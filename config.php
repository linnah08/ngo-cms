<?php
// Bulgarian time everywhere — first, so the log below shows it too.
require_once __DIR__ . '/includes/site_clock.php';

// ── Error logging ─────────────────────────────────────────────────────────────
// Log lives inside the project under logs/ (blocked from public by .htaccess).
// Tail it on the server with: tail -f /path/to/site/logs/errors.log
define('ERROR_LOG_FILE', __DIR__ . '/logs/errors.log');
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Deploys often skip logs/ (it is server-side state), so a fresh site may not
// have it — create it on first use, locked against web access.
function _om_log_dir_ready(string $dir): bool
{
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    return true;
}

function _om_log(string $level, string $message, string $file = '', int $line = 0): void
{
    if (!_om_log_dir_ready(dirname(ERROR_LOG_FILE))) return;
    $entry = '[' . date('Y-m-d H:i:s') . '] [' . $level . '] ' . $message
           . ($file ? ' in ' . $file . ':' . $line : '')
           . PHP_EOL;
    @file_put_contents(ERROR_LOG_FILE, $entry, FILE_APPEND | LOCK_EX);
}

// Catches E_WARNING, E_NOTICE, E_USER_*, etc.
set_error_handler(function(int $errno, string $errstr, string $errfile, int $errline): bool {
    _om_log($errno, $errstr, $errfile, $errline);
    return false; // let PHP also apply its default behaviour
});

// Catches uncaught exceptions (including PDOException, TypeError, etc.)
set_exception_handler(function(Throwable $e): void {
    _om_log(
        get_class($e),
        $e->getMessage() . "\n" . $e->getTraceAsString(),
        $e->getFile(),
        $e->getLine()
    );
    try {
        if (!function_exists('error_alert_capture')) {
            @require_once __DIR__ . '/includes/error-alerts.php';
        }
        if (function_exists('error_alert_capture')) {
            error_alert_capture(get_class($e), $e->getMessage(), $e->getFile(), $e->getLine());
        }
    } catch (\Throwable) {}
    http_response_code(500);
    // Show a branded error page; never expose the stack trace to the browser
    $err_page = $_SERVER['DOCUMENT_ROOT'] . '/errors/500.php';
    // nosemgrep: tainted-filename — fixed path under DOCUMENT_ROOT / code-literal asset paths
    if (file_exists($err_page)) {
        require $err_page;
    } else {
        echo '<!DOCTYPE html><html lang="bg"><head><meta charset="UTF-8"><title>500</title></head><body>'
           . '<h1>500 — Нещо се обърка</h1><p>Грешката е регистрирана. Опитай отново след малко.</p>'
           . '<h2 lang="en">Something went wrong</h2><p lang="en">The error has been logged. Please try again shortly.</p>'
           . '</body></html>';
    }
    exit(1);
});

// Catches E_ERROR / E_PARSE / compile errors that bypass the handlers above
register_shutdown_function(function(): void {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        _om_log('FATAL', $e['message'], $e['file'], $e['line']);
        try {
            if (!function_exists('error_alert_capture')) {
                @require_once ($_SERVER['DOCUMENT_ROOT'] ?? __DIR__) . '/includes/error-alerts.php';
            }
            if (function_exists('error_alert_capture')) {
                error_alert_capture('FATAL', $e['message'], $e['file'], $e['line']);
            }
        } catch (\Throwable) {}
        if (!headers_sent()) {
            http_response_code(500);
            $err_page = ($_SERVER['DOCUMENT_ROOT'] ?? __DIR__) . '/errors/500.php';
            // nosemgrep: tainted-filename — fixed path under DOCUMENT_ROOT / code-literal asset paths
            if (file_exists($err_page)) { require $err_page; }
        }
    }
});
// ─────────────────────────────────────────────────────────────────────────────

// ============================================
// SITE CONFIGURATION
// ============================================

// ── Organisation / site configuration ─────────────────────────────────────────
// All NGO-specific values (name, URL, contact, bank details, socials, analytics
// IDs, feature toggles) live in site.config.php. Copy site.config.example.php to
// site.config.php and edit it — that is the single file an adopter rebrands.
// The example is loaded as a fallback so a fresh clone still boots.
//
// Values changed later in Admin → Организация live in content/organisation.json
// and are defined first, so they win over site.config.php (see
// includes/organisation.php).
require_once __DIR__ . '/includes/organisation.php';
require_once __DIR__ . '/includes/modules.php';   // also loaded by organisation.php; here too for a site that kept an older one
$_org_predefined = org_define_overrides(org_load_overrides());
if (file_exists(__DIR__ . '/site.config.php')) {
    org_require_config(__DIR__ . '/site.config.php', $_org_predefined);
} elseif (file_exists(__DIR__ . '/site.config.example.php')) {
    org_require_config(__DIR__ . '/site.config.example.php', $_org_predefined);
}
unset($_org_predefined);

// Visual theme presets (brand_themes() / current_theme()).
require_once __DIR__ . '/includes/themes.php';

// Document numbers (document_sequence_next()), shared with another site via DOC_SEQUENCE_URL / DOC_SEQUENCE_CLIENTS.
require_once __DIR__ . '/includes/document_numbers.php';

// feature_enabled('<module>') lives in includes/organisation.php (loaded above);
// the list of optional modules and their guards in includes/modules.php.

/**
 * The phone number where it is shown by choice — header, footer, contact pages
 * — as opposed to where it has to appear regardless.
 *
 * Setting SITE_PHONE_PUBLIC to false returns '' here, which hides it in those
 * places while leaving it in the legal pages, whose text is content rather than
 * template, and on invoices and receipts. A card acquirer requires a published
 * telephone number; an owner who does not want it on every page still has to
 * have it somewhere. Undefined means shown, so existing sites do not change.
 */
function site_phone_public(): string {
    if (defined('SITE_PHONE_PUBLIC') && !SITE_PHONE_PUBLIC) return '';
    return defined('SITE_PHONE') ? (string) SITE_PHONE : '';
}

/**
 * Pre-launch notice shown as a strip at the top of every public page, switched
 * on in Admin → Организация while the site is still being filled in.
 *
 * It is deliberately only a notice: it never blocks a page, hides a price or
 * stops an order. A card acquirer reviewing the site before granting a virtual
 * POS has to be able to walk every page and the whole checkout, and showing a
 * reviewer something different from the public is not an option.
 */
function launch_banner_enabled(): bool {
    return defined('SITE_LAUNCH_BANNER') && (bool) SITE_LAUNCH_BANNER;
}

/**
 * The notice text in the given language: the owner's own wording from
 * Admin → Организация, else the default below. Never returns '' while the
 * banner is on, so the strip is never rendered empty.
 */
function launch_banner_text(string $lang): string {
    $const  = $lang === 'en' ? 'SITE_LAUNCH_BANNER_EN' : 'SITE_LAUNCH_BANNER_BG';
    $custom = defined($const) ? trim((string) constant($const)) : '';
    if ($custom !== '') return $custom;

    return $lang === 'en'
        ? 'Our site is new — we are still adding products and content.'
        : 'Сайтът ни е нов — още добавяме продукти и съдържание.';
}

// First-run: until the site has been configured (no site.config.php yet), send
// every web visitor to the install wizard so a fresh upload is "next-next-finish".
if (PHP_SAPI !== 'cli'
    && !file_exists(__DIR__ . '/site.config.php')
    && is_file(__DIR__ . '/install/index.php')
    && strncmp($_SERVER['REQUEST_URI'] ?? '', '/install', 8) !== 0) {
    header('Location: /install/');
    exit;
}


// Version of the Условия / Политика за поверителност a customer accepts at
// checkout. Stored on every order, so that months later it is possible to show
// which wording someone actually agreed to. Bump it — same date format —
// whenever the legal text changes in a way that affects the customer.
define('LEGAL_VERSION', '2026-09-20');

// Start session early — must happen before any output so the cookie can be set.
// CSRF and cart both depend on $_SESSION being available before HTML is rendered.
// By default the session cookie is host-only (no parent-domain override), so the
// site works on any hostname — including multi-label hosts that sit under a
// public suffix (e.g. *.cpanel.site, *.github.io), where a parent-domain cookie
// would be rejected by the browser and silently break login.
//
// SESSION_SHARE_SUBDOMAINS (site.config.php) shares it with the site's own
// subdomains instead — for a campaign page on e.g. kampaniya.example.org whose
// forms post to the main site with a CSRF token. See session_cookie_domain().

/**
 * The Domain for the session (and admin-bar) cookie, or '' for host-only.
 * With $share on it is SITE_URL's host — without a leading "www." — which
 * covers that host and its subdomains and never anything above it, so a site
 * on a public-suffix host keeps working. '' whenever the browser would refuse
 * it: an IP address, a one-label host like localhost, or a request arriving on
 * a host outside that domain (a hosting preview address, say).
 */
function session_cookie_domain(string $siteUrl, string $requestHost, bool $share): string {
    if (!$share) return '';
    $site = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));
    if (str_starts_with($site, 'www.') && substr_count($site, '.') >= 2) $site = substr($site, 4);
    if ($site === '' || !str_contains($site, '.') || filter_var(trim($site, '[]'), FILTER_VALIDATE_IP) !== false) return '';
    $host = strtolower(preg_replace('/:\d+$/', '', trim($requestHost)) ?? '');
    if ($host !== $site && !str_ends_with($host, '.' . $site)) return '';
    return $site;
}

/** session_cookie_domain() for this request and this site's setting. */
function site_session_cookie_domain(): string {
    return session_cookie_domain(SITE_URL, (string) ($_SERVER['HTTP_HOST'] ?? ''),
        defined('SESSION_SHARE_SUBDOMAINS') && SESSION_SHARE_SUBDOMAINS === true);
}

/**
 * The session cookie's name. A site that shares its session with its
 * subdomains keeps the shared name OMSESSID. Every other site gets a name of its
 * own, from its address: a parent site that shares (example.org sending OMSESSID
 * to every *.example.org) would otherwise hand its cookie to a separate site on
 * one of its subdomains as well. The browser sends both cookies, PHP reads only
 * the first — the parent's, the older one — and a login there never sticks: the
 * form just comes back, without a word.
 */
function session_cookie_name(string $siteUrl, bool $share): string {
    $host = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));
    if ($share || $host === '') return 'OMSESSID';
    return 'OMSESSID_' . substr(hash('sha256', $host), 0, 8);
}

/** session_cookie_name() for this site's address and setting. */
function site_session_cookie_name(): string {
    return session_cookie_name(SITE_URL, defined('SESSION_SHARE_SUBDOMAINS') && SESSION_SHARE_SUBDOMAINS === true);
}

if (session_status() === PHP_SESSION_NONE) {
    // A name of this site's own (not the default PHPSESSID, nor a parent site's
    // shared OMSESSID): see session_cookie_name().
    session_name(site_session_cookie_name());
    if (!str_starts_with(SITE_URL, 'https')) {
        // Local/HTTP: disable the Secure flag set by .user.ini.
        ini_set('session.cookie_secure', '0');
    }
    $_om_cookie_domain = PHP_SAPI === 'cli' ? '' : site_session_cookie_domain();
    if ($_om_cookie_domain !== '') ini_set('session.cookie_domain', $_om_cookie_domain);
    // PHP's default deletes a session after 24 idle minutes, which logged people out
    // mid-article long before the 8-hour admin limit. Match ADMIN_SESSION_HOURS (defined
    // further down). Hosts that clean sessions by their own cron ignore this, so open
    // admin pages also ping the server every few minutes (admin/js/session-guard.js).
    ini_set('session.gc_maxlifetime', (string) (8 * 3600));
    session_start();
    // The setting changed since this visitor's cookie was made: move the cookie
    // over once, or a host-only and a shared cookie of the same name would
    // fight (the browser sends the older one first, logging people out).
    // (A brand-new session already got the right cookie from session_start().)
    if (PHP_SAPI !== 'cli' && !isset($_COOKIE[session_name()])) {
        if ($_om_cookie_domain !== '') $_SESSION['_om_cookie_domain'] = $_om_cookie_domain;
    } elseif (PHP_SAPI !== 'cli' && !headers_sent() && ($_SESSION['_om_cookie_domain'] ?? '') !== $_om_cookie_domain) {
        $_om_cp   = session_get_cookie_params();
        $_om_opts = ['expires' => $_om_cp['lifetime'] ? time() + $_om_cp['lifetime'] : 0, 'path' => $_om_cp['path'],
                     'secure' => $_om_cp['secure'], 'httponly' => $_om_cp['httponly'], 'samesite' => $_om_cp['samesite'] ?: 'Lax'];
        $_om_old  = (string) ($_SESSION['_om_cookie_domain'] ?? '');
        setcookie(session_name(), '', ['expires' => 1, 'domain' => $_om_old] + $_om_opts);
        setcookie(session_name(), session_id(), ['domain' => $_om_cookie_domain] + $_om_opts);
        $_SESSION['_om_cookie_domain'] = $_om_cookie_domain;
    }
}

// ── Cross-subdomain admin-bar token ───────────────────────────────────────────
// A separate HMAC-signed cookie (om_admin_tok) lets subdomains (e.g. sub.example.org)
// know an admin is logged in without sharing the session cookie (which would
// cause session interference between the main site and subdomains).
// The token is set on login and cleared on logout. It shows the admin bar AND
// authorises inline edits (admin/inline-save.php), so its key must stay secret.

define('ADMIN_BAR_COOKIE', 'om_admin_tok');
define('ADMIN_BAR_TTL',    8 * 3600); // matches ADMIN_SESSION_HOURS

/**
 * HMAC key for the admin-bar cookie, derived from the random
 * SETTINGS_ENCRYPTION_KEY in db.config.php. Never derive it from anything shown
 * on the site: admin/inline-save.php accepts this cookie as login, so a
 * guessable key lets anyone forge it and edit content. Returns null when no
 * key is configured — the token is then never issued or accepted.
 */
function _admin_bar_secret(): ?string {
    if (!defined('SETTINGS_ENCRYPTION_KEY') && is_file(__DIR__ . '/db.config.php')) {
        require_once __DIR__ . '/db.config.php';
    }
    if (!defined('SETTINGS_ENCRYPTION_KEY') || strlen((string) SETTINGS_ENCRYPTION_KEY) < 16) {
        return null;
    }
    return hash_hmac('sha256', 'admin-bar-token', (string) SETTINGS_ENCRYPTION_KEY);
}

function _admin_bar_domain(): string {
    // Host-only, unless the site shares its login with its subdomains (SESSION_SHARE_SUBDOMAINS).
    return site_session_cookie_domain();
}

/**
 * The admin-bar cookie: "<expiry>|<role>|<signature>", issued at login. It carries the
 * user's real role, because admin/inline-save.php accepts it as login on subdomains and
 * must refuse a role that may not edit pages. The "v2|" in the signed text retires every
 * cookie issued before the role was recorded (they all said "admin", whoever logged in).
 */
function _admin_bar_signed(string $exp, string $role, string $secret): string {
    return hash_hmac('sha256', 'v2|' . $exp . '|' . $role, $secret);
}

function admin_bar_token_set(string $role): void {
    $secret  = _admin_bar_secret();
    if ($secret === null) return;
    if (!preg_match('/^[a-z0-9_]{1,40}$/', $role)) return;
    $exp     = (string) (time() + ADMIN_BAR_TTL);
    $value   = $exp . '|' . $role . '|' . _admin_bar_signed($exp, $role, $secret);
    $domain  = _admin_bar_domain();
    setcookie(ADMIN_BAR_COOKIE, $value, [
        'expires'  => (int) $exp,
        'path'     => '/',
        'domain'   => $domain,
        'secure'   => str_starts_with(SITE_URL, 'https'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function admin_bar_token_clear(): void {
    $domain = _admin_bar_domain();
    setcookie(ADMIN_BAR_COOKIE, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'domain'   => $domain,
        'secure'   => str_starts_with(SITE_URL, 'https'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE[ADMIN_BAR_COOKIE]);
}

/** The role a valid admin-bar cookie was issued to, or null (no cookie, expired, forged, old format). */
function admin_bar_token_role(): ?string {
    $raw = $_COOKIE[ADMIN_BAR_COOKIE] ?? '';
    if (!is_string($raw) || $raw === '') return null;
    $parts = explode('|', $raw, 3);
    if (count($parts) !== 3) return null;
    [$exp, $role, $sig] = $parts;
    if (!ctype_digit($exp) || (int) $exp < time()) return null;
    $secret = _admin_bar_secret();
    if ($secret === null) return null;
    return hash_equals(_admin_bar_signed($exp, $role, $secret), $sig) ? $role : null;
}

function admin_bar_token_verify(): bool {
    return admin_bar_token_role() !== null;
}
// ─────────────────────────────────────────────────────────────────────────────

// Content paths — always relative to document root regardless of subfolder depth
// CLI (cron/scripts) never sets DOCUMENT_ROOT — self-heal it here so every
// downstream file that reads $_SERVER['DOCUMENT_ROOT'] directly also works,
// without each CLI script having to remember to shim it first.
if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = __DIR__;
}
define('ROOT_PATH',     $_SERVER['DOCUMENT_ROOT']);

// ── Maintenance mode (self-update in progress) ────────────────────────────────
// includes/updater.php drops a `.maintenance` flag file at the repo root while
// a self-update is being applied. config.php is required by every single page
// in the app, so this check is deliberately a plain, standalone file_exists()
// rather than a call into updater.php (which may not be loaded yet, and isn't
// needed for a check this simple) — a mistake here would break the whole site,
// not just this feature. It is a strict no-op whenever `.maintenance` is
// absent, which is the case for every request today.
//
// The one request let through is the updater's own check that the updated site
// still loads (includes/updater.php, updater_boot_check()). It carries a
// one-time token that only exists in logs/ — never web-readable — for the few
// seconds of the check.
function _om_boot_check_allowed(string $root, string $given): bool
{
    $file = $root . '/logs/boot-check.token';
    if (strlen($given) < 32 || !is_file($file) || time() - (int) @filemtime($file) > 300) {
        return false;
    }
    $token = trim((string) @file_get_contents($file));
    return strlen($token) >= 32 && hash_equals($token, $given);
}
if (PHP_SAPI !== 'cli' && file_exists(ROOT_PATH . '/.maintenance')) {
    $_om_maint_uri = $_SERVER['REQUEST_URI'] ?? '/';
    $_om_is_admin  = $_om_maint_uri === '/admin' || str_starts_with($_om_maint_uri, '/admin/');
    if (!$_om_is_admin && !_om_boot_check_allowed(ROOT_PATH, (string) ($_SERVER['HTTP_X_NGO_BOOT_CHECK'] ?? ''))) {
        http_response_code(503);
        header('Retry-After: 120');
        // The branded page picks BG/EN from the URL. The inline fallback covers
        // an update that is replacing errors/ at this very moment.
        if (is_file(ROOT_PATH . '/errors/503.php')) {
            require ROOT_PATH . '/errors/503.php';
            exit;
        }
        $_om_maint_en = $_om_maint_uri === '/en' || str_starts_with($_om_maint_uri, '/en/')
            || str_starts_with($_om_maint_uri, '/en?');
        echo '<!DOCTYPE html><html lang="' . ($_om_maint_en ? 'en' : 'bg') . '"><head><meta charset="UTF-8">'
           . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
           . '<title>' . ($_om_maint_en ? 'Site update in progress' : 'Сайтът се обновява') . '</title></head>'
           . '<body style="font-family:system-ui,-apple-system,sans-serif;text-align:center;padding:4rem 1rem;">'
           . ($_om_maint_en
               ? '<h1>We\'ll be right back</h1><p>We\'re applying an update, back in a few minutes.</p>'
               : '<h1>Връщаме се след малко</h1><p>Сайтът се обновява. Ще е готов до няколко минути.</p>')
           . '</body></html>';
        exit;
    }
}
// ─────────────────────────────────────────────────────────────────────────────

define('CONTENT_PATH',  ROOT_PATH . '/content');
define('ARTICLES_PATH', CONTENT_PATH . '/articles');
define('PARTNERS_FILE', CONTENT_PATH . '/partners.json');
define('CENTRES_FILE',  CONTENT_PATH . '/centres.json');
define('IMPACT_FILE',   CONTENT_PATH . '/impact.json');
define('SETTINGS_FILE', CONTENT_PATH . '/settings.json');
define('TEMPLATES_PATH', ROOT_PATH . '/templates');

// Admin
define('ADMIN_SESSION_NAME', 'om_admin');
define('ADMIN_SESSION_HOURS', 8);

// Buffer (social media scheduling)
// Get IDs by running the curl commands in admin/payment.php → Buffer section
define('BUFFER_API_KEY',              '');
define('BUFFER_ORG_ID',               '');
define('BUFFER_LINKEDIN_CHANNEL_ID',  '');
define('BUFFER_FACEBOOK_CHANNEL_ID',  '');
define('BUFFER_INSTAGRAM_CHANNEL_ID', '');

// ============================================
// LANGUAGE HANDLING
// ============================================

function get_lang(): string {
    // URL segment takes priority: /en/... = English, everything else = Bulgarian
    // Only /en and /en/… — a Bulgarian address that merely starts with "en"
    // (a created page such as /energiya/) stays Bulgarian.
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    return preg_match('#^/en(?:[/?\#]|$)#', $uri) ? 'en' : 'bg';
}

function lang_url(string $path, string $lang = ''): string {
    if (!$lang) $lang = get_lang();
    $path = ltrim($path, '/');
    if ($lang === 'en') {
        return SITE_URL . '/en/' . $path;
    }
    return SITE_URL . '/' . $path;
}

function other_lang(): string {
    return get_lang() === 'bg' ? 'en' : 'bg';
}

/** The site's UI strings for one language (content/{lang}/strings.json + strings.site.json), cached per language. */
function lang_strings(string $lang): array {
    static $cache = [];
    $lang = $lang === 'en' ? 'en' : 'bg';
    if (!isset($cache[$lang])) {
        $file = __DIR__ . "/content/{$lang}/strings.json";
        $data = file_exists($file) ? json_decode((string) file_get_contents($file), true) : null;
        $cache[$lang] = is_array($data) ? $data : [];
        // A site's own wording lives in strings.site.json beside it — a file no
        // release ships — so strings.json itself can take every update unchanged
        // (a kept strings.json would miss each new key). Its keys win.
        // Tests point NGO_SITE_STRINGS_DIR at an empty folder, so a site's own
        // wording can't fail tests that check the built-in text.
        // (A relative folder is taken from the site root.)
        $env  = (string) getenv('NGO_SITE_STRINGS_DIR');
        if ($env !== '' && $env[0] !== '/') $env = __DIR__ . '/' . $env;
        $site = $GLOBALS['_om_site_strings_dir'] ?? ($env !== '' ? $env : __DIR__ . '/content');
        $file = "{$site}/{$lang}/strings.site.json";
        $over = file_exists($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($over)) {
            $cache[$lang] = array_filter($over, fn($v, $k) => is_string($k) && is_string($v) && $v !== '', ARRAY_FILTER_USE_BOTH)
                          + $cache[$lang];
        } elseif (file_exists($file)) {
            error_log("lang_strings: content/{$lang}/strings.site.json is not valid JSON — ignored");
        }
    }
    return $cache[$lang];
}

function t(string $key): string {
    $v = lang_strings(get_lang())[$key] ?? null;
    return is_string($v) ? $v : $key;
}

/**
 * A UI string with its built-in BG/EN text.
 *
 * The site's strings.json (or its own strings.site.json) wins when it has the
 * key, so an NGO can reword it; otherwise the default here is used. A site that customised strings.json
 * keeps its own copy through updates (the updater skips owner-changed files),
 * so new keys may be missing there — this never prints a raw key.
 *
 * $lang defaults to the page's language; pass it explicitly where the
 * language comes from elsewhere (a POST field, an order).
 *
 * $vars fills {name} placeholders — plain replacement, not sprintf, so a
 * reworded string with a stray "%" can never break the page.
 */
function t_or(string $key, string $bg, string $en, ?string $lang = null, array $vars = []): string {
    return t_lookup($key, $bg, $en, $lang, $vars);   // includes/edit_mode.php, loaded below
}

// t_lookup(), te() and cms_admin() — on-page editing (Edit mode). Declared here, before
// anything below can print a page.
require_once __DIR__ . '/includes/edit_mode.php';


/**
 * Language of a shop POST handler (cart/add.php, update.php, remove.php).
 * Those URLs have no /en/ prefix, so the form says which language it came from.
 */
function post_lang(): string {
    return ($_POST['_lang'] ?? '') === 'en' ? 'en' : 'bg';
}

/**
 * Buyer-facing shop URLs, in the buyer's language. One PHP file serves each
 * page; the /en/... paths are thin wrappers so get_lang() and the header see
 * English.
 */
function shop_path(string $page, ?string $lang = null): string {
    $lang = ($lang ?? get_lang()) === 'en' ? 'en' : 'bg';
    $paths = [
        'shop'           => ['/magazin/',                 '/en/shop/'],
        'cart'           => ['/cart/',                    '/en/cart/'],
        'checkout'       => ['/checkout/',                '/en/checkout/'],
        'confirmation'   => ['/checkout/confirmation/',   '/en/checkout/confirmation/'],
        'payment-failed' => ['/checkout/payment-failed/', '/en/checkout/payment-failed/'],
    ];
    if (!isset($paths[$page])) {
        throw new InvalidArgumentException("Unknown shop page: $page");
    }
    return $paths[$page][$lang === 'en' ? 1 : 0];
}

/** What the buyer's bank shows for a shop order (IRIS Pay by Bank). */
function shop_payment_title(string $order_number, string $lang): string {
    return t_or('checkout.pay.title', 'Поръчка', 'Order', $lang) . ' ' . $order_number;
}

function shop_payment_description(string $order_number, string $lang): string {
    $site = $lang === 'en' ? SITE_NAME_EN : SITE_NAME_BG;
    return $site . ' — ' . mb_strtolower(t_or('checkout.pay.title', 'Поръчка', 'Order', $lang)) . ' ' . $order_number;
}

/** Buyer-facing names of the delivery types (checkout and order confirmation). */
function checkout_delivery_type_labels(?string $lang = null): array {
    return [
        'office'  => t_or('checkout.type.office',  'До офис',             'To an office',           $lang),
        'apt'     => t_or('checkout.type.apt',     'До автомат',          'To a parcel locker',     $lang),
        'address' => t_or('checkout.type.address', 'До врата',            'To your door',           $lang),
        'locker'  => t_or('checkout.type.locker',  'До автомат',          'To a parcel locker',     $lang),
    ];
}

// ============================================
// CURRENCY HELPERS
// ============================================

function format_eur(float $amount): string {
    return number_format($amount, 2, '.', ' ') . ' €';
}

// Prices are EUR only: Bulgaria adopted the euro on 1 Jan 2026 and the
// dual-currency display period ended on 1 July 2026.
function price_html(float $eur): string {
    return '<span class="price">' . format_eur($eur) . '</span>';
}

// ============================================
// CONTENT HELPERS
// ============================================

function load_json(string $path): array {
    // Admin-editable content files are gitignored — the server owns them — so a
    // fresh checkout has none, and pages that read them straight out (the legal
    // pages especially) render blank. A tracked "<name>.seed.json" beside the
    // file supplies the starting text until an admin saves for the first time,
    // at which point the real file exists and takes over. save_json() always
    // writes the real path, so a seed is never overwritten.
    if (!file_exists($path)) {
        $seed = preg_replace('/\.json$/', '.seed.json', $path);
        if ($seed === null || !file_exists($seed)) return [];
        $path = $seed;
    }
    $data = json_decode(file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

function save_json(string $path, array $data): bool {
    $dir = dirname($path);
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    return file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false;
}

function get_partners(): array {
    $partners = load_json(PARTNERS_FILE);
    return array_filter($partners, fn($p) => $p['active'] ?? true);
}

function get_centres(): array {
    return load_json(CENTRES_FILE);
}

function get_impact(): array {
    return load_json(IMPACT_FILE);
}

function get_settings(): array {
    return load_json(SETTINGS_FILE);
}

// Asset URL with a cache-busting version stamp, so a re-uploaded file (logo,
// favicon) replaces the cached one even though the filename is reused.
function versioned_asset(string $rel): string {
    $rel  = '/' . ltrim($rel, '/');
    $root = $_SERVER['DOCUMENT_ROOT'] ?: dirname(__DIR__);
    // nosemgrep: tainted-filename — fixed path under DOCUMENT_ROOT / code-literal asset paths
    $v    = @filemtime($root . $rel);
    return $rel . ($v ? '?v=' . $v : '');
}
// The site's own logo and favicon, else the shipped default (org_brand_image()).
function logo_url(): string    { return versioned_asset(org_brand_image('logo.png')); }
function favicon_url(): string { return versioned_asset(org_brand_image('favicon.png')); }

function get_articles(string $lang = '', int $limit = 0): array {
    if (!$lang) $lang = get_lang();
    $dir = ARTICLES_PATH . '/' . $lang;
    if (!is_dir($dir)) return [];

    $articles = [];
    foreach (glob($dir . '/*.json') as $file) {
        $data = load_json($file);
        if (!empty($data) && ($data['status'] ?? '') === 'published') {
            $data['slug'] = basename($file, '.json');
            $articles[] = $data;
        }
    }

    // Sort by date descending
    usort($articles, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));

    if ($limit > 0) $articles = array_slice($articles, 0, $limit);
    return $articles;
}

function get_article(string $slug, string $lang = ''): ?array {
    if (!$lang) $lang = get_lang();
    $file = ARTICLES_PATH . '/' . $lang . '/' . $slug . '.json';
    if (!file_exists($file)) return null;
    $data = load_json($file);
    $data['slug'] = $slug;
    return $data;
}

function slug(string $text): string {
    $text = mb_strtolower(trim($text));
    $text = preg_replace('/[^\p{L}\p{N}\-]+/u', '-', $text);
    $text = preg_replace('/-+/', '-', $text);
    return trim($text, '-');
}

// Transliterate Cyrillic → Latin then slugify — use for filenames, not URLs.
function ascii_slug(string $text): string {
    static $map = [
        'а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ж'=>'zh','з'=>'z',
        'и'=>'i','й'=>'y','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p',
        'р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'h','ц'=>'ts','ч'=>'ch',
        'ш'=>'sh','щ'=>'sht','ъ'=>'a','ь'=>'','ю'=>'yu','я'=>'ya',
        'А'=>'a','Б'=>'b','В'=>'v','Г'=>'g','Д'=>'d','Е'=>'e','Ж'=>'zh','З'=>'z',
        'И'=>'i','Й'=>'y','К'=>'k','Л'=>'l','М'=>'m','Н'=>'n','О'=>'o','П'=>'p',
        'Р'=>'r','С'=>'s','Т'=>'t','У'=>'u','Ф'=>'f','Х'=>'h','Ц'=>'ts','Ч'=>'ch',
        'Ш'=>'sh','Щ'=>'sht','Ъ'=>'a','Ь'=>'','Ю'=>'yu','Я'=>'ya',
    ];
    $text = strtr($text, $map);
    return slug($text);
}

function format_date(string $date, string $lang = ''): string {
    if (!$lang) $lang = get_lang();
    $ts = strtotime($date);
    if (!$ts) return $date;
    $locale = $lang === 'bg' ? 'bg_BG' : 'en_US';
    if (class_exists('IntlDateFormatter')) {
        $fmt = new IntlDateFormatter($locale, IntlDateFormatter::LONG, IntlDateFormatter::NONE, null, null, 'd MMMM yyyy');
        return $fmt->format($ts);
    }
    return date('d.m.Y', $ts);
}

// ============================================
// ADMIN AUTH
// ============================================

require_once __DIR__ . '/includes/admin_session.php';   // admin_session_site()
require_once __DIR__ . '/includes/admin_login_return.php';   // admin_login_url_for_request()

function admin_logged_in(): bool {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION[ADMIN_SESSION_NAME])) return false;
    $sess = $_SESSION[ADMIN_SESSION_NAME];
    if (!hash_equals(admin_session_site(), (string) ($sess['site'] ?? ''))) {
        unset($_SESSION[ADMIN_SESSION_NAME]);
        return false;
    }
    // Check session expiry
    if (time() - ($sess['time'] ?? 0) > ADMIN_SESSION_HOURS * 3600) {
        unset($_SESSION[ADMIN_SESSION_NAME]);
        return false;
    }
    if (defined('ADMIN_SESSION_RECHECK') && !ADMIN_SESSION_RECHECK) return true;   // tests that fake a session
    try {
        require_once __DIR__ . '/admin/includes/db.php';
        return admin_session_recheck(get_pdo());
    } catch (Throwable $e) {
        // Without the database no admin page works anyway; keep the session as it is.
        error_log('admin_session_recheck: ' . $e->getMessage());
        return true;
    }
}

/**
 * Read the signed-in user's row again, so a change takes effect on their next
 * click instead of at their next login: a removed account is signed out, and a
 * changed role, name or email replaces the one remembered at login. Without this
 * a user moved to a more limited role kept their old access for as long as they
 * stayed signed in.
 */
function admin_session_recheck(PDO $pdo): bool
{
    $sess = $_SESSION[ADMIN_SESSION_NAME] ?? [];
    // SELECT *: the Latin name columns (migration 051) may not exist yet right after an update.
    $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE id = ? LIMIT 1');
    $stmt->execute([(int) ($sess['id'] ?? 0)]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        unset($_SESSION[ADMIN_SESSION_NAME]);
        if (!headers_sent()) admin_bar_token_clear();
        return false;
    }
    $role_changed = (string) ($sess['role'] ?? '') !== (string) $user['role'];
    $_SESSION[ADMIN_SESSION_NAME] = array_merge($sess, [
        'name'    => $user['name'],
        'name_en' => trim(trim((string) ($user['first_name_en'] ?? '')) . ' ' . trim((string) ($user['last_name_en'] ?? ''))),
        'email'   => $user['email'],
        'role'    => $user['role'],
    ]);
    if ($role_changed && !headers_sent()) {
        // The public site's edit bar was granted for the old role; it is set again at the next login.
        admin_bar_token_clear();
    }
    return true;
}

function admin_require_login(): void {
    if (!admin_logged_in()) {
        header('Location: ' . admin_login_url_for_request());
        exit;
    }
    // A site's own role (includes/site-extensions.php) works in its own pages, not the admin.
    require_once __DIR__ . '/includes/site_extensions.php';
    $to = site_role_redirect((string) (admin_user()['role'] ?? ''), basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
    if ($to !== null) {
        header('Location: ' . $to);
        exit;
    }
}

function admin_user(): array {
    if (session_status() === PHP_SESSION_NONE) session_start();
    return $_SESSION[ADMIN_SESSION_NAME] ?? [];
}

/**
 * The article byline a signed-in user's name gives: the full name for 'bg';
 * for 'en' the Latin full name, or the Bulgarian one when none is set.
 */
function admin_byline(array $user, string $lang): string
{
    $en = trim((string) ($user['name_en'] ?? ''));
    return $lang === 'en' && $en !== '' ? $en : (string) ($user['name'] ?? '');
}

function admin_session_refresh(): void {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (!empty($_SESSION[ADMIN_SESSION_NAME])) {
        $_SESSION[ADMIN_SESSION_NAME]['time'] = time();
    }
}

function admin_is_admin(): bool {
    return (admin_user()['role'] ?? '') === 'admin';
}

function admin_is_shop_admin(): bool {
    return (admin_user()['role'] ?? '') === 'shop_admin';
}

function admin_can_manage_shop(): bool {
    return admin_is_admin() || admin_is_shop_admin();
}

function admin_require_admin(): void {
    admin_require_login();
    if (!admin_is_admin()) {
        http_response_code(403);
        exit('Access denied');
    }
}

function admin_require_shop(): void {
    admin_require_login();
    if (!admin_can_manage_shop()) {
        http_response_code(403);
        exit('Access denied');
    }
}

function admin_can_editorial(): bool {
    return in_array(admin_user()['role'] ?? '', ['admin', 'author']);
}

/**
 * May the logged-in user change this kind of content from Edit mode on the public site?
 * The same role its admin page requires, so Edit mode never reaches further than the admin:
 *   'pages'    — page texts, FAQ, partners, centres, impact numbers (Админ → Съдържание): admin
 *   'articles' — news articles: admin or author
 *   'products' — shop products: admin or shop manager
 * $token_role: the role from the admin-bar cookie, for a subdomain request with no session.
 */
function inline_edit_allowed(string $what, ?string $token_role = null): bool {
    $role = admin_logged_in() ? (string) (admin_user()['role'] ?? '') : (string) $token_role;
    return match ($what) {
        'pages'    => $role === 'admin',
        'articles' => in_array($role, ['admin', 'author'], true),
        'products' => in_array($role, ['admin', 'shop_admin'], true),
        default    => false,
    };
}

function admin_require_editorial(): void {
    admin_require_login();
    if (!admin_can_editorial()) {
        http_response_code(403);
        exit('Access denied');
    }
}

// ============================================
// SECURITY
// ============================================

function csrf_token(): string {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . csrf_token() . '">';
}

function csrf_verify(): bool {
    return csrf_matches($_POST['csrf_token'] ?? '');
}

/**
 * Does $given match this session's CSRF token? A session that has no token yet
 * matches nothing — otherwise an empty token would pass against an empty session.
 */
function csrf_matches(mixed $given): bool {
    if (session_status() === PHP_SESSION_NONE) session_start();
    $expected = $_SESSION['csrf_token'] ?? '';
    return is_string($expected) && $expected !== '' && is_string($given) && hash_equals($expected, $given);
}

function sanitize(string $val): string {
    return htmlspecialchars(trim($val), ENT_QUOTES, 'UTF-8');
}

function h(string $val): string {
    return htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
}

/**
 * A typed-in value made safe for a CSV cell. Spreadsheets run a cell that starts
 * with = + - @ (or a tab / carriage return) as a formula, so a buyer named
 * "=HYPERLINK(...)" would act when an admin opens the export. A leading
 * apostrophe keeps it plain text. Only for text — amounts and dates stay numbers.
 */
function csv_text(?string $val): string {
    $val = (string) $val;
    return $val !== '' && strpbrk($val[0], "=+-@\t\r") !== false ? "'" . $val : $val;
}

/**
 * One CSV row as Bulgarian spreadsheets expect it. With Bulgarian number settings
 * (Excel, Numbers, Google Sheets) the decimal mark is a comma, so they split
 * columns on semicolons; a comma-separated file opens with every row crammed
 * into one column. Every CSV export writes its rows through this.
 */
function csv_row($handle, array $fields): void {
    fputcsv($handle, $fields, ';', '"', '');
}

/** An amount for a CSV cell, with a decimal comma (220,00) so it reads as a number. */
function csv_amount(float $amount): string {
    return number_format($amount, 2, ',', '');
}

// Percent-encode a URL path so Cyrillic/special filenames load on all browsers.
function asset_url(string $path): string {
    $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));
    return htmlspecialchars($encoded, ENT_QUOTES, 'UTF-8');
}

// ============================================
// SESSION & FLASH
// ============================================

function start_session(): void {
    if (session_status() === PHP_SESSION_NONE) session_start();
}

function flash_set(string $type, string $message): void {
    start_session();
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/** Returns and clears all flash messages. */
function flash_get(): array {
    start_session();
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flash;
}

// ============================================
// SHOP HELPERS
// ============================================

/** Order numbers start with this until the site picks its own prefix. */
const ORDER_PREFIX_DEFAULT = 'OM';

/**
 * The first letters of this site's order numbers (Admin → Организация →
 * „Номера на поръчките“), so two sites' orders never look alike in one inbox.
 */
function order_number_prefix(): string {
    $p = defined('ORDER_PREFIX') ? strtoupper(trim((string) ORDER_PREFIX)) : '';
    return order_prefix_valid($p) ? $p : ORDER_PREFIX_DEFAULT;
}

/** 2–5 latin capitals; CP- is taken by campaign pledge numbers. */
function order_prefix_valid(string $p): bool {
    return (bool) preg_match('/^[A-Z]{2,5}$/', $p) && $p !== 'CP';
}

function generate_order_number(): string {
    return order_number_prefix() . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
}

/**
 * Saves a new orders row under a fresh order number and returns the number used.
 * Order numbers end in four random characters, so two orders of one day can
 * draw the same one; the row is then saved again under another number instead
 * of the order failing. $sql's first placeholder is the order number, $params
 * are the others in order. $next makes the numbers (a test passes its own).
 * Safe inside a transaction: MySQL/MariaDB undo only the failed statement.
 */
function order_insert(PDO $pdo, string $sql, array $params, ?callable $next = null, int $tries = 10): string {
    $next ??= 'generate_order_number';
    $stmt = $pdo->prepare($sql);
    for ($try = 1; ; $try++) {
        $number = (string) $next();
        try {
            $stmt->execute([$number, ...array_values($params)]);
            return $number;
        } catch (PDOException $e) {
            if ($try >= $tries || !order_number_taken($e)) throw $e;
        }
    }
}

/** Whether $e is a duplicate order number (error 1062 on the order_number key). */
function order_number_taken(PDOException $e): bool {
    return (int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'order_number');
}

/**
 * Whether $n is shaped like an order number. Any prefix is accepted, not only
 * the current one: orders placed before the prefix was changed keep working.
 */
function is_order_number(string $n): bool {
    return (bool) preg_match('/^([A-Z]{2,5})-\d{8}-[A-F0-9]{4}$/i', $n, $m) && strtoupper($m[1]) !== 'CP';
}

function cart_count(): int {
    if (session_status() !== PHP_SESSION_ACTIVE) return 0;
    $n = 0;
    foreach ($_SESSION['cart'] ?? [] as $item) {
        $n += (int)($item['quantity'] ?? 0);
    }
    return $n;
}

/**
 * Ordered gallery of photo filenames for a product variant row.
 * Reads the `images` JSON column; falls back to the single primary `image`
 * (e.g. before migration 026's backfill has run, or for empty galleries).
 * The chosen primary lives in $pv['image'] — this returns display order only.
 */
function variant_gallery(array $pv): array {
    $imgs = [];
    if (!empty($pv['images'])) {
        $decoded = json_decode((string)$pv['images'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $f) {
                $f = trim((string)$f);
                if ($f !== '') $imgs[] = $f;
            }
        }
    }
    if (!$imgs && !empty($pv['image'])) {
        $imgs = [(string)$pv['image']];
    }
    return array_values(array_unique($imgs));
}

// SITE_BIC and SITE_BANK_NAME are defined in site.config.php. Who signs donation
// certificates is chosen in Admin → Организация (includes/signer.php); the old
// SIGNING_ADMIN_EMAIL in site.config.php is only its fallback.
require_once __DIR__ . '/includes/signer.php';

/** May the logged-in user sign donation certificates? Only the one chosen signer. */
function admin_can_sign(): bool {
    return admin_logged_in() && admin_is_signer(admin_user(), signing_admin());
}

// The site's own redirects (includes/site-extensions.php 'redirects'), which
// no update overwrites — so a site never has to edit the shared .htaccess.
require_once __DIR__ . '/includes/site_extensions.php';
site_redirects_apply();

// Going live: a new site is closed to visitors (a "Скоро отваряме" page) until
// the admin presses „Пусни сайта“ on the dashboard. See includes/launch.php.
require_once __DIR__ . '/includes/launch.php';
launch_holding_guard();
