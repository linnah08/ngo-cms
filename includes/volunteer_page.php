<?php
/**
 * Volunteers module — the volunteer's own page, /dobrovolci/?k=<token> (BG)
 * and /en/volunteers/?k=<token> (EN).
 *
 * volunteer_page_process() handles the request (a submission is saved, then
 * redirected; the photos are read after the redirect has gone out) and
 * returns what to show; volunteer_page_render() prints the page body between
 * the site's header and footer.
 */

require_once __DIR__ . '/volunteer_receipts.php';

const VOLUNTEER_MAX_PHOTOS = 10;

function volunteer_page_t(string $lang, string $bg, string $en): string
{
    return $lang === 'en' ? $en : $bg;
}

/**
 * $_FILES['receipts'] (multiple) as a list of single-file entries, empty slots dropped.
 *
 * @return list<array{name:string, type:string, tmp_name:string, error:int, size:int}>
 */
function volunteer_page_files(array $files): array
{
    $f = $files['receipts'] ?? null;
    if (!is_array($f) || !is_array($f['name'] ?? null)) return [];
    $out = [];
    foreach ($f['name'] as $i => $name) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $out[] = ['name' => (string) $name, 'type' => (string) ($f['type'][$i] ?? ''), 'tmp_name' => (string) ($f['tmp_name'][$i] ?? ''),
                  'error' => (int) ($f['error'][$i] ?? UPLOAD_ERR_NO_FILE), 'size' => (int) ($f['size'][$i] ?? 0)];
    }
    return $out;
}

/**
 * Handle the request. Returns the view:
 *   ['status' => 404] for a link that is not (or no longer) valid, else
 *   ['status' => 200|400|422, 'volunteer', 'cases', 'errors', 'sent', 'reports', 'token', 'old'].
 * A good submission redirects and exits.
 */
function volunteer_page_process(PDO $pdo, string $lang): array
{
    $token = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
    $vol   = $token !== '' ? volunteer_by_token($pdo, $token) : null;
    if (!$vol) return ['status' => 404];

    $cases  = volunteer_cases_for($pdo, (int) $vol['id']);
    $errors = [];
    $status = 200;
    $old    = ['case_id' => '', 'iban' => ''];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        // Over post_max_size PHP drops every field and file, CSRF token included:
        // say what happened instead of "the page was open too long".
        if (!$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            return ['status' => 413] + volunteer_page_view($pdo, $vol, $cases, $token, [
                volunteer_page_t($lang, 'Снимките са твърде големи, за да се изпратят наведнъж. Изпрати по-малко снимки в един отчет или ги снимай отново.',
                    'The photos are too large to send at once. Send fewer photos per report or take them again.'),
            ], null, $old);
        }
        if (!csrf_verify()) {
            return ['status' => 400] + volunteer_page_view($pdo, $vol, $cases, $token, [
                volunteer_page_t($lang, 'Страницата беше отворена твърде дълго. Опитай пак.', 'The page was open too long. Please try again.'),
            ], null, $old);
        }
        require_once dirname(__DIR__) . '/admin/includes/auth.php';
        if (rate_limit_exceeded('volunteer_submit', 10, 3600)) {
            return ['status' => 429] + volunteer_page_view($pdo, $vol, $cases, $token, [
                volunteer_page_t($lang, 'Изпрати твърде много отчети за кратко време. Опитай пак след час.', 'Too many reports in a short time. Please try again in an hour.'),
            ], null, $old);
        }

        $form_key = is_string($_POST['form_key'] ?? null) && preg_match('/^[0-9a-f]{32}$/', $_POST['form_key']) ? $_POST['form_key'] : null;
        $already  = $form_key !== null ? volunteer_report_by_form_key($pdo, (int) $vol['id'], $form_key) : null;
        if ($already !== null) volunteer_page_redirect_sent($token, $already, $lang);

        $case_id = (int) ($_POST['case_id'] ?? 0);
        $old['case_id'] = (string) $case_id;
        $case = null;
        foreach ($cases as $c) if ((int) $c['id'] === $case_id) $case = $c;
        if (!$case) $errors[] = volunteer_page_t($lang, 'Избери младия човек, за когото са разходите.', 'Choose the young person the expenses are for.');

        $iban = null;
        if (empty($vol['iban'])) {
            $old['iban'] = trim((string) ($_POST['iban'] ?? ''));
            $iban = volunteer_iban_normalize($old['iban']);
            if ($old['iban'] === '') {
                $errors[] = volunteer_page_t($lang, 'Напиши своя IBAN — без него не можем да ти върнем парите.',
                    'Write your IBAN — without it we cannot pay you back.');
            } elseif ($iban === null) {
                $errors[] = volunteer_page_t($lang, 'Провери IBAN-а — изглежда има грешка в него. Препиши го от банковото приложение.',
                    'Please check your IBAN — it seems to have a mistake. Copy it from your banking app.');
            }
        }

        $files = volunteer_page_files($_FILES);
        if (!$files) {
            $errors[] = volunteer_page_t($lang, 'Добави поне една снимка на бележка.', 'Add at least one photo of a receipt.');
        } elseif (count($files) > VOLUNTEER_MAX_PHOTOS) {
            $errors[] = volunteer_page_t($lang, 'Най-много 10 снимки наведнъж. Изпрати останалите в нов отчет.', 'At most 10 photos at a time. Send the rest in a new report.');
        } else {
            foreach ($files as $f) {
                $msg = volunteer_receipt_validate($f);
                if ($msg !== null) $errors[] = $lang === 'en' ? 'This photo was not accepted: „' . $f['name'] . '“. Use JPG, PNG or WebP up to 10 MB.' : $msg;
            }
        }

        if (!$errors) {
            $stored = [];
            try {
                $pdo->beginTransaction();
                $report = volunteer_report_create($pdo, (int) $vol['id'], (int) $case['id'], $form_key);
                $ins = $pdo->prepare('INSERT INTO volunteer_expenses (report_id, photo_path) VALUES (?, ?)');
                foreach ($files as $f) {
                    $path = volunteer_receipt_store($f, (int) date('Y'));
                    $stored[] = $path;
                    $ins->execute([$report['id'], $path]);
                }
                if ($iban !== null) {
                    $pdo->prepare('UPDATE volunteers SET iban = ? WHERE id = ?')->execute([$iban, $vol['id']]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                foreach ($stored as $p) @unlink(dirname(__DIR__) . '/' . $p);
                // The same form sent twice at once: the other request saved it.
                $already = $form_key !== null ? volunteer_report_by_form_key($pdo, (int) $vol['id'], $form_key) : null;
                if ($already !== null) volunteer_page_redirect_sent($token, $already, $lang);
                error_log('volunteer submit: ' . $e->getMessage());
                return ['status' => 500] + volunteer_page_view($pdo, $vol, $cases, $token, [
                    volunteer_page_t($lang, 'Нещо се обърка и отчетът не е записан. Опитай пак след малко.', 'Something went wrong and the report was not saved. Please try again shortly.'),
                ], null, $old);
            }

            volunteer_page_after_submit($pdo, $vol, $case, $report, count($files), $token, $lang);
            exit;
        }
        $status = 422;
    }

    $sent = null;
    if (ctype_digit((string) ($_GET['sent'] ?? ''))) {
        $st = $pdo->prepare('SELECT number FROM volunteer_reports WHERE number = ? AND volunteer_id = ?');
        $st->execute([(int) $_GET['sent'], $vol['id']]);
        $n = $st->fetchColumn();
        if ($n !== false) $sent = (int) $n;
    }
    return ['status' => $status] + volunteer_page_view($pdo, $vol, $cases, $token, $errors, $sent, $old);
}

function volunteer_page_view(PDO $pdo, array $vol, array $cases, string $token, array $errors, ?int $sent, array $old): array
{
    foreach ($cases as &$c) $c['remaining'] = volunteer_case_remaining($pdo, $c);
    unset($c);
    $st = $pdo->prepare('SELECT r.number, r.status, r.submitted_at, c.display_name,
                                (SELECT COALESCE(SUM(e.amount), 0) FROM volunteer_expenses e WHERE e.report_id = r.id) AS total
                           FROM volunteer_reports r JOIN volunteer_cases c ON c.id = r.case_id
                          WHERE r.volunteer_id = ? ORDER BY r.number DESC LIMIT 20');
    $st->execute([$vol['id']]);
    return ['volunteer' => $vol, 'cases' => $cases, 'token' => $token, 'errors' => $errors, 'sent' => $sent,
            'old' => $old, 'reports' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

/** The number of the report this form already created, or null. */
function volunteer_report_by_form_key(PDO $pdo, int $volunteer_id, string $form_key): ?int
{
    $st = $pdo->prepare('SELECT number FROM volunteer_reports WHERE volunteer_id = ? AND form_key = ?');
    $st->execute([$volunteer_id, $form_key]);
    $n = $st->fetchColumn();
    return $n === false ? null : (int) $n;
}

function volunteer_page_sent_url(string $token, int $number, string $lang): string
{
    return ($lang === 'en' ? '/en/volunteers/' : '/dobrovolci/') . '?k=' . rawurlencode($token) . '&sent=' . $number;
}

/** A form sent twice lands on the first one's confirmation. */
function volunteer_page_redirect_sent(string $token, int $number, string $lang): never
{
    header('Location: ' . volunteer_page_sent_url($token, $number, $lang), true, 302);
    http_response_code(302);
    exit;
}

/** Redirect the volunteer, let the connection go, then email the organisation and read the photos. */
function volunteer_page_after_submit(PDO $pdo, array $vol, array $case, array $report, int $photos, string $token, string $lang): void
{
    header('Location: ' . volunteer_page_sent_url($token, (int) $report['number'], $lang), true, 302);
    http_response_code(302);
    // Release the session first: the browser's next request (the confirmation)
    // must not wait for the photos to be read.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    ignore_user_abort(true);
    set_time_limit(0);

    try {
        require_once __DIR__ . '/mailer.php';
        $mail = volunteer_report_admin_email((int) $report['number'], (string) $vol['name'], (string) $case['display_name'], $photos, (int) $report['id']);
        send_mail(SITE_EMAIL, $mail['subject'], email_wrap($mail['body']));
    } catch (Throwable $e) {
        error_log('volunteer submit mail: ' . $e->getMessage());
    }
    try {
        $ids = $pdo->prepare("SELECT id FROM volunteer_expenses WHERE report_id = ? AND read_status = 'pending' ORDER BY id");
        $ids->execute([$report['id']]);
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) volunteer_receipt_read($pdo, (int) $id);
    } catch (Throwable $e) {
        error_log('volunteer receipt read: ' . $e->getMessage());   // the cron job retries
    }
}

/** The page body (between the site's header and footer). */
function volunteer_page_render(array $v, string $lang): void
{
    $t = static fn(string $bg, string $en): string => volunteer_page_t($lang, $bg, $en);
    $vol = $v['volunteer'];
    $first_name = trim(explode(' ', (string) $vol['name'])[0]);
    $names = array_map(fn($c) => (string) $c['display_name'], $v['cases']);
    $remaining = array_map(fn($c) => volunteer_money((float) $c['remaining']), $v['cases']);
    $guide = volunteer_guide_render(volunteer_guide_html($lang), [
        'ime'     => implode(' / ', $names),
        'link'    => volunteer_link_url($v['token'], $lang),
        'ostatak' => implode(' / ', $remaining),
    ]);
    $card = 'background:#fff;border:1px solid #e5e0d8;border-radius:12px;padding:1.25rem;margin:0 0 1.25rem;';
    $label = 'display:block;font-weight:600;margin:0 0 .4rem;';
    $input = 'display:block;width:100%;box-sizing:border-box;min-height:48px;padding:.6rem .75rem;border:1px solid #b9b2a8;border-radius:8px;font-size:1rem;background:#fff;';
    // Required is said in words, not by colour or a bare asterisk.
    $req = ' <span style="font-weight:400;">(' . h($t('задължително', 'required')) . ')</span>';
    // Each required field's own message slot: filled by the script below instead of the
    // browser's bubble, which disappears after a second; it stays until the field is fixed.
    $err = static fn(string $id, string $msg): string => '<p id="' . $id . '-err" data-msg="' . h($msg) . '" hidden'
        . ' style="margin:.4rem 0 0;color:#c53030;font-weight:600;line-height:1.5;"></p>';
    ?>
<main style="max-width:640px;margin:0 auto;padding:1.5rem 1rem 3rem;box-sizing:border-box;">
  <h1 style="font-size:1.6rem;line-height:1.25;margin:0 0 .5rem;"><?= h($t('Здравей, ', 'Hi, ') . $first_name) ?>!</h1>
  <p style="margin:0 0 1.5rem;line-height:1.6;"><?= h($t('Тук изпращаш снимки на касовите бележки, за да ти върнем парите.', 'Here you send photos of your receipts so we can pay you back.')) ?></p>

  <?php if ($v['sent'] !== null): ?>
    <div role="status" style="<?= $card ?>border-color:#2f855a;background:#f0fff4;">
      <p style="margin:0;font-weight:600;line-height:1.6;"><?= h($t('Получихме отчет № ', 'We received report No. ') . volunteer_report_number_label($v['sent'])) ?>.
        <?= h($t('Ще ти преведем парите до 7 дни и ще ти пишем по имейл.', 'We will transfer the money within 7 days and email you.')) ?></p>
    </div>
  <?php endif; ?>

  <?php if ($v['errors']): ?>
    <div role="alert" id="volunteer-errors" style="<?= $card ?>border-color:#c53030;background:#fff5f5;">
      <p style="margin:0 0 .5rem;font-weight:600;"><?= h($t('Отчетът не е изпратен:', 'The report was not sent:')) ?></p>
      <ul style="margin:0;padding-left:1.25rem;line-height:1.6;">
        <?php foreach ($v['errors'] as $e): ?><li><?= h($e) ?></li><?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <?php if (!$v['cases']): ?>
    <div style="<?= $card ?>"><p style="margin:0;line-height:1.6;"><?= h($t('Още не си свързан(а) с млад човек. Организацията ще те добави.', 'You are not linked to a young person yet. The organisation will add you.')) ?></p></div>
  <?php else: ?>
  <form method="post" enctype="multipart/form-data" action="?k=<?= h(rawurlencode($v['token'])) ?>" id="vol-form" style="<?= $card ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="form_key" value="<?= h(bin2hex(random_bytes(16))) ?>">
    <div style="margin:0 0 1.1rem;">
      <label for="vol-case" style="<?= $label ?>"><?= h($t('За кого са разходите', 'Who the expenses are for')) ?><?= $req ?></label>
      <select id="vol-case" name="case_id" required aria-describedby="vol-case-err" style="<?= $input ?>">
        <?php if (count($v['cases']) > 1): ?><option value=""><?= h($t('Избери', 'Choose')) ?></option><?php endif; ?>
        <?php foreach ($v['cases'] as $c): ?>
          <option value="<?= (int) $c['id'] ?>"<?= (string) $c['id'] === $v['old']['case_id'] ? ' selected' : '' ?>>
            <?= h($c['display_name']) ?> — <?= h($lang === 'en' ? volunteer_money((float) $c['remaining']) . ' left' : 'остават ' . volunteer_money((float) $c['remaining'])) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <?= $err('vol-case', $t('Избери младия човек, за когото са разходите.', 'Choose the young person the expenses are for.')) ?>
    </div>

    <?php if (empty($vol['iban'])): ?>
    <div style="margin:0 0 1.1rem;">
      <label for="vol-iban" style="<?= $label ?>"><?= h($t('Твоят IBAN (пишеш го само първия път)', 'Your IBAN (only the first time)')) ?><?= $req ?></label>
      <input id="vol-iban" name="iban" required autocomplete="off" inputmode="text" value="<?= h($v['old']['iban']) ?>" aria-describedby="vol-iban-err" style="<?= $input ?>">
      <?= $err('vol-iban', $t('Напиши своя IBAN — без него не можем да ти върнем парите.', 'Write your IBAN — without it we cannot pay you back.')) ?>
    </div>
    <?php endif; ?>

    <div style="margin:0 0 1.1rem;">
      <label for="vol-photos" style="<?= $label ?>"><?= h($t('Снимки на бележките', 'Photos of the receipts')) ?><?= $req ?></label>
      <p id="vol-photos-hint" style="margin:0 0 .5rem;line-height:1.5;color:#4a4540;">
        <?= h($t('Снимай само касовите бележки — не лични карти, карти за транспорт или документи. До 10 снимки.',
                 'Photograph only the receipts — not ID cards, transport cards or documents. Up to 10 photos.')) ?>
      </p>
      <input id="vol-photos" type="file" name="receipts[]" accept="image/*" multiple required aria-describedby="vol-photos-hint vol-photos-err" data-shrink-photos style="<?= $input ?>">
      <?= $err('vol-photos', $t('Добави поне една снимка на бележка.', 'Add at least one photo of a receipt.')) ?>
    </div>

    <button type="submit" id="vol-send" data-sending="<?= h($t('Изпраща се…', 'Sending…')) ?>" style="display:block;width:100%;min-height:52px;border:0;border-radius:10px;background:#0387A5;color:#fff;font-size:1.1rem;font-weight:600;cursor:pointer;">
      <?= h($t('Изпрати', 'Send')) ?>
    </button>
    <p style="margin:.75rem 0 0;font-size:.9rem;line-height:1.5;color:#4a4540;">
      <?= h($t('С изпращането потвърждаваш, че си платил(а) тези разходи за програмата.', 'By sending you confirm that you paid these expenses for the programme.')) ?>
    </p>
  </form>
  <script>
  (function () {
    // Phone photos are several MB each: shrink them to ~2000 px before sending,
    // so a report with many photos fits the server's limit and sends quickly.
    var input = document.querySelector('[data-shrink-photos]');
    var form = document.getElementById('vol-form'), send = document.getElementById('vol-send');
    if (!form) return;
    // A missing required field: our own message under it, which stays until it is fixed.
    var first = true;
    form.addEventListener('invalid', function (e) {
      var f = e.target, box = document.getElementById(f.id + '-err');
      if (!box) return;
      e.preventDefault();
      box.textContent = box.getAttribute('data-msg');
      box.hidden = false;
      box.setAttribute('role', 'alert');
      f.setAttribute('aria-invalid', 'true');
      f.style.borderColor = '#c53030';
      if (first) { first = false; f.focus(); setTimeout(function () { first = true; }, 0); }
    }, true);
    function clear(e) {
      var f = e.target, box = document.getElementById(f.id + '-err');
      if (!box || !f.checkValidity()) return;
      box.hidden = true; box.textContent = ''; box.removeAttribute('role');
      f.removeAttribute('aria-invalid');
      f.style.borderColor = '#b9b2a8';
    }
    form.addEventListener('input', clear);
    form.addEventListener('change', clear);
    if (!input) return;
    function shrink(file) {
      return new Promise(function (resolve) {
        if (!/^image\/(jpeg|png|webp)$/.test(file.type) || file.size < 1500000 || !window.createImageBitmap) return resolve(file);
        createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (img) {
          var scale = Math.min(1, 2000 / Math.max(img.width, img.height));
          var c = document.createElement('canvas');
          c.width = Math.round(img.width * scale); c.height = Math.round(img.height * scale);
          c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
          c.toBlob(function (b) {
            resolve(b ? new File([b], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : file);
          }, 'image/jpeg', 0.85);
        }).catch(function () { resolve(file); });
      });
    }
    var busy = false;
    input.addEventListener('change', function () {
      if (!window.DataTransfer) return;
      busy = true;
      Promise.all(Array.prototype.map.call(input.files, shrink)).then(function (files) {
        try { var dt = new DataTransfer(); files.forEach(function (f) { dt.items.add(f); }); input.files = dt.files; } catch (e) {}
        busy = false;
      });
    });
    form.addEventListener('submit', function (e) {
      if (busy) { e.preventDefault(); setTimeout(function () { form.requestSubmit ? form.requestSubmit() : form.submit(); }, 300); return; }
      send.disabled = true;
      send.textContent = send.getAttribute('data-sending');
    });
  })();
  </script>
  <?php endif; ?>

  <section aria-labelledby="vol-guide-title" style="<?= $card ?>line-height:1.6;">
    <h2 id="vol-guide-title" style="font-size:1.25rem;margin:0 0 .75rem;"><?= h($t('Как работи', 'How it works')) ?></h2>
    <div class="volunteer-guide" style="overflow-wrap:anywhere;word-break:break-word;"><?= $guide ?></div>
  </section>

  <?php if ($v['reports']): ?>
  <section aria-labelledby="vol-reports-title" style="<?= $card ?>">
    <h2 id="vol-reports-title" style="font-size:1.25rem;margin:0 0 .75rem;"><?= h($t('Твоите отчети', 'Your reports')) ?></h2>
    <ul style="list-style:none;margin:0;padding:0;line-height:1.6;">
      <?php foreach ($v['reports'] as $r): ?>
        <li style="padding:.5rem 0;border-top:1px solid #eee;">
          <strong>№ <?= h(volunteer_report_number_label((int) $r['number'])) ?></strong> · <?= h($r['display_name']) ?> ·
          <?= (float) $r['total'] > 0 ? h(volunteer_money((float) $r['total'])) : h($t('сумата се проверява', 'amount being checked')) ?> ·
          <?= $r['status'] === 'reimbursed' ? h($t('преведени', 'paid')) : ($r['status'] === 'cancelled' ? h($t('анулиран', 'cancelled')) : h($t('чака превод', 'waiting for transfer'))) ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
</main>
    <?php
}

/** The page shown for a link that is not valid. */
function volunteer_page_render_invalid(string $lang): void
{
    ?>
<main style="max-width:640px;margin:0 auto;padding:2rem 1rem 3rem;box-sizing:border-box;">
  <h1 style="font-size:1.5rem;margin:0 0 .75rem;"><?= h(volunteer_page_t($lang, 'Линкът не е валиден. Помоли организацията за нов.', 'This link is not valid. Please ask the organisation for a new one.')) ?></h1>
</main>
    <?php
}
