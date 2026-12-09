<?php
require_once __DIR__ . '/url.php';
require_once __DIR__ . '/modules.php';   // modules_registry(): the optional modules and their switches
/**
 * Organisation identity that admins can change after installation
 * (admin/organisation.php): name, contacts, bank details, brand, social links.
 *
 * The install wizard writes these as constants in site.config.php. Changes made
 * in the admin are saved to content/organisation.json (flat JSON, like
 * partners.json / impact.json) and win over site.config.php: config.php defines
 * the saved values first, then loads site.config.php while silencing only the
 * "already defined" warnings for those constants. So every existing reader of
 * SITE_IBAN, SITE_NAME_BG, … picks up the new value without being changed, and
 * public pages never need the database for it.
 *
 * Standalone on purpose — loaded by config.php before anything else is defined,
 * and by the install wizard, which has no config.php yet.
 */

/** Form field => constant it overrides. Also the whitelist for the JSON file. */
function org_fields(): array
{
    return [
        'site_name_bg'     => 'SITE_NAME_BG',
        'site_name_en'     => 'SITE_NAME_EN',
        'site_description_bg' => 'SITE_DESCRIPTION_BG',   // link previews + search results; see org_site_description()
        'site_description_en' => 'SITE_DESCRIPTION_EN',
        'site_legal_name_bg' => 'SITE_LEGAL_NAME_BG',
        'site_legal_name_en' => 'SITE_LEGAL_NAME_EN',
        'site_legal_same'  => 'SITE_LEGAL_SAME',   // '1': the name above is also the registered name
        'site_eik'         => 'SITE_EIK',
        'site_address'     => 'SITE_ADDRESS',
        'site_address_en'  => 'SITE_ADDRESS_EN',    // English pages and documents; empty = the Bulgarian one (org_text())
        'site_mol'         => 'SITE_MOL',
        'site_mol_en'      => 'SITE_MOL_EN',
        'site_email'       => 'SITE_EMAIL',
        'site_phone'       => 'SITE_PHONE',
        'site_iban'        => 'SITE_IBAN',
        'site_bic'         => 'SITE_BIC',
        'site_bank_name'   => 'SITE_BANK_NAME',
        'site_bank_name_en' => 'SITE_BANK_NAME_EN',
        'order_prefix'     => 'ORDER_PREFIX',     // first letters of order numbers; see order_number_prefix()
        'brand_theme'      => 'BRAND_THEME',
        'brand_primary'    => 'BRAND_PRIMARY',
        'brand_accent'     => 'BRAND_ACCENT',
        'newsletter_band'  => 'BRAND_NEWSLETTER_BAND',   // see newsletter_band_choices()
        'newsletter_band_color' => 'BRAND_NEWSLETTER_COLOR',
        'social_facebook'  => 'SOCIAL_FACEBOOK',
        'social_instagram' => 'SOCIAL_INSTAGRAM',
        'social_linkedin'  => 'SOCIAL_LINKEDIN',
        'launch_banner'    => 'SITE_LAUNCH_BANNER',
        'launch_banner_bg' => 'SITE_LAUNCH_BANNER_BG',
        'launch_banner_en' => 'SITE_LAUNCH_BANNER_EN',
        'newsletter_donate_cta'        => 'NEWSLETTER_DONATE_CTA',
        'newsletter_donate_heading_bg' => 'NEWSLETTER_DONATE_HEADING_BG',
        'newsletter_donate_heading_en' => 'NEWSLETTER_DONATE_HEADING_EN',
        'newsletter_donate_text_bg'    => 'NEWSLETTER_DONATE_TEXT_BG',
        'newsletter_donate_text_en'    => 'NEWSLETTER_DONATE_TEXT_EN',
        // Google: Search Console proof of ownership, statistics and ads (see org_google_validate()).
        'google_site_verification'  => 'GOOGLE_SITE_VERIFICATION',
        'ga4_id'                    => 'GA4_ID',
        'ga4_api_secret'            => 'GA4_API_SECRET',   // Measurement Protocol: paid orders sent from the server (includes/ga4.php)
        'gtm_id'                    => 'GTM_ID',
        'google_ads_id'             => 'GOOGLE_ADS_ID',
        'google_ads_purchase_label' => 'GOOGLE_ADS_PURCHASE_LABEL',
        'site_noindex'     => 'SITE_NOINDEX',      // '1': ask search engines not to list the site (includes/seo.php)
        'article_slugs_latin' => 'ARTICLE_SLUGS_LATIN',   // '1': new article addresses in Latin letters
        'newsletter_donate_shop'       => 'NEWSLETTER_DONATE_SHOP',
        'newsletter_donate_shop_label_bg' => 'NEWSLETTER_DONATE_SHOP_LABEL_BG',
        'newsletter_donate_shop_label_en' => 'NEWSLETTER_DONATE_SHOP_LABEL_EN',
        'shop_donate_button' => 'SHOP_DONATE_BUTTON', // '1': a „Дари сега“ button in the shop page's top banner
        'admin_logo_white' => 'ADMIN_LOGO_WHITE',   // '1': the logo is shown white in the admin's dark side menu
        'site_launched'    => 'SITE_LAUNCHED',     // set by „Пусни сайта“ (admin/launch.php), not by the form
        'signing_admin_id' => 'SIGNING_ADMIN_ID',  // user id of who signs donation certificates; see includes/signer.php
        'cert_sign_email'  => 'CERT_SIGN_EMAIL',   // '0': no „нужен подпис“ email to the signer; see cert_sign_notify_email()
    ] + org_module_fields();
}

/** Fields the Организация form never posts: module switches and the launch state. */
function org_system_fields(): array
{
    return org_module_fields() + ['site_launched' => 'SITE_LAUNCHED'];
}

/**
 * A Bulgarian ЕИК (9 digits) or БУЛСТАТ (13), with its check digits. Spaces and
 * a "BG" VAT prefix are allowed and removed. Returns the clean number or null.
 */
function org_eik_normalize(string $eik): ?string
{
    $d = preg_replace('/\s+/', '', strtoupper($eik));
    if (str_starts_with($d, 'BG')) $d = substr($d, 2);
    if (!preg_match('/^(\d{9}|\d{13})$/', $d)) return null;
    $check = static function (array $digits, array $w1, array $w2): int {
        $sum = 0; foreach ($w1 as $i => $w) $sum += $digits[$i] * $w;
        $r = $sum % 11;
        if ($r !== 10) return $r;
        $sum = 0; foreach ($w2 as $i => $w) $sum += $digits[$i] * $w;
        $r = $sum % 11;
        return $r === 10 ? 0 : $r;
    };
    $n = array_map('intval', str_split($d));
    if ($check($n, [1, 2, 3, 4, 5, 6, 7, 8], [3, 4, 5, 6, 7, 8, 9, 10]) !== $n[8]) return null;
    if (strlen($d) === 13) {
        $tail = array_slice($n, 8, 4);
        if ($check($tail, [2, 7, 3, 5], [4, 9, 5, 7]) !== $n[12]) return null;
    }
    return $d;
}

/**
 * Why org_eik_normalize() refuses a number, so the message can say what to fix:
 * 'length' when it isn't 9 or 13 digits, 'checksum' when it is but a digit is
 * wrong (e.g. "123456789"), null when it is a real ЕИК / БУЛСТАТ.
 */
function org_eik_problem(string $eik): ?string
{
    if (org_eik_normalize($eik) !== null) return null;
    $d = preg_replace('/\s+/', '', strtoupper($eik));
    if (str_starts_with($d, 'BG')) $d = substr($d, 2);
    return preg_match('/^(\d{9}|\d{13})$/', $d) ? 'checksum' : 'length';
}

/** The admin's plain-words message for a wrong ЕИК / БУЛСТАТ, or null when it is fine. */
function org_eik_error(string $eik): ?string
{
    return match (org_eik_problem($eik)) {
        'length'   => 'ЕИК / БУЛСТАТ е 9 цифри (13 за БУЛСТАТ на клон). Моля, проверете го.',
        'checksum' => 'Такъв ЕИК / БУЛСТАТ не съществува — някоя цифра е сгрешена. Препишете го от Търговския регистър или от фактура на фирмата.',
        default    => null,
    };
}

/**
 * The module switches, feature_<name> => FEATURE_<NAME>, one per module in
 * modules_registry() (includes/modules.php). Saved by Admin → Модули, not by
 * the Организация form — org_validate() leaves them out and
 * org_save_overrides() keeps whatever is saved for them.
 */
function org_module_fields(): array
{
    $out = [];
    foreach (array_keys(modules_registry()) as $name) {
        $out[module_field($name)] = 'FEATURE_' . strtoupper($name);
    }
    return $out;
}

// org_modules() — the old shape of the module list — now lives in includes/modules.php.

/**
 * Организация fields whose section is hidden because a module it serves is off
 * (Админ → Модули): the newsletter band colour without Бюлетин, the newsletter
 * donation box without Бюлетин or Дарения, the order number prefix without
 * Магазин or Дарения, the shop banner's donate button without Магазин and Дарения.
 * Their saved values are kept.
 */
function org_hidden_fields(): array
{
    $hidden = [];
    $newsletter = module_enabled_with_needs('newsletter');
    if (!$newsletter) array_push($hidden, 'newsletter_band', 'newsletter_band_color');
    if (!module_enabled_with_needs('shop') && !module_enabled_with_needs('donations')) $hidden[] = 'order_prefix';
    if (!module_certificates_enabled()) array_push($hidden, 'signing_admin_id', 'cert_sign_email');
    if (!$newsletter || !module_enabled_with_needs('donations')) {
        array_push($hidden, 'newsletter_donate_cta', 'newsletter_donate_heading_bg', 'newsletter_donate_heading_en',
            'newsletter_donate_text_bg', 'newsletter_donate_text_en');
    }
    // The box's second button goes to the shop, so it needs the shop as well.
    if (in_array('newsletter_donate_cta', $hidden, true) || !module_enabled_with_needs('shop')) {
        array_push($hidden, 'newsletter_donate_shop', 'newsletter_donate_shop_label_bg', 'newsletter_donate_shop_label_en');
    }
    // The shop banner's donate button needs both the shop and donations.
    if (!module_enabled_with_needs('shop') || !module_enabled_with_needs('donations')) $hidden[] = 'shop_donate_button';
    return $hidden;
}

/**
 * The registered legal name of whoever issues documents and receives the
 * money — printed on donation certificates, invoices and receipts. Set in
 * Admin → Организация ("Юридическо име"). A site that is a brand or project
 * of a foundation puts the foundation's name there; left empty, it is the
 * site's own name, so a site whose name is its legal name needs nothing.
 */
function org_legal_name(string $lang = 'bg'): string
{
    $en    = $lang === 'en';
    $legal = $en ? 'SITE_LEGAL_NAME_EN' : 'SITE_LEGAL_NAME_BG';
    $name  = defined($legal) ? trim((string) constant($legal)) : '';
    if ($name !== '') return $name;
    $site  = $en && defined('SITE_NAME_EN') ? 'SITE_NAME_EN' : 'SITE_NAME_BG';
    return defined($site) ? trim((string) constant($site)) : '';
}

/**
 * An Организация text in $lang: SITE_ADDRESS, SITE_MOL or SITE_BANK_NAME, or for
 * English its *_EN version — which falls back to the Bulgarian one when it is
 * empty, so a site that never filled the English one prints what it had before.
 * Plain text, not escaped.
 */
function org_text(string $const, string $lang = 'bg'): string
{
    $bg = defined($const) ? trim((string) constant($const)) : '';
    if ($lang !== 'en') return $bg;
    $en = defined($const . '_EN') ? trim((string) constant($const . '_EN')) : '';
    return $en !== '' ? $en : $bg;
}

/**
 * Is an optional feature module switched on?
 *
 * Reads the FEATURE_<NAME> constant. Its value comes, in order of precedence,
 * from:
 *   1. the switch in Admin → Модули (admin/modules.php), saved to
 *      content/organisation.json and defined before site.config.php is loaded
 *      (see includes/organisation.php) — stored as '1' / '0';
 *   2. FEATURE_<NAME> in site.config.php — the initial value until an admin
 *      saves that page (a new install's wizard writes one for every module);
 *   3. nothing set at all → on, so installs that predate a flag keep working.
 *
 * Costs nothing per call: the JSON file is read once per request by
 * config.php's bootstrap, and no database is involved, so it is safe on every public
 * page and keeps working when the database is down.
 *
 *     feature_enabled('campaign')  →  bool, from FEATURE_CAMPAIGN
 */
// Guarded: up to v0.16 this function lived in config.php, and the updater keeps a
// site's own customised config.php — declaring it again here took such a site
// down with "Cannot redeclare". The old copy reads the same constants, so either
// one answers the same.
if (!function_exists('feature_enabled')) {
function feature_enabled(string $name): bool {
    // Tests only: NGO_TEST_MODULES_OFF="donations,campaign" runs the site (and
    // the pages tests start in their own process) as one with those modules
    // off, whatever its own switches say. Never set on a real server.
    $off = (string) getenv('NGO_TEST_MODULES_OFF');
    if ($off !== '' && in_array(strtolower($name), array_map('trim', explode(',', $off)), true)) return false;
    $const = 'FEATURE_' . strtoupper($name);
    // Never set: on, so a site that updates keeps what it had — except a module
    // that is new in a release (registry 'unset_default' => false), which a site
    // gets only when someone switches it on.
    if (!defined($const)) {
        return function_exists('module_unset_default') ? module_unset_default($name) : true;
    }
    $value = constant($const);
    // The admin switch saves '1' / '0'; a hand-edited "false" / "off" means off too.
    if (is_string($value)) return filter_var(trim($value), FILTER_VALIDATE_BOOLEAN);
    return (bool) $value;
}
}

function org_overrides_path(): string
{
    return dirname(__DIR__) . '/content/organisation.json';
}

// ── Loading / applying ─────────────────────────────────────────────────────────

/**
 * Saved overrides as [CONSTANT => string]. Unknown keys and non-string values
 * are dropped; a missing or broken file means "no overrides".
 */
function org_load_overrides(?string $file = null, ?array $fields = null): array
{
    $file   ??= org_overrides_path();
    $fields ??= org_fields();
    if (!is_file($file)) return [];
    $data = json_decode((string) @file_get_contents($file), true);
    if (!is_array($data)) return [];

    $out = [];
    foreach ($fields as $key => $const) {
        if (array_key_exists($key, $data) && is_string($data[$key])) {
            $out[$const] = $data[$key];
        }
    }
    return $out;
}

/** define() each override that isn't defined yet; returns the names defined. */
function org_define_overrides(array $overrides): array
{
    $defined = [];
    foreach ($overrides as $const => $value) {
        if (!defined($const)) {
            define($const, $value);
            $defined[] = $const;
        }
    }
    return $defined;
}

/**
 * require_once a config file whose define() calls may collide with constants
 * we already defined from the overrides. Only the "Constant X already defined"
 * warning for those exact names is silenced — anything else still reaches the
 * previous error handler.
 */
function org_require_config(string $path, array $predefined): void
{
    $names = array_flip($predefined);
    $prev  = null;
    $prev  = set_error_handler(function (int $no, string $str, string $file = '', int $line = 0) use ($names, &$prev): bool {
        if ($no === E_WARNING
            && preg_match('/^Constant (\w+) already defined/', $str, $m)
            && isset($names[$m[1]])) {
            return true;
        }
        return $prev ? (bool) $prev($no, $str, $file, $line) : false;
    });
    try {
        require_once $path;
    } finally {
        restore_error_handler();
    }
}

// ── Validation ─────────────────────────────────────────────────────────────────

/** Strip spaces/dashes and upper-case, so "bg80 bnbg 9661..." is accepted. */
function org_normalize_iban(string $iban): string
{
    return strtoupper((string) preg_replace('/[\s\-]+/', '', $iban));
}

/** ISO 13616 mod-97 check — catches a single mistyped digit. */
function org_iban_valid(string $iban): bool
{
    $iban = org_normalize_iban($iban);
    if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) return false;
    $moved   = substr($iban, 4) . substr($iban, 0, 4);
    $numeric = '';
    foreach (str_split($moved) as $ch) {
        $numeric .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
    }
    $rem = 0;
    foreach (str_split($numeric, 7) as $chunk) {
        $rem = (int) (($rem . $chunk) % 97);
    }
    return $rem === 1;
}

function org_bic_valid(string $bic): bool
{
    return (bool) preg_match('/^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/', strtoupper(trim($bic)));
}

function org_color_valid(string $c): bool
{
    return (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $c);
}

function org_url_valid(string $url): bool
{
    // Not filter_var() on the raw string: it refuses https://фондация.бг, which
    // is exactly the address some of these organisations have. url_is_web()
    // checks the punycode form instead. See includes/url.php.
    return url_is_web($url);
}

/**
 * Validate the admin form. Returns ['values' => [field => clean string],
 * 'errors' => [field => plain-Bulgarian message]]. Values are returned even on
 * error so the form can be re-filled.
 */
function org_validate(array $in, array $themeKeys, ?array $signerIds = null): array
{
    $v = [];
    // Module switches are not part of this form (Admin → Модули saves them).
    foreach (array_keys(array_diff_key(org_fields(), org_system_fields())) as $k) {
        $v[$k] = is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    }
    $e = [];

    foreach (['site_name_bg' => 'на български', 'site_name_en' => 'на английски'] as $k => $lang) {
        if ($v[$k] === '') {
            $e[$k] = "Моля, въведете името на организацията {$lang}.";
        } elseif (mb_strlen($v[$k]) > 150) {
            $e[$k] = 'Името е твърде дълго (най-много 150 знака).';
        }
    }

    // One or two sentences on one line: that's how link previews and search results show it.
    foreach (['site_description_bg' => 'на български', 'site_description_en' => 'на английски'] as $k => $lang) {
        $v[$k] = trim((string) preg_replace('/\s+/u', ' ', $v[$k]));
        if (mb_strlen($v[$k]) > ORG_DESCRIPTION_MAX) {
            $e[$k] = "Краткото описание {$lang} е твърде дълго (най-много " . ORG_DESCRIPTION_MAX . ' знака).';
        }
    }

    // The legal name is optional, but it is used as a pair (the translator keeps
    // BG → EN exactly as written), so one language without the other is a mistake.
    $legal = ['site_legal_name_bg' => 'на български', 'site_legal_name_en' => 'на английски'];
    $anyLegal = $v['site_legal_name_bg'] !== '' || $v['site_legal_name_en'] !== '';
    foreach ($legal as $k => $lang) {
        if ($v[$k] === '' && $anyLegal) {
            $e[$k] = "Моля, въведете юридическото име и {$lang} — или оставете и двете полета празни.";
        } elseif (mb_strlen($v[$k]) > 150) {
            $e[$k] = 'Името е твърде дълго (най-много 150 знака).';
        }
    }

    $v['site_legal_same'] = in_array($v['site_legal_same'], ['1', 'on', 'true'], true) ? '1' : '0';

    if ($v['site_eik'] !== '') {
        $eik = org_eik_normalize($v['site_eik']);
        if ($eik === null) {
            $e['site_eik'] = org_eik_error($v['site_eik']);
        } else {
            $v['site_eik'] = $eik;
        }
    }
    foreach (['site_address', 'site_address_en'] as $k) {
        if (mb_strlen($v[$k]) > 250) $e[$k] = 'Адресът е твърде дълъг (най-много 250 знака).';
    }
    foreach (['site_mol', 'site_mol_en'] as $k) {
        if (mb_strlen($v[$k]) > 150) $e[$k] = 'Името е твърде дълго (най-много 150 знака).';
    }

    if (filter_var($v['site_email'], FILTER_VALIDATE_EMAIL) === false) {
        $e['site_email'] = 'Моля, въведете правилен имейл адрес, например info@vashata-organizacia.bg';
    }

    if ($v['site_phone'] !== '' && !preg_match('/^[0-9+()\s\-\/.]{5,30}$/', $v['site_phone'])) {
        $e['site_phone'] = 'Телефонът може да съдържа само цифри, интервали и знаците + ( ) - /';
    }

    if ($v['site_iban'] !== '') {
        $v['site_iban'] = org_normalize_iban($v['site_iban']);
        if (!org_iban_valid($v['site_iban'])) {
            $e['site_iban'] = 'Този IBAN не е правилен — вероятно има сгрешена или липсваща цифра. Препишете го внимателно от документ от банката.';
        }
    }

    if ($v['site_bic'] !== '') {
        $v['site_bic'] = strtoupper($v['site_bic']);
        if (!org_bic_valid($v['site_bic'])) {
            $e['site_bic'] = 'BIC кодът трябва да е 8 или 11 латински букви и цифри, например STSABGSF.';
        }
    }

    foreach (['site_bank_name', 'site_bank_name_en'] as $k) {
        if (mb_strlen($v[$k]) > 150) $e[$k] = 'Името на банката е твърде дълго (най-много 150 знака).';
    }

    // Empty means the default prefix (order_number_prefix() in config.php).
    $v['order_prefix'] = strtoupper($v['order_prefix']);
    if ($v['order_prefix'] !== '' && !order_prefix_valid($v['order_prefix'])) {
        $e['order_prefix'] = $v['order_prefix'] === 'CP'
            ? 'CP е запазено за номерата от кампаниите. Моля, изберете други букви.'
            : 'Моля, въведете от 2 до 5 латински букви, например AB.';
    }

    if (!in_array($v['brand_theme'], $themeKeys, true)) {
        $e['brand_theme'] = 'Моля, изберете един от стиловете.';
    }
    foreach (['brand_primary' => 'основния', 'brand_accent' => 'допълнителния'] as $k => $label) {
        if (!org_color_valid($v[$k])) {
            $e[$k] = "Моля, изберете {$label} цвят от палитрата.";
        } else {
            $v[$k] = strtoupper($v[$k]);
        }
    }

    // Newsletter band: one of the fixed choices (newsletter_band_choices() in
    // includes/themes.php); nothing chosen yet means "as it is now". Only "Друг
    // цвят" needs a colour; with another choice a colour still in the picker is
    // kept when valid, so switching back finds it again.
    if ($v['newsletter_band'] === '') $v['newsletter_band'] = 'default';
    if (!in_array($v['newsletter_band'], ['default', 'primary', 'accent', 'custom'], true)) {
        $v['newsletter_band'] = 'default';
        $e['newsletter_band'] = 'Моля, изберете цвят за лентата за бюлетина от вариантите.';
    }
    if (org_color_valid($v['newsletter_band_color'])) {
        $v['newsletter_band_color'] = strtoupper($v['newsletter_band_color']);
    } elseif ($v['newsletter_band'] === 'custom') {
        $e['newsletter_band_color'] = 'Моля, изберете цвят за лентата за бюлетина от палитрата.';
    } else {
        $v['newsletter_band_color'] = '';
    }

    foreach (['social_facebook' => 'Facebook', 'social_instagram' => 'Instagram', 'social_linkedin' => 'LinkedIn'] as $k => $label) {
        if ($v[$k] !== '' && !org_url_valid($v[$k])) {
            $e[$k] = "Моля, поставете пълния адрес на страницата ви във {$label}, започващ с https://";
        }
    }

    // An unticked checkbox is simply absent from the POST, which the loop above
    // turns into ''. Store an explicit '0' instead — otherwise the saved value
    // reads as "not set", and the banner could never be switched back off.
    $v['launch_banner'] = ($in['launch_banner'] ?? '') === '1' ? '1' : '0';
    // Same for the newsletter donate box — off unless ticked.
    $v['newsletter_donate_cta'] = ($in['newsletter_donate_cta'] ?? '') === '1' ? '1' : '0';
    // And for Latin article addresses — off (Cyrillic, as before) unless ticked.
    $v['article_slugs_latin'] = ($in['article_slugs_latin'] ?? '') === '1' ? '1' : '0';
    $v['newsletter_donate_shop'] = ($in['newsletter_donate_shop'] ?? '') === '1' ? '1' : '0';
    $v['shop_donate_button'] = ($in['shop_donate_button'] ?? '') === '1' ? '1' : '0';
    $v['admin_logo_white'] = ($in['admin_logo_white'] ?? '') === '1' ? '1' : '0';
    // The „нужен подпис“ email is on by default, but an unticked box is saved as '0' like the others.
    $v['cert_sign_email'] = ($in['cert_sign_email'] ?? '') === '1' ? '1' : '0';

    foreach (['launch_banner_bg' => 'на български', 'launch_banner_en' => 'на английски'] as $k => $lang) {
        if (mb_strlen($v[$k]) > 200) {
            $e[$k] = "Съобщението {$lang} е твърде дълго (най-много 200 знака).";
        }
    }

    $nl_limits = [
        'newsletter_donate_heading_bg' => ['заглавието на български', 120],
        'newsletter_donate_heading_en' => ['заглавието на английски', 120],
        'newsletter_donate_text_bg'    => ['текстът на български', 300],
        'newsletter_donate_text_en'    => ['текстът на английски', 300],
        'newsletter_donate_shop_label_bg' => ['надписът на бутона към магазина на български', 40],
        'newsletter_donate_shop_label_en' => ['надписът на бутона към магазина на английски', 40],
    ];
    foreach ($nl_limits as $k => [$what, $max]) {
        if (mb_strlen($v[$k]) > $max) {
            $e[$k] = 'В поканата за дарение ' . $what . " е твърде дълъг (най-много {$max} знака).";
        }
    }

    foreach (org_google_validate($v) as $k => $msg) $e[$k] = $msg;
    $v['site_noindex'] = ($in['site_noindex'] ?? '') === '1' ? '1' : '0';

    // Who signs donation certificates: an id from $signerIds (the admins). The
    // caller looks those up in the database; without them the saved choice is kept.
    if ($signerIds === null) {
        unset($v['signing_admin_id']);
    } else {
        require_once __DIR__ . '/signer.php';
        $signer = signing_admin_validate($v['signing_admin_id'], $signerIds);
        $v['signing_admin_id'] = $signer['value'];
        if ($signer['error'] !== null) $e['signing_admin_id'] = $signer['error'];
    }

    // Sections the page hides because their module is off are not posted:
    // leave them out, so org_save_overrides() keeps what is saved for them.
    foreach (org_hidden_fields() as $k) unset($v[$k], $e[$k]);
    return ['values' => $v, 'errors' => $e];
}

/**
 * The Search Console code from what an admin pasted: the code itself, Google's
 * whole <meta name="google-site-verification" content="…"> tag, or the DNS
 * record "google-site-verification=…". null when it is none of these.
 */
function org_google_verification_code(string $in): ?string
{
    $in = trim($in);
    if (preg_match('/content\s*=\s*["\']([^"\']*)["\']/i', $in, $m)) {
        $in = trim($m[1]);
    } elseif (preg_match('/^google-site-verification\s*[=:]\s*(.*)$/i', $in, $m)) {
        $in = trim($m[1]);
    }
    return preg_match('/^[A-Za-z0-9_\-]{20,100}$/', $in) ? $in : null;
}

/**
 * Clean the Google fields in $v in place (codes upper-cased, the verification
 * code pulled out of a pasted tag); returns [field => plain-Bulgarian error].
 * The format checks also keep anything but the expected letters and digits out
 * of the <script> where these IDs are printed.
 */
function org_google_validate(array &$v): array
{
    $e = [];
    foreach (['google_site_verification', 'ga4_id', 'ga4_api_secret', 'gtm_id', 'google_ads_id', 'google_ads_purchase_label'] as $k) {
        $v[$k] = trim((string) ($v[$k] ?? ''));
    }

    if ($v['google_site_verification'] !== '') {
        $code = org_google_verification_code($v['google_site_verification']);
        if ($code === null) {
            $e['google_site_verification'] = 'Това не прилича на код от Google Search Console. Изберете там начина „HTML маркер“ (HTML tag) и поставете тук целия ред, който Google показва.';
        } else {
            $v['google_site_verification'] = $code;
        }
    }

    if ($v['ga4_id'] !== '') {
        $v['ga4_id'] = strtoupper($v['ga4_id']);
        if (str_starts_with($v['ga4_id'], 'UA-')) {
            $e['ga4_id'] = 'Номерата, започващи с UA-, са от старата версия на Google Analytics, която вече не работи. Създайте свойство в Google Analytics 4 и поставете номера му, започващ с G-.';
        } elseif (!preg_match('/^G-[A-Z0-9]{4,20}$/', $v['ga4_id'])) {
            $e['ga4_id'] = 'Номерът за Google Analytics започва с G- и продължава с латински букви и цифри, например G-AB12CD34EF.';
        }
    }
    if ($v['ga4_api_secret'] !== '' && !preg_match('/^[A-Za-z0-9_\-]{10,64}$/', $v['ga4_api_secret'])) {
        $e['ga4_api_secret'] = 'Тайният ключ съдържа само латински букви, цифри, - и _. Копирайте го от Google Analytics — колоната „Тайна стойност“.';
    }
    if ($v['gtm_id'] !== '') {
        $v['gtm_id'] = strtoupper($v['gtm_id']);
        if (!preg_match('/^GTM-[A-Z0-9]{4,12}$/', $v['gtm_id'])) {
            $e['gtm_id'] = 'Номерът за Google Tag Manager започва с GTM- и продължава с латински букви и цифри, например GTM-AB12CD3.';
        }
    }
    if ($v['google_ads_id'] !== '') {
        $v['google_ads_id'] = strtoupper($v['google_ads_id']);
        if (!preg_match('/^AW-\d{6,15}$/', $v['google_ads_id'])) {
            $e['google_ads_id'] = 'Номерът за Google Ads започва с AW- и продължава с цифри, например AW-123456789.';
        }
    }
    if ($v['google_ads_purchase_label'] !== '' && !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $v['google_ads_purchase_label'])) {
        $e['google_ads_purchase_label'] = 'Етикетът за покупка съдържа само латински букви, цифри, - и _. Копирайте го от Google Ads — частта след наклонената черта.';
    }
    return $e;
}

// ── Saving ─────────────────────────────────────────────────────────────────────

/**
 * Atomically write the overrides file (write temp + rename).
 *
 * Fields missing from $values keep what is saved now, so the Организация form
 * and Admin → Модули can each save their own part without wiping the other's.
 */
function org_save_overrides(array $values, ?string $file = null): bool
{
    $file ??= org_overrides_path();
    $saved = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    if (!is_array($saved)) $saved = [];
    $out  = [];
    foreach (array_keys(org_fields()) as $k) {
        if (isset($values[$k]) && is_string($values[$k])) {
            $out[$k] = $values[$k];
        } elseif (isset($saved[$k]) && is_string($saved[$k])) {
            $out[$k] = $saved[$k];
        }
    }
    $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;

    $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) return false;
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

// ── Logo ───────────────────────────────────────────────────────────────────────

const ORG_LOGO_MAX_BYTES = 2 * 1024 * 1024;
const ORG_LOGO_MAX_SIDE  = 4000;

// The logo and favicon a site uploads (Admin → Организация, or the install
// wizard) live in a folder no release ships and git never tracks, so neither an
// update nor a git deploy can put the neutral default back over them. The
// release still ships that default at assets/images/<name>, used only while a
// site has none of its own.
const ORG_BRAND_DIR = 'assets/images/uploads';

// sha256 of every neutral default ngo-cms has shipped at assets/images/<name>.
// A file there with any other hash is a site's own (uploaded before
// ORG_BRAND_DIR existed, or committed in a fork). Add the new hash here when the
// default picture changes — tests/OrganisationTest.php checks the shipped one.
const ORG_BRAND_DEFAULT_HASHES = [
    'logo.png'    => ['4efc73c61ccb6766a48aeee6123a1425f48b46950e65b632381df52e6e935715'],
    'favicon.png' => ['95e5a2e9cc5e7e211fb60f931eedc01748e6bc3ccf10b14c3f14ee52a530dfa7'],
];

/**
 * Site-relative path (no leading slash) of the site's logo.png or favicon.png:
 * its own copy in ORG_BRAND_DIR, else the shipped default. A site that still
 * has its own picture at the old path, assets/images/<name>, has it copied to
 * ORG_BRAND_DIR the first time it is read; if that copy cannot be made, the old
 * path is used as it is.
 */
function org_brand_image(string $name, ?string $root = null): string
{
    static $cache = [];
    $root ??= (($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__));
    $root  = rtrim($root, '/');
    $own   = ORG_BRAND_DIR . '/' . $name;
    $old   = 'assets/images/' . $name;
    // nosemgrep: tainted-filename — name is the literal logo.png/favicon.png; tmp from random_bytes
    if (is_file("$root/$own")) return $own;
    $key = "$root|$name";
    if (isset($cache[$key]) && $cache[$key] === $old) return $old;

    $cache[$key] = $old;
    // nosemgrep: tainted-filename — name is the literal logo.png/favicon.png; tmp from random_bytes
    $hash = is_file("$root/$old") ? hash_file('sha256', "$root/$old") : false;
    if ($hash === false || in_array($hash, ORG_BRAND_DEFAULT_HASHES[$name] ?? [], true)) {
        return $old;   // the shipped default, or nothing at all
    }
    $dir = "$root/" . ORG_BRAND_DIR;
    $tmp = "$dir/.$name.tmp-" . bin2hex(random_bytes(4));
    // nosemgrep: tainted-filename — name is the literal logo.png/favicon.png; tmp from random_bytes
    if ((is_dir($dir) || @mkdir($dir, 0755, true)) && @copy("$root/$old", $tmp) && @rename($tmp, "$root/$own")) {
        return $own;
    }
    // nosemgrep: tainted-filename — name is the literal logo.png/favicon.png; tmp from random_bytes
    @unlink($tmp);
    return $old;
}

/** Absolute path of the site's logo.png or favicon.png (see org_brand_image()). */
function org_brand_image_file(string $name, ?string $root = null): string
{
    $root ??= (($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__));
    return rtrim($root, '/') . '/' . org_brand_image($name, $root);
}

/** Absolute path of the folder an uploaded logo and favicon are written to. */
function org_brand_dir(?string $root = null): string
{
    $root ??= (($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__));
    return rtrim($root, '/') . '/' . ORG_BRAND_DIR;
}

/** Build a square favicon from a logo (fit + centre on transparent). */
function make_favicon(string $src, string $dest, int $size = 64): void
{
    if (!function_exists('imagecreatetruecolor')) return;  // GD optional
    $info = @getimagesize($src);
    $im = match ($info['mime'] ?? '') {
        'image/png'  => @imagecreatefrompng($src),
        'image/jpeg' => @imagecreatefromjpeg($src),
        'image/webp' => @imagecreatefromwebp($src),
        default      => null,
    };
    if (!$im) return;
    $sw = imagesx($im); $sh = imagesy($im);
    $scale = min($size / $sw, $size / $sh);
    $nw = max(1, (int) round($sw * $scale));
    $nh = max(1, (int) round($sh * $scale));
    $canvas = imagecreatetruecolor($size, $size);
    imagesavealpha($canvas, true);
    imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 255, 255, 255, 127));
    imagecopyresampled($canvas, $im, intdiv($size - $nw, 2), intdiv($size - $nh, 2), 0, 0, $nw, $nh, $sw, $sh);
    @imagepng($canvas, $dest);
    imagedestroy($canvas);
    imagedestroy($im);
}

/**
 * Validate one $_FILES entry as a PNG/JPEG/WebP picture and decode it, turned
 * upright. Returns [GdImage, null] or [null, plain-Bulgarian error]. $noun
 * names the picture in the messages: ['Файлът с логото', 'Логото'].
 */
function org_decode_upload(array $upload, bool $requireUploaded, array $noun): array
{
    [$file, $it] = $noun;
    $err = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return [null, "{$file} е твърде голям. Максимумът е 2 MB — намалете размера му и опитайте отново."];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return [null, "{$it} не можа да се качи. Опитайте отново."];
    }
    $tmp = (string) ($upload['tmp_name'] ?? '');
    if ($tmp === '' || !is_file($tmp) || ($requireUploaded && !is_uploaded_file($tmp))) {
        return [null, "{$it} не можа да се качи. Опитайте отново."];
    }
    if (filesize($tmp) > ORG_LOGO_MAX_BYTES) {
        return [null, "{$file} е твърде голям. Максимумът е 2 MB — намалете размера му и опитайте отново."];
    }

    $allowed = ['image/png', 'image/jpeg', 'image/webp'];
    $mime    = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $info    = @getimagesize($tmp);
    if (!in_array($mime, $allowed, true) || !$info || ($info['mime'] ?? '') !== $mime) {
        return [null, "{$it} трябва да е картинка във формат PNG, JPG или WebP."];
    }
    if ($info[0] < 1 || $info[1] < 1 || $info[0] > ORG_LOGO_MAX_SIDE || $info[1] > ORG_LOGO_MAX_SIDE) {
        return [null, "{$it} е с твърде големи размери (най-много " . ORG_LOGO_MAX_SIDE . ' × ' . ORG_LOGO_MAX_SIDE . ' пиксела).'];
    }
    if (!function_exists('imagecreatetruecolor')) {
        return [null, 'Сървърът не може да обработва картинки (липсва модулът GD). Помолете хостинг доставчика си да го включи.'];
    }

    $im = match ($mime) {
        'image/png'  => @imagecreatefrompng($tmp),
        'image/jpeg' => @imagecreatefromjpeg($tmp),
        'image/webp' => @imagecreatefromwebp($tmp),
    };
    if (!$im) {
        return [null, 'Картинката изглежда повредена и не може да се отвори. Опитайте с друг файл.'];
    }
    // A phone photo: turn it the way the browser showed it (GD ignores EXIF).
    require_once __DIR__ . '/images.php';
    $im = image_apply_orientation($im, image_exif_orientation($tmp));
    if (!imageistruecolor($im)) imagepalettetotruecolor($im);
    return [$im, null];
}

/**
 * Validate an uploaded logo and install it as $imagesDir/logo.png, then
 * regenerate $imagesDir/favicon.png. The image is decoded and re-encoded as a
 * real PNG, so nothing but pixel data ever lands on disk. For a site's own
 * logo, $imagesDir is org_brand_dir() (created if missing).
 *
 * $upload is one $_FILES entry. $requireUploaded=false lets tests pass a plain
 * temp file. Returns null on success, or a plain-Bulgarian error message.
 */
function org_save_logo(array $upload, string $imagesDir, bool $requireUploaded = true): ?string
{
    [$im, $error] = org_decode_upload($upload, $requireUploaded, ['Файлът с логото', 'Логото']);
    if ($im === null) return $error;
    imagealphablending($im, false);
    imagesavealpha($im, true);

    if (!is_dir($imagesDir)) @mkdir($imagesDir, 0755, true);
    $logo    = rtrim($imagesDir, '/') . '/logo.png';
    $staging = $logo . '.tmp-' . bin2hex(random_bytes(4));
    $ok = @imagepng($im, $staging);
    imagedestroy($im);
    if (!$ok || !@rename($staging, $logo)) {
        @unlink($staging);
        return 'Логото не можа да се запише на сървъра. Опитайте отново или се свържете с поддръжката.';
    }

    make_favicon($logo, rtrim($imagesDir, '/') . '/favicon.png');
    return null;
}

// ── Sharing: the picture and text shown when someone shares a link ─────────────
//
// Facebook, Viber, Messenger, Discord… show a picture, the page title and a short
// description for a shared link (Open Graph tags, includes/seo.php). Both are
// the site owner's, set in Admin → Организация:
//   assets/images/share-upload.jpg — a picture the admin uploaded, used as is;
//   assets/images/share.png        — otherwise, made from the logo on a white
//                                    card with bands in the main colour.
// Neither file ships in a release, so an update never touches them.

const ORG_SHARE_W = 1200;
const ORG_SHARE_H = 630;
const ORG_DESCRIPTION_MAX = 300;

/** Short description of the organisation, for link previews and search results. */
function org_site_description(string $lang = 'bg'): string
{
    $en    = $lang === 'en';
    $const = $en ? 'SITE_DESCRIPTION_EN' : 'SITE_DESCRIPTION_BG';
    $desc  = defined($const) ? trim((string) constant($const)) : '';
    if ($desc !== '') return $desc;
    $site  = $en && defined('SITE_NAME_EN') ? 'SITE_NAME_EN' : 'SITE_NAME_BG';
    return defined($site) ? trim((string) constant($site)) : '';
}

/**
 * Is the logo drawn white in the admin's dark side menu? Admin → Организация →
 * Визия → „Покажи логото в бяло в тъмното меню“ (ADMIN_LOGO_WHITE); off by
 * default, so the logo keeps its own colours. Meant for a dark, one-colour logo
 * that would vanish on the dark menu.
 */
function org_admin_logo_white(): bool
{
    return defined('ADMIN_LOGO_WHITE') && filter_var((string) constant('ADMIN_LOGO_WHITE'), FILTER_VALIDATE_BOOLEAN);
}

/** Inline style for the side menu's logo: white when org_admin_logo_white(), else ''. Inline, so a stale admin.css cannot lose it. */
function org_admin_logo_style(): string
{
    return org_admin_logo_white() ? 'filter:brightness(0) invert(1);' : '';
}

/**
 * Who the organisation is, for the AI that drafts social media posts
 * (admin/social-ajax.php, admin/linkedin-ajax.php): its name and the short
 * description from Admin → Организация (Кратко описание), so a post knows what
 * the organisation does. $lang is the language of the post: its name and
 * description in that language, the other language's description when that one
 * is empty. '' when neither a name nor a description is set — the prompt then
 * stays generic. One line, without anything that could pass for markup.
 */
function org_ai_context(string $lang = 'bg'): string
{
    $en    = $lang === 'en';
    $const = static fn(string $c): string => defined($c) ? trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) constant($c)))) : '';
    $name  = $const($en ? 'SITE_NAME_EN' : 'SITE_NAME_BG') ?: $const('SITE_NAME_BG');
    $desc  = $const($en ? 'SITE_DESCRIPTION_EN' : 'SITE_DESCRIPTION_BG') ?: $const($en ? 'SITE_DESCRIPTION_BG' : 'SITE_DESCRIPTION_EN');
    if ($desc === $name) $desc = '';
    if ($name === '' && $desc === '') return '';
    $text = $name !== '' && $desc !== '' ? rtrim($name, '.') . '. ' . $desc : ($name !== '' ? $name : $desc);
    return ($en ? 'ABOUT THE ORGANISATION: ' : 'ЗА ОРГАНИЗАЦИЯТА: ') . $text;
}

/** "#RRGGBB" → [r, g, b], or null. */
function org_hex_rgb(string $hex): ?array
{
    if (!org_color_valid($hex)) return null;
    return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
}

/** Write a GD image to $dest atomically (temp file + rename). */
function org_write_image(\GdImage $im, string $dest, string $type): bool
{
    $staging = $dest . '.tmp-' . bin2hex(random_bytes(4));
    $ok = $type === 'jpeg' ? @imagejpeg($im, $staging, 86) : @imagepng($im, $staging);
    if (!$ok || !@rename($staging, $dest)) {
        @unlink($staging);
        return false;
    }
    return true;
}

/**
 * Build the automatic share picture: the logo centred on a white 1200×630 card,
 * with a band in $color (the site's main colour) along the top and bottom.
 * Best effort — returns false when GD is missing or nothing could be written.
 */
function org_make_share_image(string $logo, string $dest, string $color = ''): bool
{
    if (!function_exists('imagecreatetruecolor') || !is_file($logo)) return false;
    $info = @getimagesize($logo);
    $src = match ($info['mime'] ?? '') {
        'image/png'  => @imagecreatefrompng($logo),
        'image/jpeg' => @imagecreatefromjpeg($logo),
        'image/webp' => @imagecreatefromwebp($logo),
        default      => null,
    };
    if (!$src) return false;

    $W = ORG_SHARE_W; $H = ORG_SHARE_H;
    $card = imagecreatetruecolor($W, $H);
    imagefill($card, 0, 0, imagecolorallocate($card, 255, 255, 255));
    $band = org_hex_rgb($color);
    if ($band) {
        $c = imagecolorallocate($card, $band[0], $band[1], $band[2]);
        imagefilledrectangle($card, 0, 0, $W - 1, 11, $c);
        imagefilledrectangle($card, 0, $H - 12, $W - 1, $H - 1, $c);
    }

    // Fit inside a generous safe area; a tiny logo grows at most 3×, so it
    // doesn't turn into a blur.
    $sw = imagesx($src); $sh = imagesy($src);
    $scale = min(($W - 240) / $sw, ($H - 200) / $sh, 3.0);
    $nw = max(1, (int) round($sw * $scale));
    $nh = max(1, (int) round($sh * $scale));
    imagealphablending($card, true);
    imagecopyresampled($card, $src, intdiv($W - $nw, 2), intdiv($H - $nh, 2), 0, 0, $nw, $nh, $sw, $sh);
    imagedestroy($src);

    $ok = org_write_image($card, $dest, 'png');
    imagedestroy($card);
    return $ok;
}

/**
 * Validate an uploaded share picture and install it as $imagesDir/share-upload.jpg,
 * cropped from the centre to 1200×630 (what Facebook and others show). Returns
 * null on success, or a plain-Bulgarian error message.
 */
function org_save_share_image(array $upload, string $imagesDir, bool $requireUploaded = true): ?string
{
    [$src, $error] = org_decode_upload($upload, $requireUploaded, ['Файлът с картинката за споделяне', 'Картинката за споделяне']);
    if ($src === null) return $error;

    $W = ORG_SHARE_W; $H = ORG_SHARE_H;
    $sw = imagesx($src); $sh = imagesy($src);
    $scale = max($W / $sw, $H / $sh);
    $cw = (int) round($W / $scale); $ch = (int) round($H / $scale);
    $card = imagecreatetruecolor($W, $H);
    // JPEG has no transparency: put a see-through picture on white, not black.
    imagefill($card, 0, 0, imagecolorallocate($card, 255, 255, 255));
    imagealphablending($card, true);
    imagecopyresampled($card, $src, 0, 0, intdiv($sw - $cw, 2), intdiv($sh - $ch, 2), $W, $H, $cw, $ch);
    imagedestroy($src);

    $ok = org_write_image($card, rtrim($imagesDir, '/') . '/share-upload.jpg', 'jpeg');
    imagedestroy($card);
    return $ok ? null : 'Картинката за споделяне не можа да се запише на сървъра. Опитайте отново или се свържете с поддръжката.';
}

/** The uploaded share picture, if there is one. */
function org_share_upload_exists(?string $root = null): bool
{
    $root ??= dirname(__DIR__);
    return is_file($root . '/assets/images/share-upload.jpg');
}

/**
 * Site-relative path of the picture shown for a shared link: the uploaded one,
 * else the one made from the logo — made now if it's missing (a site that had
 * its logo before this existed) — else the logo itself.
 */
function org_share_image_path(?string $root = null): string
{
    $root ??= dirname(__DIR__);
    $dir  = $root . '/assets/images';
    $logo = org_brand_image('logo.png', $root);
    if (is_file($dir . '/share-upload.jpg')) return '/assets/images/share-upload.jpg';
    if (is_file($dir . '/share.png'))        return '/assets/images/share.png';
    if (is_file($root . '/' . $logo) && is_writable($dir)
        && org_make_share_image($root . '/' . $logo, $dir . '/share.png', defined('BRAND_PRIMARY') ? (string) BRAND_PRIMARY : '')) {
        return '/assets/images/share.png';
    }
    return '/' . $logo;
}

/**
 * Share picture URL path with a version stamp: link previews are cached by
 * address, so a new picture needs a new one for Facebook & co. to fetch it.
 */
function org_share_image_url(?string $root = null): string
{
    $root ??= dirname(__DIR__);
    $path = org_share_image_path($root);
    $v = @filemtime($root . $path);
    return $path . ($v ? '?v=' . $v : '');
}
