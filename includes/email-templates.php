<?php
/**
 * Email template content management.
 *
 * Content is stored in the settings table as JSON under the key
 * "email_tpl_{key}", with fields: subject_bg, intro_bg, outro_bg,
 * subject_en, intro_en, outro_en.
 *
 * Templates support simple {{variable}} placeholders that are replaced
 * via email_tpl_render(). The PHP template files handle dynamic data
 * blocks (tables, conditional sections); only the free-text parts
 * (subject, intro, outro) are stored here.
 */

function _email_tpl_defaults(): array {
    return [

        'campaign-confirmation' => [
            'subject_bg' => 'Благодарим ти! Твоята подкрепа за кампанията — {{pledge_number}}',
            'intro_bg'   => '<h2>Благодарим за твоята подкрепа!</h2>'
                          . '<p>Здравей, {{name}},</p>'
                          . '<p>Получихме успешно твоята подкрепа за кампанията. Ти си невероятен!</p>',
            'outro_bg'   => '<p>Твоят принос ни помага да продължим работата си.</p>',
            'subject_en' => 'Thank you! Your support for our campaign — {{pledge_number}}',
            'intro_en'   => '<h2>Thank you for your support!</h2>'
                          . '<p>Hello {{name}},</p>'
                          . '<p>We have successfully received your support for our campaign. You are amazing!</p>',
            'outro_en'   => '<p>Your contribution helps us continue our work.</p>',
        ],

        'campaign-ticket' => [
            'subject_bg' => 'Твоят билет за {{event_name}} — {{pledge_number}}',
            'intro_bg'   => '<h2>Твоят билет за {{event_name}}!</h2>'
                          . '<p>Здравей, {{name}},</p>'
                          . '<p>Твоята покупка е потвърдена. Намираш билета си в прикачения PDF файл. Моля, представи го (на хартия или на екран) при влизане на събитието.</p>',
            'outro_bg'   => '<p>Ще се видим скоро! Благодарим, че ни подкрепяш.</p>',
            'subject_en' => 'Your ticket for {{event_name}} — {{pledge_number}}',
            'intro_en'   => '<h2>Your ticket for {{event_name}}!</h2>'
                          . '<p>Hello {{name}},</p>'
                          . '<p>Your purchase is confirmed. Your ticket is attached as a PDF. Please present it (printed or on screen) when entering the event.</p>',
            'outro_en'   => '<p>See you soon! Thank you for supporting us.</p>',
        ],

        'order-confirmation-customer' => [
            'subject_bg' => 'Благодарим за вашата поръчка! — {{order_number}}',
            'intro_bg'   => '<h2>Благодарим за вашата поръчка!</h2>'
                          . '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Получихме вашата поръчка и ще я обработим в рамките на 24 часа.</p>',
            'outro_bg'   => '<p>Ще получите потвърждение от нас в рамките на 24 часа.</p>',
            'subject_en' => 'Thank you for your order! — {{order_number}}',
            'intro_en'   => '<h2>Thank you for your order!</h2>'
                          . '<p>Hello {{customer_name}},</p>'
                          . '<p>We have received your order and will process it within 24 hours.</p>',
            'outro_en'   => '<p>You will receive a confirmation from us within 24 hours.</p>',
        ],

        'order-shipped-customer' => [
            'subject_bg' => 'Вашата поръчка е изпратена — {{order_number}}',
            'intro_bg'   => '<h2>Вашата поръчка е изпратена! 📦</h2>'
                          . '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Поръчка <strong>{{order_number}}</strong> е изпратена с {{courier}}.</p>',
            'outro_bg'   => '<p>Очаквана доставка: 1–3 работни дни.</p>',
            'subject_en' => 'Your order has been shipped — {{order_number}}',
            'intro_en'   => '<h2>Your order has been shipped! 📦</h2>'
                          . '<p>Hello {{customer_name}},</p>'
                          . '<p>Order <strong>{{order_number}}</strong> has been dispatched via {{courier}}.</p>',
            'outro_en'   => '<p>Expected delivery: 1–3 working days.</p>',
        ],

        'donation-confirmation-customer' => [
            'subject_bg' => 'Благодарим за вашето дарение!',
            'intro_bg'   => '<h2>Благодарим за вашето дарение!</h2>'
                          . '<p>Здравейте, {{donor_name}},</p>'
                          . '<p>Получихме успешно вашето дарение от <strong>{{amount_eur}} €</strong> за ' . SITE_NAME_BG . '. Вашата подкрепа прави истинска разлика.</p>',
            'outro_bg'   => '<p>Благодарим ви, че сте част от нашата кауза.</p>',
            'subject_en' => 'Thank you for your donation!',
            'intro_en'   => '<h2>Thank you for your donation!</h2>'
                          . '<p>Hello {{donor_name}},</p>'
                          . '<p>We have successfully received your donation of <strong>{{amount_eur}} €</strong> to ' . (defined('SITE_NAME_EN') ? SITE_NAME_EN : SITE_NAME_BG) . '. Your support makes a real difference.</p>',
            'outro_en'   => '<p>Thank you for being part of our cause.</p>',
        ],

        // Worded without „вие“/„ти“, so it fits a site that speaks either way.
        'donation-cert' => [
            'subject_bg' => 'Сертификат за дарение',
            'intro_bg'   => '<h2>Сертификат за дарение</h2>'
                          . '<p>{{donor_name}}, прилагаме подписания сертификат за дарението от <strong>{{amount_eur}} €</strong>.</p>',
            'outro_bg'   => '<p>Благодарим за подкрепата!</p>',
            'subject_en' => 'Your donation certificate',
            'intro_en'   => '<h2>Your donation certificate</h2>'
                          . '<p>Hello {{donor_name}},</p>'
                          . '<p>Attached is the signed certificate for your donation of <strong>{{amount_eur}} €</strong>.</p>',
            'outro_en'   => '<p>Thank you for your support!</p>',
        ],

        'order-cancelled-customer' => [
            'subject_bg' => 'Вашата поръчка {{order_number}} е отменена',
            'intro_bg'   => '<h2>Поръчката е отменена</h2>'
                          . '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Вашата поръчка <strong>{{order_number}}</strong> е отменена и сумата ще бъде върната по картата, с която е извършено плащането, в рамките на 3–5 работни дни.</p>',
            'outro_bg'   => '<p>Ако имате въпроси, не се колебайте да се свържете с нас.</p>',
            'subject_en' => 'Your order {{order_number}} has been cancelled',
            'intro_en'   => '<h2>Order cancelled</h2>'
                          . '<p>Hello {{customer_name}},</p>'
                          . '<p>Your order <strong>{{order_number}}</strong> has been cancelled and the amount will be returned to your card within 3–5 working days.</p>',
            'outro_en'   => '<p>If you have any questions, please don\'t hesitate to contact us.</p>',
        ],

        'order-payment-failed-customer' => [
            'subject_bg' => 'Плащането за поръчка {{order_number}} не беше завършено',
            'intro_bg'   => '<h2>Плащането не беше завършено</h2>'
                          . '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Не получихме плащането за вашата поръчка <strong>{{order_number}}</strong>. Възможно е плащането да е било отказано или страницата на банката да е била затворена преди края.</p>'
                          . '<p>Поръчката е запазена до <strong>{{cancel_date}}</strong>. Имате {{cancel_days}} дни да я завършите с бутона по-долу, след това тя ще бъде отменена автоматично.</p>',
            'outro_bg'   => '<p>Ако вече сте платили, не е нужно да правите нищо.</p>',
            'subject_en' => 'The payment for order {{order_number}} was not completed',
            'intro_en'   => '<h2>Payment not completed</h2>'
                          . '<p>Hello {{customer_name}},</p>'
                          . '<p>We did not receive the payment for your order <strong>{{order_number}}</strong>. The payment may have been declined, or the bank page was closed before it finished.</p>'
                          . '<p>Your order is saved until <strong>{{cancel_date}}</strong>. You have {{cancel_days}} days to complete it with the button below; after that it will be cancelled automatically.</p>',
            'outro_en'   => '<p>If you have already paid, there is nothing more you need to do.</p>',
        ],

        'cart-reminder-customer' => [
            'subject_bg' => 'Оставихте нещо в количката си',
            'intro_bg'   => '<h2>Още не сте завършили</h2>'
                          . '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Започнахте поръчка в нашия сайт, но не я завършихте. Запазихме я за вас — можете да продължите от там, докъдето стигнахте.</p>',
            'outro_bg'   => '<p style="color:#6b6560;font-size:14px;">Получавате това писмо, защото поискахте да ви напомним.</p>',
            'subject_en' => 'You left something in your cart',
            'intro_en'   => '<h2>You have not finished yet</h2>'
                          . '<p>Hello {{customer_name}},</p>'
                          . '<p>You started an order on our website but did not finish it. We kept it for you, so you can carry on from where you stopped.</p>',
            'outro_en'   => '<p style="color:#6b6560;font-size:14px;">You\'re getting this because you asked us to remind you.</p>',
        ],

        'donation-payment-failed-customer' => [
            'subject_bg' => 'Дарението ви не беше завършено',
            'intro_bg'   => '<h2>Дарението не беше завършено</h2>'
                          . '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Благодарим, че решихте да ни подкрепите! Не получихме плащането за вашето дарение от <strong>{{amount_eur}} €</strong>. Възможно е плащането да е било отказано или страницата на банката да е била затворена преди края.</p>'
                          . '<p>Можете да опитате отново с бутона по-долу.</p>',
            'outro_bg'   => '<p>Ако вече сте платили, не е нужно да правите нищо.</p>',
            'subject_en' => 'Your donation was not completed',
            'intro_en'   => '<h2>Donation not completed</h2>'
                          . '<p>Hello {{customer_name}},</p>'
                          . '<p>Thank you for choosing to support us! We did not receive the payment for your donation of <strong>{{amount_eur}} €</strong>. The payment may have been declined, or the bank page was closed before it finished.</p>'
                          . '<p>You can try again with the button below.</p>',
            'outro_en'   => '<p>If you have already paid, there is nothing more you need to do.</p>',
        ],

        'order-refund-customer' => [
            'subject_bg' => 'Върнахме ви {{refund_eur}} € по поръчка {{order_number}}',
            'intro_bg'   => '<h2>Част от сумата е върната</h2>'
                          . '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Върнахме ви <strong>{{refund_eur}} €</strong> по поръчка <strong>{{order_number}}</strong> (причина: {{reason}}). Поръчката ви остава в сила.</p>',
            'outro_bg'   => '<p>Благодарим ви за търпението.</p>',
            'subject_en' => 'We have returned {{refund_eur}} € for order {{order_number}}',
            'intro_en'   => '<h2>Part of your payment is back</h2>'
                          . '<p>Hello {{customer_name}},</p>'
                          . '<p>We have returned <strong>{{refund_eur}} €</strong> for order <strong>{{order_number}}</strong> (reason: {{reason}}). Your order is otherwise unchanged.</p>',
            'outro_en'   => '<p>Thank you for your patience.</p>',
        ],

        'credit-note-customer' => [
            'subject_bg' => 'Кредитен документ към поръчка {{order_number}}',
            'intro_bg'   => '<h2>Кредитен документ</h2>'
                          . '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Вашата поръчка <strong>{{order_number}}</strong> е отменена. '
                          . 'Намирате кредитното известие (№{{doc_number}}) като прикачен PDF файл.</p>',
            'outro_bg'   => '<p>Сумата ще бъде върната по картата, с която е извършено плащането, в рамките на 3–5 работни дни.</p>',
            'subject_en' => 'Credit document for order {{order_number}}',
            'intro_en'   => '<h2>Credit document</h2>'
                          . '<p>Hello {{customer_name}},</p>'
                          . '<p>Your order <strong>{{order_number}}</strong> has been cancelled. '
                          . 'Please find the credit note (№{{doc_number}}) attached as a PDF.</p>',
            'outro_en'   => '<p>The amount will be returned to your card within 3–5 working days.</p>',
        ],

        'pledge-reversed-customer' => [
            'subject_bg' => 'Върнато плащане — {{pledge_number}}',
            'intro_bg'   => '<h2>Върнато плащане</h2>'
                          . '<p>Здравей {{name}},</p>'
                          . '<p>Плащането ти по кампанията в размер на <strong>{{amount_eur}} EUR</strong> '
                          . '(референтен номер <strong>{{pledge_number}}</strong>) е отменено и сумата '
                          . 'ще бъде върната по картата, с която е извършено плащането, '
                          . 'в рамките на 3–5 работни дни.</p>',
            'outro_bg'   => '<p>При въпроси се свържи с нас на <a href="mailto:' . (defined('SITE_EMAIL') ? SITE_EMAIL : '') . '">' . (defined('SITE_EMAIL') ? SITE_EMAIL : '') . '</a>.</p>',
            'subject_en' => 'Refunded payment — {{pledge_number}}',
            'intro_en'   => '<h2>Payment refunded</h2>'
                          . '<p>Hi {{name}},</p>'
                          . '<p>Your campaign contribution of <strong>{{amount_eur}} EUR</strong> '
                          . '(reference <strong>{{pledge_number}}</strong>) has been cancelled and '
                          . 'the amount will be returned to your card within 3–5 working days.</p>',
            'outro_en'   => '<p>If you have questions, contact us at <a href="mailto:' . (defined('SITE_EMAIL') ? SITE_EMAIL : '') . '">' . (defined('SITE_EMAIL') ? SITE_EMAIL : '') . '</a>.</p>',
        ],

        // ── Ready-made messages for "Имейл до клиента" on the order page ────────
        // (see admin_message_presets()). The admin can still edit them before sending.

        'admin-product-unavailable' => [
            'subject_bg' => 'Относно вашата поръчка {{order_number}}',
            'intro_bg'   => '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>За съжаление, един или повече от продуктите във вашата поръчка '
                          . '<strong>{{order_number}}</strong> в момента не са налични.</p>'
                          . '<p>Моля, отговорете на този имейл, за да уточним как да продължим — '
                          . 'замяна с друг продукт, изчакване на наличност или връщане на сумата.</p>',
            'outro_bg'   => '<p>Извиняваме се за неудобството и благодарим за разбирането.</p>',
            'subject_en' => 'Regarding your order {{order_number}}',
            'intro_en'   => '<p>Hello {{customer_name}},</p>'
                          . '<p>Unfortunately, one or more of the products in your order '
                          . '<strong>{{order_number}}</strong> are currently out of stock.</p>'
                          . '<p>Please reply to this email so we can agree how to proceed — '
                          . 'a replacement, waiting for restock, or a refund.</p>',
            'outro_en'   => '<p>We apologise for the inconvenience and thank you for your understanding.</p>',
        ],

        // A shop order that went out before anyone noticed its online payment never arrived.
        // The composer adds the "Опитай отново" button between intro and outro.
        'admin-payment-recovery' => [
            'subject_bg' => 'Моля, завършете плащането за поръчка {{order_number}}',
            'intro_bg'   => '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Благодарим ви за поръчката! Тя вече е изпратена към вас, но при проверка открихме, че плащането ѝ не е стигнало до нас. Причината е технически проблем при нас, който забелязахме едва сега. Вината не е ваша.</p>'
                          . '<p>Молим ви да завършите плащането на <strong>{{amount_eur}} €</strong> с бутона по-долу. Отнема по-малко от минута, а поръчката ви няма да бъде отменена.</p>',
            'outro_bg'   => '<p>Ако междувременно вече сте платили по друг начин или банката ви е удържала сума, не плащайте повторно — пишете ни и ще проверим.</p>'
                          . '<p>Съжаляваме за неудобството и благодарим за търпението!</p>',
            'subject_en' => 'Please complete the payment for order {{order_number}}',
            'intro_en'   => '<p>Hello {{customer_name}},</p>'
                          . '<p>Thank you for your order! It is already on its way to you, but when checking we found that its payment never reached us. The cause was a technical problem on our side that we only noticed now. It is not your fault.</p>'
                          . '<p>Please complete the payment of <strong>{{amount_eur}} €</strong> with the button below. It takes less than a minute, and your order will not be cancelled.</p>',
            'outro_en'   => '<p>If you have already paid in another way, or your bank has charged you, please do not pay again — write to us and we will check.</p>'
                          . '<p>We are sorry for the inconvenience and thank you for your patience!</p>',
        ],

        'admin-order-delayed' => [
            'subject_bg' => 'Малко забавяне с поръчка {{order_number}}',
            'intro_bg'   => '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Искаме да ви уведомим, че обработката на вашата поръчка '
                          . '<strong>{{order_number}}</strong> ще отнеме малко повече време от обичайното.</p>',
            'outro_bg'   => '<p>Ще ви пишем веднага щом поръчката бъде изпратена. '
                          . 'Благодарим ви за търпението!</p>',
            'subject_en' => 'A short delay with order {{order_number}}',
            'intro_en'   => '<p>Hello {{customer_name}},</p>'
                          . '<p>We wanted to let you know that processing your order '
                          . '<strong>{{order_number}}</strong> is taking a little longer than usual.</p>',
            'outro_en'   => '<p>We will write to you as soon as it ships. Thank you for your patience!</p>',
        ],

        'invoice-customer' => [
            'subject_bg' => 'Фактура за {{order_number}}',
            'intro_bg'   => '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>Изпращаме ви фактурата за <strong>{{order_number}}</strong> — ще я намерите прикачена към този имейл.</p>',
            'outro_bg'   => '<p>Ако нещо във фактурата трябва да бъде поправено, просто отговорете на този имейл. Благодарим ви!</p>',
            'subject_en' => 'Invoice for {{order_number}}',
            'intro_en'   => '<p>Hello {{customer_name}},</p>'
                          . '<p>Please find attached the invoice for <strong>{{order_number}}</strong>.</p>',
            'outro_en'   => '<p>If anything on the invoice needs correcting, just reply to this email. Thank you!</p>',
        ],

        'admin-need-info' => [
            'subject_bg' => 'Нужна ни е информация за {{order_number}}',
            'intro_bg'   => '<p>Здравейте, {{customer_name}},</p>'
                          . '<p>За да продължим с <strong>{{order_number}}</strong>, '
                          . 'се нуждаем от малко допълнителна информация:</p>'
                          . '<p>[опишете какво ви е необходимо]</p>',
            'outro_bg'   => '<p>Моля, отговорете на този имейл. Благодарим ви!</p>',
            'subject_en' => 'We need some details for {{order_number}}',
            'intro_en'   => '<p>Hello {{customer_name}},</p>'
                          . '<p>To go ahead with <strong>{{order_number}}</strong>, '
                          . 'we need a little more information:</p>'
                          . '<p>[describe what you need]</p>',
            'outro_en'   => '<p>Please reply to this email. Thank you!</p>',
        ],

        'error-alert' => [
            'subject_bg' => '[' . (defined('SITE_NAME_BG') ? SITE_NAME_BG : 'Site') . '] Грешка на сайта — {{error_class}}',
            'intro_bg'   => '<h2>Грешка на сайта</h2>'
                          . '<p>Засечена е нова грешка на <strong>{{timestamp}}</strong>.</p>',
            'outro_bg'   => '<p>Провери логовете на сървъра за повече детайли.</p>',
            'subject_en' => '[' . (defined('SITE_NAME_EN') ? SITE_NAME_EN : 'Site') . '] Site error — {{error_class}}',
            'intro_en'   => '<h2>Site error detected</h2>'
                          . '<p>A new error was captured at <strong>{{timestamp}}</strong>.</p>',
            'outro_en'   => '<p>Check the server logs for more details.</p>',
        ],

        'error-digest' => [
            'subject_bg' => '[' . (defined('SITE_NAME_BG') ? SITE_NAME_BG : 'Site') . '] {{count}} грешки — {{period}}',
            'intro_bg'   => '<h2>Обобщение на грешките</h2>'
                          . '<p>За периода <strong>{{from_date}} – {{to_date}}</strong> са засечени <strong>{{count}}</strong> грешки.</p>',
            'outro_bg'   => '<p>Провери логовете на сървъра за повече детайли.</p>',
            'subject_en' => '[' . (defined('SITE_NAME_EN') ? SITE_NAME_EN : 'Site') . '] {{count}} errors — {{period}}',
            'intro_en'   => '<h2>Error digest</h2>'
                          . '<p>For the period <strong>{{from_date}} – {{to_date}}</strong>, <strong>{{count}}</strong> errors were captured.</p>',
            'outro_en'   => '<p>Check the server logs for more details.</p>',
        ],

        // Groundwork for a future AI auto-fix routine (not implemented in this
        // repo). Not currently sent by anything; kept ready so a routine can
        // call render_email('ai-fix-success'|'ai-fix-failed', ['row' => $row])
        // once it exists.
        'ai-fix-success' => [
            'subject_bg' => '[' . (defined('SITE_NAME_BG') ? SITE_NAME_BG : 'Site') . '] ✅ Автоматично поправена грешка — {{error_class}}',
            'intro_bg'   => '<h2>Грешката е поправена автоматично</h2>'
                          . '<p>Открита и поправена е грешка в <strong>{{file}}:{{line}}</strong>. Промяната вече е на живо (auto-deploy).</p>',
            'outro_bg'   => '<p>Провери прикачения commit, ако искаш да видиш точно какво е променено.</p>',
            'subject_en' => '[' . (defined('SITE_NAME_EN') ? SITE_NAME_EN : 'Site') . '] ✅ Auto-fixed error — {{error_class}}',
            'intro_en'   => '<h2>Error fixed automatically</h2>'
                          . '<p>An error was found and fixed in <strong>{{file}}:{{line}}</strong>. The fix is already live (auto-deployed).</p>',
            'outro_en'   => '<p>Check the linked commit if you want to see exactly what changed.</p>',
        ],

        'ai-fix-failed' => [
            'subject_bg' => '[' . (defined('SITE_NAME_BG') ? SITE_NAME_BG : 'Site') . '] ⚠️ Неуспешен опит за автоматична поправка — {{error_class}}',
            'intro_bg'   => '<h2>Автоматичната поправка не успя</h2>'
                          . '<p>Опит за поправка на грешка в <strong>{{file}}:{{line}}</strong> не успя. Нищо не е променено на сайта.</p>',
            'outro_bg'   => '<p>Виж бележките по-долу и известията за грешки в админ панела, за да поправиш ръчно.</p>',
            'subject_en' => '[' . (defined('SITE_NAME_EN') ? SITE_NAME_EN : 'Site') . '] ⚠️ Auto-fix attempt failed — {{error_class}}',
            'intro_en'   => '<h2>Automatic fix failed</h2>'
                          . '<p>An attempt to fix an error in <strong>{{file}}:{{line}}</strong> did not succeed. Nothing was changed on the site.</p>',
            'outro_en'   => '<p>See the notes below and the error alerts admin page to fix manually.</p>',
        ],

    ];
}

/**
 * Get rendered template fields for a given key and language.
 * Returns ['subject', 'intro', 'outro'] with {{vars}} already substituted.
 *
 * @param array<string,scalar> $vars
 */
function email_tpl_get(string $key, string $lang = 'bg', array $vars = []): array {
    $defaults = _email_tpl_defaults();
    $stored   = [];
    $json     = setting_get('email_tpl_' . $key, '');
    if ($json !== '') {
        $stored = json_decode($json, true) ?? [];
    }
    $def = $defaults[$key] ?? [];

    $result = [];
    foreach (['subject', 'intro', 'outro'] as $field) {
        $bg = $stored[$field . '_bg'] ?? $def[$field . '_bg'] ?? '';
        $en = $stored[$field . '_en'] ?? $def[$field . '_en'] ?? '';
        $raw = ($lang === 'en' && $en !== '') ? $en : $bg;
        $result[$field] = email_tpl_render($raw, $vars);
    }
    return $result;
}

/**
 * The placeholders every email about an order can use: {{customer_name}},
 * {{order_number}} and {{amount_eur}} (the order total, e.g. 24.00). Senders add
 * their own on top, so an admin-edited template never shows a raw {{…}}.
 *
 * @return array{customer_name:string,order_number:string,amount_eur:string}
 */
function email_tpl_order_vars(array $order): array {
    return [
        'customer_name' => (string) ($order['customer_name'] ?? ''),
        'order_number'  => (string) ($order['order_number'] ?? ''),
        'amount_eur'    => number_format((float) ($order['total_eur'] ?? 0), 2, '.', ''),
    ];
}

/**
 * Replace {{placeholder}} tokens in $html with escaped values from $vars.
 *
 * @param array<string,scalar> $vars
 */
function email_tpl_render(string $html, array $vars): string {
    foreach ($vars as $k => $v) {
        $html = str_replace('{{' . $k . '}}', htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'), $html);
    }
    return $html;
}

/**
 * Convenience: return only the rendered subject for a template.
 *
 * @param array<string,scalar> $vars
 */
function email_tpl_subject(string $key, string $lang = 'bg', array $vars = []): string {
    return email_tpl_get($key, $lang, $vars)['subject'];
}

/**
 * Ready-made messages for the "Имейл до клиента" composer on the order and
 * pledge pages. Their text is stored and edited like every other template
 * (Съдържание → Имейл шаблони), under the same key in _email_tpl_defaults();
 * this registry only adds the admin-facing label, the placeholders the editor
 * lists, and the order types the message makes sense for.
 *
 * retry_button: the message asks the buyer to pay, so it gets the "Опитай отново"
 * button, is offered only while the order can still be paid online, and counts
 * as the "payment didn't go through" email (the cron won't send its own).
 *
 * needs_doc: the message sends that document (attached by the admin), so it is offered
 * only once the order has it.
 *
 * @return array<string,array{label:string,vars:string[],types:string[],retry_button?:bool,needs_doc?:string}>
 */
function admin_message_presets(): array {
    return [
        'admin-product-unavailable' => [
            'label' => 'Поръчка: Продукт не е наличен',
            'vars'  => ['{{customer_name}}', '{{order_number}}'],
            'types' => ['physical'],
        ],
        'admin-payment-recovery' => [
            'label'        => 'Поръчка: Изпратена, но неплатена — технически проблем (с бутон „Опитай отново“)',
            'vars'         => ['{{customer_name}}', '{{order_number}}', '{{amount_eur}}'],
            'types'        => ['physical'],
            'retry_button' => true,
        ],
        'admin-order-delayed' => [
            'label' => 'Поръчка: Забавяне',
            'vars'  => ['{{customer_name}}', '{{order_number}}'],
            'types' => ['physical'],
        ],
        'invoice-customer' => [
            'label'     => 'Изпращане на фактура',
            'vars'      => ['{{customer_name}}', '{{order_number}}'],
            'types'     => ['physical'],
            'needs_doc' => 'invoice',
        ],
        'admin-need-info' => [
            'label' => 'Нужна е информация от клиента',
            'vars'  => ['{{customer_name}}', '{{order_number}}'],
            'types' => ['physical', 'donation', 'pledge', 'ticket'],
        ],
    ];
}

/**
 * Return raw (unrendered) stored or default content for the admin UI.
 * Returns all six fields: subject_bg, intro_bg, outro_bg, subject_en, intro_en, outro_en.
 */
function email_tpl_raw(string $key): array {
    $defaults = _email_tpl_defaults();
    $stored   = [];
    $json     = setting_get('email_tpl_' . $key, '');
    if ($json !== '') {
        $stored = json_decode($json, true) ?? [];
    }
    $def = $defaults[$key] ?? [];

    $out = [];
    foreach (['subject_bg', 'intro_bg', 'outro_bg', 'subject_en', 'intro_en', 'outro_en'] as $f) {
        $out[$f] = $stored[$f] ?? $def[$f] ?? '';
    }
    return $out;
}
