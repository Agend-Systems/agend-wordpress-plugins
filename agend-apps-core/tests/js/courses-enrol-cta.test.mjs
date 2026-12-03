/**
 * Courses detail enrol button (assets/js/courses-catalogue.js): a member who
 * is signed in to WordPress is offered enrolment in place in every member
 * sign-in mode, not sent round the sign-in gate. `window.agendApps.loggedIn`
 * is true only in `credentials` mode; `signedIn` is true whenever a WordPress
 * user is signed in.
 *
 * Run with: node --test agend-apps-core/tests/js/courses-enrol-cta.test.mjs
 *
 * The widget is booted from its recorded server markup (the course detail deep
 * link on the dedicated page) with the config overridden per test, and the
 * course detail request answered by a stub.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const source = readFileSync(new URL('../../assets/js/courses-catalogue.js', import.meta.url), 'utf8');
const markup = JSON.parse(readFileSync(new URL('../fixtures/courses-catalogue-render.json', import.meta.url), 'utf8')).deeplink_dedicated;

const COURSE = {
  id: 'c0ffee00-0000-4000-8000-000000000001',
  slug: 'first-aid-basics',
  title: 'First Aid Basics',
  is_free: false,
  base_price: 120,
  lessons_count: 4,
};
const COURSE_LINK = 'https://api.agend.com.au/sso/example-org/lms-course/__AGEND_COURSE_SLUG__';

function boot({ page, config }) {
  const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://site.example/courses/', runScripts: 'outside-only' });
  const { window } = dom;
  window.document.body.innerHTML = markup;
  const root = window.document.querySelector('.agend-courses-catalogue');
  const cfg = JSON.parse(root.getAttribute('data-agend-courses-config'));
  root.setAttribute('data-agend-courses-config', JSON.stringify({ ...cfg, deepLink: COURSE.slug, ...config }));

  const requests = [];
  window.fetch = (url, init) => {
    requests.push({ url: String(url), method: (init && init.method) || 'GET' });
    const body = String(url).includes('/lms/courses/' + COURSE.slug)
      ? { success: true, data: COURSE }
      : { success: true, data: [], meta: { pagination: { page: 1, limit: 9, total: 0, total_pages: 0, has_next: false, has_prev: false } } };
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });
  };
  window.agendApps = { restUrl: 'https://site.example/wp-json/agend-apps/v1/', nonce: 'n', ...page };
  window.eval(source);
  return { window, root, requests };
}

async function settle(window) {
  for (let i = 0; i < 10; i += 1) {
    await new Promise((resolve) => window.setTimeout(resolve, 0));
  }
}

function pricingPanel(root) {
  return root.querySelector('.agend-lms-detail__panel--pricing');
}

test('should link a signed-in member to the course in Learn when WordPress is the identity provider and there is no cart', async () => {
  const { window, root } = boot({
    page: { signedIn: true, loggedIn: false, memberAuthMode: 'wordpress' },
    config: { cartEnabled: false, memberCourseUrl: COURSE_LINK },
  });
  await settle(window);

  const cta = pricingPanel(root).querySelector('a.agend-lms-detail__cta');
  assert.equal(cta.textContent, 'Enrol Now');
  assert.equal(cta.getAttribute('href'), 'https://api.agend.com.au/sso/example-org/lms-course/first-aid-basics');
  assert.equal(pricingPanel(root).textContent.includes('Sign in to enrol'), false);
});

test('should offer Add to Cart to a signed-in member when WordPress is the identity provider and the shop cart is on', async () => {
  const { window, root } = boot({
    page: { signedIn: true, loggedIn: false, memberAuthMode: 'wordpress' },
    config: { cartEnabled: true, memberCourseUrl: COURSE_LINK },
  });
  await settle(window);

  const button = pricingPanel(root).querySelector('button.agend-lms-detail__cta');
  assert.equal(button.textContent, 'Add to Cart');
  assert.equal(pricingPanel(root).querySelector('a.agend-lms-detail__cta'), null);
});

test('should not offer the sign-in gate button to a signed-in member when WordPress is the identity provider', async () => {
  const { window, root } = boot({
    page: { signedIn: true, loggedIn: false, memberAuthMode: 'wordpress' },
    config: { cartEnabled: false, memberCourseUrl: COURSE_LINK },
  });
  await settle(window);

  assert.equal(root.querySelector('.agend-lms-gate'), null);
  assert.equal(root.querySelector('button.agend-lms-detail__cta[data-agend-course-slug]'), null);
});

test('should keep the sign-in gate for a signed-out visitor', async () => {
  const { window, root } = boot({
    page: { signedIn: false, loggedIn: false, memberAuthMode: 'wordpress' },
    config: { cartEnabled: false, memberCourseUrl: COURSE_LINK },
  });
  await settle(window);

  const cta = pricingPanel(root).querySelector('button.agend-lms-detail__cta');
  assert.equal(cta.getAttribute('data-agend-course-slug'), COURSE.slug);
  cta.click();

  const gate = root.querySelector('.agend-lms-gate a.agend-lms-gate__cta');
  assert.equal(gate.textContent, 'Sign in to enrol');
  assert.ok(gate.getAttribute('href').startsWith('/wp-login.php?redirect_to='));
});

test('should add the course to the cart from the server-rendered Add to Cart button', async () => {
  const dom = new JSDOM(
    '<!doctype html><body><div class="agend-courses-catalogue agend-courses-catalogue--ssr"><div class="agend-lms-detail__panel">'
      + '<button type="button" class="agend-lms-detail__cta" data-agend-course-cart="' + COURSE.id + '">Add to Cart</button>'
      + '</div></div></body>',
    { url: 'https://site.example/courses/course/first-aid-basics/', runScripts: 'outside-only' },
  );
  const { window } = dom;
  const posts = [];
  window.fetch = (url, init) => {
    posts.push({ url: String(url), method: init && init.method, body: init && init.body });
    return Promise.resolve({ status: 200, json: () => Promise.resolve({ data: {} }) });
  };
  window.agendApps = { restUrl: 'https://site.example/wp-json/agend-apps/v1/', nonce: 'n', signedIn: true, loggedIn: false };
  window.eval(source);
  await settle(window);

  const button = window.document.querySelector('[data-agend-course-cart]');
  button.click();
  await settle(window);

  const add = posts.find((p) => p.method === 'POST' && p.url.endsWith('/cart/items'));
  assert.ok(add);
  assert.deepEqual(JSON.parse(add.body), { productType: 'courses', productId: COURSE.id, quantity: 1 });
  assert.equal(button.textContent, 'Added to Cart ✓');
});

test('should keep the portal hand-off for a signed-in member in credentials mode without a cart', async () => {
  const { window, root, requests } = boot({
    page: { signedIn: true, loggedIn: true, memberAuthMode: 'credentials' },
    config: { cartEnabled: false, memberCourseUrl: '' },
  });
  await settle(window);

  const button = pricingPanel(root).querySelector('button.agend-lms-detail__cta');
  assert.equal(button.textContent, 'Enrol Now');
  button.click();
  await settle(window);

  assert.ok(requests.some((r) => r.method === 'POST' && r.url.endsWith('/auth/portal-handoff')));
});
