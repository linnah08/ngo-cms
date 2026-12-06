<?php
// admin/inline-save.php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/settings.php';

// ── CORS: allow credentialed requests from subdomains of this site ────────────
$_origin    = $_SERVER['HTTP_ORIGIN'] ?? '';
$_site_host = url_host(SITE_URL) ?: '';
$_site_origin = rtrim(SITE_URL, '/');
if ($_origin !== '') {
    $is_subdomain = (bool) preg_match(
        '/^https?:\/\/[a-z0-9\-]+\.' . preg_quote($_site_host, '/') . '(:\d+)?$/',
        $_origin
    );
    if ($_origin === $_site_origin || $is_subdomain) {
        header('Access-Control-Allow-Origin: ' . $_origin);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        header('Vary: Origin');
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
// ─────────────────────────────────────────────────────────────────────────────

header('Content-Type: application/json');

function save_json_response(array $data): never { echo json_encode($data); exit; }

// Auth: session (main site) or signed admin-bar token (subdomain visitors).
// Everything saved here is page content, which only an admin may change — the same rule as
// Админ → Съдържание and the campaign page. An author or shop manager is logged in, but refused.
$_session_auth = admin_logged_in();
$_token_role   = $_session_auth ? null : admin_bar_token_role();
if (!$_session_auth && $_token_role === null) {
    save_json_response(['ok' => false, 'error' => 'unauthorized']);
}
if (!inline_edit_allowed('pages', $_token_role)) {
    http_response_code(403);
    save_json_response(['ok' => false, 'error' => 'forbidden']);
}
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/inline_html.php';   // inline_clean_html()

if ($_SERVER['REQUEST_METHOD'] !== 'POST') save_json_response(['ok' => false, 'error' => 'method']);

// Support both raw JSON body (AJAX) and $GLOBALS override (tests)
$raw   = $GLOBALS['_om_raw_input'] ?? file_get_contents('php://input');
$body  = json_decode($raw, true) ?? [];

// CSRF is only required for session auth; token auth is CSRF-safe via SameSite=Lax + CORS allowlist
if ($_session_auth && !csrf_matches($body['csrf_token'] ?? '')) {
    save_json_response(['ok' => false, 'error' => 'csrf']);
}

$section = $body['section'] ?? '';
$fields  = $body['fields']  ?? [];
if (!is_array($fields) || empty($section)) {
    save_json_response(['ok' => false, 'error' => 'invalid input']);
}

// Handle menus section separately (before the allowed-sections whitelist)
if ($section === 'menus') {
    $menus = load_json(CONTENT_PATH . '/menus.json');
    foreach ($fields as $menu_key => $items) {
        if (!in_array($menu_key, ['header', 'footer_nav', 'footer_help'], true)) continue;
        foreach (['bg', 'en'] as $lang) {
            if (!isset($items[$lang]) || !is_array($items[$lang])) continue;
            foreach ($items[$lang] as $idx => $item) {
                if (isset($menus[$menu_key][$lang][$idx])) {
                    $menus[$menu_key][$lang][$idx]['label'] = trim(strip_tags($item['label'] ?? ''));
                }
            }
        }
    }
    save_json(CONTENT_PATH . '/menus.json', $menus);
    save_json_response(['ok' => true]);
}

// Handle array-indexed sections (centre, partner) before the field whitelist
// Campaign UI strings (nav tabs, eyebrows, panel h2s) stored as JSON blob
if ($section === 'lf_ui') {
    $allowed_lf_keys = [
        'tab_idea', 'tab_faq', 'tab_budget', 'tab_rewards', 'tab_series', 'tab_event',
        'eyebrow_idea', 'eyebrow_faq', 'eyebrow_budget', 'eyebrow_rewards', 'eyebrow_series',
        'h2_faq', 'h2_budget',
    ];
    $lf_ui = json_decode(setting_get('lf_ui', '{}'), true) ?: [];
    foreach ($fields as $field => $values) {
        if (!in_array($field, $allowed_lf_keys, true)) continue;
        $lf_ui[$field]        = trim(strip_tags($values['bg'] ?? ''));
        $lf_ui[$field . '_en'] = trim(strip_tags($values['en'] ?? ''));
    }
    setting_set('lf_ui', json_encode($lf_ui, JSON_UNESCAPED_UNICODE));
    save_json_response(['ok' => true]);
}

if ($section === 'centre') {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/ui_wording.php';   // ui_wording_clean()
    $centres = load_json(CENTRES_FILE);
    foreach ($fields as $field => $values) {
        // A centre's name or description: name_<idx> / description_<idx>, plain text.
        // A language the editor did not send keeps its text.
        if (preg_match('/^(name|description)_(\d+)$/', (string) $field, $m) && is_array($values) && isset($centres[(int) $m[2]])) {
            foreach (['bg', 'en'] as $l) {
                if (array_key_exists($l, $values)) $centres[(int) $m[2]][$m[1] . '_' . $l] = ui_wording_clean(is_string($values[$l]) ? $values[$l] : '');
            }
            continue;
        }
        if (!preg_match('/^image_(\d+)$/', $field, $m)) continue;
        $idx  = (int)$m[1];
        $path = trim(strip_tags($values['bg'] ?? ''));
        if ($path !== '' && isset($centres[$idx])) {
            $centres[$idx]['image'] = $path;
        }
    }
    save_json(CENTRES_FILE, $centres);
    save_json_response(['ok' => true]);
}

// Impact numbers (content/impact.json): number_<idx> (one value for both languages)
// and label_<idx> (BG and EN), plain text. Items can't be added or moved from here.
if ($section === 'impact') {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/ui_wording.php';   // ui_wording_clean()
    $impact = load_json(IMPACT_FILE);
    foreach ($fields as $field => $values) {
        if (!preg_match('/^(number|label)_(\d+)$/', (string) $field, $m) || !is_array($values)) continue;
        $idx = (int) $m[2];
        if (!isset($impact[$idx])) continue;
        $clean = static fn(string $l): ?string => array_key_exists($l, $values) ? ui_wording_clean(is_string($values[$l]) ? $values[$l] : '') : null;
        if ($m[1] === 'number') {
            // Edited in one language, carried in the other unchanged: the one that differs is the new number.
            $old = (string) ($impact[$idx]['number'] ?? '');
            $bg = $clean('bg'); $en = $clean('en');
            $new = ($bg !== null && $bg !== $old) ? $bg : (($en !== null && $en !== $old) ? $en : $old);
            if ($new !== '') $impact[$idx]['number'] = $new;
        } else {
            if (($v = $clean('bg')) !== null) $impact[$idx]['label_bg'] = $v;
            if (($v = $clean('en')) !== null) $impact[$idx]['label_en'] = $v;
        }
    }
    save_json_response(save_json(IMPACT_FILE, $impact) ? ['ok' => true] : ['ok' => false, 'error' => 'Текстът не се запази. Опитайте отново.']);
}

if ($section === 'partner') {
    $partners = load_json(PARTNERS_FILE);
    foreach ($fields as $field => $values) {
        if (!preg_match('/^logo_(\d+)$/', $field, $m)) continue;
        $idx  = (int)$m[1];
        $path = trim(strip_tags($values['bg'] ?? ''));
        if ($path !== '' && isset($partners[$idx])) {
            $partners[$idx]['logo'] = $path;
        }
    }
    save_json(PARTNERS_FILE, $partners);
    save_json_response(['ok' => true]);
}

// Campaign FAQ — stored in the DB `campaign_faq` setting as a JSON array of
// {q, a, q_en, a_en}. Fields arrive indexed: q_<idx> (plain text) and a_<idx>
// (richtext answer). Untouched language/field values are preserved.
if ($section === 'faq') {
    $faq = json_decode(setting_get('campaign_faq', '[]'), true) ?: [];
    foreach ($fields as $field => $values) {
        if (!preg_match('/^([qa])_(\d+)$/', $field, $m)) continue;
        $which = $m[1];           // 'q' or 'a'
        $idx   = (int)$m[2];
        if (!isset($faq[$idx])) continue;
        if ($which === 'q') {
            $faq[$idx]['q']    = trim(strip_tags($values['bg'] ?? ''));
            $faq[$idx]['q_en'] = trim(strip_tags($values['en'] ?? ''));
        } else {
            $faq[$idx]['a']    = inline_clean_html($values['bg'] ?? '');
            $faq[$idx]['a_en'] = inline_clean_html($values['en'] ?? '');
        }
    }
    setting_set('campaign_faq', json_encode($faq, JSON_UNESCAPED_UNICODE));
    save_json_response(['ok' => true]);
}

// Campaign settings — stored in the DB settings table, not pages.json
if ($section === 'campaign_settings') {
    $allowed_settings = [
        'title'       => ['campaign_title',       'campaign_title_en'],
        'description' => ['campaign_description', 'campaign_description_en'],
    ];
    foreach ($fields as $field => $values) {
        if (!isset($allowed_settings[$field])) continue;
        [$bg_key, $en_key] = $allowed_settings[$field];
        $bg_val = $field === 'description'
            ? inline_clean_html($values['bg'] ?? '')
            : trim(strip_tags($values['bg'] ?? ''));
        $en_val = $field === 'description'
            ? inline_clean_html($values['en'] ?? '')
            : trim(strip_tags($values['en'] ?? ''));
        setting_set($bg_key, $bg_val);
        setting_set($en_key, $en_val);
    }
    save_json_response(['ok' => true]);
}

// A legal page's body (includes/legal_pages.php): the same text Admin → Съдържание edits.
if ($section === 'legal') {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/legal_pages.php';
    save_json_response(legal_inline_save($fields));
}

// Как да помогна: the page's title and intro line (pages.json how_to_help), as plain text.
// A language the editor did not send keeps its text.
if ($section === 'how_to_help') {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/ui_wording.php';   // ui_wording_clean()
    $pages = load_json(CONTENT_PATH . '/pages.json');
    foreach ($fields as $field => $values) {
        if (!in_array($field, ['title', 'intro'], true) || !is_array($values)) continue;
        foreach (['bg' => $field, 'en' => $field . '_en'] as $l => $k) {
            if (array_key_exists($l, $values)) $pages['how_to_help'][$k] = ui_wording_clean(is_string($values[$l]) ? $values[$l] : '');
        }
    }
    save_json_response(save_json(CONTENT_PATH . '/pages.json', $pages) ? ['ok' => true] : ['ok' => false, 'error' => 'Текстът не се запази. Опитайте отново.']);
}

// Page wording printed with te(): titles, labels, headings, buttons (includes/ui_wording.php).
if ($section === 'ui') {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/ui_wording.php';
    save_json_response(ui_wording_save($fields));
}

// One campaign's page (/kampanii/<slug>/, /en/campaigns/<slug>/): its title and text,
// "campaign:<id>". Goal, dates, state, photo and expenses stay in Админ → Кампании.
if (is_string($section) && preg_match('/^campaign:(\d{1,10})$/', $section, $_cm)) {
    if (!feature_enabled('campaign')) save_json_response(['ok' => false, 'error' => 'unknown section']);
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/campaigns.php';
    save_json_response(campaign_inline_save((int) $_cm[1], $fields));
}

// Front-page sections (content/home.json): section is "home:<section id>".
if (str_starts_with($section, 'home:')) {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/home.php';
    save_json_response(home_inline_save(substr($section, 5), $fields));
}

// Sections of a page created in Admin → Страници: "page:<page id>:<section id>".
if (is_string($section) && str_starts_with($section, 'page:')) {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/home.php';
    $parts = explode(':', $section);
    if (count($parts) !== 3 || !cpage_valid_id($parts[1]) || cpage_get($parts[1]) === null) {
        save_json_response(['ok' => false, 'error' => 'unknown page']);
    }
    home_target_page($parts[1]);
    save_json_response(home_inline_save($parts[2], $fields));
}

// The title of a page built from blocks — a created page or a built-in one such as
// За нас: "pagetitle:<page id>", field "title". Nothing else of the page changes here.
if (is_string($section) && str_starts_with($section, 'pagetitle:')) {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/home.php';
    $pid = substr($section, 10);
    if (!cpage_valid_id($pid) || cpage_get($pid) === null) save_json_response(['ok' => false, 'error' => 'unknown page']);
    $title = $fields['title'] ?? null;
    if (!is_array($title)) save_json_response(['ok' => false, 'error' => 'invalid input']);
    $r = cpage_update($pid, function (array $p) use ($title) {
        // A language the editor did not send keeps its stored title.
        foreach (['bg', 'en'] as $l) {
            if (!array_key_exists($l, $title)) continue;
            $p['title_' . $l] = cpage_clean_title(home_plain_text(is_string($title[$l]) ? $title[$l] : ''));
        }
        return $p['title_bg'] === '' ? 'Заглавието не може да е празно.' : $p;
    });
    save_json_response($r['ok'] ? ['ok' => true] : ['ok' => false, 'error' => $r['error']]);
}

// Allowed field map: section → [field_name => [bg_key, en_key]]
$allowed = [
    'home' => [
        'hero_title'           => ['hero_title',           'hero_title_en'],
        'hero_text'            => ['hero_text',            'hero_text_en'],
        'hero_cta_primary'     => ['hero_cta_primary',     'hero_cta_primary_en'],
        'hero_cta_secondary'   => ['hero_cta_secondary',   'hero_cta_secondary_en'],
        'hero_image'           => ['hero_image',           'hero_image'],
        'mission_title'        => ['mission_title',        'mission_title_en'],
        'mission_text'         => ['mission_text',         'mission_text_en'],
        'mission_cta_primary'  => ['mission_cta_primary',  'mission_cta_primary_en'],
        'mission_cta_secondary'=> ['mission_cta_secondary','mission_cta_secondary_en'],
        'mission_image'        => ['mission_image',        'mission_image'],
        'section_impact'       => ['section_impact',       'section_impact_en'],
        'section_centres'      => ['section_centres',      'section_centres_en'],
        'section_news'         => ['section_news',         'section_news_en'],
        'section_partners'     => ['section_partners',     'section_partners_en'],
        'section_mission'      => ['section_mission',      'section_mission_en'],
        'section_shop'         => ['section_shop',         'section_shop_en'],
        'news_btn_all'         => ['news_btn_all',         'news_btn_all_en'],
        'shop_btn_all'         => ['shop_btn_all',         'shop_btn_all_en'],
        'cta_heading'          => ['cta_heading',          'cta_heading_en'],
        'cta_body'             => ['cta_body',             'cta_body_en'],
        'cta_btn_donate'       => ['cta_btn_donate',       'cta_btn_donate_en'],
        'cta_btn_help'         => ['cta_btn_help',         'cta_btn_help_en'],
    ],
    'campaign' => [
        'title' => ['title', 'title_en'],
        'text'  => ['text',  'text_en'],
        'cta'   => ['cta',   'cta_en'],
        'image' => ['image', 'image'],
    ],
    'shop' => [
        'donation_text' => ['donation_text_bg', 'donation_text_en'],
        'hero_title'    => ['hero_title_bg',    'hero_title_en'],
        'hero_text'     => ['hero_text_bg',     'hero_text_en'],
    ],
    'donation' => [
        'title' => ['title', 'title_en'],
    ],

    'footer' => [
        'tagline'      => ['tagline',      'tagline_en'],
        'social_fb'    => ['social_fb',    'social_fb'],
        'social_ig'    => ['social_ig',    'social_ig'],
    ],
    // Newsletter topic opt-in (templates/newsletter-topics.php). The topic
    // names themselves (topic_<id>_name) are saved to the DB above.
    'newsletter' => [
        'topics_heading'        => ['topics_heading',        'topics_heading_en'],
        // Sign-up card on the confirmation pages (templates/newsletter-confirm-card.php).
        'confirm_heading'       => ['confirm_heading',       'confirm_heading_en'],
        'confirm_button'        => ['confirm_button',        'confirm_button_en'],
        // Sign-up band above the footer (templates/footer.php).
        'banner_title'          => ['banner_title',          'banner_title_en'],
        'banner_text'           => ['banner_text',           'banner_text_en'],
    ],
];

// Newsletter topic names live in the newsletter_topics table, not pages.json.
// The rest of the section (heading, confirmation card) carries on below.
if ($section === 'newsletter') {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/newsletter.php';
    foreach ($fields as $field => $values) {
        if (!preg_match('/^topic_(\d+)_name$/', (string) $field, $m)) continue;
        unset($fields[$field]);
        $topic = newsletter_topic_get((int) $m[1]);
        $bg    = newsletter_clean_topic_name($values['bg'] ?? '');
        // A topic can't be left without a name; keep the old one instead.
        if ($topic && $bg !== '') {
            newsletter_topic_rename((int) $topic['id'], $bg, newsletter_clean_topic_name($values['en'] ?? ''));
        }
    }
    if (!$fields) save_json_response(['ok' => true]);
}

if (!isset($allowed[$section])) {
    save_json_response(['ok' => false, 'error' => 'unknown section']);
}

$pages = load_json(CONTENT_PATH . '/pages.json');
if (!isset($pages[$section])) $pages[$section] = [];

foreach ($fields as $field => $values) {
    if (!isset($allowed[$section][$field])) continue; // skip unknown fields
    [$bg_key, $en_key] = $allowed[$section][$field];
    $pages[$section][$bg_key] = inline_clean_html($values['bg'] ?? '');
    $pages[$section][$en_key] = inline_clean_html($values['en'] ?? '');
}

save_json(CONTENT_PATH . '/pages.json', $pages);
save_json_response(['ok' => true]);
