<?php
/**
 * A site's own extensions to the shared code.
 *
 * includes/site-extensions.php is site-owned: no release ships it, so the
 * updater never touches it (like includes/themes-site.php). Without it every
 * site behaves exactly as ngo-cms does on its own. With it, a site can add:
 *
 *   'recipients'     => donation recipients beside the organisation itself
 *                       (more than one → donors choose; see donation_recipients())
 *   'roles'          => admin roles of its own (see site_admin_roles())
 *   'order_filters'  => filter buttons on Админ → Поръчки (site_order_filters())
 *   'reports'        => extra monthly report files (site_reports())
 *   'report_rows'    => its own lines in the main monthly report (site_report_rows())
 *   'campaigns'      => its own money and settings on a campaign (site_campaign_extension())
 *   'document_types' => its own document kinds and numbering (site_document_types())
 *   'admin_nav'      => its own links in the admin menu (site_admin_nav())
 *   'footer_partial' => its own PHP file(s) shown above the footer (site_footer_partials())
 *   'sitemap_urls'   => extra addresses for /sitemap.xml (site_sitemap_paths())
 *   'shop_header'    => its own PHP file in place of the shop's header (site_shop_header_file())
 *   'redirects'      => its own permanent redirects (site_redirects())
 *
 * The file returns an array with any of those keys. Each entry is checked; a
 * broken one is logged and skipped — a mistake in that file must never take the
 * site down.
 */

/**
 * Where a site keeps its extensions. Site-owned: never in a release. Tests point
 * it elsewhere: $GLOBALS['_om_site_extensions_file'] in the test's own process,
 * NGO_SITE_EXTENSIONS_FILE (an absolute path) for a test web server it starts.
 */
function site_extensions_file(): string
{
    if (isset($GLOBALS['_om_site_extensions_file'])) return (string) $GLOBALS['_om_site_extensions_file'];
    $env = (string) getenv('NGO_SITE_EXTENSIONS_FILE');
    return $env !== '' ? $env : dirname(__DIR__) . '/includes/site-extensions.php';
}

/** The raw array the site's file returns, or [] (missing, unreadable or not an array). */
function site_extensions(): array
{
    static $cache = [];
    $file = site_extensions_file();
    if (array_key_exists($file, $cache)) return $cache[$file];
    if ($file === '' || !is_file($file)) return $cache[$file] = [];
    try {
        $ext = (static fn(string $f) => require $f)($file);
    } catch (Throwable $e) {
        error_log('site_extensions: ' . $file . ' failed to load — ' . $e->getMessage());
        return $cache[$file] = [];
    }
    if (!is_array($ext)) {
        error_log('site_extensions: ' . $file . ' does not return an array — ignored');
        return $cache[$file] = [];
    }
    return $cache[$file] = $ext;
}

/** One section of the site's extensions, as a [key => array] map (non-arrays dropped). */
function site_extension_section(string $section): array
{
    $list = site_extensions()[$section] ?? [];
    if (!is_array($list)) {
        error_log("site_extensions: '$section' is not a list — ignored");
        return [];
    }
    return array_filter($list, static fn($v, $k) => is_string($k) && is_array($v), ARRAY_FILTER_USE_BOTH);
}

/** A key a site may use for its own entries: lowercase letters, digits, _ or -. */
function site_extension_key_ok(string $key): bool
{
    return (bool) preg_match('/^[a-z][a-z0-9_-]{1,39}$/', $key);
}

/**
 * $path when it is a path on this site ("/quiz/", "/admin/quiz.php?tab=2"), else
 * null. Never another host: "//evil.example", "/\evil", "https://…", spaces and
 * control characters are all refused.
 */
function site_extension_local_path(mixed $path): ?string
{
    if (!is_string($path) || $path === '' || strlen($path) > 500) return null;
    if (!preg_match('#^/(?![/\\\\])[^\s\\\\\x00-\x1f\x7f]*$#u', $path)) return null;
    return $path;
}

/** The site's root directory (where config.php lives). Tests point it elsewhere. */
function site_extension_root(): string
{
    return (string) ($GLOBALS['_om_site_root'] ?? dirname(__DIR__));
}

/**
 * The absolute path of a site's own PHP file given relative to the site root
 * ("templates/site/quiz-banner.php"), or null when it isn't a .php file inside
 * the site that exists. "..", absolute paths and links leading outside are refused.
 */
function site_extension_php_file(mixed $rel): ?string
{
    if (!is_string($rel) || !preg_match('#^[A-Za-z0-9_][A-Za-z0-9_/.-]*\.php$#', $rel) || str_contains($rel, '..')) return null;
    $root = realpath(site_extension_root());
    $file = realpath(site_extension_root() . '/' . $rel);
    if ($root === false || $file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) return null;
    return $file;
}

/**
 * Show a site's own PHP file. It sees only $vars (e.g. $lang). If it throws,
 * nothing it printed is shown and the error is logged — a broken site file
 * never takes the page down. Returns whether it ran.
 */
function site_extension_render(string $file, array $vars = []): bool
{
    $level = ob_get_level();
    ob_start();
    try {
        (static function (string $__file, array $__vars): void {
            extract($__vars, EXTR_SKIP);
            include $__file;
        })($file, $vars);
    } catch (Throwable $e) {
        while (ob_get_level() > $level) ob_end_clean();
        error_log('site_extensions: ' . basename($file) . ' failed — ' . $e->getMessage());
        return false;
    }
    while (ob_get_level() > $level + 1) ob_end_flush();
    ob_end_flush();
    return true;
}

// ── Footer and sitemap ───────────────────────────────────────────────────────

/**
 * The site's own files shown on every public page just above the footer's
 * sign-up band (e.g. an invitation to a quiz): 'footer_partial' is one path
 * relative to the site root, or a list of them. Files that are missing or
 * outside the site are logged and skipped.
 */
function site_footer_partials(): array
{
    $raw = site_extensions()['footer_partial'] ?? [];
    $out = [];
    foreach ((array) $raw as $rel) {
        $file = site_extension_php_file($rel);
        if ($file === null) { error_log('site_extensions: footer_partial ' . (is_string($rel) ? "'$rel'" : '') . ' is not a .php file inside the site — skipped'); continue; }
        $out[] = $file;
    }
    return array_values(array_unique($out));
}

/**
 * Extra addresses for /sitemap.xml: 'sitemap_urls' is a list of paths on this
 * site ("/quiz/"), or BG/EN pairs (['bg' => '/test/', 'en' => '/en/quiz/']).
 * Returns the paths, each once; anything else is logged and skipped.
 */
function site_sitemap_paths(): array
{
    $raw = site_extensions()['sitemap_urls'] ?? [];
    if (!is_array($raw)) { error_log("site_extensions: 'sitemap_urls' is not a list — ignored"); return []; }
    $out = [];
    foreach ($raw as $entry) {
        foreach (is_array($entry) ? $entry : [$entry] as $p) {
            $path = site_extension_local_path($p);
            if ($path === null || str_contains($path, '#')) { error_log('site_extensions: sitemap address ' . (is_string($p) ? "'$p'" : '') . ' is not a path on this site — skipped'); continue; }
            $out[$path] = true;
        }
    }
    return array_keys($out);
}

// ── Shop header ──────────────────────────────────────────────────────────────

/**
 * The site's own PHP file that replaces the plain header of the shop page
 * (/magazin/, /en/shop/), or null for the built-in one. 'shop_header' in
 * includes/site-extensions.php wins; else the active theme preset's
 * 'shop_header' (includes/themes-site.php). A path from the site root.
 */
function site_shop_header_file(): ?string
{
    $rel = site_extensions()['shop_header'] ?? null;
    if ($rel === null && function_exists('current_theme')) $rel = current_theme()['shop_header'] ?? null;
    if ($rel === null || $rel === '') return null;
    $file = site_extension_php_file($rel);
    if ($file === null) error_log('site_extensions: shop_header ' . (is_string($rel) ? "'$rel'" : '') . ' is not a .php file inside the site — the built-in header is shown');
    return $file;
}

// ── Redirects ────────────────────────────────────────────────────────────────

/**
 * The site's own permanent (301) redirects: 'redirects' => ['/old/' => '/new/'].
 * Both sides are paths on this site — never another host. A key ending in *
 * matches every address that starts with it ('/blog/*' => '/novini/'); when the
 * target ends in * too, the rest of the address is kept ('/blog/*' => '/novini/*').
 * An exact key also matches without (or with) its trailing slash.
 * Returns [from => to], checked; broken entries are logged and skipped.
 */
/** A full https:// address a site may send visitors to: no wildcard, spaces or quotes. */
function site_redirect_external_ok(string $to): bool
{
    return str_starts_with($to, 'https://') && preg_match('/[\s"\'<>*\\\\]/', $to) === 0
        && filter_var($to, FILTER_VALIDATE_URL) !== false && (string) parse_url($to, PHP_URL_HOST) !== '';
}

function site_redirects(): array
{
    $raw = site_extensions()['redirects'] ?? [];
    if (!is_array($raw)) { error_log("site_extensions: 'redirects' is not a list — ignored"); return []; }
    $out = [];
    foreach ($raw as $from => $to) {
        $from = (string) $from;
        $wild = str_ends_with($from, '*');
        $from_ok = site_extension_local_path($wild ? substr($from, 0, -1) : $from) !== null
            && !str_contains($wild ? substr($from, 0, -1) : $from, '*');
        // The target is a path on this site, or a full https:// address the site
        // wrote itself (e.g. a campaign on its own subdomain) — never one that keeps
        // part of the visitor's address.
        $to_ok = is_string($to) && (
            (site_extension_local_path(str_ends_with($to, '*') && $wild ? substr($to, 0, -1) : $to) !== null
                && !str_contains(rtrim($to, '*'), '*') && (!str_ends_with($to, '*') || $wild))
            || site_redirect_external_ok($to)
        );
        $ok = $from_ok && $to_ok && $from !== $to;
        if (!$ok) { error_log("site_extensions: redirect '$from' needs a path on this site, and a path or a full https:// address as target — skipped"); continue; }
        $out[$from] = $to;
    }
    return $out;
}

/**
 * Where a request for $requestUri is sent by the site's redirects (the query
 * string kept), or null. Exact addresses win over * ones; the longest * wins.
 */
function site_redirect_target(string $requestUri): ?string
{
    $list = site_redirects();
    if (!$list) return null;
    $raw_path = (string) preg_replace('/[?#].*$/s', '', $requestUri);
    $path = rawurldecode($raw_path === '' ? '/' : $raw_path);
    $qs   = (string) (parse_url('http://x' . (str_starts_with($requestUri, '/') ? $requestUri : '/'), PHP_URL_QUERY) ?? '');
    $trim = static fn(string $p): string => $p === '/' ? '/' : rtrim($p, '/');

    $target = null;
    foreach ($list as $from => $to) {
        if (!str_ends_with($from, '*') && $trim(rawurldecode($from)) === $trim($path)) { $target = $to; break; }
    }
    if ($target === null) {
        $best = -1;
        foreach ($list as $from => $to) {
            if (!str_ends_with($from, '*')) continue;
            $prefix = rawurldecode(substr($from, 0, -1));
            if (strlen($prefix) > $best && str_starts_with($path, $prefix)) {
                $best   = strlen($prefix);
                $target = str_ends_with($to, '*') ? substr($to, 0, -1) . substr($path, strlen($prefix)) : $to;
            }
        }
    }
    if ($target !== null && site_redirect_external_ok($target)) return $target;   // a full address the site wrote, as written
    // The finished address must still be a path here (the kept rest comes from the visitor).
    if ($target === null || site_extension_local_path($target) === null) return null;
    if ($trim(rawurldecode((string) strtok($target, '?#'))) === $trim($path)) return null;   // already there
    $target = (string) preg_replace_callback('/[^\x21-\x7E]/', static fn($m) => rawurlencode($m[0]), $target);
    if ($qs !== '' && !str_contains($target, '?')) $target .= '?' . $qs;
    return $target;
}

/**
 * Send the visitor on when the site has a redirect for this address. Only for
 * page views (GET/HEAD) and never for the admin, the APIs or the installer, so
 * a broad * rule cannot lock anyone out. Called from config.php and from the
 * 404 page (for a site that kept an older config.php).
 */
function site_redirects_apply(?string $requestUri = null, ?string $method = null, bool $cli = PHP_SAPI === 'cli'): void
{
    if ($cli) return;
    $requestUri ??= (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $method     ??= strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET', 'HEAD'], true)) return;
    if (preg_match('#^/(admin|api|install)(/|$|\?)#', $requestUri)) return;
    $to = site_redirect_target($requestUri);
    if ($to === null || headers_sent()) return;
    header('Location: ' . $to, true, 301);
    exit;
}

// ── Admin menu ───────────────────────────────────────────────────────────────

/**
 * A site's own links in the admin menu: key => [label, href, roles, active_nav].
 * `href` is a path on this site (its own admin page or any other page), `roles`
 * the roles that see the link (default: administrators only), `active_nav` the
 * $active_nav value of the page it opens (default: the key) so the link lights
 * up there. With $role, only the links that role sees.
 */
function site_admin_nav(?string $role = null): array
{
    $out = [];
    foreach (site_extension_section('admin_nav') as $key => $n) {
        $label = trim((string) ($n['label'] ?? ''));
        $href  = site_extension_local_path($n['href'] ?? null);
        if (!site_extension_key_ok($key) || $label === '' || $href === null) {
            error_log("site_extensions: admin menu link '$key' needs a label and a link to a page on this site — skipped");
            continue;
        }
        $roles = array_values(array_filter((array) ($n['roles'] ?? ['admin']), 'is_string'));
        if (!$roles) $roles = ['admin'];
        $active = (string) ($n['active_nav'] ?? $key);
        $out[$key] = ['label' => $label, 'href' => $href, 'roles' => $roles,
                      'active_nav' => preg_match('/^[a-z0-9_-]{1,40}$/i', $active) ? $active : $key];
    }
    if ($role === null) return $out;
    return array_filter($out, static fn($n) => in_array($role, $n['roles'], true));
}

// ── Donation recipients ──────────────────────────────────────────────────────

/** The recipient every donation goes to unless a site lists others. */
const DONATION_RECIPIENT_DEFAULT = 'foundation';

/**
 * Who a donation can go to: key => [label_bg, label_en, hint_bg, hint_en,
 * hint_url, hint_url_bg, hint_url_en, purpose_bg, purpose_en, order_label_bg,
 * order_label_en, default]. Without site recipients there is one — the
 * organisation itself, with the purpose from site.config (DONATION_PURPOSE_BG/EN)
 * — and donors are never asked to choose. A site's list replaces it; exactly one
 * entry is the default (the first, unless one says 'default' => true).
 * hint_bg/hint_en is plain text shown under the choice, followed by a "learn more"
 * link: hint_url_bg on the Bulgarian site, hint_url_en on the English one, each
 * falling back to hint_url (one link for both). A link is a path on the site
 * ("/novini/…") or a full http(s) address; anything else is dropped.
 * The label and hint are what donors read, and an admin can reword them on the
 * page in Edit mode (donation_recipient_wording_key()); the file's text is the
 * default. order_label — ['bg' => …, 'en' => …], or one text for both — is the
 * recipient's name on order lines, emails, admin lists and reports („Дарение за
 * <order_label>“); without it the label is used.
 * certificates_url — a page on the site — marks a recipient that issues its own
 * donation certificates there (its own details and numbering): the
 * organisation's own certificate page (admin/manual-cert.php) leaves it out and
 * links there instead.
 */
function donation_recipients(): array
{
    static $cache = null;
    $file = site_extensions_file();
    if (is_array($cache) && $cache['file'] === $file) return $cache['list'];

    $site_bg = defined('SITE_NAME_BG') ? (string) SITE_NAME_BG : '';
    $site_en = defined('SITE_NAME_EN') ? (string) SITE_NAME_EN : $site_bg;
    $own = [DONATION_RECIPIENT_DEFAULT => [
        'label_bg'   => $site_bg,
        'label_en'   => $site_en,
        'hint_bg'    => '', 'hint_en' => '', 'hint_url' => '', 'hint_url_bg' => '', 'hint_url_en' => '',
        'purpose_bg' => defined('DONATION_PURPOSE_BG') ? (string) DONATION_PURPOSE_BG : 'За дейността и програмите на ' . $site_bg,
        'purpose_en' => defined('DONATION_PURPOSE_EN') ? (string) DONATION_PURPOSE_EN : 'For the activities and programmes of ' . $site_en,
        'order_label_bg' => $site_bg,
        'order_label_en' => $site_en,
        'certificates_url' => '',
        'campaigns_only' => false,
        'default'    => true,
    ]];

    $list = [];
    foreach (site_extension_section('recipients') as $key => $r) {
        if (!site_extension_key_ok($key)) { error_log("site_extensions: recipient key '$key' is not allowed — skipped"); continue; }
        $label_bg = trim((string) ($r['label_bg'] ?? ''));
        $purpose_bg = trim((string) ($r['purpose_bg'] ?? ''));
        if ($label_bg === '' || $purpose_bg === '') { error_log("site_extensions: recipient '$key' needs label_bg and purpose_bg — skipped"); continue; }
        $base = $own[$key] ?? [];
        $label_en = trim((string) ($r['label_en'] ?? '')) ?: $label_bg;
        $order    = $r['order_label'] ?? null;
        $order_bg = trim((string) (is_array($order) ? ($order['bg'] ?? '') : (is_string($order) ? $order : '')));
        $order_en = trim((string) (is_array($order) ? ($order['en'] ?? '') : (is_string($order) ? $order : '')));
        $list[$key] = [
            'label_bg'   => $label_bg,
            'label_en'   => $label_en,
            'hint_bg'    => trim((string) ($r['hint_bg'] ?? '')),
            'hint_en'    => trim((string) ($r['hint_en'] ?? '')),
            'hint_url'   => $url = donation_recipient_url_clean($r['hint_url'] ?? ''),
            'hint_url_bg'=> donation_recipient_url_clean($r['hint_url_bg'] ?? '') ?: $url,
            'hint_url_en'=> donation_recipient_url_clean($r['hint_url_en'] ?? '') ?: $url,
            'purpose_bg' => $purpose_bg,
            'purpose_en' => trim((string) ($r['purpose_en'] ?? '')) ?: ($base['purpose_en'] ?? $purpose_bg),
            // A Bulgarian order name alone serves both languages, like label_bg.
            'order_label_bg' => $order_bg ?: $label_bg,
            'order_label_en' => $order_en ?: ($order_bg ?: $label_en),
            'certificates_url' => site_extension_local_path($r['certificates_url'] ?? null) ?? '',
            'campaigns_only' => !empty($r['campaigns_only']),
            'default'    => !empty($r['default']),
        ];
    }
    if (!$list) $list = $own;

    // Exactly one default.
    $defaults = array_keys(array_filter($list, static fn($r) => $r['default']));
    $default  = $defaults[0] ?? array_key_first($list);
    foreach ($list as $k => &$r) $r['default'] = ($k === $default);
    unset($r);

    $cache = ['file' => $file, 'list' => $list];
    return $list;
}

/** A recipient's "learn more" link as given, or '' unless it is a site path or an http(s) address. */
function donation_recipient_url_clean(mixed $url): string
{
    $url = is_string($url) ? trim($url) : '';
    return preg_match('#^(/(?![/\\\\])|https?://)[^\s"<>]*$#', $url) ? $url : '';
}

/** The recipient's "learn more" link for $lang ('' when there is none). */
function donation_recipient_hint_url(?string $key, string $lang = 'bg'): string
{
    $r = donation_recipients()[donation_recipient_clean($key)];
    return $lang === 'en' ? $r['hint_url_en'] : $r['hint_url_bg'];
}

/**
 * The recipients whose donation certificates the organisation issues itself
 * (admin/manual-cert.php): every one without its own certificates_url. The
 * default recipient always stays, so the list is never empty.
 */
function donation_recipients_certified_here(): array
{
    return array_filter(donation_recipients(), static fn($r) => $r['certificates_url'] === '' || $r['default']);
}

/** The recipients that issue their own certificates: key => certificates_url. */
function donation_recipients_certified_elsewhere(): array
{
    $out = [];
    foreach (donation_recipients() as $k => $r) {
        if ($r['certificates_url'] !== '' && !$r['default']) $out[$k] = $r['certificates_url'];
    }
    return $out;
}

/** The site's recipient keys, the default one included — for an admin choice of recipient. */
function donation_recipient_keys(): array
{
    return array_keys(donation_recipients());
}

/**
 * The recipients a donor picks from for a general donation: all but those that
 * get donations only through a campaign ('campaigns_only'). The default one is
 * always there, so the list is never empty.
 */
function donation_recipients_offered(): array
{
    return array_filter(donation_recipients(), static fn($r) => !$r['campaigns_only'] || $r['default']);
}

/** The recipient a donor picked for a general donation, or the default when it isn't one they may pick. */
function donation_recipient_offered_clean(mixed $value): string
{
    return is_string($value) && isset(donation_recipients_offered()[$value]) ? $value : donation_recipient_default();
}

/** Does the site have more than one recipient? (Donors choose only among donation_recipients_offered().) */
function donation_recipients_choosable(): bool
{
    return count(donation_recipients()) > 1;
}

function donation_recipient_default(): string
{
    foreach (donation_recipients() as $k => $r) if ($r['default']) return $k;
    return DONATION_RECIPIENT_DEFAULT;
}

/** A posted or stored recipient, or the default when it isn't one of the site's. */
function donation_recipient_clean(mixed $value): string
{
    return (is_string($value) && isset(donation_recipients()[$value])) ? $value : donation_recipient_default();
}

/** The recipient's name in $lang. */
function donation_recipient_label(?string $key, string $lang = 'bg'): string
{
    $r = donation_recipients()[donation_recipient_clean($key)];
    return $lang === 'en' ? $r['label_en'] : $r['label_bg'];
}

/**
 * The recipient's name on an order line, in emails, admin lists and reports:
 * its order_label, else its label (the donor-facing name).
 */
function donation_recipient_order_label(?string $key, string $lang = 'bg'): string
{
    $r = donation_recipients()[donation_recipient_clean($key)];
    return $lang === 'en' ? $r['order_label_en'] : $r['order_label_bg'];
}

/**
 * The Edit-mode wording key of a recipient's 'label' or 'hint' on the donation
 * form, e.g. donation.recipient_label.partner_centre (a '-' in the recipient key
 * becomes '_', as wording keys allow only letters, digits and '_').
 */
function donation_recipient_wording_key(string $key, string $field): string
{
    return 'donation.recipient_' . ($field === 'hint' ? 'hint' : 'label') . '.' . str_replace('-', '_', $key);
}

/** What the donation is for — printed on the donation certificate. */
function donation_recipient_purpose(?string $key, string $lang = 'bg'): string
{
    $r = donation_recipients()[donation_recipient_clean($key)];
    return $lang === 'en' ? $r['purpose_en'] : $r['purpose_bg'];
}

/** The recipient of a donation line in an order's items JSON (old lines have none: the default). */
function donation_line_recipient(array $line): string
{
    return donation_recipient_clean($line['recipient'] ?? null);
}

// ── Admin roles ──────────────────────────────────────────────────────────────

/** The roles ngo-cms itself knows: key => label shown in Админ → Потребители. */
const ADMIN_BUILTIN_ROLES = ['admin' => 'Администратор', 'author' => 'Автор', 'shop_admin' => 'Магазин'];

/**
 * A site's own admin roles: key => [label, home, admin_pages]. Someone with such
 * a role logs in through the normal admin login but works only in the site's own
 * pages: every admin page sends them to `home` (a path on this site), except the
 * admin/*.php files listed in `admin_pages`. They never get the public site's
 * edit bar. A site's own page checks the role with admin_require_site_role().
 */
function site_admin_roles(): array
{
    $out = [];
    foreach (site_extension_section('roles') as $key => $r) {
        if (!site_extension_key_ok($key) || isset(ADMIN_BUILTIN_ROLES[$key])) { error_log("site_extensions: role '$key' is not allowed — skipped"); continue; }
        $home = (string) ($r['home'] ?? '');
        if (!preg_match('#^/[A-Za-z0-9/_.-]*$#', $home) || str_starts_with($home, '/admin')) { error_log("site_extensions: role '$key' needs a home outside /admin — skipped"); continue; }
        $out[$key] = [
            'label'       => trim((string) ($r['label'] ?? '')) ?: $key,
            'home'        => $home,
            'admin_pages' => array_values(array_filter((array) ($r['admin_pages'] ?? []), static fn($p) => is_string($p) && preg_match('/^[a-z0-9_-]+\.php$/', $p))),
        ];
    }
    return $out;
}

/** Every role a user can have: key => label (ngo-cms's own first). */
function admin_roles(): array
{
    return ADMIN_BUILTIN_ROLES + array_map(static fn($r) => $r['label'], site_admin_roles());
}

/** Is this one of the site's own roles (not admin, author or shop manager)? */
function admin_role_is_site_role(string $role): bool
{
    return isset(site_admin_roles()[$role]);
}

/**
 * Where a site-role user goes instead of $script (an admin/*.php basename), or
 * null when they may stay (or aren't a site-role user).
 */
function site_role_redirect(string $role, string $script): ?string
{
    $r = site_admin_roles()[$role] ?? null;
    if ($r === null || in_array($script, $r['admin_pages'], true)) return null;
    return $r['home'];
}

/** For a site's own page: only someone with $role (or an administrator) gets in. */
function admin_require_site_role(string $role, string $login = '/admin/login.php'): void
{
    if (!admin_logged_in()) { header('Location: ' . $login); exit; }
    $mine = (string) (admin_user()['role'] ?? '');
    if ($mine !== $role && $mine !== 'admin') { http_response_code(403); exit('Нямате достъп до тази страница.'); }
}

// ── Order list filters ───────────────────────────────────────────────────────

/**
 * A site's own filter buttons on Админ → Поръчки: key => [label, where, params].
 * `where` is an SQL condition on the orders table written by the site itself
 * (never built from visitor input), e.g. a product the site follows closely.
 */
function site_order_filters(): array
{
    $out = [];
    foreach (site_extension_section('order_filters') as $key => $f) {
        $label = trim((string) ($f['label'] ?? ''));
        $where = trim((string) ($f['where'] ?? ''));
        if (!site_extension_key_ok($key) || $label === '' || $where === '' || str_contains($where, ';')) {
            error_log("site_extensions: order filter '$key' needs a label and a where condition — skipped");
            continue;
        }
        $out[$key] = ['label' => $label, 'where' => $where, 'params' => array_values(array_filter((array) ($f['params'] ?? []), 'is_scalar'))];
    }
    return $out;
}

/**
 * SQL for "has a donation line for $recipient". Old lines without a recipient
 * belong to the default one, so the default matches every donation that names
 * none of the other recipients. Returns [condition, params].
 */
function donation_recipient_sql(string $recipient): array
{
    $search = "JSON_SEARCH(items, 'one', ?, NULL, '$[*].recipient') IS NOT NULL";
    if ($recipient !== donation_recipient_default()) return [$search, [$recipient]];
    $others = array_values(array_diff(array_keys(donation_recipients()), [$recipient]));
    if (!$others) return ['1=1', []];
    return ['NOT (' . implode(' OR ', array_fill(0, count($others), $search)) . ')', $others];
}

// ── Monthly reports ──────────────────────────────────────────────────────────

/**
 * A site's own monthly report files: key => [label, filename, csv, summary].
 * `csv` is a function (int $year, int $month): string returning the CSV text;
 * `summary` optionally returns one plain-text line for the monthly email
 * (e.g. an amount owed to a partner). `filename` is a sprintf pattern given
 * year and month, e.g. "partner-%04d-%02d.csv". Offered on Админ → Месечен
 * отчет and attached to the monthly report email.
 */
function site_reports(): array
{
    $out = [];
    foreach (site_extension_section('reports') as $key => $r) {
        $label = trim((string) ($r['label'] ?? ''));
        $file  = (string) ($r['filename'] ?? '');
        if (!site_extension_key_ok($key) || $label === '' || !is_callable($r['csv'] ?? null)
            || !preg_match('/^[A-Za-z0-9_%.-]+\.csv$/', $file)) {
            error_log("site_extensions: report '$key' needs a label, a filename ending in .csv and a csv function — skipped");
            continue;
        }
        $out[$key] = ['label' => $label, 'filename' => $file, 'csv' => $r['csv'],
                      'summary' => is_callable($r['summary'] ?? null) ? $r['summary'] : null];
    }
    return $out;
}

/** One site report for a month: ['name' => file name, 'csv' => text], or null when it fails (logged). */
function site_report_build(string $key, int $year, int $month): ?array
{
    $r = site_reports()[$key] ?? null;
    if ($r === null) return null;
    try {
        $csv = ($r['csv'])($year, $month);
        if (!is_string($csv)) throw new UnexpectedValueException('did not return text');
        return ['name' => sprintf($r['filename'], $year, $month), 'csv' => $csv];
    } catch (Throwable $e) {
        error_log("site_extensions: report '$key' failed — " . $e->getMessage());
        return null;
    }
}

/** A site report's line for the monthly email, or '' (none, or it failed). */
function site_report_summary(string $key, int $year, int $month): string
{
    $fn = site_reports()[$key]['summary'] ?? null;
    if ($fn === null) return '';
    try {
        return trim((string) $fn($year, $month));
    } catch (Throwable $e) {
        error_log("site_extensions: report '$key' summary failed — " . $e->getMessage());
        return '';
    }
}

/**
 * Lines a site adds to the main monthly report itself — sales recorded in a
 * place of its own, not as orders ('report_rows', a function of the year and
 * month). Each row needs a date (Y-m-d), a label and an amount; a broken one is
 * logged and skipped, and a function that fails adds nothing.
 *
 * @return list<array{date:string, number:string, label:string, status:string, amount:float, customer:string, recipient:string}>
 */
function site_report_rows(int $year, int $month): array
{
    $fn = site_extensions()['report_rows'] ?? null;
    if ($fn === null) return [];
    try {
        if (!is_callable($fn)) throw new UnexpectedValueException('is not a function');
        $rows = $fn($year, $month);
        if (!is_array($rows)) throw new UnexpectedValueException('did not return a list');
    } catch (Throwable $e) {
        error_log("site_extensions: 'report_rows' failed — " . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        if (!is_array($r) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($r['date'] ?? '')) || trim((string) ($r['label'] ?? '')) === '' || !is_numeric($r['amount'] ?? null)) {
            error_log("site_extensions: a line of 'report_rows' needs a date, a label and an amount — skipped");
            continue;
        }
        $out[] = ['date' => $r['date'], 'number' => (string) ($r['number'] ?? ''), 'label' => trim((string) $r['label']),
                  'status' => (string) ($r['status'] ?? 'Платена'), 'amount' => round((float) $r['amount'], 2),
                  'customer' => (string) ($r['customer'] ?? ''), 'recipient' => (string) ($r['recipient'] ?? '')];
    }
    return $out;
}

// ── Campaigns ────────────────────────────────────────────────────────────────

/**
 * What a site adds to its campaigns ('campaigns'), every part optional:
 *   'income' => fn(array $campaign): array  money counted towards the campaign that
 *               is not a donation line for it (site_campaign_income())
 *   'kinds'  => [kind => ['label_bg' => …, 'label_en' => …]]  the names of that money
 *   'note'   => fn(array $campaign, string $lang): string  a line of HTML under the total on the campaign's page
 *   'form'   => fn(array $campaign, array $post): string  its own card (HTML) in the
 *               campaign's form in Админ → Кампании; $post is what was typed when a save is refused
 *   'check'  => fn(array $post, ?int $id, array $campaign): mixed  checks its fields; throws
 *               InvalidArgumentException with a message in plain words to refuse the save
 *   'save'   => fn(int $id, mixed $checked): void  saves what 'check' returned
 */
function site_campaign_extension(string $part): mixed
{
    $ext = site_extensions()['campaigns'] ?? [];
    if (!is_array($ext)) return null;
    $v = $ext[$part] ?? null;
    return $part === 'kinds' ? (is_array($v) ? $v : []) : (is_callable($v) ? $v : null);
}

/**
 * The site's own money for a campaign, as rows of campaign_donation_list().
 * 'shared' (default true) — the share the organisation keeps applies to it.
 */
function site_campaign_income(array $campaign): array
{
    $fn = site_campaign_extension('income');
    if ($fn === null) return [];
    try {
        $rows = $fn($campaign);
        if (!is_array($rows)) throw new UnexpectedValueException('did not return a list');
    } catch (Throwable $e) {
        error_log("site_extensions: 'campaigns' income failed — " . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        if (!is_array($r) || !is_numeric($r['amount'] ?? null) || !is_string($r['kind'] ?? null) || strtotime((string) ($r['date'] ?? '')) === false) {
            error_log("site_extensions: a row of 'campaigns' income needs a date, a kind and an amount — skipped");
            continue;
        }
        $out[] = ['date' => (string) $r['date'], 'name' => (string) ($r['name'] ?? ''), 'kind' => $r['kind'], 'amount' => round((float) $r['amount'], 2),
                  'order_id' => isset($r['order_id']) ? (int) $r['order_id'] : null, 'note' => (string) ($r['note'] ?? ''),
                  'public_name' => '', 'cert_number' => null, 'cert_not_needed' => false,
                  'shared' => (bool) ($r['shared'] ?? true), 'undated' => !empty($r['undated'])];
    }
    return $out;
}

/** The name of one of the site's own kinds of campaign money. */
function site_campaign_kind_label(string $kind, string $lang): string
{
    $k  = site_campaign_extension('kinds')[$kind] ?? [];
    $bg = trim((string) ($k['label_bg'] ?? '')) ?: $kind;
    return $lang === 'en' ? (trim((string) ($k['label_en'] ?? '')) ?: $bg) : $bg;
}

/** The site's own card in the campaign's form, or ''. */
function site_campaign_form(array $campaign, array $post = []): string
{
    return site_campaign_html('form', $campaign, $post);
}

/** The site's own line under the total on the campaign's page, or ''. */
function site_campaign_note(array $campaign, string $lang): string
{
    return site_campaign_html('note', $campaign, $lang);
}

function site_campaign_html(string $part, mixed ...$args): string
{
    $fn = site_campaign_extension($part);
    if ($fn === null) return '';
    try {
        return (string) $fn(...$args);
    } catch (Throwable $e) {
        error_log("site_extensions: 'campaigns' $part failed — " . $e->getMessage());
        return '';
    }
}

// ── Document types ───────────────────────────────────────────────────────────

/**
 * A site's own document kinds (e.g. a certificate its own pages issue):
 * key => [label, plural, digits]. The site's pages create and number them
 * (document_sequence_next(), includes/document_numbers.php); ngo-cms lists their counter on Админ → Плащания
 * and names their files when an admin downloads them. documents.type and
 * document_sequences.type take the key as it is.
 */
function site_document_types(): array
{
    $builtin = ['invoice', 'receipt', 'donation_cert', 'credit_note', 'storno_receipt', 'distribution_protocol'];
    $out = [];
    foreach (site_extension_section('document_types') as $key => $d) {
        $label = trim((string) ($d['label'] ?? ''));
        if (!site_extension_key_ok($key) || strlen($key) > 30 || in_array($key, $builtin, true) || $label === '') {
            error_log("site_extensions: document type '$key' needs a label and a new key of up to 30 characters — skipped");
            continue;
        }
        $digits = (int) ($d['digits'] ?? 5);
        $out[$key] = ['label' => $label, 'plural' => trim((string) ($d['plural'] ?? '')) ?: $label, 'digits' => max(1, min(12, $digits))];
    }
    return $out;
}

/** What a document of $type is called in the admin ("Фактура", or a site's own label). */
function document_type_label(string $type): string
{
    $builtin = ['invoice' => 'Фактура', 'receipt' => 'Бележка', 'donation_cert' => 'Сертификат',
                'credit_note' => 'Кредитно известие', 'storno_receipt' => 'Сторно бележка'];
    return $builtin[$type] ?? (site_document_types()[$type]['label'] ?? 'Документ');
}
