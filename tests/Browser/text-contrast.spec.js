// @ts-check
/**
 * No unreadable text on public pages: every visible piece of text, BG and EN,
 * must stand out from what is really behind it.
 *
 * This is the check that catches "white on white": a block of white text (the
 * teal donation section) with a light box inside it that sets its own
 * background but not its own text colour. That shipped twice on the donation
 * form — once for its headings, once for the „Даряваш за:“ campaign note — and
 * reading the CSS doesn't catch it, because the colour comes from three levels up.
 *
 * The bar is 2.5:1, under WCAG AA (4.5:1). AA is the target, but the default
 * teal is 4.2:1 against white and the footer's faded text about 3:1 — a theme
 * colour choice, not a bug in one block — so AA here would fail every page.
 * 2.5:1 still stops what this exists for: white on a light box is about 1.1:1.
 * Raise MIN_RATIO when the theme reaches AA.
 *
 * Text drawn over a photo or a gradient is skipped: its background can't be
 * known from styles. Public pages only, nothing is written. A page that 404s
 * belongs to a module this site has switched off and is skipped.
 */
const { test, expect } = require('@playwright/test');

const MIN_RATIO = 2.5;

const PAGES = [
  '/', '/za-nas/', '/proekti/', '/novini/', '/kontakti/', '/kak-da-pomogna/', '/magazin/', '/donation/',
  '/kampanii/', '/usloviya/', '/cart/',
  '/en/', '/en/about/', '/en/projects/', '/en/news/', '/en/contacts/', '/en/how-to-help/', '/en/shop/',
  '/en/donation/', '/en/campaigns/', '/en/terms/', '/en/cart/',
];

/**
 * Runs in the page. Returns the text elements whose contrast is under `min`.
 * @param {number} min
 * @returns {{where: string, text: string, fg: string, bg: string, ratio: number, need: number}[]}
 */
function findLowContrast(min) {
  /** @param {string} c */
  const parse = c => {
    const m = c.match(/rgba?\(([^)]+)\)/);
    if (!m) return null;
    const p = m[1].split(/[\s,/]+/).filter(Boolean).map(Number);
    return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
  };
  /** Paint `top` over the opaque `under`. */
  const over = (top, under) => ({
    r: top.r * top.a + under.r * (1 - top.a),
    g: top.g * top.a + under.g * (1 - top.a),
    b: top.b * top.a + under.b * (1 - top.a),
    a: 1,
  });
  const lum = c => {
    const ch = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; };
    return 0.2126 * ch(c.r) + 0.7152 * ch(c.g) + 0.0722 * ch(c.b);
  };
  const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  const css = c => `rgb(${Math.round(c.r)},${Math.round(c.g)},${Math.round(c.b)})`;

  /** The opaque colour behind `el`, or null when a photo/gradient is in the way. */
  const background = el => {
    const layers = [];
    for (let n = el; n; n = n.parentElement) {
      const s = getComputedStyle(n);
      if (s.backgroundImage && s.backgroundImage !== 'none') return null;
      const c = parse(s.backgroundColor);
      if (c && c.a > 0) { layers.push(c); if (c.a >= 1) break; }
    }
    let bg = { r: 255, g: 255, b: 255, a: 1 };   // the canvas
    for (let i = layers.length - 1; i >= 0; i--) bg = over(layers[i], bg);
    return bg;
  };

  /** Hidden, clipped (screen-reader-only) or not drawn at all. */
  const invisible = el => {
    for (let n = el; n; n = n.parentElement) {
      const s = getComputedStyle(n);
      if (s.display === 'none' || s.visibility === 'hidden' || Number(s.opacity) === 0) return true;
      if (s.clip === 'rect(0px, 0px, 0px, 0px)' || s.clipPath === 'inset(50%)') return true;
    }
    const r = el.getBoundingClientRect();
    return r.width < 2 || r.height < 2;
  };

  const describe = el => {
    const parts = [];
    for (let n = el; n && n !== document.body && parts.length < 3; n = n.parentElement) {
      let p = n.tagName.toLowerCase();
      if (n.id) p += '#' + n.id;
      else if (typeof n.className === 'string' && n.className.trim()) p += '.' + n.className.trim().split(/\s+/).slice(0, 2).join('.');
      parts.unshift(p);
    }
    return parts.join(' > ');
  };

  const seen = new Set();
  const bad = [];
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  for (let t = walker.nextNode(); t; t = walker.nextNode()) {
    const el = t.parentElement;
    if (!el || seen.has(el) || !t.textContent || !t.textContent.trim()) continue;
    seen.add(el);
    if (['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE', 'OPTION'].includes(el.tagName)) continue;
    if (invisible(el)) continue;

    const s = getComputedStyle(el);
    const bg = background(el);
    if (!bg) continue;
    const fgRaw = parse(s.color);
    if (!fgRaw) continue;
    // Text that fades with its own opacity is drawn fainter than its colour says.
    let opacity = 1;
    for (let n = el; n; n = n.parentElement) opacity *= Number(getComputedStyle(n).opacity);
    const fg = over({ ...fgRaw, a: fgRaw.a * opacity }, bg);

    const need = min;
    const got = ratio(fg, bg);
    if (got < need) {
      bad.push({ where: describe(el), text: t.textContent.trim().slice(0, 50), fg: css(fg), bg: css(bg), ratio: Math.round(got * 100) / 100, need });
    }
  }
  return bad;
}

/** @param {import('@playwright/test').Page} page @param {string} path */
async function expectReadable(page, path) {
  const res = await page.goto(path);
  test.skip(res?.status() === 404, `${path} is switched off on this site`);
  expect(res?.status(), `${path} should load`).toBeLessThan(400);
  await page.waitForLoadState('networkidle');
  // Animations would be caught half-faded in.
  await page.addStyleTag({ content: '*,*::before,*::after{transition:none!important;animation:none!important}' });

  const bad = await page.evaluate(findLowContrast, MIN_RATIO);
  const report = bad.slice(0, 10)
    .map(b => `  ${b.ratio}:1 (needs ${b.need}) ${b.fg} on ${b.bg} — "${b.text}" in ${b.where}`)
    .join('\n');
  expect(bad, `${path} has text that is hard or impossible to read:\n${report}\n`).toEqual([]);
}

for (const path of PAGES) {
  test(`text is readable on ${path}`, async ({ page }) => {
    await expectReadable(page, path);
  });
}

// The donation form for a campaign shows an extra note („Даряваш за: …“).
for (const [list, label] of [['/kampanii/', 'BG'], ['/en/campaigns/', 'EN']]) {
  test(`text is readable on the ${label} donation form for a campaign`, async ({ page }) => {
    const res = await page.goto(list);
    test.skip(res?.status() === 404, 'campaigns are switched off on this site');
    const href = await page.locator('a[href*="?campaign="]').first().getAttribute('href', { timeout: 3000 }).catch(() => null);
    test.skip(!href, 'no running campaign to donate to');
    await expectReadable(page, /** @type {string} */ (href));
  });
}
