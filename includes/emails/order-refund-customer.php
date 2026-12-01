<?php
// Variables: $order (array), $tpl (rendered subject/intro/outro), $refund_eur (float),
//            $by_card (bool), $credit_note (?string formatted number), $lang ('bg'|'en')
$en = ($lang ?? 'bg') === 'en';
echo $tpl['intro'];
?>

<div class="box">
  <strong><?= $en ? 'Order' : 'Поръчка' ?>:</strong> <?= htmlspecialchars($order['order_number'], ENT_QUOTES, 'UTF-8') ?><br>
  <strong><?= $en ? 'Returned' : 'Върната сума' ?>:</strong> <?= htmlspecialchars(number_format((float) $refund_eur, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?> €<br>
  <?php if ($by_card): ?>
    <?= $en ? 'It goes back to the card you paid with, usually within 3–5 working days.' : 'Сумата се връща по картата, с която сте платили, обикновено до 3–5 работни дни.' ?>
  <?php else: ?>
    <?= $en ? 'We have sent it to the account you paid from.' : 'Изпратихме я по сметката, от която сте платили.' ?>
  <?php endif; ?>
  <?php if (!empty($credit_note)): ?>
    <br><strong><?= $en ? 'Credit note' : 'Кредитно известие' ?>:</strong> №<?= htmlspecialchars((string) $credit_note, ENT_QUOTES, 'UTF-8') ?> (<?= $en ? 'attached PDF' : 'прикачен PDF' ?>)
  <?php endif; ?>
</div>

<?php echo $tpl['outro']; ?>

<p style="color:#6b6560;font-size:14px;">
  <?= $en ? 'Questions?' : 'При въпроси:' ?>
  <a href="mailto:<?= defined('SITE_EMAIL') ? SITE_EMAIL : '' ?>"><?= defined('SITE_EMAIL') ? SITE_EMAIL : '' ?></a>
</p>
