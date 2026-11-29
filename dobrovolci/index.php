<?php
/**
 * Volunteers — a volunteer's own page, /dobrovolci/?k=<token> (module "volunteers").
 * /en/volunteers/ is the same page in English.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/volunteer_page.php';
start_session();

// Module switched off in Admin → Модули — the page does not exist (site's 404).
module_public_guard('volunteers');

$lang = $volunteer_page_lang ?? 'bg';
$view = volunteer_page_process(get_pdo(), $lang);
http_response_code($view['status']);

$page_title       = $lang === 'en' ? 'Volunteer expenses' : 'Разходи на доброволци';
$page_description = $lang === 'en' ? 'Send photos of your receipts.' : 'Изпрати снимки на касовите бележки.';
// A personal link: never indexed, never passed on in the Referer header.
$page_head_extra  = '<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">';
$page_no_tracking = true;   // the address carries the volunteer's personal link

require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
if ($view['status'] === 404) {
    volunteer_page_render_invalid($lang);
} else {
    volunteer_page_render($view, $lang);
}
require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
