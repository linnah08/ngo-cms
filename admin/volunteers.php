<?php
/**
 * Admin → Доброволци: volunteers and their personal links, the young people
 * (cases) each one accompanies with their limits, and the guide volunteers
 * see on their page and get by email. Module "volunteers".
 */
$page_title_admin = 'Доброволци';
$active_nav       = 'volunteers';
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteers.php';

admin_require_login();
admin_require_admin();
module_admin_guard('volunteers');

$pdo = get_pdo();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        http_response_code(400);
        exit('Страницата беше отворена твърде дълго. Презаредете я и опитайте отново.');
    }
    $action = (string) ($_POST['action'] ?? '');
    $vid    = (int) ($_POST['volunteer_id'] ?? 0);
    $vol    = null;
    if ($vid > 0) {
        $st = $pdo->prepare('SELECT * FROM volunteers WHERE id = ?');
        $st->execute([$vid]);
        $vol = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    switch ($action) {
        case 'add_volunteer':
            $name  = trim((string) ($_POST['name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                flash_set('error', 'Попълнете име и имейл на доброволеца. Имейлът ни трябва, за да му пишем, когато преведем парите.');
                break;
            }
            volunteer_create($pdo, mb_substr($name, 0, 200), mb_substr($email, 0, 200), mb_substr($phone, 0, 50));
            flash_set('success', 'Доброволецът е добавен. Копирайте линка му от таблицата и му го изпратете.');
            break;

        case 'new_link':
            if (!$vol) { flash_set('error', 'Този доброволец не съществува.'); break; }
            volunteer_regenerate_token($pdo, $vid);
            flash_set('success', 'Новият линк на ' . $vol['name'] . ' е готов. Старият вече не работи — изпратете му новия.');
            break;

        case 'set_active':
            if (!$vol) { flash_set('error', 'Този доброволец не съществува.'); break; }
            $on = ($_POST['active'] ?? '') === '1';
            $pdo->prepare('UPDATE volunteers SET active = ? WHERE id = ?')->execute([$on ? 1 : 0, $vid]);
            flash_set('success', $on ? 'Линкът на ' . $vol['name'] . ' работи отново.' : 'Линкът на ' . $vol['name'] . ' е спрян.');
            break;

        case 'add_case':
            $name  = trim((string) ($_POST['display_name'] ?? ''));
            $limit = trim(str_replace(',', '.', (string) ($_POST['limit_eur'] ?? '')));
            if (!$vol) { flash_set('error', 'Изберете доброволец.'); break; }
            if ($name === '') { flash_set('error', 'Попълнете име и инициал на младия човек, например „Петър П.“.'); break; }
            if ($limit !== '' && (!is_numeric($limit) || (float) $limit <= 0)) {
                flash_set('error', 'Лимитът трябва да е сума в евро, например 150. Оставете го празно за общия лимит.');
                break;
            }
            $case_id = volunteer_case_create($pdo, mb_substr($name, 0, 100), $vid, $limit === '' ? null : round((float) $limit, 2));
            $token = volunteer_link_token($vol);
            $send  = ($_POST['send_guide'] ?? '') === '1';
            $mailed = false;
            if ($send && $token !== null && $vol['active']) {
                require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/mailer.php';
                $case = ['id' => $case_id, 'limit_eur' => $limit === '' ? null : $limit];
                $mail = volunteer_guide_email((string) $vol['name'], $name, volunteer_link_url($token), volunteer_case_remaining($pdo, $case), volunteer_guide_html('bg'));
                $mailed = send_mail((string) $vol['email'], $mail['subject'], email_wrap($mail['body']));
            }
            flash_set('success', $name . ' е свързан(а) с ' . $vol['name'] . '. '
                . (!$send ? 'Както избрахте, не изпратихме гайда по имейл — изпратете линка ръчно, ако е нужно.'
                   : ($mailed ? 'Изпратихме на доброволеца гайда и линка по имейл.' : 'Гайдът не беше изпратен по имейл — изпратете линка ръчно.')));
            break;

        case 'close_case':
            $pdo->prepare('UPDATE volunteer_cases SET closed_at = NOW() WHERE id = ? AND closed_at IS NULL')->execute([(int) ($_POST['case_id'] ?? 0)]);
            flash_set('success', 'Случаят е приключен. Доброволецът вече не може да изпраща разходи за него.');
            break;

        case 'save_settings':
            $limit = trim(str_replace(',', '.', (string) ($_POST['case_limit'] ?? '')));
            if ($limit !== '' && (!is_numeric($limit) || (float) $limit <= 0)) {
                flash_set('error', 'Лимитът трябва да е сума в евро, например 150.');
                break;
            }
            setting_set('volunteers_case_limit', $limit);
            setting_set('volunteers_guide_bg', (string) ($_POST['guide_bg'] ?? ''));
            setting_set('volunteers_guide_en', (string) ($_POST['guide_en'] ?? ''));
            flash_set('success', 'Гайдът и лимитът са запазени.');
            break;

        default:
            flash_set('error', 'Непознато действие. Презаредете страницата и опитайте отново.');
    }
    header('Location: /admin/volunteers.php');
    http_response_code(302);
    exit;
}

$volunteers = $pdo->query('SELECT * FROM volunteers ORDER BY active DESC, name')->fetchAll(PDO::FETCH_ASSOC);
$cases = $pdo->query('SELECT c.*, v.name AS volunteer_name FROM volunteer_cases c JOIN volunteers v ON v.id = c.volunteer_id
                       ORDER BY c.closed_at IS NOT NULL, c.display_name')->fetchAll(PDO::FETCH_ASSOC);
$cases_by_vol = [];
foreach ($cases as &$c) {
    $c['limit']     = volunteer_case_limit($c);
    $c['spent']     = volunteer_case_spent($pdo, (int) $c['id']);
    $c['remaining'] = round($c['limit'] - $c['spent'], 2);
    if (!$c['closed_at']) $cases_by_vol[(int) $c['volunteer_id']][] = $c['display_name'];
}
unset($c);

$guide_bg = setting_get('volunteers_guide_bg') !== '' ? setting_get('volunteers_guide_bg') : volunteer_guide_default('bg');
$guide_en = setting_get('volunteers_guide_en') !== '' ? setting_get('volunteers_guide_en') : volunteer_guide_default('en');
$limit_setting = setting_get('volunteers_case_limit');

$flashes = flash_get();
$page_head_extra = tinymce_script_tag();
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-header.php';

$card = 'background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:1.25rem;margin-bottom:1.5rem;';
$inp  = 'display:block;width:100%;box-sizing:border-box;min-height:42px;padding:.5rem .65rem;border:1px solid #cbd5e1;border-radius:6px;font-size:.95rem;';
$lbl  = 'display:block;font-weight:600;margin:0 0 .3rem;font-size:.9rem;';
$btn  = 'display:inline-block;min-height:40px;padding:.45rem 1rem;border-radius:6px;border:1px solid #0387A5;background:#0387A5;color:#fff;font-weight:600;cursor:pointer;font-size:.9rem;';
$btn2 = 'display:inline-block;min-height:36px;padding:.35rem .75rem;border-radius:6px;border:1px solid #cbd5e1;background:#fff;color:#1f2937;cursor:pointer;font-size:.85rem;';
?>
<h1 style="font-size:1.5rem;margin:0 0 .5rem;">Доброволци</h1>
<p style="margin:0 0 1.5rem;color:#4b5563;line-height:1.6;max-width:760px;">Всеки доброволец има личен линк, през който изпраща снимки на касовите бележки. Свържете го с младите хора, които придружава — той ще вижда колко остава от лимита им. Отчетите са в <a href="/admin/volunteer-expenses.php">Разходи на доброволци</a>.</p>

<?php foreach ($flashes as $f): $ok = ($f['type'] ?? '') === 'success'; ?>
  <div role="<?= $ok ? 'status' : 'alert' ?>" style="padding:.9rem 1.25rem;border-radius:8px;margin-bottom:1rem;line-height:1.5;<?= $ok ? 'background:#e6f4ea;border:1px solid #a8d5b0;color:#1e5128;' : 'background:#fdf0ef;border:1px solid #f0c4c0;color:#9b2c1f;' ?>">
    <?= $ok ? '✓ ' : '' ?><?= h((string) $f['message']) ?>
  </div>
<?php endforeach; ?>

<section style="<?= $card ?>" aria-labelledby="vol-list-title">
  <h2 id="vol-list-title" style="font-size:1.15rem;margin:0 0 1rem;">Доброволци</h2>
  <?php if (!$volunteers): ?>
    <p style="margin:0 0 1rem;color:#4b5563;">Още няма добавени доброволци.</p>
  <?php else: ?>
  <div style="overflow-x:auto;">
  <table style="width:100%;border-collapse:collapse;font-size:.92rem;">
    <thead><tr style="text-align:left;border-bottom:2px solid #e5e7eb;">
      <th style="padding:.5rem;">Име</th><th style="padding:.5rem;">Контакт</th><th style="padding:.5rem;">Млади хора</th><th style="padding:.5rem;">Линк</th><th style="padding:.5rem;"></th>
    </tr></thead>
    <tbody>
    <?php foreach ($volunteers as $v): $token = volunteer_link_token($v); $url = $token ? volunteer_link_url($token) : ''; ?>
      <tr style="border-bottom:1px solid #f1f5f9;<?= $v['active'] ? '' : 'opacity:.6;' ?>">
        <td style="padding:.6rem .5rem;"><strong><?= h($v['name']) ?></strong><?= $v['active'] ? '' : '<br><span style="font-size:.8rem;color:#9b2c1f;">линкът е спрян</span>' ?></td>
        <td style="padding:.6rem .5rem;"><?= h($v['email']) ?><?= $v['phone'] !== '' ? '<br>' . h($v['phone']) : '' ?></td>
        <td style="padding:.6rem .5rem;"><?= h(implode(', ', $cases_by_vol[(int) $v['id']] ?? [])) ?: '—' ?></td>
        <td style="padding:.6rem .5rem;min-width:220px;">
          <?php if ($url !== ''): ?>
            <input type="text" readonly value="<?= h($url) ?>" aria-label="Линк на <?= h($v['name']) ?>" id="vol-link-<?= (int) $v['id'] ?>" style="<?= $inp ?>font-size:.8rem;min-height:34px;margin-bottom:.35rem;">
            <button type="button" style="<?= $btn2 ?>" data-copy="vol-link-<?= (int) $v['id'] ?>">Копирай линка</button>
          <?php else: ?>
            <span style="color:#9b2c1f;font-size:.85rem;">Линкът не може да се покаже — създайте нов.</span>
          <?php endif; ?>
        </td>
        <td style="padding:.6rem .5rem;white-space:nowrap;">
          <form method="post" style="display:inline;">
            <?= csrf_field() ?><input type="hidden" name="action" value="new_link"><input type="hidden" name="volunteer_id" value="<?= (int) $v['id'] ?>">
            <button type="submit" style="<?= $btn2 ?>" data-confirm="Старият линк на <?= h($v['name']) ?> ще спре да работи. Да създам ли нов?" data-confirm-ok="Нов линк">Нов линк</button>
          </form>
          <form method="post" style="display:inline;">
            <?= csrf_field() ?><input type="hidden" name="action" value="set_active"><input type="hidden" name="volunteer_id" value="<?= (int) $v['id'] ?>">
            <input type="hidden" name="active" value="<?= $v['active'] ? '0' : '1' ?>">
            <button type="submit" style="<?= $btn2 ?>"><?= $v['active'] ? 'Спри линка' : 'Пусни линка' ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>

  <h3 style="font-size:1rem;margin:1.5rem 0 .75rem;">Добави доброволец</h3>
  <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:.75rem;align-items:end;">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_volunteer">
    <div><label for="nv-name" style="<?= $lbl ?>">Име и фамилия <span style="font-weight:400;color:#6b7280;">(задължително)</span></label><input id="nv-name" name="name" required maxlength="200" style="<?= $inp ?>"></div>
    <div><label for="nv-email" style="<?= $lbl ?>">Имейл <span style="font-weight:400;color:#6b7280;">(задължително)</span></label><input id="nv-email" name="email" type="email" required maxlength="200" style="<?= $inp ?>"></div>
    <div><label for="nv-phone" style="<?= $lbl ?>">Телефон <span style="font-weight:400;color:#6b7280;">(по желание)</span></label><input id="nv-phone" name="phone" maxlength="50" style="<?= $inp ?>"></div>
    <div><button type="submit" style="<?= $btn ?>">Добави</button></div>
  </form>
</section>

<section style="<?= $card ?>" aria-labelledby="case-list-title">
  <h2 id="case-list-title" style="font-size:1.15rem;margin:0 0 .5rem;">Млади хора</h2>
  <p style="margin:0 0 1rem;color:#4b5563;font-size:.9rem;">Само име и инициал — без ЕГН и снимки.</p>
  <?php if ($cases): ?>
  <div style="overflow-x:auto;">
  <table style="width:100%;border-collapse:collapse;font-size:.92rem;">
    <thead><tr style="text-align:left;border-bottom:2px solid #e5e7eb;">
      <th style="padding:.5rem;">Млад човек</th><th style="padding:.5rem;">Доброволец</th><th style="padding:.5rem;">Лимит</th><th style="padding:.5rem;">Похарчено</th><th style="padding:.5rem;">Остават</th><th style="padding:.5rem;"></th>
    </tr></thead>
    <tbody>
    <?php foreach ($cases as $c): $over = $c['remaining'] < 0; ?>
      <tr style="border-bottom:1px solid #f1f5f9;<?= $c['closed_at'] ? 'opacity:.6;' : '' ?>">
        <td style="padding:.6rem .5rem;"><strong><?= h($c['display_name']) ?></strong><?= $c['closed_at'] ? '<br><span style="font-size:.8rem;color:#6b7280;">приключен</span>' : '' ?></td>
        <td style="padding:.6rem .5rem;"><?= h($c['volunteer_name']) ?></td>
        <td style="padding:.6rem .5rem;"><?= h(volunteer_money($c['limit'])) ?></td>
        <td style="padding:.6rem .5rem;"><?= h(volunteer_money($c['spent'])) ?></td>
        <td style="padding:.6rem .5rem;<?= $over ? 'color:#9b2c1f;font-weight:600;' : '' ?>"><?= h(volunteer_money($c['remaining'])) ?><?= $over ? ' — над лимита' : '' ?></td>
        <td style="padding:.6rem .5rem;">
          <?php if (!$c['closed_at']): ?>
          <form method="post" style="display:inline;">
            <?= csrf_field() ?><input type="hidden" name="action" value="close_case"><input type="hidden" name="case_id" value="<?= (int) $c['id'] ?>">
            <button type="submit" style="<?= $btn2 ?>" data-confirm="Доброволецът вече няма да може да изпраща разходи за <?= h($c['display_name']) ?>. Отчетите остават." data-confirm-ok="Приключи">Приключи</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>

  <h3 style="font-size:1rem;margin:1.5rem 0 .75rem;">Свържи млад човек с доброволец</h3>
  <?php if (!$volunteers): ?>
    <p style="margin:0;color:#4b5563;">Първо добавете доброволец.</p>
  <?php else: ?>
  <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:.75rem;align-items:end;">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_case">
    <div><label for="nc-name" style="<?= $lbl ?>">Име и инициал <span style="font-weight:400;color:#6b7280;">(задължително)</span></label><input id="nc-name" name="display_name" required maxlength="100" placeholder="Петър П." style="<?= $inp ?>"></div>
    <div><label for="nc-vol" style="<?= $lbl ?>">Доброволец <span style="font-weight:400;color:#6b7280;">(задължително)</span></label>
      <select id="nc-vol" name="volunteer_id" required style="<?= $inp ?>"><option value="">Изберете</option>
        <?php foreach ($volunteers as $v): if (!$v['active']) continue; ?><option value="<?= (int) $v['id'] ?>"><?= h($v['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div><label for="nc-limit" style="<?= $lbl ?>">Лимит в евро <span style="font-weight:400;color:#6b7280;">(по желание — иначе <?= h(volunteer_money(volunteer_case_limit([]))) ?>)</span></label><input id="nc-limit" name="limit_eur" inputmode="decimal" style="<?= $inp ?>"></div>
    <div><label style="display:flex;gap:.5rem;align-items:center;min-height:42px;font-size:.9rem;"><input type="checkbox" name="send_guide" value="1" checked style="width:20px;height:20px;"> Изпрати гайда по имейл</label></div>
    <div><button type="submit" style="<?= $btn ?>">Свържи</button></div>
  </form>
  <?php endif; ?>
</section>

<section style="<?= $card ?>" aria-labelledby="guide-title">
  <h2 id="guide-title" style="font-size:1.15rem;margin:0 0 .5rem;">Гайд за доброволците и лимит</h2>
  <p style="margin:0 0 1rem;color:#4b5563;font-size:.9rem;line-height:1.6;">Гайдът стои най-горе на страницата на доброволеца и му се изпраща по имейл, когато го свържете с млад човек. Тези думи се попълват сами: <code>{{ime}}</code> — името на младия човек, <code>{{link}}</code> — личният линк, <code>{{ostatak}}</code> — колко остава от лимита.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_settings">
    <div style="margin-bottom:1rem;max-width:260px;"><label for="vs-limit" style="<?= $lbl ?>">Общ лимит на млад човек, в евро</label>
      <input id="vs-limit" name="case_limit" inputmode="decimal" value="<?= h($limit_setting) ?>" placeholder="150" style="<?= $inp ?>"></div>
    <div style="margin-bottom:1rem;"><label for="guide_bg" style="<?= $lbl ?>">Гайд на български</label>
      <textarea id="guide_bg" name="guide_bg" rows="12" style="width:100%;"><?= h($guide_bg) ?></textarea></div>
    <div style="margin-bottom:1rem;"><label for="guide_en" style="<?= $lbl ?>">Гайд на английски</label>
      <textarea id="guide_en" name="guide_en" rows="12" data-translate-from="guide_bg" style="width:100%;"><?= h($guide_en) ?></textarea></div>
    <button type="submit" style="<?= $btn ?>">Запази</button>
  </form>
</section>

<script>
tinymce.init(Object.assign({}, window._tinyBase, { selector: '#guide_bg, #guide_en', min_height: 320 }));
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-copy]');
  if (!b) return;
  var input = document.getElementById(b.getAttribute('data-copy'));
  input.select();
  (navigator.clipboard ? navigator.clipboard.writeText(input.value) : Promise.reject()).catch(function () { document.execCommand('copy'); });
  var old = b.textContent; b.textContent = 'Копирано ✓';
  setTimeout(function () { b.textContent = old; }, 2000);
});
</script>
<?php require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/admin-footer.php'; ?>
