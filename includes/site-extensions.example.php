<?php
/**
 * Example of a site's own extensions file. To use it, copy it to
 * includes/site-extensions.php (that name is never part of a release, so
 * updates leave it alone) and keep only what the site needs. Without the file,
 * ngo-cms works exactly as it does out of the box.
 *
 * Every section is optional. A broken entry is logged and skipped.
 * See includes/site_extensions.php for what each key means.
 */
return [
    // Donation recipients. More than one → donors choose who the donation is for.
    // List the organisation itself too; old donations belong to the default.
    // The key (lower-case letters, digits, '-' or '_') is stored with each
    // donation, so never rename one that has donations. label and hint are what
    // donors read on the form; an admin can reword both there in Edit mode, and
    // the text here is the default. order_label is optional: the recipient's name
    // on order lines („Дарение за …“), emails, Админ → Поръчки and the reports,
    // when that should differ from what donors read (default: the label).
    'recipients' => [
        'foundation' => [
            'label_bg' => 'Фондация Пример', 'label_en' => 'Example Foundation',
            'purpose_bg' => 'За дейността и програмите на фондацията',
            'purpose_en' => 'For the foundation\'s activities and programmes',
            'default' => true,
        ],
        'partner_centre' => [
            'label_bg' => 'Партньорски център', 'label_en' => 'Partner centre',
            'hint_bg' => 'Дарението отива изцяло за работата на центъра.',
            'hint_en' => 'The donation goes entirely to the centre\'s work.',
            // "Научете повече" link after the hint, per language. hint_url alone
            // gives one link for both languages.
            'hint_url_bg' => '/novini/partnyorski-centar/',
            'hint_url_en' => '/en/news/partner-centre/',
            'purpose_bg' => 'За работата на партньорския център',
            'purpose_en' => 'For the partner centre\'s work',
            // Name on order lines, emails, admin and reports. One text for both
            // languages also works: 'order_label' => 'Център Пример'.
            'order_label' => ['bg' => 'Център Пример', 'en' => 'Example Centre'],
            // Optional: the centre issues its own donation certificates (its own
            // details and numbering) on a page of the site's own. Админ →
            // Сертификат за дарение then leaves it out and links there instead.
            // 'certificates_url' => '/partner/cert.php',
            // Optional: donors can't pick it for a general donation; it gets only
            // what is given to a campaign whose recipient it is (Админ → Кампании).
            // 'campaigns_only' => true,
        ],
    ],

    // Admin roles of the site's own. They land on `home` (a page of the site's
    // own) and can open only the admin pages listed in admin_pages.
    'roles' => [
        'partner_admin' => ['label' => 'Партньорски център', 'home' => '/partner/', 'admin_pages' => []],
    ],

    // Extra filter buttons on Админ → Поръчки: an SQL condition on `orders`.
    // Not needed for "orders containing product X": Поръчки has a built-in
    // „Поръчки с продукт“ list that does that and adds a „Бр.“ column with how
    // many of the product each order has (bookmarkable: /admin/orders.php?product=<id>).
    'order_filters' => [
        'big_orders' => ['label' => 'Над 100 €', 'where' => 'total_eur >= ?', 'params' => [100]],
    ],

    // Lines of the site's own in the main monthly report — sales it records in a
    // place of its own rather than as orders. A line needs a date, a label and an
    // amount; number, status, customer and recipient are optional.
    'report_rows' => static function (int $year, int $month): array {
        return []; // [['date' => '2026-05-03', 'label' => 'Базар', 'amount' => 120.0, 'status' => 'Платена']]
    },

    // Money and settings of the site's own on campaigns (Админ → Кампании).
    'campaigns' => [
        // Counted towards the campaign beside its donations. shared: the percent
        // the organisation keeps applies to it, like to a donation (default true).
        // undated: the date is only a stand-in, shown as „За целия период“.
        'income' => static function (array $campaign): array {
            return []; // [['date' => '2026-05-03 12:00:00', 'name' => 'Базар', 'kind' => 'bazaar', 'amount' => 120.0, 'shared' => false]]
        },
        'kinds' => ['bazaar' => ['label_bg' => 'От базари', 'label_en' => 'From bazaars']],
        // A line of HTML under the total on the campaign's page.
        // 'note' => static fn (array $campaign, string $lang): string => '',
        // Its own card in the campaign's form: form(campaign, posted) returns the
        // HTML; check(posted, id, campaign) throws InvalidArgumentException with a
        // message in plain words, or returns what save(id, checked) then stores.
        // 'form' => …, 'check' => …, 'save' => …,
    ],

    // Extra files for Админ → Месечен отчет and the monthly report email.
    // The csv function may reuse the main report's helpers from
    // includes/reports/monthly-orders.php: monthly_report_payment_label($order)
    // (Платена / Върната / Неплатена (издадена фактура)) and
    // monthly_report_order_lines($order) (an order split into accounting lines).
    'reports' => [
        'partner' => [
            'label'    => 'Отчет за партньора',
            'filename' => 'partner-%04d-%02d.csv',
            'csv'      => static function (int $year, int $month): string {
                return "Дата,Сума\n";   // build the CSV here
            },
            'summary'  => static fn(int $year, int $month): string => '',   // one line for the email, or ''
        ],
    ],

    // Document kinds the site's own pages issue (numbered with document_sequence_next()).
    'document_types' => [
        'partner_cert' => ['label' => 'Сертификат (партньор)', 'plural' => 'Сертификати за партньора', 'digits' => 5],
    ],

    // Links of the site's own in the admin menu (shown above „Поддръжка“).
    // href: a page on this site. roles: who sees it (default: administrators only).
    // active_nav: the $active_nav value of the page it opens, so the link lights up there.
    'admin_nav' => [
        'quiz' => ['label' => 'Тест', 'href' => '/admin/site/quiz.php', 'roles' => ['admin', 'author'], 'active_nav' => 'quiz'],
    ],

    // A PHP file of the site's own, shown on every public page just above the
    // footer's sign-up band (one path from the site root, or a list). It gets
    // $lang ('bg' or 'en'); if it fails, the page shows without it. Keep it in a
    // folder no release ships, e.g. templates/site/.
    'footer_partial' => 'templates/site/footer-banner.php',

    // Extra addresses for /sitemap.xml: paths on this site, or BG/EN pairs.
    'sitemap_urls' => [
        ['bg' => '/test/', 'en' => '/en/quiz/'],
        '/kampaniya-2026/',
    ],

    // A designed header for the shop page (/magazin/, /en/shop/) in place of the
    // plain title and sentence. A PHP file from the site root; it gets $lang,
    // $pages, $donations_on and $shop_hero (['title' => …, 'text' => …], the
    // texts edited on the page) and $shop_donate_on (the optional „Дари сега“
    // button, Организация → Страница на магазина; print it where it fits with
    // shop_donate_button($lang, 'your classes', 'your inline style') — it returns
    // '' while the button is off). If it fails, the plain header shows. A theme
    // preset in includes/themes-site.php may name it instead ('shop_header').
    'shop_header' => 'templates/site/shop-header.php',

    // Permanent (301) redirects of the site's own — no update overwrites them, so
    // there is no need to edit the shared .htaccess. The key is a path on this
    // site; the target is a path here or a full https:// address you write out
    // (e.g. a campaign on your own subdomain). A key ending in * catches everything under
    // it; a target ending in * keeps the rest of the address. The query string
    // is kept. The admin, /api/ and the installer are never redirected.
    'redirects' => [
        '/en/donate/' => '/en/donation/',
        '/blog/*'     => '/novini/*',
        '/old-shop/*' => '/magazin/',
        '/campaign/'  => 'https://kampaniya.example.org/',
    ],
];
