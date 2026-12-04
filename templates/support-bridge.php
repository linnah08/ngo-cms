<?php
/**
 * "Support us" band under a story — an article or a project page: donate, shop,
 * become a partner. Each card shows only when its feature is on.
 *
 * Vars: $lang ('bg'|'en'). Inline styles only — main.css may be stale-cached.
 */
$_sb_en = ($lang ?? 'bg') === 'en';
?>
<!-- ── Conversion bridge ──────────────────────────────────────────────────── -->
<section style="background:#f8fafb;border-top:1px solid var(--border);padding:3.5rem 1rem;">
  <div style="max-width:900px;margin:0 auto;text-align:center;">
    <p style="font-size:.8rem;text-transform:uppercase;letter-spacing:.1em;color:var(--text-muted);margin:0 0 .6rem;font-weight:600;"><?= te('news.bridge.label', 'Подкрепете ни', 'Support us') ?></p>
    <h2 style="font-size:1.6rem;margin:0 0 .75rem;line-height:1.3;"><?= te('news.bridge.heading', 'Истории като тази са възможни с вашата помощ.', 'Stories like this are possible with your help.') ?></h2>
    <p style="color:var(--text-muted);font-size:1rem;margin:0 0 2.5rem;max-width:560px;margin-left:auto;margin-right:auto;"><?= te('news.bridge.text', 'Всеки принос — голям или малък — ни помага да продължим работата си.', 'Every contribution — large or small — helps us continue our work.') ?></p>
    <div style="display:flex;flex-wrap:wrap;gap:1.25rem;justify-content:center;align-items:stretch;">

      <?php if (feature_enabled('donations')): ?>
      <!-- Donate -->
      <div style="background:#fff;border:1px solid var(--border);border-radius:var(--radius-lg);padding:2rem 1.75rem;flex:1;min-width:220px;max-width:280px;display:flex;flex-direction:column;align-items:center;gap:1rem;">
        <div style="font-size:2rem;">❤️</div>
        <h3 style="margin:0;font-size:1.05rem;"><?= te('news.bridge.donate_title', 'Направи дарение', 'Make a donation') ?></h3>
        <p style="margin:0;font-size:.88rem;color:var(--text-muted);text-align:center;"><?= te('news.bridge.donate_text', 'Подкрепете пряко работата ни.', 'Support our work directly.') ?></p>
        <a href="<?= $_sb_en ? '/en/donation/' : '/donation/' ?>" class="btn btn--primary" style="margin-top:auto;width:100%;text-align:center;justify-content:center;"><?= te('news.bridge.donate_btn', 'Дари сега', 'Donate now') ?></a>
      </div>
      <?php endif; ?>

      <?php if (module_enabled_with_needs('shop')): ?>
      <!-- Shop -->
      <div style="background:#fff;border:1px solid var(--border);border-radius:var(--radius-lg);padding:2rem 1.75rem;flex:1;min-width:220px;max-width:280px;display:flex;flex-direction:column;align-items:center;gap:1rem;">
        <div style="font-size:2rem;">🛍️</div>
        <h3 style="margin:0;font-size:1.05rem;"><?= te('news.bridge.shop_title', 'Подкрепи мисията ни', 'Support our mission') ?></h3>
        <p style="margin:0;font-size:.88rem;color:var(--text-muted);text-align:center;"><?= te('news.bridge.shop_text', 'Купете продукт от нашия магазин и помогнете за финансирането на програмите ни.', 'Buy from our shop and help fund the programmes that make a difference.') ?></p>
        <a href="<?= $_sb_en ? '/en/shop/' : '/magazin/' ?>" class="btn btn--outline" style="margin-top:auto;width:100%;text-align:center;justify-content:center;"><?= te('news.bridge.shop_btn', 'Към магазина', 'Visit the shop') ?></a>
      </div>
      <?php endif; ?>

      <!-- Partner -->
      <div style="background:#fff;border:1px solid var(--border);border-radius:var(--radius-lg);padding:2rem 1.75rem;flex:1;min-width:220px;max-width:280px;display:flex;flex-direction:column;align-items:center;gap:1rem;">
        <div style="font-size:2rem;">🤝</div>
        <h3 style="margin:0;font-size:1.05rem;"><?= te('news.bridge.partner_title', 'Станете партньор', 'Become a partner') ?></h3>
        <p style="margin:0;font-size:.88rem;color:var(--text-muted);text-align:center;"><?= te('news.bridge.partner_text', 'Организация, компания или институция? Нека работим заедно.', 'An organisation, company or institution? Let\'s work together.') ?></p>
        <a href="<?= $_sb_en ? '/en/contacts/' : '/kontakti/' ?>" class="btn btn--outline" style="margin-top:auto;width:100%;text-align:center;justify-content:center;"><?= te('news.bridge.partner_btn', 'Свържете се с нас', 'Get in touch') ?></a>
      </div>

    </div>
  </div>
</section>
