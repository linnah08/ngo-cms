<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/launch.php';   // also for a site that kept an older config.php
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/mailer.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/articles.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/buffer.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/order_view.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/signer.php';   // also for a site that kept an older config.php
admin_require_login();

$page_title_admin = 'Начало';
$active_nav       = 'dashboard';

$can_sign      = admin_can_sign() && module_certificates_enabled();
$can_shop      = admin_can_manage_shop();
$can_editorial = admin_can_editorial();
$pdo           = get_pdo();
// Certificates are issued but nobody can sign them: tell admins and shop staff.
$signer_notice = (admin_is_admin() || $can_shop)
    ? signer_missing_notice_html(signing_admin(), module_certificates_enabled(), admin_is_admin())
    : '';

// ── Mail transport check: warn admins when no way to send email is configured ──
$mail_not_configured = false;
if (admin_is_admin()) {
    try { $mail_not_configured = mail_transport() === 'none'; } catch (Throwable $e) { error_log('dashboard mail_transport: ' . $e->getMessage()); }
}

// Scheduled jobs that this site needs but that aren't running (admins only — they fix it in cPanel).
$job_problems = [];
if (admin_is_admin()) {
    try {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/scheduled_jobs.php';
        $job_problems = scheduled_jobs_problems();
    } catch (Throwable $e) { error_log('dashboard scheduled_jobs: ' . $e->getMessage()); }
}

// ── Unified moderation inbox: pending comments, reviews & new contacts ──
$inbox = [];
if ($can_editorial && module_enabled_with_needs('comments_reviews')) {
    try {
        foreach ($pdo->query("SELECT author_name, content, created_at FROM comments WHERE status='pending' ORDER BY created_at DESC")->fetchAll() as $c) {
            $inbox[] = [
                'kind' => 'comment', 'icon' => '💬', 'label' => 'Коментар',
                'who' => $c['author_name'], 'context' => '',
                'snippet' => $c['content'], 'date' => $c['created_at'],
                'link' => '/admin/comments.php?source=comments&filter=pending',
            ];
        }
    } catch (Throwable $e) { /* table may not exist */ }
}
if ($can_editorial && module_enabled_with_needs('contact_form')) {
    try {
        foreach ($pdo->query("SELECT name, message, created_at FROM contact_submissions WHERE status='new' ORDER BY created_at DESC")->fetchAll() as $m) {
            $inbox[] = [
                'kind' => 'contact', 'icon' => '✉', 'label' => 'Контакт',
                'who' => $m['name'], 'context' => '',
                'snippet' => $m['message'], 'date' => $m['created_at'],
                'link' => '/admin/comments.php?source=contacts&cfilter=new',
            ];
        }
    } catch (Throwable $e) { /* table may not exist */ }
}
if ($can_shop && module_admin_page_visible('product-reviews.php')) {
    try {
        foreach ($pdo->query("SELECT r.author_name, r.content, r.created_at, r.product_id, p.name_bg AS product_name
                              FROM product_reviews r LEFT JOIN products p ON p.id = r.product_id
                              WHERE r.status='pending' ORDER BY r.created_at DESC")->fetchAll() as $r) {
            $inbox[] = [
                'kind' => 'review', 'icon' => '⭐', 'label' => 'Отзив',
                'who' => $r['author_name'], 'context' => $r['product_name'] ?? ('#' . (int)$r['product_id']),
                'snippet' => $r['content'], 'date' => $r['created_at'],
                'link' => '/admin/product-reviews.php?product_id=' . (int)$r['product_id'] . '&filter=pending',
            ];
        }
    } catch (Throwable $e) { /* table may not exist */ }
}
usort($inbox, fn($a, $b) => strcmp($b['date'], $a['date'])); // newest first

// ── Unsigned donation certs ───────────────────────────────────────────────────
$unsigned_certs = [];
if ($can_sign) {
    $stmt = $pdo->query(
        "SELECT d.id, d.formatted_number, d.generated_at, o.customer_name
         FROM documents d
         JOIN orders o ON o.id = d.order_id
         WHERE d.type = 'donation_cert' AND d.signed_at IS NULL
         ORDER BY d.generated_at ASC"
    );
    $unsigned_certs = $stmt->fetchAll();
}

// ── Paid donations without a cert ────────────────────────────────────────────
$uncerted_donations = [];
if ($can_shop && module_certificates_enabled()) {
    // Dedicated donation orders AND product orders with a donation add-on line.
    $uncerted_donations = orders_paid_donations_without_cert($pdo);
}

// ── Orders whose customer asked for an invoice that isn't issued yet ─────────
$uninvoiced_orders = [];
if ($can_shop) {
    $uninvoiced_orders = orders_needing_invoice($pdo);
}

// ── Physical orders awaiting shipping (new + confirmed, must have delivery_type) ──
// delivery_type is always set at checkout for real physical orders; filtering it
// out also drops any orders that were accidentally stored with type='physical'.
// Online payments (card / IRIS) only count once paid — an unpaid order must not
// be shipped; it shows as "Неплатена" in Поръчки instead.
$shipping_items = [];
if ($can_shop) {
    $stmt = $pdo->query(
        "SELECT id, order_number AS number, customer_name AS name,
                items, created_at, status, 'order' AS kind
         FROM orders
         WHERE type = 'physical'
           AND status IN ('new', 'confirmed')
           AND delivery_type IN ('office','apt','address','locker')
           AND (payment_status = 'paid' OR COALESCE(payment_method, '') NOT IN ('card', 'iris'))
         ORDER BY created_at ASC"
    );
    foreach ($stmt->fetchAll() as $o) {
        $items      = json_decode($o['items'] ?? '[]', true) ?: [];
        $item_count = array_sum(array_column($items, 'qty')) ?: count($items);
        $shipping_items[] = [
            'kind'    => 'order',
            'link'    => '/admin/order-view.php?id=' . (int)$o['id'],
            'number'  => $o['number'],
            'name'    => $o['name'],
            'meta'    => $item_count . ' арт.',
            'date'    => $o['created_at'],
        ];
    }

    // ── Campaign pledges awaiting shipping (reward OR arranged delivery) ───────
    // Gated at the collection step, not at the card: the "За изпращане" card is
    // shared with physical orders, so skipping the card itself would hide those
    // too. With no pledges collected the card simply renders orders only.
    if (feature_enabled('campaign')) {
        require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/pledge_shipping.php';
        foreach (pledges_awaiting_shipping($pdo) as $p) {
            // Link to order-view (label + status live there); pledge-view as fallback.
            $link = !empty($p['order_id'])
                ? '/admin/order-view.php?id=' . (int)$p['order_id']
                : '/admin/pledge-view.php?id=' . (int)$p['id'];
            $shipping_items[] = [
                'kind'   => 'pledge',
                'link'   => $link,
                'number' => $p['number'],
                'name'   => $p['name'],
                'meta'   => $p['reward_title'] ?: 'Награда',
                'date'   => $p['created_at'],
            ];
        }
    }

    usort($shipping_items, fn($a, $b) => strcmp($a['date'], $b['date']));
}

// ── Calendar: 4 weeks starting from Monday of the current week ───────────────
$tz        = new DateTimeZone('Europe/Sofia');
$today_dt  = new DateTimeImmutable('today', $tz);
$today_str = $today_dt->format('Y-m-d');

$dow_today = (int)$today_dt->format('N'); // 1=Mon … 7=Sun
$cal_start = $today_dt->modify('-' . ($dow_today - 1) . ' days');

$cal_dates = [];
for ($i = 0; $i <= 27; $i++) {
    $cal_dates[] = $cal_start->modify("+{$i} days")->format('Y-m-d');
}
$calendar = array_fill_keys($cal_dates, []);

$social_on    = module_enabled_with_needs('social');
$articles_dir = ARTICLES_PATH . '/bg';
$site_social  = [];   // articles' Buffer post ids live here: those posts are skipped in Buffer's list below
if (is_dir($articles_dir)) {
    foreach (glob($articles_dir . '/*.json') as $file) {
        $a = load_json($file);
        if (!is_array($a)) continue;
        $site_social[] = $a;
        $title = $a['title'] ?? basename($file, '.json');
        $slug  = $a['slug'] ?? '';

        // Website: draft article whose publish date falls in range
        if (article_is_scheduled($a, @filemtime($file) ?: null)) {
            $d = $a['date'];
            if (isset($calendar[$d])) {
                $calendar[$d][] = ['ch' => 'web', 'title' => $title, 'time' => 'публикуване', 'slug' => $slug, 'src' => 'site'];
            }
        }

        // The rest is social posts — not shown while „Социални мрежи“ is off (Admin → Модули).
        if (!$social_on) continue;

        // Scheduled and published social posts (rules + tests: article_social_calendar_entries()).
        foreach (article_social_calendar_entries($a, $tz) as $e) {
            if (isset($calendar[$e['date']])) {
                $calendar[$e['date']][] = ['ch' => $e['ch'], 'title' => $title, 'time' => $e['time'], 'slug' => $slug, 'src' => 'site'];
            }
        }
    }
}

// Every other post in Buffer — made in Buffer itself, on any channel, scheduled or already sent.
// Buffer's answer is kept for 10 minutes (logs/buffer-calendar-cache.json) so the page doesn't wait on it.
$buffer_failed = false;
$buffer_key    = $social_on ? setting_resolve('buffer_api_key', 'BUFFER_API_KEY') : '';
$buffer_org    = $social_on ? setting_resolve('buffer_org_id', 'BUFFER_ORG_ID') : '';
if ($buffer_key !== '' && $buffer_org !== '') {
    foreach (glob(ARTICLES_PATH . '/en/*.json') ?: [] as $file) {
        $a = load_json($file);
        if (is_array($a)) $site_social[] = $a;
    }
    $utc       = new DateTimeZone('UTC');
    $win_start = $cal_start->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
    $win_end   = $cal_start->modify('+28 days')->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
    try {
        $buffer = buffer_cached_posts(
            $_SERVER['DOCUMENT_ROOT'] . '/logs/buffer-calendar-cache.json',
            hash('sha256', $buffer_org . '|' . $win_start),
            time(),
            fn() => buffer_fetch_posts($buffer_org, $win_start, $win_end, fn(string $q) => buffer_graphql($buffer_key, $q))
        );
    } catch (Throwable $e) {
        error_log('dashboard buffer calendar: ' . $e->getMessage());
        $buffer = ['ok' => false, 'nodes' => []];
    }
    $buffer_failed = empty($buffer['ok']);
    foreach (buffer_calendar_entries($buffer['nodes'] ?? [], buffer_article_post_ids($site_social), $tz) as $e) {
        if (!isset($calendar[$e['date']])) continue;
        $calendar[$e['date']][] = [
            'ch' => $e['ch'], 'title' => $e['text'] !== '' ? $e['text'] : '(без текст)', 'time' => $e['time'], 'slug' => '',
            'src' => 'buffer', 'channel' => $e['channel'], 'link' => $e['link'], 'sent' => $e['sent'],
        ];
    }
}
// Within a day: the site's publishing first, then by time.
foreach ($calendar as &$day_events) {
    usort($day_events, fn($x, $y) => [$x['ch'] !== 'web', $x['time']] <=> [$y['ch'] !== 'web', $y['time']]);
}
unset($day_events);

// ── Locale helpers ────────────────────────────────────────────────────────────
$bg_days_short   = ['', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Нд'];
$bg_months_short = ['', 'яну', 'фев', 'мар', 'апр', 'май', 'юни', 'юли', 'авг', 'сеп', 'окт', 'ное', 'дек'];

$ch_labels = ['web' => 'Сайт', 'fb' => 'FB', 'ig' => 'IG', 'igs' => 'IGS', 'li' => 'LI',
              'twitter' => 'X', 'threads' => 'TH', 'bluesky' => 'BS', 'mastodon' => 'MA', 'tiktok' => 'TT',
              'youtube' => 'YT', 'pinterest' => 'PI', 'googlebusiness' => 'GB', 'startpage' => 'SP',
              'substack' => 'SS', 'whatsapp' => 'WA'];
// Full names, for the popup and for screen readers.
$ch_names = ['web' => 'Сайт', 'fb' => 'Facebook', 'ig' => 'Instagram', 'igs' => 'Instagram Story', 'li' => 'LinkedIn',
             'twitter' => 'X', 'threads' => 'Threads', 'bluesky' => 'Bluesky', 'mastodon' => 'Mastodon', 'tiktok' => 'TikTok',
             'youtube' => 'YouTube', 'pinterest' => 'Pinterest', 'googlebusiness' => 'Google Business', 'startpage' => 'Start Page',
             'substack' => 'Substack', 'whatsapp' => 'WhatsApp'];
$ch_other_color = 'background:#eceff1;color:#37474f;';
// Small globe on entries made from the site; entries made in Buffer have none.
$site_icon = '<svg aria-hidden="true" focusable="false" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" style="margin-right:3px;flex:0 0 auto;"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20"/></svg>';
$ch_colors = [
    'web' => 'background:#e4f0f5;color:#0387A5;',
    'fb'  => 'background:#e8f0fe;color:#1877f2;',
    'ig'  => 'background:#fce4ec;color:#c2185b;',
    'igs' => 'background:#fef3c7;color:#b45309;',
    'li'  => 'background:#e3f2fd;color:#0a66c2;',
];

// Relative time in Bulgarian for the inbox.
if (!function_exists('dash_time_ago')) {
    function dash_time_ago(string $datetime): string {
        $ts = strtotime($datetime);
        if ($ts === false) return '';
        $diff = time() - $ts;
        if ($diff < 60)     return 'току-що';
        if ($diff < 3600)   return 'преди ' . (int)($diff / 60) . ' мин';
        if ($diff < 86400)  return 'преди ' . (int)($diff / 3600) . ' ч';
        if ($diff < 172800) return 'вчера';
        if ($diff < 604800) return 'преди ' . (int)($diff / 86400) . ' дни';
        return date('d.m.Y', $ts);
    }
}
// Single-line snippet from possibly-HTML text.
if (!function_exists('dash_snippet')) {
    function dash_snippet(string $text, int $len = 60): string {
        $t = trim(preg_replace('/\s+/', ' ', strip_tags($text)));
        return mb_strimwidth($t, 0, $len, '…');
    }
}

require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-header.php';
?>

<div class="admin-page-header">
  <h1>Добре дошли, <?= h($current_user['name'] ?? 'Admin') ?></h1>
</div>

<?php foreach (flash_get() as $_f): ?>
<div role="status" style="padding:.85rem 1.1rem;border-radius:8px;margin-bottom:.75rem;font-size:.92rem;<?= $_f['type'] === 'success' ? 'background:#e6f4ea;border:1px solid #a8d5b0;color:#1b5e2a;' : 'background:#fdf0ef;border:1px solid #f0c4c0;color:#7a2318;' ?>"><?= h($_f['message']) ?></div>
<?php endforeach; ?>

<?php
// ── Go-live checklist (includes/launch.php) ───────────────────────────────────
// Until every item is done: before launch it leads to „Пусни сайта“; after,
// it keeps reminding of what is still missing.
if (admin_is_admin()):
    $_launched   = site_launched();
    $_checklist  = launch_checklist();
    $_open       = array_values(array_filter($_checklist, fn($i) => !$i['done']));
    $_req_open   = count(array_filter($_open, fn($i) => $i['required']));
    if (!$_launched || $_open):
?>
<section id="go-live" aria-labelledby="go-live-title" style="background:#fff;border:1px solid var(--border);border-left:4px solid <?= $_req_open ? '#b45309' : 'var(--teal)' ?>;border-radius:8px;padding:1.1rem 1.25rem;margin-bottom:1rem;">
  <h2 id="go-live-title" style="font-size:1.1rem;margin:0 0 .3rem;">
    <?= $_launched ? 'Какво още липсва' : 'Преди да пуснете сайта' ?>
  </h2>
  <p style="margin:0 0 .9rem;font-size:.9rem;line-height:1.5;color:var(--text-muted);">
    <?php if (!$_launched): ?>
      Сайтът още не е отворен за посетители — те виждат страница „Скоро отваряме“, а вие виждате истинския сайт.
      <?= $_req_open ? 'Изпълнете задължителните задачи, после натиснете „Пусни сайта“.' : 'Всички задължителни задачи са готови — можете да пуснете сайта.' ?>
    <?php else: ?>
      <?= $_req_open ? 'Някои неща, които законът изисква, все още липсват.' : 'Сайтът работи. Тези неща не са задължителни, но силно препоръчваме да ги настроите.' ?>
    <?php endif; ?>
  </p>
  <ul style="list-style:none;margin:0;padding:0;display:grid;gap:.4rem;">
  <?php foreach ($_checklist as $_i): if ($_launched && $_i['done']) continue; ?>
    <li style="display:flex;gap:.6rem;align-items:flex-start;padding:.55rem .7rem;border-radius:6px;background:<?= $_i['done'] ? '#f3f8f4' : 'var(--warm-grey,#f6f5f2)' ?>;">
      <span aria-hidden="true" style="flex:0 0 1.3rem;font-weight:700;color:<?= $_i['done'] ? '#2d6a35' : ($_i['required'] ? '#b45309' : '#6b7280') ?>;"><?= $_i['done'] ? '✓' : ($_i['required'] ? '!' : '○') ?></span>
      <span style="flex:1;min-width:0;font-size:.9rem;line-height:1.45;">
        <strong><?= h($_i['label']) ?></strong>
        <span style="font-size:.8rem;color:var(--text-muted);"> — <?= $_i['done'] ? 'готово' : ($_i['required'] ? 'задължително' : 'препоръчително') ?></span>
        <?php if (!$_i['done']): ?><br><span style="color:var(--text-muted);"><?= h($_i['why']) ?></span><?php endif; ?>
      </span>
      <?php if (!$_i['done']): ?>
      <a href="<?= h($_i['href']) ?>" style="flex:0 0 auto;align-self:center;font-weight:600;font-size:.85rem;color:var(--teal);white-space:nowrap;">Попълнете<span style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;"> — <?= h($_i['label']) ?></span></a>
      <?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
  <?php if (!$_launched): ?>
  <form method="POST" action="/admin/launch.php" style="margin:1rem 0 0;">
    <?= csrf_field() ?>
    <button type="submit" class="btn btn--primary" <?= $_req_open ? 'disabled aria-describedby="go-live-why"' : '' ?>
            style="min-height:44px;<?= $_req_open ? 'background:#e5e7eb;border-color:#e5e7eb;color:#6b7280;cursor:not-allowed;box-shadow:none;' : '' ?>">Пусни сайта</button>
    <?php if ($_req_open): ?>
    <span id="go-live-why" style="margin-left:.6rem;font-size:.85rem;color:var(--text-muted);"><?= h(launch_tasks_left($_req_open)) ?></span>
    <?php endif; ?>
  </form>
  <?php endif; ?>
</section>
<?php endif; endif; ?>

<?php if ($mail_not_configured): ?>
<div role="alert" style="display:flex;flex-wrap:wrap;align-items:center;gap:.75rem 1rem;background:#fdf0ef;border:1px solid #f0c4c0;border-left:4px solid #c0392b;border-radius:8px;padding:.9rem 1.1rem;margin-bottom:.75rem;color:#7a2318;">
  <div style="flex:1 1 320px;min-width:0;font-size:.9rem;line-height:1.5;">
    <strong style="display:block;color:#c0392b;margin-bottom:.15rem;">Сайтът не изпраща имейли</strong>
    Писмата за забравена парола, потвържденията на поръчки и съобщенията от формата за контакт не достигат до никого,
    защото не е настроен имейл сървър.
  </div>
  <a href="/admin/email-settings.php" style="flex:0 0 auto;display:inline-block;background:#c0392b;color:#fff;text-decoration:none;font-weight:600;font-size:.85rem;padding:.55rem 1rem;border-radius:6px;">Настрой имейла</a>
</div>
<?php endif; ?>

<?php if ($job_problems): ?>
<div role="alert" style="display:flex;flex-wrap:wrap;align-items:center;gap:.75rem 1rem;background:#fdf0ef;border:1px solid #f0c4c0;border-left:4px solid #c0392b;border-radius:8px;padding:.9rem 1.1rem;margin-bottom:.75rem;color:#7a2318;">
  <div style="flex:1 1 320px;min-width:0;font-size:.9rem;line-height:1.5;">
    <strong style="display:block;color:#c0392b;margin-bottom:.15rem;">
      <?= count($job_problems) === 1 ? 'Една автоматична задача не работи' : count($job_problems) . ' автоматични задачи не работят' ?>
    </strong>
    <ul style="margin:.2rem 0 0;padding-left:1.1rem;">
      <?php foreach ($job_problems as $jk => $p): ?>
        <li>
          <a href="/admin/scheduled-jobs.php#job-<?= h($jk) ?>" style="color:inherit;font-weight:600;"><?= h($p['job']['label']) ?></a> —
          <?= $p['status'] === 'late'
              ? 'спряла, последно ' . h(scheduled_jobs_ago((int) $p['last'], time()))
              : 'не е настроена' ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
  <a href="/admin/scheduled-jobs.php" style="flex:0 0 auto;display:inline-block;background:#c0392b;color:#fff;text-decoration:none;font-weight:600;font-size:.85rem;padding:.55rem 1rem;border-radius:6px;">Как да <?= count($job_problems) === 1 ? 'я' : 'ги' ?> настроя</a>
</div>
<?php endif; ?>

<?= $signer_notice /* built from fixed text, see signer_missing_notice_html() */ ?>

<?php if ($can_editorial || $can_shop): ?>
<?php
  $kind_pill = [
      'review'  => 'background:#fff4e0;color:#b8860b;',
      'comment' => 'background:#e8f0fe;color:#1877f2;',
      'contact' => 'background:#e6f4ea;color:#2d6a35;',
  ];
?>
<div style="background:#fff;border:1px solid var(--border);border-radius:8px;padding:.85rem 1rem;margin-bottom:.75rem;">
  <div style="display:flex;align-items:center;gap:.4rem;margin-bottom:.6rem;">
    <h3 style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);margin:0;flex:1;">Нуждае се от внимание</h3>
    <?php if ($inbox): ?>
    <span style="display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 5px;border-radius:10px;font-size:.67rem;font-weight:700;color:#fff;background:#c0392b;"><?= count($inbox) ?></span>
    <?php endif; ?>
  </div>
  <?php if (!$inbox): ?>
    <p style="font-size:.78rem;color:var(--text-muted);font-style:italic;margin:0;">Няма нищо за преглед.</p>
  <?php else: ?>
    <div style="max-height:240px;overflow-y:auto;">
    <?php foreach ($inbox as $it): ?>
      <a href="<?= h($it['link']) ?>"
         style="display:flex;align-items:center;gap:.5rem;padding:.4rem .5rem;border-radius:4px;font-size:.78rem;background:#fff;margin-bottom:.28rem;border:1px solid var(--border);text-decoration:none;color:inherit;"
         onmouseover="this.style.background='var(--warm-grey)'" onmouseout="this.style.background='#fff'">
        <span style="<?= $kind_pill[$it['kind']] ?? '' ?>display:inline-flex;align-items:center;gap:.25rem;padding:.1rem .45rem;border-radius:3px;font-size:.68rem;font-weight:700;flex-shrink:0;white-space:nowrap;"><?= $it['icon'] ?> <?= h($it['label']) ?></span>
        <span style="font-weight:600;flex-shrink:0;max-width:11rem;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= h($it['who']) ?><?php if ($it['context'] !== ''): ?> · <?= h($it['context']) ?><?php endif; ?></span>
        <span style="color:var(--text-muted);flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= h(dash_snippet($it['snippet'])) ?></span>
        <span style="color:var(--text-muted);font-size:.68rem;white-space:nowrap;flex-shrink:0;"><?= h(dash_time_ago($it['date'])) ?></span>
        <span style="font-size:.68rem;color:var(--teal);font-weight:600;flex-shrink:0;">Виж →</span>
      </a>
    <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($can_sign || $can_shop): ?>
<div style="display:flex;flex-wrap:wrap;gap:.75rem;margin-bottom:.75rem;align-items:flex-start;">

  <?php if ($can_sign): ?>
  <!-- Unsigned donation certs -->
  <div style="flex:1 1 260px;min-width:0;background:#fff;border:1px solid var(--border);border-radius:8px;padding:.85rem 1rem;">
    <div style="display:flex;align-items:center;gap:.4rem;margin-bottom:.6rem;">
      <h3 style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);margin:0;flex:1;">Сертификати за подписване</h3>
      <?php if ($unsigned_certs): ?>
      <span style="display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 5px;border-radius:10px;font-size:.67rem;font-weight:700;color:#fff;background:#c0392b;"><?= count($unsigned_certs) ?></span>
      <?php endif; ?>
    </div>
    <?php if (!$unsigned_certs): ?>
      <p style="font-size:.78rem;color:var(--text-muted);font-style:italic;margin:0;">Всички сертификати са подписани.</p>
    <?php else: ?>
      <div style="max-height:168px;overflow-y:auto;">
      <?php foreach ($unsigned_certs as $c): ?>
      <form method="POST" action="/admin/sign-document.php" style="margin:0 0 .28rem;">
        <?= csrf_field() ?>
        <input type="hidden" name="doc_id" value="<?= (int)$c['id'] ?>">
        <button type="submit"
           style="width:100%;display:flex;align-items:center;gap:.45rem;padding:.35rem .5rem;border-radius:4px;font-size:.76rem;background:#fff;border:1px solid var(--border);color:inherit;cursor:pointer;font-family:inherit;text-align:left;"
           onmouseover="this.style.background='var(--warm-grey)'" onmouseout="this.style.background='#fff'">
          <span style="width:6px;height:6px;border-radius:50%;flex-shrink:0;background:#c0392b;"></span>
          <span style="font-weight:600;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= h($c['formatted_number']) ?></span>
          <span style="color:var(--text-muted);font-size:.68rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:8rem;"><?= h($c['customer_name']) ?></span>
          <span style="font-size:.68rem;color:var(--teal);font-weight:600;flex-shrink:0;">Подпиши →</span>
        </button>
      </form>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($can_shop): ?>
  <?php if (module_certificates_enabled()): ?>
  <!-- Paid donations without a cert -->
  <div style="flex:1 1 260px;min-width:0;background:#fff;border:1px solid var(--border);border-radius:8px;padding:.85rem 1rem;">
    <div style="display:flex;align-items:center;gap:.4rem;margin-bottom:.6rem;">
      <h3 style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);margin:0;flex:1;">Дарения без сертификат</h3>
      <?php if ($uncerted_donations): ?>
      <span style="display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 5px;border-radius:10px;font-size:.67rem;font-weight:700;color:#fff;background:var(--teal);"><?= count($uncerted_donations) ?></span>
      <?php endif; ?>
    </div>
    <?php if (!$uncerted_donations): ?>
      <p style="font-size:.78rem;color:var(--text-muted);font-style:italic;margin:0;">Всички дарения имат сертификат.</p>
    <?php else: ?>
      <form method="POST" action="/admin/donation-cert-not-needed.php" id="uncerted-form" style="margin:0;">
      <?= csrf_field() ?>
      <div style="max-height:168px;overflow-y:auto;">
      <?php foreach ($uncerted_donations as $don): ?>
      <?php $don_meta = trim((string)$don['customer_name']); ?>
      <div style="display:flex;align-items:stretch;gap:.4rem;margin-bottom:.3rem;">
        <input type="checkbox" name="ids[]" value="<?= (int)$don['id'] ?>" class="uncerted-cb"
               aria-label="Избери <?= h($don['order_number']) ?>"
               style="width:16px;height:16px;margin:0;align-self:center;flex-shrink:0;cursor:pointer;">
        <a href="/admin/order-view.php?id=<?= (int)$don['id'] ?>"
           style="flex:1 1 0;min-width:0;display:flex;flex-direction:column;justify-content:center;gap:.1rem;padding:.3rem .45rem;border-radius:4px;font-size:.76rem;line-height:1.25;background:#fff;border:1px solid var(--border);text-decoration:none;color:inherit;"
           onmouseover="this.style.background='var(--warm-grey)'" onmouseout="this.style.background='#fff'">
          <span style="display:flex;flex-wrap:wrap;align-items:baseline;column-gap:.4rem;min-width:0;">
            <span style="flex:1 1 auto;min-width:0;font-weight:600;overflow-wrap:anywhere;"><?= h($don['order_number']) ?></span>
            <span style="flex-shrink:0;font-size:.7rem;white-space:nowrap;"><?= format_eur((float)$don['donation_eur']) ?></span>
          </span>
          <span style="display:flex;align-items:baseline;gap:.4rem;font-size:.68rem;min-width:0;">
            <span style="flex:1;min-width:0;color:var(--text-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= h($don_meta) ?></span>
            <span style="flex-shrink:0;color:var(--teal);font-weight:600;white-space:nowrap;">Генерирай →</span>
          </span>
        </a>
        <button type="submit" name="only" value="<?= (int)$don['id'] ?>"
                title="Това дарение не се нуждае от сертификат — махни го от списъка"
                aria-label="<?= h($don['order_number']) ?>: сертификатът не е нужен"
                style="flex:0 0 4.6rem;padding:.25rem .3rem;border-radius:4px;font-size:.66rem;line-height:1.2;font-family:inherit;background:#fff;border:1px solid var(--border);color:var(--text-muted);cursor:pointer;text-align:center;">Не е нужен</button>
      </div>
      <?php endforeach; ?>
      </div>
      <div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;margin-top:.45rem;padding-top:.45rem;border-top:1px solid var(--border);font-size:.74rem;">
        <label style="display:inline-flex;align-items:center;gap:.35rem;cursor:pointer;margin:0;font-size:.74rem;font-weight:400;text-transform:none;letter-spacing:normal;color:inherit;">
          <input type="checkbox" id="uncerted-all" style="width:16px;height:16px;margin:0;cursor:pointer;"> Избери всички
        </label>
        <button type="submit" id="uncerted-bulk" disabled
                style="margin-left:auto;padding:.3rem .6rem;border-radius:4px;font-size:.72rem;font-family:inherit;font-weight:600;background:#fff;border:1px solid var(--border);color:var(--text-muted);cursor:pointer;white-space:nowrap;">Не е нужен сертификат</button>
      </div>
      </form>
      <script>
      (function () {
        var form = document.getElementById('uncerted-form');
        var all  = document.getElementById('uncerted-all');
        var bulk = document.getElementById('uncerted-bulk');
        var cbs  = form.querySelectorAll('.uncerted-cb');
        function sync() {
          var n = 0;
          cbs.forEach(function (cb) { if (cb.checked) n++; });
          bulk.disabled = n === 0;
          bulk.style.opacity = n === 0 ? '.55' : '1';
          bulk.style.cursor = n === 0 ? 'default' : 'pointer';
          bulk.textContent = n === 0 ? 'Не е нужен сертификат'
                                     : 'Не е нужен сертификат (' + n + ')';
          all.checked = n === cbs.length;
          all.indeterminate = n > 0 && n < cbs.length;
        }
        all.addEventListener('change', function () {
          cbs.forEach(function (cb) { cb.checked = all.checked; });
          sync();
        });
        cbs.forEach(function (cb) { cb.addEventListener('change', sync); });
        sync();
      })();
      </script>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <!-- Orders that asked for an invoice that isn't issued yet -->
  <section aria-labelledby="uninvoiced-title" style="flex:1 1 260px;min-width:0;background:#fff;border:1px solid var(--border);border-radius:8px;padding:.85rem 1rem;">
    <div style="display:flex;align-items:center;gap:.4rem;margin-bottom:.6rem;">
      <h3 id="uninvoiced-title" style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);margin:0;flex:1;">За фактуриране</h3>
      <?php if ($uninvoiced_orders): ?>
      <span aria-label="<?= count($uninvoiced_orders) ?> поръчки чакат фактура" style="display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 5px;border-radius:10px;font-size:.67rem;font-weight:700;color:#fff;background:var(--teal);"><?= count($uninvoiced_orders) ?></span>
      <?php endif; ?>
    </div>
    <?php if (!$uninvoiced_orders): ?>
      <p style="font-size:.78rem;color:var(--text-muted);font-style:italic;margin:0;">Няма поръчки, които чакат фактура.</p>
    <?php else: ?>
      <div style="max-height:168px;overflow-y:auto;">
      <?php foreach ($uninvoiced_orders as $inv):
        $inv_who = $inv['company_name'] !== '' ? $inv['company_name'] : $inv['customer_name'];
      ?>
      <a href="/admin/order-view.php?id=<?= (int)$inv['id'] ?>"
         style="display:flex;flex-direction:column;gap:.1rem;padding:.3rem .45rem;border-radius:4px;font-size:.76rem;line-height:1.25;background:#fff;margin-bottom:.3rem;border:1px solid var(--border);text-decoration:none;color:inherit;"
         onmouseover="this.style.background='var(--warm-grey)'" onmouseout="this.style.background='#fff'">
        <span style="display:flex;flex-wrap:wrap;align-items:baseline;column-gap:.4rem;min-width:0;">
          <span style="flex:1 1 auto;min-width:0;font-weight:600;overflow-wrap:anywhere;"><?= h($inv['order_number']) ?></span>
          <span style="flex-shrink:0;font-size:.7rem;white-space:nowrap;"><?= format_eur((float)$inv['total_eur']) ?></span>
        </span>
        <span style="display:flex;align-items:baseline;gap:.4rem;font-size:.68rem;min-width:0;">
          <span style="flex:1;min-width:0;color:var(--text-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= h($inv_who) ?></span>
          <span style="flex-shrink:0;color:var(--teal);font-weight:600;white-space:nowrap;">Издай фактура →</span>
        </span>
      </a>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- Physical orders + pledges awaiting shipping -->
  <div style="flex:1 1 260px;min-width:0;background:#fff;border:1px solid var(--border);border-radius:8px;padding:.85rem 1rem;">
    <div style="display:flex;align-items:center;gap:.4rem;margin-bottom:.6rem;">
      <h3 style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);margin:0;flex:1;">За изпращане</h3>
      <?php if ($shipping_items): ?>
      <span style="display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 5px;border-radius:10px;font-size:.67rem;font-weight:700;color:#fff;background:var(--amber);"><?= count($shipping_items) ?></span>
      <?php endif; ?>
    </div>
    <?php if (!$shipping_items): ?>
      <p style="font-size:.78rem;color:var(--text-muted);font-style:italic;margin:0;">Няма неизпратени поръчки.</p>
    <?php else: ?>
      <div style="max-height:168px;overflow-y:auto;">
      <?php foreach ($shipping_items as $s):
        $dot = $s['kind'] === 'pledge' ? 'var(--green-dark)' : 'var(--amber)';
      ?>
      <a href="<?= h($s['link']) ?>"
         style="display:flex;align-items:center;gap:.45rem;padding:.35rem .5rem;border-radius:4px;font-size:.76rem;background:#fff;margin-bottom:.28rem;border:1px solid var(--border);text-decoration:none;color:inherit;"
         onmouseover="this.style.background='var(--warm-grey)'" onmouseout="this.style.background='#fff'">
        <span style="width:6px;height:6px;border-radius:50%;flex-shrink:0;background:<?= $dot ?>;"></span>
        <span style="font-weight:600;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= h($s['number']) ?></span>
        <span style="color:var(--text-muted);font-size:.68rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:9rem;"><?= h($s['name']) ?> · <?= h($s['meta']) ?></span>
        <span style="font-size:.68rem;color:var(--teal);font-weight:600;flex-shrink:0;">Виж →</span>
      </a>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

</div>
<?php endif; ?>

<!-- Calendar: 4 weeks -->
<div style="background:#fff;border:1px solid var(--border);border-radius:8px;padding:.85rem 1rem;">
  <div style="display:flex;align-items:center;gap:.6rem;margin-bottom:.75rem;">
    <h3 style="font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);margin:0;">Планирано съдържание</h3>
    <span style="font-size:.72rem;color:var(--text-muted);">
      <?php
      $first_dt = new DateTimeImmutable($cal_dates[0],  $tz);
      $last_dt  = new DateTimeImmutable($cal_dates[27], $tz);
      $range    = $first_dt->format('j') . ' ' . $bg_months_short[(int)$first_dt->format('n')];
      if ($first_dt->format('Y') !== $last_dt->format('Y')) {
          $range .= ' ' . $first_dt->format('Y');
      }
      $range .= ' — ' . $last_dt->format('j') . ' ' . $bg_months_short[(int)$last_dt->format('n')] . ' ' . $last_dt->format('Y');
      echo h($range);
      ?>
    </span>
  </div>
  <div style="display:grid;grid-template-columns:repeat(7,1fr);gap:.4rem;">
    <!-- Day-of-week header row -->
    <?php foreach (['Пн','Вт','Ср','Чт','Пт','Сб','Нд'] as $dow_hdr): ?>
    <div style="text-align:center;font-size:.67rem;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.04em;padding-bottom:.3rem;"><?= $dow_hdr ?></div>
    <?php endforeach; ?>
    <!-- Day cells -->
    <?php foreach ($cal_dates as $date_str):
      $cell_dt  = new DateTimeImmutable($date_str, $tz);
      $day_num  = (int)$cell_dt->format('j');
      $is_today = ($date_str === $today_str);
      $events   = $calendar[$date_str];
    ?>
    <div style="background:<?= $is_today ? '#f0f9fc' : 'var(--off-white)' ?>;border:1px solid <?= $is_today ? 'var(--teal)' : 'var(--border)' ?>;border-radius:6px;padding:.4rem .35rem;min-height:58px;display:flex;flex-direction:column;gap:.2rem;">
      <div style="font-size:.68rem;font-weight:700;color:<?= $is_today ? 'var(--teal)' : 'var(--text-muted)' ?>;margin-bottom:.1rem;"><?= $day_num ?><?= $is_today ? ' ●' : '' ?></div>
      <div style="display:flex;flex-wrap:wrap;gap:2px;">
        <?php foreach ($events as $ev):
          $from_site = ($ev['src'] ?? 'site') === 'site';
          $ch_name   = $ch_names[$ev['ch']] ?? $ev['ch'];
        ?>
        <button type="button"
          onclick="dashPopShow(this)"
          aria-label="<?= h($ch_name . ($from_site ? ', от сайта' : ', от Buffer') . ', ' . $ev['time'] . ': ' . $ev['title']) ?>"
          data-ch="<?= h($ev['ch']) ?>"
          data-ch-name="<?= h($ch_name) ?>"
          data-src="<?= $from_site ? 'site' : 'buffer' ?>"
          data-title="<?= h($ev['title']) ?>"
          data-time="<?= h($ev['time']) ?>"
          data-slug="<?= h($ev['slug']) ?>"
          data-channel="<?= h($ev['channel'] ?? '') ?>"
          data-link="<?= h($ev['link'] ?? '') ?>"
          data-sent="<?= !empty($ev['sent']) ? '1' : '' ?>"
          style="<?= $ch_colors[$ev['ch']] ?? $ch_other_color ?>display:inline-flex;align-items:center;padding:2px 5px;border-radius:3px;font-size:.62rem;font-weight:700;cursor:pointer;border:none;font-family:inherit;line-height:1.4;"
          onmouseover="this.style.opacity='.75'" onmouseout="this.style.opacity='1'"
        ><?= $from_site ? $site_icon : '' ?><?= h($ch_labels[$ev['ch']] ?? strtoupper(substr($ev['ch'], 0, 2))) ?></button>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php if ($buffer_key !== '' && $buffer_org !== ''): ?>
  <p style="display:flex;align-items:center;gap:.3rem;flex-wrap:wrap;font-size:.72rem;color:var(--text-muted);margin:.6rem 0 0;">
    <span style="display:inline-flex;align-items:center;color:#0387A5;"><?= $site_icon ?></span>
    направено от сайта · без иконка — направено направо в Buffer
  </p>
  <?php endif; ?>
  <?php if ($buffer_failed): ?>
  <p role="status" style="font-size:.78rem;color:#8a4b00;background:#fff4e5;border:1px solid #f0c48a;border-radius:6px;padding:.45rem .65rem;margin:.6rem 0 0;">
    <span aria-hidden="true">⚠</span> Публикациите, направени направо в Buffer, не можаха да се заредят. Тук се виждат само тези от сайта. Ще опитаме отново след 2 минути.
  </p>
  <?php endif; ?>
</div>

<!-- Popup overlay (transparent, closes popup on click outside) -->
<div id="dashPopOverlay" onclick="dashPopClose()"
     style="display:none;position:fixed;inset:0;z-index:999;"></div>

<!-- Popup card -->
<div id="dashPop"
     style="display:none;position:fixed;z-index:1000;background:#fff;border:1px solid var(--border);border-radius:8px;box-shadow:0 8px 32px rgba(0,0,0,.15);padding:.9rem 1rem 1rem;min-width:210px;max-width:290px;">
  <button type="button" onclick="dashPopClose()" aria-label="Затвори"
          style="position:absolute;top:0;right:0;min-width:44px;min-height:44px;background:none;border:none;cursor:pointer;font-size:.9rem;color:var(--text-muted);line-height:1;padding:0;"><span aria-hidden="true">✕</span></button>
  <div id="dashPopCh"    style="display:inline-block;padding:2px 8px;border-radius:3px;font-size:.7rem;font-weight:700;margin-bottom:.5rem;"></div>
  <div id="dashPopTitle" style="font-weight:700;color:var(--text);margin-bottom:.3rem;font-size:.85rem;line-height:1.35;"></div>
  <div id="dashPopTime"  style="color:var(--text-muted);font-size:.75rem;margin-bottom:.3rem;"></div>
  <div id="dashPopSrc"   style="color:var(--text-muted);font-size:.72rem;margin-bottom:.55rem;"></div>
  <a id="dashPopLink" href="#"
     style="font-size:.75rem;color:var(--teal);font-weight:600;text-decoration:none;">Редактирай статията →</a>
</div>

<script>
(function () {
  var chStyle = {
    web: 'background:#e4f0f5;color:#0387A5;',
    fb:  'background:#e8f0fe;color:#1877f2;',
    ig:  'background:#fce4ec;color:#c2185b;',
    igs: 'background:#fef3c7;color:#b45309;',
    li:  'background:#e3f2fd;color:#0a66c2;'
  };
  var chLabel = { web: 'Сайт', fb: 'Facebook', ig: 'Instagram', igs: 'Instagram Story', li: 'LinkedIn' };

  window.dashPopShow = function (btn) {
    var ch    = btn.dataset.ch;
    var title = btn.dataset.title;
    var time  = btn.dataset.time;
    var slug  = btn.dataset.slug;

    var fromSite = btn.dataset.src !== 'buffer';
    var channel  = btn.dataset.channel || '';

    var chEl = document.getElementById('dashPopCh');
    chEl.textContent = (btn.dataset.chName || chLabel[ch] || ch) + (channel ? ' · ' + channel : '');
    chEl.setAttribute('style',
      (chStyle[ch] || 'background:#eceff1;color:#37474f;') +
      'display:inline-block;padding:2px 8px;border-radius:3px;font-size:.7rem;font-weight:700;margin-bottom:.5rem;'
    );
    document.getElementById('dashPopTitle').textContent = title;
    document.getElementById('dashPopTime').textContent  = '🕐 ' + time + (btn.dataset.sent ? ' · публикувано' : '');
    document.getElementById('dashPopSrc').textContent   = fromSite ? 'Направено от сайта' : 'Направено направо в Buffer';

    var link = document.getElementById('dashPopLink');
    if (fromSite) {
      link.href = '/admin/article-edit.php?slug=' + encodeURIComponent(slug);
      link.textContent = 'Редактирай статията →';
      link.removeAttribute('target');
      link.removeAttribute('rel');
    } else {
      var live = btn.dataset.sent && btn.dataset.link;
      link.href = live ? btn.dataset.link : 'https://publish.buffer.com/calendar';
      link.textContent = live ? 'Виж публикацията →' : 'Отвори в Buffer →';
      link.target = '_blank';
      link.rel = 'noopener';
    }

    var rect = btn.getBoundingClientRect();
    var pop  = document.getElementById('dashPop');
    pop.style.display = 'block';
    pop.style.top  = (rect.bottom + 6) + 'px';
    pop.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - 298)) + 'px';
    document.getElementById('dashPopOverlay').style.display = 'block';
  };

  window.dashPopClose = function () {
    document.getElementById('dashPop').style.display = 'none';
    document.getElementById('dashPopOverlay').style.display = 'none';
  };
})();
</script>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-footer.php'; ?>
