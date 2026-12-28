<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/products.php';
start_session();

// Module switched off in Admin → Модули — the shop does not exist (site's 404).
module_public_guard('shop');

$lang = get_lang();
$pdo  = get_pdo();

$shop_url = shop_path('shop', $lang);

// Redirect to shop if cart is empty
$cart = $_SESSION['cart'] ?? [];
if (empty($cart)) {
    header('Location: ' . $shop_url);
    exit;
}

$page_title = $lang === 'bg' ? 'Количка' : 'Cart';
$page_head_extra = '<style>@media(max-width:640px){table{display:block;overflow-x:auto;-webkit-overflow-scrolling:touch;}}@media(max-width:640px){.order-lines th,.order-lines td{padding-left:.4rem!important;padding-right:.4rem!important;}.order-lines th:first-child,.order-lines td:first-child{padding-left:.75rem!important;}.order-lines th:last-child,.order-lines td:last-child{padding-right:.25rem!important;}.order-lines th:last-child{width:44px!important;}.order-lines td:first-child{overflow-wrap:anywhere;hyphens:auto;-webkit-hyphens:auto;}.order-lines tbody td:nth-child(3){font-size:.9rem;white-space:nowrap;}.order-lines input[type=number]{width:52px!important;}.cart-stock-msg,.checkout-stock-msg{white-space:normal!important;}}</style>';
$flash      = flash_get();
$cart_data = [];
$subtotal  = 0.0;

if (!empty($cart)) {
    $ids  = array_column($cart, 'product_id');
    $in   = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT * FROM products WHERE id IN ($in) AND active=1");
    $stmt->execute($ids);
    $products_by_id = [];
    foreach ($stmt->fetchAll() as $p) {
        $products_by_id[$p['id']] = $p;
    }

    foreach ($cart as $item) {
        $pid = $item['product_id'];
        if (!isset($products_by_id[$pid])) continue;
        $p        = $products_by_id[$pid];
        // Variant stock is only known below, once product_variants is read.
        $preorder = $p['type'] !== 'variant' && product_is_preorder($p, (int)$p['stock']);
        $qty      = ($p['type'] === 'variant' || $preorder)
            ? (int)$item['quantity']
            : min((int)$item['quantity'], max(0, (int)$p['stock']));
        $line     = $qty * (float)$p['price_eur'];
        $subtotal += $line;
        $cart_data[] = [
            'product'         => $p,
            'quantity'        => $qty,
            'line_eur'        => $line,
            'preorder'        => $preorder,
            'colour'          => $item['colour']          ?? null,
            'size'            => $item['size']            ?? null,
            'design_file'     => $item['design_file']     ?? null,
            'design_position' => $item['design_position'] ?? null,
            'variant_id'      => $item['variant_id']      ?? null,
            'variant_label'   => $item['variant_label']   ?? null,
            'variant_image'   => null,
            'variant_stock'   => null,
        ];
    }
}

$variant_image_ids = array_filter(array_column($cart_data, 'variant_id'));
if ($variant_image_ids) {
    $in3 = implode(',', array_fill(0, count($variant_image_ids), '?'));
    $vi2 = $pdo->prepare("SELECT id, image, stock FROM product_variants WHERE id IN ($in3)");
    $vi2->execute(array_values($variant_image_ids));
    $vi2_map = [];
    foreach ($vi2->fetchAll() as $vir) $vi2_map[$vir['id']] = $vir;
    foreach ($cart_data as &$cd) {
        if ($cd['variant_id'] && isset($vi2_map[$cd['variant_id']])) {
            $cd['variant_image'] = $vi2_map[$cd['variant_id']]['image'];
            $cd['variant_stock'] = (int)$vi2_map[$cd['variant_id']]['stock'];
            $cd['preorder']      = product_is_preorder($cd['product'], $cd['variant_stock']);
        }
    }
    unset($cd);
}

require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
?>

<section class="section section--grey page-hero" style="padding-top:3rem;padding-bottom:1.5rem;">
  <div class="container">
    <h1><?= $lang === 'bg' ? 'Количка' : 'Cart' ?></h1>
  </div>
</section>

<section class="section">
  <div class="container" style="max-width:800px;">

    <?php /* Text already on the page is not read out by itself, so the first message takes the focus (script below). */ ?>
    <?php foreach ($flash as $f): ?>
    <div role="<?= $f['type'] === 'error' ? 'alert' : 'status' ?>" tabindex="-1" data-cart-message style="outline-offset:3px;padding:.9rem 1.25rem;border-radius:6px;margin-bottom:1.5rem;
      <?php if ($f['type'] === 'success'): ?>background:#e6f4ea;border:1px solid #a8d5b0;color:#2d6a35;
      <?php elseif ($f['type'] === 'info'): ?>background:#eef4fb;border:1px solid #a9c4e4;color:#1d4a7a;
      <?php else: ?>background:#fdf0ef;border:1px solid #f0c4c0;color:#c0392b;<?php endif; ?>">
      <?= h($f['message']) ?>
    </div>
    <?php endforeach; ?>


    <!-- Hidden form used by JS remove buttons (must be outside the update form) -->
    <form id="removeForm" method="POST" action="/cart/remove.php">
      <?= csrf_field() ?>
      <input type="hidden" name="_lang" value="<?= h($lang) ?>">
      <input type="hidden" id="removeIndex" name="cart_index" value="">
    </form>

    <form method="POST" action="/cart/update.php" id="cartForm">
      <?= csrf_field() ?>
      <input type="hidden" name="_lang" value="<?= h($lang) ?>">
      <div style="background:#fff;border:1px solid var(--border);border-radius:var(--radius-lg);overflow:hidden;margin-bottom:1.5rem;">
        <table class="order-lines" style="width:100%;border-collapse:collapse;">
          <thead>
            <tr style="background:var(--off-white);">
              <th style="padding:.65rem 1rem;text-align:left;font-size:.72rem;text-transform:uppercase;letter-spacing:.09em;color:var(--text-muted);"><?= $lang === 'bg' ? 'Продукт' : 'Product' ?></th>
              <th style="padding:.65rem 1rem;text-align:center;font-size:.72rem;text-transform:uppercase;letter-spacing:.09em;color:var(--text-muted);"><?= $lang === 'bg' ? 'Бр.' : 'Qty' ?></th>
              <th style="padding:.65rem 1rem;text-align:right;font-size:.72rem;text-transform:uppercase;letter-spacing:.09em;color:var(--text-muted);"><?= $lang === 'bg' ? 'Сума' : 'Total' ?></th>
              <th style="padding:.65rem 1rem;width:40px;"></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($cart_data as $ri => $row): $p = $row['product']; ?>
            <?php $_line_name = ($lang === 'bg' ? $p['name_bg'] : ($p['name_en'] ?: $p['name_bg'])) . (!empty($row['variant_label']) ? ' — ' . $row['variant_label'] : ''); /* for screen readers */ ?>
            <tr style="border-top:1px solid var(--border);">
              <td style="padding:.75rem 1rem;vertical-align:middle;">
                <div style="display:flex;align-items:center;gap:1rem;">
                  <?php
                    $variants_arr = json_decode($p['variants'] ?? '{}', true) ?? [];
                    $is_print     = $p['type'] === 'print';
                    $has_design   = $is_print && !empty($row['design_file']);
                    $print_area   = $variants_arr['print_area'] ?? null;
                    $preview_data = null;
                    if ($is_print && $p['image']) {
                        $preview_data = json_encode([
                            'shirt'    => '/assets/images/products/' . $p['image'],
                            'colour'   => $row['colour'] ?? '#ffffff',
                            'design'   => $has_design ? '/cart/design-thumb.php?file=' . urlencode(basename($row['design_file'])) : null,
                            'pos'      => $row['design_position'],
                            'pa'       => $print_area,
                        ]);
                    }
                  ?>
                  <?php
                    $prod_url = ($lang === 'bg' ? '/magazin/' : '/en/shop/') . h($p['slug']) . '/';
                  ?>
                  <?php if ($is_print && $has_design): ?>
                    <img src="/cart/design-thumb.php?file=<?= urlencode(basename($row['design_file'])) ?>" alt="design"
                         style="width:48px;height:48px;object-fit:cover;border-radius:4px;flex-shrink:0;cursor:pointer;"
                         onclick='openPreview(<?= htmlspecialchars($preview_data, ENT_QUOTES) ?>)' title="<?= $lang === 'bg' ? 'Преглед' : 'Preview' ?>">
                  <?php elseif ($p['type'] === 'variant' && !empty($row['variant_image'])): ?>
                    <a href="<?= $prod_url ?>">
                      <img src="/assets/images/products/<?= h($row['variant_image']) ?>" alt=""
                           style="width:48px;height:48px;object-fit:cover;border-radius:4px;flex-shrink:0;">
                    </a>
                  <?php elseif ($p['image']): ?>
                    <?php if ($is_print): ?>
                      <img src="/assets/images/products/<?= h($p['image']) ?>" alt=""
                           style="width:48px;height:48px;object-fit:cover;border-radius:4px;flex-shrink:0;cursor:pointer;"
                           onclick='openPreview(<?= htmlspecialchars($preview_data, ENT_QUOTES) ?>)' title="<?= $lang === 'bg' ? 'Преглед' : 'Preview' ?>">
                    <?php else: ?>
                      <a href="<?= $prod_url ?>">
                        <img src="/assets/images/products/<?= h($p['image']) ?>" alt=""
                             style="width:48px;height:48px;object-fit:cover;border-radius:4px;flex-shrink:0;">
                      </a>
                    <?php endif; ?>
                  <?php endif; ?>
                  <div>
                    <a href="<?= $prod_url ?>" style="color:inherit;text-decoration:none;">
                      <strong><?= h($lang === 'bg' ? $p['name_bg'] : ($p['name_en'] ?: $p['name_bg'])) ?></strong>
                    </a>
                    <div style="font-size:.8rem;color:var(--text-muted);"><?= price_html((float)$p['price_eur']) ?></div>
                    <?php if (!empty($row['colour']) || !empty($row['size'])): ?>
                      <div style="font-size:.78rem;color:var(--text-muted);margin-top:.2rem;">
                        <?php
                          $parts = [];
                          if (!empty($row['colour'])) {
                              $variants = json_decode($p['variants'] ?? '{}', true) ?? [];
                              $colours  = array_column($variants['colours'] ?? [], null, 'name');
                              $clabel   = $colours[$row['colour']][$lang === 'bg' ? 'label_bg' : 'label_en'] ?? ucfirst($row['colour']);
                              $parts[]  = ($lang === 'bg' ? 'Цвят' : 'Colour') . ': ' . $clabel;
                          }
                          if (!empty($row['size'])) {
                              $parts[] = ($lang === 'bg' ? 'Размер' : 'Size') . ': ' . $row['size'];
                          }
                          echo h(implode(' · ', $parts));
                        ?>
                      </div>
                    <?php endif; ?>
                    <?php if (!empty($row['variant_label'])): ?>
                      <div style="font-size:.78rem;color:var(--text-muted);margin-top:.2rem;">
                        <?= h($row['variant_label']) ?>
                      </div>
                    <?php endif; ?>
                    <?php if (!empty($row['preorder'])) require $_SERVER['DOCUMENT_ROOT'] . '/templates/preorder-line.php'; ?>
                  </div>
                </div>
              </td>
              <?php $stock_max = $p['type'] === 'variant' ? (int)($row['variant_stock'] ?? 999) : (int)$p['stock']; ?>
              <td style="padding:.75rem 1rem;text-align:center;vertical-align:middle;">
                <input type="number" name="quantity[<?= $ri ?>]"
                       value="<?= $row['quantity'] ?>"
                       id="cartQty<?= (int) $ri ?>"
                       aria-label="<?= h(t_or('cart.qty_for', 'Брой: {name}', 'Quantity: {name}', $lang, ['name' => $_line_name])) ?>"
                       min="1"
                       data-max="<?= !empty($row['preorder']) ? 999999 : $stock_max ?>"
                       style="width:60px;text-align:center;padding:.35rem .5rem;border:1px solid var(--border);border-radius:4px;font-size:.9rem;min-height:44px;"
                       oninput="cartQtyCheck(this)" onchange="cartQtyDone(this)">
                <?php if (empty($row['preorder'])): ?>
                <div class="cart-stock-msg" role="alert" style="display:none;font-size:.75rem;color:#c0392b;font-weight:600;margin-top:.3rem;white-space:nowrap;">
                  <?= $lang === 'bg' ? "Налични: {$stock_max} бр." : "Only {$stock_max} available" ?>
                </div>
                <?php endif; ?>
              </td>
              <td style="padding:.75rem 1rem;text-align:right;vertical-align:middle;font-weight:600;">
                <?= price_html($row['line_eur']) ?>
              </td>
              <td style="padding:.75rem 1rem;text-align:center;vertical-align:middle;">
                <button type="button" onclick="removeItem(<?= $ri ?>)"
                        style="background:none;border:none;cursor:pointer;color:#c0392b;font-size:1.1rem;padding:0;min-width:44px;min-height:44px;"
                        title="<?= $lang === 'bg' ? 'Премахни' : 'Remove' ?>"
                        aria-label="<?= h(t_or('cart.remove_item', 'Премахни: {name}', 'Remove: {name}', $lang, ['name' => $_line_name])) ?>"><span aria-hidden="true">✕</span></button>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;margin-bottom:2rem;">
        <div>
          <a href="<?= $shop_url ?>" style="font-size:.9rem;color:var(--text-muted);text-decoration:none;align-self:center;">
            ← <?= $lang === 'bg' ? 'Продължи пазаруването' : 'Continue shopping' ?>
          </a>
        </div>
        <div style="text-align:right;">
          <div style="font-size:.9rem;color:var(--text-muted);margin-bottom:.25rem;">
            <?= $lang === 'bg' ? 'Междинна сума:' : 'Subtotal:' ?>
          </div>
          <div style="font-size:1.5rem;font-weight:700;color:var(--teal);">
            <?= price_html($subtotal) ?>
          </div>
        </div>
      </div>
    </form>

    <script>
    function removeItem(cartIndex) {
        // No save on the way out: the line numbers change with the removal.
        clearTimeout(cartSaveTimer);
        cartLeaving = true;
        document.getElementById('removeIndex').value = cartIndex;
        document.getElementById('removeForm').submit();
    }
    // While typing: only says when there isn't that much. True when the number is fine.
    function cartQtyCheck(el) {
        var over = parseInt(el.value, 10) > parseInt(el.dataset.max, 10);
        var msg  = el.parentNode.querySelector('.cart-stock-msg');
        el.style.borderColor = over ? '#c0392b' : '';
        if (over) el.setAttribute('aria-invalid', 'true'); else el.removeAttribute('aria-invalid');
        if (msg) msg.style.display = over ? 'block' : 'none';
        return !over;
    }
    // Finished (left the field, Enter, an arrow): saved, with a short wait so that
    // several arrow presses are one save.
    var cartSaveTimer = null, cartLeaving = false;
    function cartQtyDone(el) {
        if (!(parseInt(el.value, 10) >= 1)) el.value = 1;
        clearTimeout(cartSaveTimer);
        if (cartQtyCheck(el) && cartUnsaved()) cartSaveTimer = setTimeout(cartSave, 600);
    }
    function cartUnsaved() {
        return Array.prototype.some.call(document.querySelectorAll('#cartForm input[type="number"]'),
            function (i) { return i.value !== i.defaultValue; });
    }
    function cartSave() {
        cartLeaving = true;
        // The page reloads: remember where the buyer was, so the keyboard stays there.
        try { sessionStorage.setItem('cartFocus', document.activeElement && document.activeElement.id || ''); } catch (e) {}
        document.getElementById('cartForm').submit();
    }
    // Leaving for another page right after typing: save on the way out.
    window.addEventListener('pagehide', function () {
        if (cartLeaving || !cartUnsaved() || !navigator.sendBeacon) return;
        navigator.sendBeacon('/cart/update.php', new FormData(document.getElementById('cartForm')));
    });
    // Back button: the browser may bring the page back as it was left.
    window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
    (function () {
        var id = '', message = document.querySelector('[data-cart-message]');
        try { id = sessionStorage.getItem('cartFocus') || ''; sessionStorage.removeItem('cartFocus'); } catch (e) {}
        var to = message || (id && document.getElementById(id));
        if (to) to.focus();
    })();
    </script>

    <?php if (array_filter(array_column($cart_data, 'preorder'))) require $_SERVER['DOCUMENT_ROOT'] . '/templates/preorder-notice.php'; ?>
    <div style="text-align:right;">
      <a href="<?= h(shop_path('checkout', $lang)) ?>" id="cartCheckout" class="btn btn--primary" style="padding:.9rem 2rem;font-size:1rem;">
        <?= $lang === 'bg' ? 'Продължи към поръчка →' : 'Proceed to checkout →' ?>
      </a>
    </div>
    <script>
    // A quantity typed but not saved yet: save it first, then on to the checkout
    // (cart/update.php) — or back here, with a message, if there isn't that much.
    document.getElementById('cartCheckout').addEventListener('click', function (e) {
        if (!cartUnsaved() || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        clearTimeout(cartSaveTimer);
        cartLeaving = true;
        var next = document.createElement('input');
        next.type = 'hidden'; next.name = 'next'; next.value = 'checkout';
        var form = document.getElementById('cartForm');
        form.appendChild(next);
        form.submit();
    });
    </script>

  </div>
</section>

<!-- Print preview modal -->
<div id="previewOverlay" onclick="closePreview()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:9000;align-items:center;justify-content:center;">
  <div onclick="event.stopPropagation()" style="background:#fff;border-radius:12px;padding:1.25rem;max-width:480px;width:calc(100vw - 2rem);position:relative;">
    <button type="button" onclick="closePreview()" aria-label="<?= h(t_or('common.close', 'Затвори', 'Close', $lang)) ?>" style="position:absolute;top:.75rem;right:.75rem;background:none;border:none;font-size:1.4rem;cursor:pointer;line-height:1;color:var(--text-muted);min-width:44px;min-height:44px;"><span aria-hidden="true">✕</span></button>
    <h3 style="margin:0 0 1rem;font-size:1rem;"><?= $lang === 'bg' ? 'Преглед на продукта' : 'Product preview' ?></h3>
    <canvas id="previewCanvas" style="width:100%;border-radius:8px;background:var(--off-white);display:block;"></canvas>
    <p id="previewHint" style="margin:.75rem 0 0;font-size:.78rem;color:var(--text-muted);text-align:center;display:none;"><?= $lang === 'bg' ? 'Наслагването показва позицията на печата — точните цветове може да варират.' : 'Overlay shows print position — exact colours may vary.' ?></p>
  </div>
</div>

<script>
function openPreview(data) {
  var overlay = document.getElementById('previewOverlay');
  overlay.style.display = 'flex';

  var canvas = document.getElementById('previewCanvas');
  var ctx    = canvas.getContext('2d');
  ctx.clearRect(0, 0, canvas.width, canvas.height);

  // Load and tint shirt
  var shirt = new Image();
  shirt.onload = function() {
    canvas.width  = shirt.naturalWidth;
    canvas.height = shirt.naturalHeight;
    ctx.drawImage(shirt, 0, 0);

    // Tint
    var hex = (data.colour || '#ffffff').replace('#','');
    var nr  = parseInt(hex.slice(0,2),16)/255;
    var ng  = parseInt(hex.slice(2,4),16)/255;
    var nb  = parseInt(hex.slice(4,6),16)/255;
    var imgd = ctx.getImageData(0, 0, canvas.width, canvas.height);
    var d = imgd.data;
    for (var i = 0; i < d.length; i += 4) {
      d[i]   = Math.round(d[i]   * nr);
      d[i+1] = Math.round(d[i+1] * ng);
      d[i+2] = Math.round(d[i+2] * nb);
    }
    ctx.putImageData(imgd, 0, 0);

    // Draw print area guide
    if (data.pa) {
      ctx.strokeStyle = 'rgba(3,135,165,.5)';
      ctx.lineWidth   = Math.max(2, canvas.width / 200);
      ctx.setLineDash([8, 5]);
      ctx.strokeRect(data.pa.x * canvas.width, data.pa.y * canvas.height, data.pa.w * canvas.width, data.pa.h * canvas.height);
      ctx.setLineDash([]);
    }

    // Overlay design if present
    if (data.design && data.pos) {
      var hint = document.getElementById('previewHint');
      hint.style.display = 'block';
      var design = new Image();
      design.onload = function() {
        var pos = data.pos;
        var pw  = pos.scale * canvas.width;
        var ph  = pw * (design.naturalHeight / design.naturalWidth);
        var cx  = pos.x * canvas.width;
        var cy  = pos.y * canvas.height;
        ctx.save();
        ctx.translate(cx, cy);
        ctx.rotate(pos.rotation || 0);
        ctx.drawImage(design, -pw/2, -ph/2, pw, ph);
        ctx.restore();
      };
      design.src = data.design;
    } else {
      document.getElementById('previewHint').style.display = 'none';
    }
  };
  shirt.src = data.shirt;
}

function closePreview() {
  document.getElementById('previewOverlay').style.display = 'none';
  document.getElementById('previewHint').style.display = 'none';
}

document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') closePreview();
});
</script>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php'; ?>
