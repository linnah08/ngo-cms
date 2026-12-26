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

/** The largest online donation: per campaign, for the general donation, and for the whole payment. */
const DONATION_MAX_EUR = 50000;

/**
 * Check a donation form submission. Returns the donor-facing error messages
 * (empty when it is fine), in $lang.
 */
function donation_validate(float $amount, string $name, string $email, string $donor_type,
                           string $company, string $eik, string $lang, string $vat = '', bool $check_amount = true): array {
    require_once __DIR__ . '/form_validation.php';
    $errors = [];
    if ($check_amount && $amount < 1) {
        $errors[] = t_or('donation.err.amount_min', 'Сумата трябва да е поне 1 €.', 'The amount must be at least 1 €.', $lang);
    }
    if ($check_amount && $amount > DONATION_MAX_EUR) {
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
    'nl_topics', 'nl_optin', 'campaign_pick', 'campaign_amount', 'general_pick',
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
        if ($f === 'campaign_pick') {   // the ticked campaigns: a list of slugs
            $old[$f] = array_values(array_filter((array) $v, fn ($x) => is_string($x) && donation_slug_ok($x)));
            continue;
        }
        if ($f === 'campaign_amount') {   // slug => the amount typed for it
            $old[$f] = [];
            foreach ((array) $v as $slug => $a) {
                if (is_string($slug) && donation_slug_ok($slug) && is_scalar($a)) $old[$f][$slug] = mb_substr(trim((string) $a), 0, 20);
            }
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
    // While general donations are off and other campaigns are open, the form
    // offers only those — so don't promise the money goes to general work.
    $opts   = donation_form_options();
    $notice = $opts['campaigns'] && !$opts['general']
        ? t_or('donation.campaign.ended_pick', 'Тази кампания вече е приключила — избери друга от списъка по-долу.', 'This campaign has ended — please choose another one from the list below.', $lang)
        : t_or('donation.campaign.ended', 'Тази кампания вече е приключила — дарението ти ще отиде за общата дейност на организацията.', 'This campaign has ended — your donation will support the general work of the organisation.', $lang);
    return ['campaign' => null, 'notice' => $notice];
}

/** A campaign slug as campaign_save() allows it — checked before it is looked up or kept. */
function donation_slug_ok(string $slug): bool {
    return (bool) preg_match('/^[a-z0-9-]{2,80}$/', $slug);
}

/**
 * May donors give to the organisation in general, not only to a campaign?
 * Admin → Кампании → „Общи дарения“ (setting donations_allow_general), on by
 * default. Only matters while a campaign is open: with none, the form always
 * takes a general donation, so it is never empty.
 */
function donation_general_allowed(): bool {
    require_once __DIR__ . '/settings.php';
    return setting_get('donations_allow_general', '1') !== '0';
}

/**
 * What the donation form offers: the open campaigns (ticked one by one, an
 * amount each) and/or a general donation (one amount, and a recipient when
 * the site has several).
 *
 * @return array{campaigns: list<array>, general: bool}
 */
function donation_form_options(): array {
    $campaigns = donation_open_campaigns();
    return ['campaigns' => $campaigns, 'general' => !$campaigns || donation_general_allowed()];
}

/** A typed amount as a number, or null when it isn't one ("", "abc", "1e5"). */
function donation_amount_value(mixed $v): ?float {
    if (!is_scalar($v)) return null;
    $v = str_replace([' ', ','], ['', '.'], trim((string) $v));
    return preg_match('/^\d{1,7}(\.\d{1,2})?$/', $v) ? round((float) $v, 2) : null;
}

/**
 * The donation lines a form submission asks for, checked. Returns the order's
 * items lines — one per ticked campaign ({type, name_bg, name_en, amount_eur,
 * recipient, campaign_id}) and the general one ({type, amount_eur, recipient})
 * — their total, and the donor-facing errors (empty when it is fine).
 *
 * POST: campaign_pick[] = ticked slugs, campaign_amount[<slug>] = their amounts
 * (an amount for an unticked campaign is ignored); general_pick = 1 with
 * `amount` and `donation_recipient` for the general donation. A form from
 * before campaigns were ticked (still open in a tab) posts no campaign_pick:
 * its `campaign` field or "campaign:<slug>" recipient is that one campaign with
 * `amount`, and a plain `amount` is the general donation.
 *
 * @return array{lines: list<array>, total: float, errors: list<string>}
 */
function donation_lines_from_post(array $post, string $lang): array {
    require_once __DIR__ . '/site_extensions.php';
    $opts   = donation_form_options();
    $open   = [];
    foreach ($opts['campaigns'] as $c) $open[$c['slug']] = $c;
    $errors = [];
    $lines  = [];

    // Which campaigns, with how much.
    $picks = [];   // slug => raw amount
    if (array_key_exists('campaign_pick', $post)) {
        $amounts = is_array($post['campaign_amount'] ?? null) ? $post['campaign_amount'] : [];
        foreach ((array) $post['campaign_pick'] as $slug) {
            if (!is_string($slug)) continue;
            $picks[$slug] = $amounts[$slug] ?? '';
        }
        $general = !empty($post['general_pick']);
    } elseif (($legacy = donation_campaign_slug_from_post($post)) !== '') {
        $picks[$legacy] = $post['amount'] ?? '';
        $general = false;
    } else {
        $general = !empty($post['general_pick']) || array_key_exists('amount', $post);
    }

    $max = number_format(DONATION_MAX_EUR, 0, ',', ' ');
    foreach ($picks as $slug => $raw) {
        $slug = trim($slug);
        $c    = $open[$slug] ?? null;
        if ($c === null) {
            $known = null;
            if (donation_slug_ok($slug) && feature_enabled('campaign')) {
                require_once __DIR__ . '/campaigns.php';
                $known = campaign_by_slug($slug);
                if ($known !== null && !campaign_is_public($known)) $known = null;   // a draft's title is not public
            }
            $errors[] = $known
                ? t_or('donation.err.campaign_closed', 'Кампанията „{title}“ вече не приема дарения. Махни отметката от нея.', 'The campaign “{title}” no longer takes donations. Please untick it.', $lang, ['title' => campaign_title($known, $lang)])
                : t_or('donation.err.campaign_unknown', 'Една от избраните кампании вече не приема дарения. Избери отново от списъка.', 'One of the campaigns you picked no longer takes donations. Please choose again from the list.', $lang);
            continue;
        }
        $title  = campaign_title($c, $lang);
        $amount = donation_amount_value($raw);
        if ($amount === null || $amount < 1) {
            $errors[] = t_or('donation.err.campaign_amount', 'Напиши сума поне 1 € за „{title}“.', 'Please enter at least 1 € for “{title}”.', $lang, ['title' => $title]);
            continue;
        }
        if ($amount > DONATION_MAX_EUR) {
            $errors[] = t_or('donation.err.campaign_amount_max', 'Сумата за „{title}“ е над {max} € — това е най-голямото онлайн дарение.', 'The amount for “{title}” is over {max} € — the largest online donation.', $lang, ['title' => $title, 'max' => $max]);
            continue;
        }
        $lines[] = [
            'type'        => 'donation',
            // The line's name on the order, in emails and in the admin — in both languages, like a shop line.
            'name_bg'     => t_or('donation.line.campaign', 'Дарение за „{title}“', 'Donation to “{title}”', 'bg', ['title' => campaign_title($c, 'bg')]),
            'name_en'     => t_or('donation.line.campaign', 'Дарение за „{title}“', 'Donation to “{title}”', 'en', ['title' => campaign_title($c, 'en')]),
            'amount_eur'  => $amount,
            'recipient'   => campaign_recipient($c),
            'campaign_id' => (int) $c['id'],
        ];
    }

    if ($general) {
        if (!$opts['general']) {
            $errors[] = t_or('donation.err.general_off', 'В момента даряваме само за кампаниите — избери поне една от тях.', 'Right now donations go to our campaigns — please pick at least one.', $lang);
        } else {
            $amount = donation_amount_value($post['amount'] ?? '');
            if ($amount === null || $amount < 1) {
                $errors[] = $picks
                    ? t_or('donation.err.general_amount', 'Напиши сума поне 1 € за общата подкрепа.', 'Please enter at least 1 € for the general support.', $lang)
                    : t_or('donation.err.amount_min', 'Сумата трябва да е поне 1 €.', 'The amount must be at least 1 €.', $lang);
            } elseif ($amount > DONATION_MAX_EUR) {
                $errors[] = t_or('donation.err.amount_max', 'Максималната сума за онлайн дарение е 50 000 €.', 'The largest online donation is 50,000 €.', $lang);
            } else {
                $r = $post['donation_recipient'] ?? null;
                $lines[] = ['type' => 'donation', 'amount_eur' => $amount,
                            'recipient' => donation_recipient_offered_clean(is_string($r) && !str_starts_with($r, 'campaign:') ? $r : null)];
            }
        }
    }

    if (!$picks && !$general) {
        $errors[] = $opts['general']
            ? t_or('donation.err.pick_one', 'Избери поне една кампания (или общата подкрепа) и напиши сума.', 'Please pick at least one campaign (or the general support) and enter an amount.', $lang)
            : t_or('donation.err.pick_campaign', 'Избери поне една кампания и напиши сума.', 'Please pick at least one campaign and enter an amount.', $lang);
    }

    $total = round(array_sum(array_column($lines, 'amount_eur')), 2);
    if (!$errors && $total > DONATION_MAX_EUR) {
        $errors[] = t_or('donation.err.total_max', 'Общата сума е {total} €, а най-голямото онлайн дарение е {max} €. Намали някоя от сумите.', 'The total is {total} €, and the largest online donation is {max} €. Please lower one of the amounts.', $lang, ['total' => number_format($total, 2, ',', ' '), 'max' => $max]);
    }
    return ['lines' => $errors ? [] : $lines, 'total' => $errors ? 0.0 : $total, 'errors' => $errors];
}

/**
 * The order's single campaign (orders.campaign_id) for these lines: set when
 * every line is for one and the same campaign, so older readers of
 * orders.campaign_id keep working; null when there are several or a general line.
 */
function donation_lines_campaign_id(array $lines): ?int {
    $ids = array_unique(array_map(fn ($l) => isset($l['campaign_id']) ? (int) $l['campaign_id'] : 0, $lines));
    return count($ids) === 1 && $ids[0] > 0 ? $ids[0] : null;
}
