/**
 * Course member prices in the Courses widget (assets/js/courses-catalogue.js):
 * the card, the detail's Course Pricing panel and the sign-in gate show the
 * member price beside the course price, and mark the signed-in member's own
 * price (`viewer_price`, sent only with their bearer) as theirs.
 *
 * Run with: node --test agend-apps-core/tests/js/courses-member-price.test.mjs
 *
 * The widget is booted from its recorded server markup (the catalogue grid,
 * or the course detail deep link) with the course requests answered by a stub.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const source = readFileSync(new URL('../../assets/js/courses-catalogue.js', import.meta.url), 'utf8');
const fixtures = JSON.parse(readFileSync(new URL('../fixtures/courses-catalogue-render.json', import.meta.url), 'utf8'));

const PLAIN = {
  id: 'c0ffee00-0000-4000-8000-000000000001',
  slug: 'first-aid-basics',
  title: 'First Aid Basics',
  is_free: false,
  base_price: 120,
  member_price: null,
  member_pricing: 'none',
  lessons_count: 4,
};
const FREE_FOR_MEMBERS = { ...PLAIN, base_price: 89, member_price: 0, member_pricing: 'free' };
const DISCOUNTED = { ...PLAIN, base_price: 120, member_price: 60, member_pricing: 'discounted' };

function boot({ markup, course, list, page = {}, config = {} }) {
  const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://site.example/courses/', runScripts: 'outside-only' });
  const { window } = dom;
  window.document.body.innerHTML = fixtures[markup];
  const root = window.document.querySelector('.agend-courses-catalogue');
  const cfg = JSON.parse(root.getAttribute('data-agend-courses-config'));
  const deepLink = markup === 'deeplink_dedicated' ? { deepLink: course.slug } : {};
  root.setAttribute('data-agend-courses-config', JSON.stringify({ ...cfg, ...deepLink, cartEnabled: false, ...config }));

  window.fetch = (url) => {
    const body = course && String(url).includes('/lms/courses/' + course.slug)
      ? { success: true, data: course }
      : { success: true, data: list || [], meta: { pagination: { page: 1, limit: 9, total: (list || []).length, total_pages: 1, has_next: false, has_prev: false } } };
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });
  };
  window.agendApps = { restUrl: 'https://site.example/wp-json/agend-apps/v1/', nonce: 'n', ...page };
  window.eval(source);
  return { window, root };
}

async function settle(window) {
  for (let i = 0; i < 10; i += 1) {
    await new Promise((resolve) => window.setTimeout(resolve, 0));
  }
}

function rows(container, rowSelector, labelSelector, valueSelector) {
  return Array.from(container.querySelectorAll(rowSelector)).map((row) => ({
    label: row.querySelector(labelSelector).textContent,
    value: row.querySelector(valueSelector).textContent,
    yours: row.classList.contains('is-yours'),
    other: row.classList.contains('is-other'),
    free: row.querySelector(valueSelector).classList.contains('is-free'),
  }));
}

function detailRows(root) {
  return rows(root.querySelector('.agend-lms-detail__panel--pricing'), '.agend-lms-detail__price-row', '.agend-lms-detail__price-label', '.agend-lms-detail__price-value');
}

function gateRows(root) {
  return rows(root.querySelector('.agend-lms-gate'), '.agend-lms-gate__price', 'span:first-child', '.agend-lms-gate__price-value');
}

function cardRows(root) {
  return rows(root.querySelector('.agend-lms-card'), '.agend-lms-card__price-row', '.agend-lms-card__price-label', '.agend-lms-card__price');
}

async function openGate(window, root) {
  root.querySelector('button.agend-lms-detail__cta[data-agend-course-slug]').click();
  await settle(window);
}

test('should show Free for members beside the course price on the detail panel', async () => {
  const { window, root } = boot({ markup: 'deeplink_dedicated', course: FREE_FOR_MEMBERS });
  await settle(window);

  assert.deepEqual(detailRows(root), [
    { label: 'Members', value: 'Free', yours: false, other: false, free: true },
    { label: 'Non-Members', value: '$89.00', yours: false, other: false, free: false },
  ]);
});

test('should show the discounted member price beside the course price on the detail panel', async () => {
  const { window, root } = boot({ markup: 'deeplink_dedicated', course: DISCOUNTED });
  await settle(window);

  assert.deepEqual(detailRows(root).map((row) => [row.label, row.value]), [['Members', '$60.00'], ['Non-Members', '$120.00']]);
});

test('should show the member price beside the course price on the sign-in gate', async () => {
  const { window, root } = boot({ markup: 'deeplink_dedicated', course: FREE_FOR_MEMBERS, page: { signedIn: false } });
  await settle(window);
  await openGate(window, root);

  assert.deepEqual(gateRows(root).map((row) => [row.label, row.value, row.free]), [['Members', 'Free', true], ['Non-Members', '$89.00', false]]);
});

test('should show a member-priced course card with a row per price', async () => {
  const { window, root } = boot({ markup: 'defaults', list: [FREE_FOR_MEMBERS] });
  await settle(window);

  assert.deepEqual(cardRows(root).map((row) => [row.label, row.value, row.free]), [['Members', 'Free', true], ['Non-Members', '$89.00', false]]);
});

test('should render a course without a member price exactly as before', async () => {
  const grid = boot({ markup: 'defaults', list: [PLAIN] });
  await settle(grid.window);
  const footer = grid.root.querySelector('.agend-lms-card__footer');
  assert.equal(footer.querySelector('.agend-lms-card__prices'), null);
  assert.equal(footer.querySelector('span.agend-lms-card__price').outerHTML, '<span class="agend-lms-card__price">$120.00</span>');

  const detail = boot({ markup: 'deeplink_dedicated', course: PLAIN, page: { signedIn: false } });
  await settle(detail.window);
  const panel = detail.root.querySelector('.agend-lms-detail__panel--pricing');
  assert.equal(panel.querySelectorAll('.agend-lms-detail__price-row').length, 1);
  assert.equal(
    panel.querySelector('.agend-lms-detail__price-row').outerHTML,
    '<div class="agend-lms-detail__price-row"><span class="agend-lms-detail__price-label">Price</span><span class="agend-lms-detail__price-value">$120.00</span></div>',
  );

  await openGate(detail.window, detail.root);
  assert.equal(
    detail.root.querySelector('.agend-lms-gate__price').outerHTML,
    '<div class="agend-lms-gate__price"><span>Price</span><span class="agend-lms-gate__price-value">$120.00</span></div>',
  );
});

test('should mark no row as the viewer\'s when the course carries no viewer price', async () => {
  const { window, root } = boot({ markup: 'deeplink_dedicated', course: DISCOUNTED, page: { signedIn: true } });
  await settle(window);

  assert.equal(detailRows(root).some((row) => row.yours || row.other), false);
});

test('should mark the member row as the viewer\'s when their price is the member price', async () => {
  const { window, root } = boot({ markup: 'deeplink_dedicated', course: { ...FREE_FOR_MEMBERS, viewer_price: 0 }, page: { signedIn: true } });
  await settle(window);

  assert.deepEqual(detailRows(root).map((row) => [row.label, row.yours, row.other]), [['Members', true, false], ['Non-Members', false, true]]);
});

test('should mark the non-member row as the viewer\'s when a signed-in non-member pays the course price', async () => {
  const { window, root } = boot({ markup: 'defaults', list: [{ ...DISCOUNTED, viewer_price: 120 }], page: { signedIn: true } });
  await settle(window);

  assert.deepEqual(cardRows(root).map((row) => [row.label, row.yours]), [['Members', false], ['Non-Members', true]]);
});

test('should add a Your price row when the viewer pays a membership tier price', async () => {
  const { window, root } = boot({ markup: 'deeplink_dedicated', course: { ...DISCOUNTED, viewer_price: 30 }, page: { signedIn: true } });
  await settle(window);

  assert.deepEqual(detailRows(root).map((row) => [row.label, row.value, row.yours]), [
    ['Members', '$60.00', false],
    ['Non-Members', '$120.00', false],
    ['Your price', '$30.00', true],
  ]);
});

test('should add a Your price row to a course without a member price when the viewer pays a tier price', async () => {
  const { window, root } = boot({ markup: 'defaults', list: [{ ...PLAIN, viewer_price: 0 }], page: { signedIn: true } });
  await settle(window);

  assert.deepEqual(cardRows(root).map((row) => [row.label, row.value, row.yours]), [['Price', '$120.00', false], ['Your price', 'Free', true]]);
});

test('should keep a single price unmarked when the viewer pays the course price', async () => {
  const { window, root } = boot({ markup: 'deeplink_dedicated', course: { ...PLAIN, viewer_price: 120 }, page: { signedIn: true } });
  await settle(window);

  assert.deepEqual(detailRows(root), [{ label: 'Price', value: '$120.00', yours: false, other: false, free: false }]);
});

test('should use the site\'s own label for the non-member price, as text', async () => {
  const { window, root } = boot({
    markup: 'deeplink_dedicated',
    course: DISCOUNTED,
    page: { pricingLabels: { nonMember: '<img src=x onerror=alert(1)>' } },
  });
  await settle(window);

  const label = root.querySelectorAll('.agend-lms-detail__price-label')[1];
  assert.equal(label.textContent, '<img src=x onerror=alert(1)>');
  assert.equal(label.querySelector('img'), null);
});
