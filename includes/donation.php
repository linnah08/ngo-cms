<?php
/**
 * The standalone donation flow (the donation page /donation/ → donation/checkout.php
 * → the bank → donation/confirmation/), in the donor's language.
 *
 * Same pattern as the shop (shop_path(), t_or()): one PHP file per page, the
 * /en/... path is a thin wrapper, and the order's stored language (orders.lang)
 * decides where payment returns land.
 */

/**
 * Donor-facing donation URLs. The form lives on its own page, /donation/
 * (older links to the shop's #donation anchor are forwarded there by the shop
 * page); the payment-failed page is the shared one from shop_path().
 */
function donation_path(string $page, ?string $lang = null): string {
    $lang = ($lang ?? get_lang()) === 'en' ? 'en' : 'bg';
    return match ($page) {
        'form'         => $lang === 'en' ? '/en/donation/' : '/donation/',
        'confirmation' => $lang === 'en' ? '/en/donation/confirmation/' : '/donation/confirmation/',
        default        => throw new InvalidArgumentException("Unknown donation page: $page"),
    };
}

/**
 * Does the shop page's top banner show a „Дари сега“ button? Admin → Организация →
 * Страница на магазина (SHOP_DONATE_BUTTON); off by default, and never while the
 * donations module is off — the button would lead to a page that is not there.
 */
function shop_donate_button_on(): bool {
    if (!defined('SHOP_DONATE_BUTTON') || !filter_var((string) constant('SHOP_DONATE_BUTTON'), FILTER_VALIDATE_BOOLEAN)) return false;
    return function_exists('module_enabled_with_needs') ? module_enabled_with_needs('donations') : feature_enabled('donations');
}

/**
 * The shop banner's „Дари сега“ / "Donate now" button to the donation page, or ''
 * when shop_donate_button_on() says no. Its text is the wording key
 * shop.hero.donate_button, editable on the page in Edit mode. A site with its own
 * shop header (theme 'shop_header') calls this too, with its own class and style.
 */
function shop_donate_button(string $lang, string $class = 'btn btn--primary', string $style = ''): string {
    if (!shop_donate_button_on()) return '';
    return '<a href="' . h(donation_path('form', $lang)) . '" class="' . h($class) . '"' . ($style !== '' ? ' style="' . h($style) . '"' : '') . '>'
         . te('shop.hero.donate_button', 'Дари сега', 'Donate now', $lang) . '</a>';
}

/**
 * Title and intro of the donation page, in $lang, with generic defaults for a
 * site that has not written its own yet. Stored in pages.json where the shop's
 * donation block always kept them: donation.title(_en) and
 * shop.donation_text_bg/_en (rich text from the admin editor).
 *
 * @return array{title: string, intro_html: string}
 */
function donation_page_content(array $pages, string $lang): array {
    $en    = $lang === 'en';
    $title = trim((string) ($pages['donation'][$en ? 'title_en' : 'title'] ?? ''));
    $intro = trim((string) ($pages['shop'][$en ? 'donation_text_en' : 'donation_text_bg'] ?? ''));
    if ($title === '') {
        $title = t_or('donation.page.title', 'Направи дарение', 'Make a donation', $lang);
    }
    if ($intro === '') {
        $site  = $en ? SITE_NAME_EN : SITE_NAME_BG;
        $intro = '<p>' . h(t_or('donation.page.intro', 'Вашето дарение подкрепя дейността и програмите на {site}. Всяка сума има значение — благодарим ви!', 'Your donation supports the work and programmes of {site}. Every amount makes a difference — thank you!', $lang, ['site' => $site])) . '</p>';
    }
    return ['title' => $title, 'intro_html' => $intro];
}

/** What the donor's bank shows for a donation (IRIS Pay by Bank). */
function donation_payment_title(string $order_number, string $lang): string {
    return t_or('donation.pay.title', 'Дарение', 'Donation', $lang) . ' ' . $order_number;
}

function donation_payment_description(string $order_number, string $lang): string {
    $site = $lang === 'en' ? SITE_NAME_EN : SITE_NAME_BG;
    return $site . ' — ' . mb_strtolower(t_or('donation.pay.title', 'Дарение', 'Donation', $lang)) . ' ' . $order_number;
}

/**
 * Check a donation form submission. Returns the donor-facing error messages
 * (empty when it is fine), in $lang.
 */
function donation_validate(float $amount, string $name, string $email, string $donor_type,
                           string $company, string $eik, string $lang, string $vat = ''): array {
    require_once __DIR__ . '/form_validation.php';
    $errors = [];
    if ($amount < 1) {
        $errors[] = t_or('donation.err.amount_min', 'Сумата трябва да е поне 1 €.', 'The amount must be at least 1 €.', $lang);
    }
    if ($amount > 50000) {
        $errors[] = t_or('donation.err.amount_max', 'Максималната сума за онлайн дарение е 50 000 €.', 'The largest online donation is 50,000 €.', $lang);
    }
    if ($name === '') {
        $errors[] = t_or('donation.err.name', 'Моля въведете вашите имена.', 'Please enter your name.', $lang);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = t_or('donation.err.email', 'Невалиден имейл адрес.', 'Please enter a valid email address.', $lang);
    }
    if ($donor_type === 'company') {
        if ($company === '') {
            $errors[] = t_or('donation.err.company', 'Въведете наименование на фирмата.', 'Please enter the company name.', $lang);
        }
        if ($eik === '') {
            $errors[] = t_or('donation.err.eik', 'Въведете ЕИК / Булстат.', 'Please enter the company ID (EIK / BULSTAT).', $lang);
        } elseif (($eik_problem = org_eik_problem($eik)) === 'length') {
            $errors[] = t_or('donation.err.eik_length', 'ЕИК / Булстат е 9 цифри (13 за БУЛСТАТ на клон). Моля, проверете го.', 'The company ID (EIK / BULSTAT) is 9 digits (13 for a branch’s BULSTAT). Please check it.', $lang);
        } elseif ($eik_problem === 'checksum') {
            $errors[] = t_or('donation.err.eik_invalid', 'Такъв ЕИК / Булстат не съществува — някоя цифра е сгрешена. Препишете го от Търговския регистър или от фактура на фирмата.', 'No company has this ID (EIK / BULSTAT) — one of the digits is wrong. Please copy it from the Commercial Register or from one of the company’s invoices.', $lang);
        }
        if ($vat !== '' && form_vat_normalize($vat) === null) {
            $errors[] = t_or('donation.err.vat_invalid', 'ДДС номерът започва с кода на държавата, например BG123456789.', 'The VAT number starts with the country code, e.g. BG123456789.', $lang);
        }
    }
    return $errors;
}

/** Form fields kept after a failed submission, so the donor doesn't type them again. */
const DONATION_FORM_FIELDS = [
    'amount', 'donor_name', 'donor_email', 'donation_message', 'donor_type',
    'invoice_company', 'invoice_eik', 'invoice_vat', 'payment_method', 'donation_recipient', 'campaign',
    'nl_topics', 'nl_optin',
];

/**
 * Remember why a donation was not accepted (shown inside the form, next to
 * the fields, not at the top of the shop page) and what the donor typed.
 */
function donation_form_fail(array $errors, array $post): void {
    start_session();
    $old = [];
    foreach (DONATION_FORM_FIELDS as $f) {
        $v = $post[$f] ?? '';
        if ($f === 'nl_topics') {   // the ticked newsletter topics: a list of ids
            $old[$f] = array_values(array_map('intval', array_filter((array) $v, 'is_scalar')));
            continue;
        }
        $old[$f] = is_string($v) ? mb_substr(trim($v), 0, 2000) : '';
    }
    $_SESSION['donation_form'] = ['errors' => array_values($errors), 'old' => $old];
}

/** Returns and clears the remembered errors and values: ['errors' => [...], 'old' => [...]]. */
function donation_form_state(): array {
    start_session();
    $state = $_SESSION['donation_form'] ?? [];
    unset($_SESSION['donation_form']);
    return [
        'errors' => is_array($state['errors'] ?? null) ? $state['errors'] : [],
        'old'    => is_array($state['old'] ?? null) ? $state['old'] : [],
    ];
}

/**
 * The campaigns a donor can pick in the donation form's recipient list: the
 * open ones, newest first. Empty with the campaign module off.
 */
function donation_open_campaigns(): array {
    if (!feature_enabled('campaign')) return [];
    require_once __DIR__ . '/campaigns.php';
    return array_values(array_filter(campaigns_all('active'), 'campaign_is_open'));
}

/**
 * The campaign slug a donation form posted: a "campaign:<slug>" pick in the
 * recipient list, else the older hidden `campaign` field (forms still open in
 * a tab from before the list). '' when neither — checked by
 * donation_campaign_from_request().
 */
function donation_campaign_slug_from_post(array $post): string {
    $r = $post['donation_recipient'] ?? '';
    if (is_string($r) && str_starts_with($r, 'campaign:')) return substr($r, 9);
    $c = $post['campaign'] ?? '';
    return is_string($c) ? $c : '';
}

/**
 * The campaign a donation is for, from the form (?campaign=<slug> on the page,
 * a hidden `campaign` field on the POST). Only the slug is read, then checked:
 * a campaign that has ended, is a draft or doesn't exist is not tagged, and
 * the donor is told so — the donation still goes to the organisation.
 *
 * @return array{campaign: ?array, notice: string}
 */
function donation_campaign_from_request(array $src, string $lang): array {
    $slug = $src['campaign'] ?? '';
    if (!is_string($slug) || ($slug = trim($slug)) === '' || !feature_enabled('campaign')) {
        return ['campaign' => null, 'notice' => ''];
    }
    require_once __DIR__ . '/campaigns.php';
    $c = preg_match('/^[a-z0-9-]{2,80}$/', $slug) ? campaign_by_slug($slug) : null;
    if ($c !== null && campaign_is_open($c)) {
        return ['campaign' => $c, 'notice' => ''];
    }
    $notice = t_or('donation.campaign.ended', 'Тази кампания вече е приключила — дарението ти ще отиде за общата дейност на организацията.', 'This campaign has ended — your donation will support the general work of the organisation.', $lang);
    return ['campaign' => null, 'notice' => $notice];
}
