<?php
/**
 * „✎ Поправи името“ under a donation certificate — a fold-out form that corrects
 * the donor's name and issues the certificate again (donation_cert_correct_name()).
 * Expects $cnf_order (the orders row) and $cnf_signed (bool). Posts to the page it
 * sits on with action=correct_cert_name. Included by order-view.php and pledge-view.php.
 */
$cnf_company = donation_cert_is_company($cnf_order);
$cnf_label   = $cnf_company ? 'Правилно име на фирмата' : 'Правилно име на дарителя';
$cnf_field   = 'cert-name-' . (int) $cnf_order['id'];
?>
<details style="margin-top:.6rem;font-size:.85rem;">
  <summary style="cursor:pointer;display:inline-block;padding:.3rem .2rem;min-height:24px;color:var(--text,#1f2937);font-weight:600;">
    ✎ Поправи името
  </summary>
  <form method="POST" style="margin-top:.5rem;padding:.75rem;border:1px solid #d1d5db;border-radius:6px;background:#fafafa;">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="correct_cert_name">
    <label for="<?= h($cnf_field) ?>" style="display:block;font-weight:600;margin-bottom:.35rem;"><?= h($cnf_label) ?></label>
    <input type="text" id="<?= h($cnf_field) ?>" name="cert_name" required maxlength="<?= DONATION_CERT_NAME_MAX ?>"
           value="<?= h(donation_cert_donor_name($cnf_order)) ?>" aria-describedby="<?= h($cnf_field) ?>-help"
           style="width:100%;box-sizing:border-box;padding:.5rem .75rem;border:1px solid #6b7280;border-radius:6px;font-size:.9rem;font-family:inherit;">
    <p id="<?= h($cnf_field) ?>-help" style="margin:.5rem 0 .75rem;color:#4b5563;font-size:.8rem;line-height:1.45;">
      Името се поправя и в <?= $cnf_order['type'] === 'pledge' ? 'данните на поддръжника' : 'поръчката' ?>.
      Сертификатът се генерира отново със същия номер<?= $cnf_signed ? ' и подписът се премахва — трябва да бъде подписан пак' : '' ?>.
      След подписа дарителят получава поправения сертификат по имейл.
      Промяната се записва във вътрешните бележки на поръчката.
    </p>
    <button type="submit" class="btn btn--primary" style="font-size:.85rem;padding:.45rem .9rem;min-height:44px;">
      Запази и генерирай отново
    </button>
  </form>
</details>
