<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/admin/includes/db.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/products.php';
start_session();

// Module switched off in Admin → Модули — the shop does not exist (site's 404).
module_public_guard('shop');

$lang = get_lang();
$pdo  = get_pdo();

// ── Route: /magazin/SLUG/ or /en/shop/SLUG/ → single product ─────────────────
$_uri_parts = explode('/', trim(strtok($_SERVER['REQUEST_URI'], '?'), '/'));
$_slug_idx  = $lang === 'bg' ? 1 : 2;
$raw  = basename(str_replace(['..', "\0"], '', rawurldecode($_uri_parts[$_slug_idx] ?? '')));
$slug = $raw !== '' ? $raw : null;

if ($slug) {
    $stmt = $pdo->prepare('SELECT * FROM products WHERE slug = ? AND active = 1');
    $stmt->execute([$slug]);
    $p = $stmt->fetch();

    $variants      = [];
    $is_print      = false;
    $is_custom     = false;
    $print_colours = [];
    $print_sizes   = [];
    $print_area    = ['x'=>0.28,'y'=>0.18,'w'=>0.44,'h'=>0.50];

    if ($p && $p['type'] === 'print') {
        $is_print      = true;
        $variants      = json_decode($p['variants'] ?? '{}', true) ?? [];
        $print_colours = $variants['colours']    ?? [];
        $print_sizes   = $variants['sizes']      ?? [];
        $print_area    = $variants['print_area'] ?? $print_area;
        $is_custom     = !empty($variants['custom']);
        $size_guide    = $variants['size_guide'] ?? '';
    }

    $is_variant    = false;
    $prod_variants = [];
    $variant_attrs = [];

    if ($p && $p['type'] === 'variant') {
        $is_variant    = true;
        $variant_attrs = json_decode($p['variant_attributes'] ?? '[]', true) ?? [];
        $pv_stmt = $pdo->prepare(
            'SELECT * FROM product_variants WHERE product_id = ? AND active = 1 ORDER BY sort_order'
        );
        $pv_stmt->execute([$p['id']]);
        $prod_variants = $pv_stmt->fetchAll();
    }
    // The variant the page starts on: the first in-stock one (null if all sold
    // out — unless the product takes pre-orders, then its first variant).
    $p_preorder_on = $p && !empty($p['preorder_enabled']);
    // ?v=<link slug> (see variant_link_slug()) starts on that variant — for ads about one variant.
    $pv_wanted  = is_string($_GET['v'] ?? null) ? $_GET['v'] : null;
    $default_pv = product_default_variant($prod_variants, $p_preorder_on, $pv_wanted);
    // Several variants → the top of the page is a photo grid of all of them
    // instead of one big photo, so visitors see every variant at once.
    $pv_multi   = $is_variant && count($prod_variants) > 1;

    if (!$p) {
        http_response_code(404);
        $page_title = $lang === 'bg' ? 'Продуктът не е намерен' : 'Product not found';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
        echo '<section class="section"><div class="container"><h1>404</h1><p><a href="' . ($lang === 'bg' ? '/magazin/' : '/en/shop/') . '">' . ($lang === 'bg' ? '← Към магазина' : '← Back to shop') . '</a></p></div></section>';
        require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
        exit;
    }

    $name      = $lang === 'bg' ? $p['name_bg'] : ($p['name_en'] ?: $p['name_bg']);
    $desc      = $lang === 'bg' ? $p['description_bg'] : ($p['description_en'] ?: $p['description_bg']);
    $shop_url  = $lang === 'bg' ? '/magazin/' : '/en/shop/';
    $flash     = flash_get();
    $page_title = $name;

    // ── SEO: Open Graph image + Product structured data ──
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/seo.php';
    $seo_type = 'product';
    $_prod_img = $p['image'] ? '/assets/images/products/' . $p['image'] : '/' . org_brand_image('logo.png');
    $og_image  = $_prod_img;
    $_prod_schema = [
        '@context'    => 'https://schema.org',
        '@type'       => 'Product',
        'name'        => $name,
        'description' => trim(mb_substr(html_entity_decode(strip_tags($desc ?? ''), ENT_QUOTES, 'UTF-8'), 0, 300)),
        'image'       => seo_abs_url($_prod_img),
        'sku'         => $p['slug'],
        'brand'       => ['@type' => 'Brand', 'name' => SITE_NAME_EN],
    ];
    if ((float)$p['price_eur'] > 0) {
        $_prod_schema['offers'] = [
            '@type'         => 'Offer',
            'price'         => number_format((float)$p['price_eur'], 2, '.', ''),
            'priceCurrency' => 'EUR',
            'availability'  => product_is_in_stock($p, $prod_variants)
                ? 'https://schema.org/InStock'
                : (product_can_buy($p, $prod_variants) ? 'https://schema.org/PreOrder' : 'https://schema.org/OutOfStock'),
            'url'           => rtrim(SITE_URL, '/') . ($lang === 'bg' ? '/magazin/' : '/en/shop/') . rawurlencode($p['slug']) . '/',
        ];
    }
    // ── Reviews: real aggregateRating + review (only when ≥1 approved) ──
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/product_reviews.php';
    // Reviews are part of „Коментари и отзиви“ (Admin → Модули): off = no reviews, no rating.
    $reviews_on       = module_enabled_with_needs('comments_reviews');
    $approved_reviews = $reviews_on ? product_reviews_fetch_approved($pdo, (int)$p['id']) : [];
    $review_schema = product_reviews_schema($approved_reviews);
    if ($review_schema) {
        $_prod_schema = array_merge($_prod_schema, $review_schema);
    }
    $seo_jsonld = [$_prod_schema];

    $page_head_extra = '<style>
@media(max-width:640px){.product-detail-grid{grid-template-columns:1fr!important;gap:1.5rem!important;}.company-fields-grid{grid-template-columns:1fr!important;}}
.print-swatch{width:32px;height:32px;border-radius:50%;border:3px solid transparent;cursor:pointer;transition:border-color .15s;box-shadow:inset 0 0 0 1px rgba(0,0,0,0.18);}
.print-swatch.active{border-color:var(--teal);}
.print-size-btn{padding:.4rem .9rem;border:2px solid var(--border);border-radius:6px;background:#fff;cursor:pointer;font-size:.9rem;font-weight:600;transition:border-color .15s,background .15s;}
.print-size-btn.active{border-color:var(--teal);background:#e8f7f9;}
.print-size-btn:disabled{opacity:.4;cursor:default;}
@keyframes size-pulse{0%,100%{outline:2px solid transparent}50%{outline:2px solid var(--teal);outline-offset:4px;}}
#sizeBtns{animation:size-pulse 1.8s ease-in-out 3;}
.pv-choices{border:0;margin:0 0 1rem;padding:0;min-width:0;}
.pv-choices legend{font-size:.85rem;font-weight:600;margin-bottom:.6rem;padding:0;}
.pv-option{display:flex;align-items:center;gap:.75rem;min-height:44px;box-sizing:border-box;margin:0;text-transform:none;letter-spacing:normal;font-size:1rem;font-weight:400;color:var(--text,inherit);padding:.6rem .9rem;border:2px solid var(--border);border-radius:8px;cursor:pointer;transition:border-color .15s;}
.pv-option:hover{border-color:var(--teal);}
.pv-option.active,.pv-option:has(.pv-radio:checked){border-color:var(--teal);background:#e8f7f9;}
.pv-option:has(.pv-radio:focus-visible){outline:3px solid var(--teal);outline-offset:2px;}
.pv-option.disabled{opacity:.6;cursor:not-allowed;}
.pv-option.disabled:hover{border-color:var(--border);}
.pv-radio{width:1.15rem;height:1.15rem;margin:0;flex-shrink:0;accent-color:var(--teal);cursor:inherit;}
.pv-radio:focus-visible{outline:3px solid var(--teal);outline-offset:2px;}
.pv-selected{display:none;font-size:.75rem;font-weight:700;color:#1b5e63;}
.pv-option.active .pv-selected,.pv-option:has(.pv-radio:checked) .pv-selected{display:inline;}
@media (prefers-reduced-motion:reduce){.pv-option{transition:none;}}
.pv-thumb{width:40px;height:40px;object-fit:cover;border-radius:4px;flex-shrink:0;background:var(--off-white);}
.pv-thumbstrip{display:flex;gap:.5rem;margin-top:.6rem;flex-wrap:wrap;}
.pv-thumbstrip img{width:52px;height:52px;object-fit:cover;border-radius:4px;cursor:pointer;border:2px solid transparent;transition:border-color .15s;}
.pv-thumbstrip img.active{border-color:var(--teal);}
@media(max-width:640px){.product-detail-grid:not(.has-pv-grid) #pvGallery{display:none!important;}}
.pv-grid .pv-option{position:relative;flex-direction:column;align-items:stretch;gap:.35rem;min-height:0;padding:0;border:0;background:none;text-align:left;}
.pv-grid .pv-option.active,.pv-grid .pv-option:has(.pv-radio:checked){background:none;}
.pv-grid .pv-radio{position:absolute;opacity:0;width:1px;height:1px;}
.pv-grid .pv-tile__img{box-shadow:0 0 0 2px var(--border);transition:box-shadow .15s;}
.pv-grid .pv-option:hover .pv-tile__img{box-shadow:0 0 0 2px var(--teal);}
.pv-grid .pv-option.active .pv-tile__img,.pv-grid .pv-option:has(.pv-radio:checked) .pv-tile__img{box-shadow:0 0 0 3px var(--teal);}
.pv-grid .pv-option.disabled .pv-tile__img{opacity:.5;box-shadow:0 0 0 2px var(--border);}
.pv-grid .pv-option:has(.pv-radio:focus-visible){outline:3px solid var(--teal);outline-offset:3px;border-radius:var(--radius);}
.pv-grid .pv-option.active .pv-selected,.pv-grid .pv-option:has(.pv-radio:checked) .pv-selected{display:block;}
</style>';
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
?>

<section class="section">
  <div class="container" style="max-width:960px;">

    <div style="margin-bottom:2rem;">
      <a href="<?= $shop_url ?>" style="font-size:.85rem;color:var(--text-muted);">
        ← <?= te('shop.back', 'Обратно към магазина', 'Back to shop', $lang) ?>
      </a>
    </div>

    <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/product-flash.php'; ?>

    <div style="display:grid;grid-template-columns:1fr 1fr;gap:4rem;align-items:start;" class="product-detail-grid<?= $pv_multi ? ' has-pv-grid' : '' ?>">

      <?php if ($pv_multi): ?>
      <!-- All variants at a glance: pick one by its photo -->
      <div>
        <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/product-variant-chooser.php'; ?>
        <!-- More photos of the chosen variant (filled by JS; hidden when it has only one) -->
        <div class="pv-thumbstrip" id="pvGallery" style="margin-top:.75rem;"></div>
      </div>
      <?php else: ?>
      <!-- Image / Mockup -->
      <?php $initial_src = $p['image'] ? '/assets/images/products/' . $p['image'] : ''; ?>
      <?php
        if ($is_variant && !empty($prod_variants)) {
            $first_pv = $default_pv ?? $prod_variants[0];
            $initial_src = $first_pv['image'] ? '/assets/images/products/' . $first_pv['image'] : '';
        }
      ?>
      <span class="om-img-wrap"
            data-cms-field="image"
            data-cms-section="product"
            data-cms-id="<?= $p['id'] ?>"
            style="display:block;">
      <div id="mockupContainer" style="border-radius:var(--radius-lg);background:var(--off-white);aspect-ratio:1;position:relative;overflow:hidden;">
        <?php if ($is_variant): ?>
          <?php if ($initial_src): ?>
            <img id="mockupImg" src="<?= h($initial_src) ?>" alt="<?= h($name) ?>"
                 style="width:100%;height:100%;object-fit:cover;display:block;border-radius:var(--radius-lg);">
          <?php else: ?>
            <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;color:var(--text-muted);font-size:5rem;">🖼</div>
          <?php endif; ?>
        <?php elseif ($initial_src): ?>
          <?php if ($is_print): ?>
            <canvas id="mockupCanvas" style="width:100%;height:100%;display:block;"></canvas>
            <?php if ($is_custom): ?>
              <div id="printAreaGuide" style="position:absolute;box-sizing:border-box;border:2px dashed rgba(0,150,200,0.6);pointer-events:none;
                left:<?= ($print_area['x'] * 100) ?>%;top:<?= ($print_area['y'] * 100) ?>%;
                width:<?= ($print_area['w'] * 100) ?>%;height:<?= ($print_area['h'] * 100) ?>%;"></div>
              <div id="designWrap" style="display:none;position:absolute;cursor:move;touch-action:none;user-select:none;outline:2px dashed rgba(0,150,200,0.8);outline-offset:2px;">
                <img id="designImg" src="" alt="" draggable="false" style="display:block;width:100%;height:100%;pointer-events:none;">
                <div id="designHandle" style="position:absolute;bottom:-5px;right:-5px;width:12px;height:12px;background:var(--teal);cursor:se-resize;touch-action:none;"></div>
              </div>
            <?php endif; ?>
          <?php else: ?>
            <img id="mockupImg" src="<?= h($initial_src) ?>" alt="<?= h($name) ?>"
                 style="width:100%;height:100%;object-fit:cover;display:block;">
          <?php endif; ?>
        <?php else: ?>
          <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;color:var(--text-muted);font-size:5rem;">🖼</div>
        <?php endif; ?>
      </div>
      <?php if ($is_variant && !empty($prod_variants)): ?>
      <!-- Photo gallery for the selected variant (populated by JS; hidden on phones) -->
      <div class="pv-thumbstrip" id="pvGallery" style="margin-top:.75rem;"></div>
      <?php endif; ?>
      <?php if ($_show_admin_bar): ?><span class="om-img-overlay">📷 Replace</span><?php endif; ?>
      </span>
      <?php endif; ?>

      <!-- Details -->
      <div style="display:flex;flex-direction:column;gap:1.5rem;">
        <h1 style="font-size:1.75rem;margin:0;line-height:1.25;"
            data-cms-field="name"
            data-cms-section="product"
            data-cms-type="text"
            data-cms-bg="<?= h($p['name_bg'] ?? '') ?>"
            data-cms-en="<?= h($p['name_en'] ?? '') ?>"
            data-cms-id="<?= $p['id'] ?>"><?= h($name) ?></h1>

        <div><?= price_html((float)$p['price_eur']) ?></div>

        <?php if ($is_variant && !empty($prod_variants) && !$pv_multi): ?>
          <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/product-variant-chooser.php'; ?>
        <?php endif; ?>

        <?php
          $show_cart_form = product_can_buy($p, $prod_variants);
          // Does the line the buyer starts on sell as a pre-order?
          $start_preorder = $show_cart_form && product_is_preorder(
              $p, $is_variant ? (int)($default_pv['stock'] ?? 0) : (int)$p['stock']
          );
        ?>
        <?php if ($show_cart_form): ?>
          <?php if ($p_preorder_on): ?>
          <div id="preorderNotice" role="status"
               style="<?= $start_preorder ? '' : 'display:none;' ?>padding:.8rem 1.1rem;background:#fef3c7;border:1px solid #d97706;color:#78350f;border-radius:var(--radius);line-height:1.5;">
            <strong><span aria-hidden="true">⏳ </span><?= h(product_preorder_label($lang)) ?></strong>
            <span style="display:block;font-size:.92rem;"><?= te('shop.preorder.page_body', 'В момента е изчерпан, но можете да го поръчате сега.', 'Sold out right now, but you can order it today.', $lang) ?>
              <?= h(product_preorder_text($p, $lang)) ?></span>
          </div>
          <?php endif; ?>
          <form method="POST" action="/cart/add.php"
                <?= $is_custom ? 'enctype="multipart/form-data"' : '' ?>
                id="addToCartForm">
            <?= csrf_field() ?>
            <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
            <input type="hidden" name="redirect"   value="product">
            <input type="hidden" name="_lang"      value="<?= h($lang) ?>">

            <?php if ($is_variant): ?>
              <input type="hidden" name="variant_id" id="variantIdInput"
                     value="<?= $default_pv ? (int)$default_pv['id'] : '' ?>">
            <?php endif; ?>

            <?php if ($is_print && !empty($print_colours)): ?>
            <!-- Colour selector -->
            <div style="margin-bottom:1rem;">
              <div style="font-size:.85rem;font-weight:600;margin-bottom:.5rem;">
                <?= te('shop.product.colour', 'Цвят', 'Colour', $lang) ?>: <span id="colourLabel" style="font-weight:400;"></span>
              </div>
              <div style="display:flex;gap:.5rem;flex-wrap:wrap;">
                <?php foreach ($print_colours as $ci => $c): ?>
                  <button type="button"
                          class="print-swatch<?= $ci === 0 ? ' active' : '' ?>"
                          style="background:<?= h($c['name']) ?>;"
                          title="<?= h($lang === 'bg' ? $c['label_bg'] : $c['label_en']) ?>"
                          data-colour="<?= h($c['name']) ?>"
                          data-label="<?= h($lang === 'bg' ? $c['label_bg'] : $c['label_en']) ?>"
                          data-mockup="<?= h($c['mockup']) ?>"
                          onclick="selectColour(this)">
                  </button>
                <?php endforeach; ?>
              </div>
              <input type="hidden" name="colour" id="colourInput"
                     value="<?= h($print_colours[0]['name'] ?? '') ?>">
            </div>
            <?php endif; ?>

            <?php if ($is_print && !empty($print_sizes)): ?>
            <!-- Size selector -->
            <div style="margin-bottom:1.25rem;">
              <div style="font-size:.85rem;font-weight:600;margin-bottom:.5rem;">
                <?= te('shop.product.size', 'Размер', 'Size', $lang) ?> *
              </div>
              <div id="sizeBtns" style="display:flex;gap:.5rem;flex-wrap:wrap;">
                <?php foreach ($print_sizes as $s): ?>
                  <button type="button" class="print-size-btn"
                          data-size="<?= h($s) ?>"
                          onclick="selectSize(this)">
                    <?= h($s) ?>
                  </button>
                <?php endforeach; ?>
              </div>
              <input type="hidden" name="size" id="sizeInput" value="">
              <?php if (!empty($size_guide)): ?>
                <button type="button" onclick="openSizeGuide()"
                        style="margin-top:.5rem;background:none;border:none;padding:0;font-size:.8rem;color:var(--teal);cursor:pointer;text-decoration:underline;">
                  <?= te('shop.product.size_guide', 'Таблица с размери', 'Size guide', $lang) ?>
                </button>
              <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($is_custom): ?>
            <!-- Design file upload (canvas is in the image block above) -->
            <div style="margin-bottom:1.25rem;">
              <div style="font-size:.85rem;font-weight:600;margin-bottom:.75rem;">
                <?= te('shop.product.your_design', 'Твоят дизайн', 'Your design', $lang) ?>
              </div>
              <div style="display:flex;gap:.75rem;align-items:center;flex-wrap:wrap;">
                <button type="button" class="btn btn--outline"
                        onclick="document.getElementById('designFileInput').click()">
                  <?= te('shop.product.upload_design', 'Качи твоя дизайн', 'Upload your design', $lang) ?>
                </button>
                <button type="button" class="btn btn--outline" id="centerBtn"
                        onclick="centerDesign()" style="display:none;">
                  <?= te('shop.product.centre', 'Центрирай', 'Centre', $lang) ?>
                </button>
                <span id="designFileName" style="font-size:.82rem;color:var(--text-muted);"></span>
              </div>
              <input type="file" id="designFileInput" name="design"
                     accept="image/jpeg,image/png,image/webp"
                     style="display:none;"
                     onchange="loadDesignFile(this)">
              <input type="hidden" name="design_position" id="designPositionInput" value="">
            </div>
            <?php endif; ?>

            <button type="submit" id="addToCartBtn" class="btn btn--primary"
                    style="font-size:1rem;padding:.8rem 2rem;"
                    <?= $is_print && !empty($print_sizes) ? 'disabled' : '' ?>>
              <?= te('shop.add_to_cart', 'Добави в количката', 'Add to cart', $lang) ?>
            </button>
            <?php if ($is_print && !empty($print_sizes)): ?>
              <p id="sizeHint" role="alert" style="font-size:.875rem;font-weight:700;color:#b45309;background:#fef3c7;border:2px solid #f59e0b;border-radius:6px;padding:.55rem .85rem;margin-top:.75rem;display:flex;align-items:center;gap:.5rem;">
                <span aria-hidden="true" style="font-size:1.1rem;">⚠</span>
                <?= te('shop.product.pick_size', 'Изберете размер, за да продължите.', 'Select a size to continue.', $lang) ?>
              </p>
            <?php endif; ?>
          </form>

          <?php if ($is_print): ?>
          <script>
          // Canvas pixel tinting
          var _canvas = document.getElementById('mockupCanvas');
          var _ctx    = _canvas ? _canvas.getContext('2d') : null;
          var _origData = null;

          (function(){
            if (_canvas) {
              var img = new Image();
              img.onload = function() {
                _canvas.width  = img.naturalWidth;
                _canvas.height = img.naturalHeight;
                _ctx.drawImage(img, 0, 0);
                _origData = _ctx.getImageData(0, 0, _canvas.width, _canvas.height);
                var first = document.querySelector('.print-swatch');
                if (first) _tintCanvas(first.dataset.colour);
              };
              img.src = <?= json_encode($initial_src) ?>;
            }
            var firstSwatch = document.querySelector('.print-swatch');
            if (firstSwatch) {
              var lbl = document.getElementById('colourLabel');
              if (lbl) lbl.textContent = firstSwatch.dataset.label;
            }
          })();

          function _tintCanvas(hex) {
            if (!_origData || !_ctx) return;
            var r = parseInt(hex.slice(1,3),16), g = parseInt(hex.slice(3,5),16), b = parseInt(hex.slice(5,7),16);
            var nr = r/255, ng = g/255, nb = b/255;
            var out = new ImageData(new Uint8ClampedArray(_origData.data), _origData.width, _origData.height);
            var d = out.data;
            for (var i = 0; i < d.length; i += 4) {
              d[i]   = d[i]   * nr;
              d[i+1] = d[i+1] * ng;
              d[i+2] = d[i+2] * nb;
            }
            _ctx.putImageData(out, 0, 0);
          }

          function selectColour(btn) {
            document.querySelectorAll('.print-swatch').forEach(function(b){ b.classList.remove('active'); });
            btn.classList.add('active');
            document.getElementById('colourInput').value = btn.dataset.colour;
            var lbl = document.getElementById('colourLabel');
            if (lbl) lbl.textContent = btn.dataset.label;
            _tintCanvas(btn.dataset.colour);
          }

          function selectSize(btn) {
            document.querySelectorAll('.print-size-btn').forEach(function(b){ b.classList.remove('active'); });
            btn.classList.add('active');
            document.getElementById('sizeInput').value = btn.dataset.size;
            var cartBtn = document.getElementById('addToCartBtn');
            if (cartBtn) cartBtn.disabled = false;
            var hint = document.getElementById('sizeHint');
            if (hint) hint.style.display = 'none';
            var sizeBtns = document.getElementById('sizeBtns');
            if (sizeBtns) sizeBtns.style.animation = 'none';
          }
          </script>
          <?php if ($is_custom): ?>
          <script>
          (function() {
            var wrap = document.getElementById('designWrap');
            var handle = document.getElementById('designHandle');
            var container = document.getElementById('mockupContainer');
            var ox = 0, oy = 0, ow = 0, oh = 0;

            function savePos() {
              var cw = container.offsetWidth, ch = container.offsetHeight || cw;
              document.getElementById('designPositionInput').value = JSON.stringify({
                x: (ox + wrap.offsetWidth / 2) / cw,
                y: (oy + wrap.offsetHeight / 2) / ch,
                scale: wrap.offsetWidth / cw,
                rotation: 0,
              });
            }

            // Drag to move
            wrap.addEventListener('mousedown', function(e) {
              if (e.target === handle) return;
              e.preventDefault();
              var sx = e.clientX - ox, sy = e.clientY - oy;
              function move(e) { ox = e.clientX - sx; oy = e.clientY - sy; wrap.style.left = ox + 'px'; wrap.style.top = oy + 'px'; savePos(); }
              function up() { document.removeEventListener('mousemove', move); document.removeEventListener('mouseup', up); }
              document.addEventListener('mousemove', move);
              document.addEventListener('mouseup', up);
            });

            // Drag handle to resize
            handle.addEventListener('mousedown', function(e) {
              e.preventDefault(); e.stopPropagation();
              var sx = e.clientX, sw = wrap.offsetWidth, sh = wrap.offsetHeight, aspect = sw / sh;
              function move(e) {
                var nw = Math.max(40, sw + (e.clientX - sx));
                wrap.style.width  = nw + 'px';
                wrap.style.height = (nw / aspect) + 'px';
                savePos();
              }
              function up() { document.removeEventListener('mousemove', move); document.removeEventListener('mouseup', up); }
              document.addEventListener('mousemove', move);
              document.addEventListener('mouseup', up);
            });

            window.centerDesign = function() {
              if (!wrap.offsetWidth) return;
              var cw = container.offsetWidth;
              var ch = container.offsetHeight || cw; // aspect-ratio:1 but abs children collapse height
              var pa = <?= json_encode($print_area) ?>;
              ox = pa.x * cw + (pa.w * cw - wrap.offsetWidth) / 2;
              wrap.style.left = ox + 'px';
              savePos();
            };

            window.loadDesignFile = function(input) {
              var file = input.files[0];
              if (!file) return;
              var span = document.getElementById('designFileName');
              if (span) span.textContent = file.name;
              var img = document.getElementById('designImg');
              var url = URL.createObjectURL(file);
              img.onload = function() {
                var cw = container.offsetWidth, ch = container.offsetHeight || cw;
                var pa = <?= json_encode($print_area) ?>;
                ow = pa.w * cw * 0.6;
                oh = ow * (img.naturalHeight / img.naturalWidth);
                ox = pa.x * cw + (pa.w * cw - ow) / 2;
                oy = pa.y * ch + (pa.h * ch - oh) / 2;
                wrap.style.width  = ow + 'px';
                wrap.style.height = oh + 'px';
                wrap.style.left   = ox + 'px';
                wrap.style.top    = oy + 'px';
                wrap.style.display = '';
                savePos();
                var cb = document.getElementById('centerBtn');
                if (cb) cb.style.display = '';
              };
              img.src = url;
            };
          })();
          </script>
          <?php endif; ?>
          <?php endif; ?>

        <?php else: ?>
          <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/product-out-of-stock.php'; ?>
        <?php endif; ?>

        <?php
          // A variant's own description (written in the admin under the variant),
          // shown under the cart while that variant is chosen — its own box,
          // headed with the variant's name, so it doesn't read as the shared text.
          $pv_descs = [];
          foreach ($prod_variants as $pv) {
              $d = $lang === 'bg' ? ($pv['description_bg'] ?? '') : (($pv['description_en'] ?? '') ?: ($pv['description_bg'] ?? ''));
              if (trim(strip_tags((string)$d)) !== '') {
                  $pv_descs[(int)$pv['id']] = [
                      'label' => $lang === 'bg' ? $pv['label_bg'] : (($pv['label_en'] ?? '') ?: $pv['label_bg']),
                      'html'  => $d,
                  ];
              }
          }
          $pv_start_id = $default_pv ? (int)$default_pv['id'] : 0;
        ?>
        <?php if ($pv_descs): ?>
          <div id="pvDescs" aria-live="polite">
            <?php foreach ($pv_descs as $pv_id => $pd): ?>
              <section class="pv-desc" id="pvd-<?= $pv_id ?>" aria-labelledby="pvdh-<?= $pv_id ?>"<?= $pv_start_id === $pv_id ? '' : ' hidden' ?>
                       style="border-left:4px solid var(--teal);background:#eef8fa;padding:.9rem 1.1rem;border-radius:0;line-height:1.8;">
                <h2 id="pvdh-<?= $pv_id ?>" style="font-size:1rem;margin:0 0 .35rem;line-height:1.35;color:#025e70;">
                  <?= te('shop.variant_about', 'За „{name}“', 'About “{name}”', $lang, ['name' => $pd['label']]) ?>
                </h2>
                <div><?= $pd['html'] ?></div>
              </section>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <?php if ($desc): ?>
          <div style="line-height:1.8;color:var(--text-muted);"
               data-cms-field="description"
               data-cms-section="product"
               data-cms-type="richtext"
               data-cms-bg="<?= h($p['description_bg'] ?? '') ?>"
               data-cms-en="<?= h($p['description_en'] ?? '') ?>"
               data-cms-id="<?= $p['id'] ?>"><?= $desc ?></div>
        <?php endif; ?>
      </div>

    </div>
  </div>
</section>

<?php if (!empty($size_guide)): ?>
<!-- Size guide modal -->
<div id="sizeGuideOverlay" onclick="closeSizeGuide()" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:9000;align-items:center;justify-content:center;">
  <div onclick="event.stopPropagation()" style="background:#fff;border-radius:12px;padding:1.25rem;max-width:720px;width:calc(100vw - 2rem);max-height:90vh;overflow-y:auto;position:relative;">
    <button type="button" onclick="closeSizeGuide()" aria-label="<?= h(t_or('common.close', 'Затвори', 'Close', $lang)) ?>" style="position:absolute;top:.75rem;right:.75rem;background:none;border:none;font-size:1.4rem;cursor:pointer;line-height:1;color:var(--text-muted);min-width:44px;min-height:44px;"><span aria-hidden="true">✕</span></button>
    <h3 style="margin:0 0 1rem;font-size:1rem;"><?= te('shop.product.size_guide', 'Таблица с размери', 'Size guide', $lang) ?></h3>
    <img src="/assets/images/products/<?= h($size_guide) ?>" alt="Size guide" style="width:100%;height:auto;border-radius:6px;display:block;">
  </div>
</div>
<script>
function openSizeGuide()  { document.getElementById('sizeGuideOverlay').style.display = 'flex'; }
function closeSizeGuide() { document.getElementById('sizeGuideOverlay').style.display = 'none'; }
document.addEventListener('keydown', function(e) { if (e.key === 'Escape') closeSizeGuide(); });
</script>
<?php endif; ?>

<?php if ($is_variant && !empty($prod_variants)): ?>
<script>
var _pvData = <?= json_encode(
  array_map(fn($pv) => [
    'id'     => (int)$pv['id'],
    'image'  => $pv['image'] ? '/assets/images/products/' . $pv['image'] : '',
    'images' => array_map(fn($f) => '/assets/images/products/' . $f, variant_gallery($pv)),
    'stock'  => (int)$pv['stock'],
    'slug'   => variant_link_slug($pv),
    // In stock, or sold out on a product that takes pre-orders.
    'buyable'  => (int)$pv['stock'] > 0 || $p_preorder_on,
    'preorder' => (int)$pv['stock'] <= 0 && $p_preorder_on,
  ], $prod_variants)
, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

var _galleryImgs = [];
var _galleryIdx  = 0;

// Swap only the main image to gallery photo i (wraps around)
function galleryShow(i) {
  if (!_galleryImgs.length) return;
  _galleryIdx = (i + _galleryImgs.length) % _galleryImgs.length;
  var img = document.getElementById('mockupImg')
         || document.querySelector('.pv-grid .pv-option.active .pv-tile__img img');
  if (img) img.src = _galleryImgs[_galleryIdx];
  document.querySelectorAll('#pvGallery img').forEach(function(t, idx){
    t.classList.toggle('active', idx === _galleryIdx);
  });
}

// Build the thumbnail strip for a variant's photos (hidden if it has <= 1).
// The active thumb tracks the primary photo, which is what the main image shows.
function renderGallery(vid) {
  var pv = _pvData.find(function(v){ return v.id === vid; });
  _galleryImgs = (pv && pv.images && pv.images.length) ? pv.images.slice()
               : (pv && pv.image ? [pv.image] : []);
  var primaryIdx = pv ? _galleryImgs.indexOf(pv.image) : -1;
  if (primaryIdx < 0) primaryIdx = 0;
  _galleryIdx = primaryIdx;
  var wrap = document.getElementById('pvGallery');
  if (!wrap) return;
  if (_galleryImgs.length <= 1) { wrap.style.display = 'none'; wrap.innerHTML = ''; return; }
  wrap.style.display = '';
  wrap.innerHTML = _galleryImgs.map(function(src, idx){
    return '<img src="' + src + '" class="' + (idx === primaryIdx ? 'active' : '') + '" '
         + 'onclick="galleryShow(' + idx + ')" alt="">';
  }).join('');
}

function selectVariant(vid) {
  var pv = _pvData.find(function(v){ return v.id === vid; });
  if (!pv || !pv.buyable) return;

  var notice = document.getElementById('preorderNotice');
  if (notice) notice.style.display = pv.preorder ? '' : 'none';

  var inp = document.getElementById('variantIdInput');
  if (inp) inp.value = vid;

  var img = document.getElementById('mockupImg');
  if (img && pv.image) img.src = pv.image;

  // .active mirrors the checked radio, for browsers without CSS :has().
  // Grid tiles go back to their main photo (the gallery may have swapped one).
  document.querySelectorAll('.pv-option').forEach(function(el){
    el.classList.remove('active');
    var tv = _pvData.find(function(v){ return 'pvo-' + v.id === el.id; });
    var tImg = el.querySelector('.pv-tile__img img');
    if (tv && tImg && tv.image) tImg.src = tv.image;
  });
  var opt = document.getElementById('pvo-' + vid);
  if (opt) opt.classList.add('active');
  var radio = document.getElementById('pvr-' + vid);
  if (radio && !radio.checked) radio.checked = true;

  // The chosen variant's own description (if it has one)
  document.querySelectorAll('#pvDescs .pv-desc').forEach(function(el){
    el.hidden = el.id !== 'pvd-' + vid;
  });

  // The address becomes this variant's link, so it can be copied or shared
  if (pv.slug && window.history && history.replaceState) {
    try {
      var u = new URL(window.location.href);
      u.searchParams.set('v', pv.slug);
      history.replaceState(history.state, '', u.toString());
    } catch (e) {}
  }

  renderGallery(vid);
}

// Mobile: swipe the main image left/right through the selected variant's photos
(function () {
  var c = document.getElementById('mockupContainer');
  if (!c) return;
  var x0 = null;
  c.addEventListener('touchstart', function(e){ x0 = e.touches[0].clientX; }, { passive: true });
  c.addEventListener('touchend', function(e){
    if (x0 === null) return;
    var dx = e.changedTouches[0].clientX - x0; x0 = null;
    if (Math.abs(dx) < 40) return;
    galleryShow(_galleryIdx + (dx < 0 ? 1 : -1));
  }, { passive: true });
})();

renderGallery(<?= (int)($default_pv ?? $prod_variants[0])['id'] ?>);

</script>
<?php endif; ?>

<?php
    $slug    = $p['slug'];
    $reviews = $approved_reviews;   // already fetched above for the schema
    if ($reviews_on) require $_SERVER['DOCUMENT_ROOT'] . '/templates/product-reviews.php';
    require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php';
    exit;
}

// ── LISTING ───────────────────────────────────────────────────────────────────
$page_title      = $lang === 'bg' ? 'Магазин' : 'Shop';
$page_head_extra = '<style>@media(max-width:640px){.product-detail-grid{grid-template-columns:1fr!important;gap:1.5rem!important;}}</style>';
// Search-engine description; a site can reword it in strings.site.json ({name} = the organisation).
$page_description = t_or('shop.page_description', 'Подкрепете {name} с покупка от нашия магазин.', 'Support {name} with a purchase from our shop.',
    $lang, ['name' => $lang === 'bg' ? SITE_NAME_BG : SITE_NAME_EN]);

$pages = load_json(CONTENT_PATH . '/pages.json');

// The donation form lives on its own page; the shop points donors there.
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/donation.php';
$_donations_on = feature_enabled('donations');
$_donation_url = donation_path('form', $lang);
$_dp           = donation_page_content($pages, $lang);

$products = $pdo->query('SELECT * FROM products WHERE active=1 ORDER BY sort_order, id')->fetchAll();

// Variant products keep their own image/stock empty — borrow them from their
// active variants, and note which have exactly one variant (those get a plain
// "Add to cart" instead of "Choose variant"). Same data the homepage cards use.
$_variant_support = product_variant_support_data($pdo, $products);
$variant_images   = $_variant_support['images'];
$variant_stock    = $_variant_support['stock'];
$variant_single   = $_variant_support['single'];
// Products set to „Показвай всеки вариант като отделна карта“ get one card per variant.
$products         = product_cards_expand($pdo, $products);

$flash    = flash_get();
require $_SERVER['DOCUMENT_ROOT'] . '/templates/header.php';
?>

<?php
// Editable on the page (inline CMS). The defaults don't mention donating
// unless the site takes donations (Админ → Модули).
$_shop_hero = [
    'title' => ($pages['shop']['hero_title_' . $lang] ?? '') ?: ($_donations_on
        ? ($lang === 'bg' ? 'Пазарувай и подкрепи' : 'Shop & Support')
        : ($lang === 'bg' ? 'Магазин' : 'Shop')),
    'text'  => ($pages['shop']['hero_text_' . $lang] ?? '') ?: t_or('shop.hero.text', 'Всяка покупка подкрепя каузата ни.', 'Every purchase supports our cause.', $lang),
];
// A site may bring its own designed header (includes/site-extensions.php or its
// theme: 'shop_header'). If that file is missing or fails, the plain one shows.
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/site_extensions.php';   // also for a site that kept an older config.php
$_shop_header_file = site_shop_header_file();
$_shop_header_done = $_shop_header_file !== null && site_extension_render($_shop_header_file, [
    'lang' => $lang, 'pages' => $pages, 'shop_hero' => $_shop_hero, 'donations_on' => $_donations_on,
    // The optional „Дари сега“ button (Организация → Страница на магазина): true when it is switched on.
    // The header prints it with shop_donate_button($lang, <its class>, <its style>).
    'shop_donate_on' => shop_donate_button_on(),
]);
?>
<?php if (!$_shop_header_done): ?>
<!-- Hero -->
<section class="section section--grey page-hero" style="padding-top:3rem;padding-bottom:1.5rem;">
  <div class="container">
    <h1 style="margin:0;" data-cms-field="hero_title" data-cms-section="shop" data-cms-type="text"
        data-cms-bg="<?= h($pages['shop']['hero_title_bg'] ?? '') ?>"
        data-cms-en="<?= h($pages['shop']['hero_title_en'] ?? '') ?>"><?= h($_shop_hero['title']) ?></h1>
    <p class="lead" style="margin-top:1rem;max-width:640px;"
       data-cms-field="hero_text" data-cms-section="shop" data-cms-type="text"
       data-cms-bg="<?= h($pages['shop']['hero_text_bg'] ?? '') ?>"
       data-cms-en="<?= h($pages['shop']['hero_text_en'] ?? '') ?>"><?= h($_shop_hero['text']) ?></p>
    <?php if (($_shop_donate = shop_donate_button($lang)) !== ''): ?>
    <div style="margin-top:1.5rem;"><?= $_shop_donate ?></div>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php foreach ($flash as $f): ?>
<div class="container" style="margin-top:1.5rem;">
  <div role="<?= $f['type'] === 'success' ? 'status' : 'alert' ?>" style="padding:.9rem 1.25rem;border-radius:6px;
    <?= $f['type'] === 'success' ? 'background:#e6f4ea;border:1px solid #a8d5b0;color:#2d6a35;' : 'background:#fdf0ef;border:1px solid #f0c4c0;color:#c0392b;' ?>">
    <?= h($f['message']) ?>
  </div>
</div>
<?php endforeach; ?>

<!-- ── SECTION A: Products ─────────────────────────────────────────────────── -->
<section class="section">
  <div class="container">
    <div class="section-header" style="margin-bottom:2rem;">
      <span class="section-label"><?= te('shop.products.label', 'Продукти', 'Products', $lang) ?></span>
      <h2><?= te('shop.products.heading', 'Нашите продукти', 'Our products', $lang) ?></h2>
    </div>

    <?php if (empty($products)): ?>
      <p style="color:var(--text-muted);text-align:center;padding:3rem 0;">
        <?= te('shop.products.empty', 'Скоро ще добавим продукти.', 'Products coming soon.', $lang) ?>
      </p>
    <?php else: ?>
    <div class="grid grid--3" style="gap:2rem;align-items:stretch;">
      <?php $card_removable = true; $card_redirect = 'shop'; ?>
      <?php foreach ($products as $p): ?>
        <?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/product-card.php'; ?>
      <?php endforeach; ?>
    </div>
    <?php if (admin_logged_in()): ?>
    <a href="/admin/product-edit.php?new=1" class="om-add-btn" style="display:none">+ Add product</a>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

<!-- ── SECTION B: Donations ───────────────────────────────────────────────── -->
<?php if ($_donations_on): ?>
<?php /* Kept as #donation: sites have saved links to /magazin/#donation and
         /en/shop/#donation. Those go on to the donation page (script below);
         without JavaScript this block's button does the same. */ ?>
<section id="donation" class="section section--teal" style="margin-top:3rem;">
  <script>if (location.hash === '#donation') location.replace(<?= json_encode($_donation_url) ?>);</script>
  <div class="container">
    <div style="max-width:640px;margin:0 auto;text-align:center;">
      <span class="section-label">
        <?= te('donation.label', 'Дарение', 'Donation', $lang) ?>
      </span>
      <h2 style="margin-bottom:1rem;"
          data-cms-field="title"
          data-cms-section="donation"
          data-cms-type="text"
          data-cms-bg="<?= h($pages['donation']['title'] ?? '') ?>"
          data-cms-en="<?= h($pages['donation']['title_en'] ?? '') ?>">
        <?= h($_dp['title']) ?>
      </h2>
      <div style="color:rgba(255,255,255,.85);margin-bottom:2rem;"
           data-cms-field="donation_text"
           data-cms-section="shop"
           data-cms-type="richtext"
           data-cms-bg="<?= h($pages['shop']['donation_text_bg'] ?? '') ?>"
           data-cms-en="<?= h($pages['shop']['donation_text_en'] ?? '') ?>">
        <?= $_dp['intro_html'] ?>
      </div>
      <a href="<?= h($_donation_url) ?>" class="btn btn--primary" style="min-width:12rem;justify-content:center;">
        <?= te('donation.submit', 'Дари сега', 'Donate now', $lang) ?>
      </a>
    </div>
  </div>
</section>
<?php endif; ?>

<?php require $_SERVER['DOCUMENT_ROOT'] . '/templates/footer.php'; ?>
