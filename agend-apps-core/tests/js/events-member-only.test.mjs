/**
 * A members-only event reaches a viewer who is not an entitled member as a
 * teaser, and the gateway refuses a teaser's tickets. The widget says who the
 * event is for instead of offering a registration that ends in "No tickets
 * are available". Run with node --test on this file.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const source = readFileSync(new URL('../../assets/js/events-catalogue.js', import.meta.url), 'utf8');
const purifier = readFileSync(new URL('../../assets/js/vendor/purify.min.js', import.meta.url), 'utf8');
const markup = JSON.parse(readFileSync(new URL('../fixtures/events-catalogue-render.json', import.meta.url), 'utf8')).defaults;

const SLUG = 'members-night';
const base = {
  id: 'event-1',
  slug: SLUG,
  name: 'Members Night',
  member_only: true,
  start_date: '2027-02-26T07:00:00Z',
  end_date: '2027-02-26T10:00:00Z',
  timezone: 'Australia/Melbourne',
};
const teaser = {
  ...base,
  description: null,
  capacity: null,
  teaser: { access: 'member_only', event_url: 'https://app.example.test/events/members-night' },
};
const memberEvent = { ...base, description: '<p>Drinks and canapés.</p>', viewer_price_group: 'member' };
const tickets = [{ ticket: { id: 't1', name: 'General Admission', price: 0 }, pricingTiers: [] }];

async function boot({ detail, page = {}, cfgExtra = {}, url = 'https://site.example/events/', deepLink = SLUG, list = [detail], storage = null }) {
  const dom = new JSDOM('<!doctype html><body></body>', { url, runScripts: 'outside-only' });
  const { window } = dom;
  window.document.body.innerHTML = markup;
  const root = window.document.querySelector('.agend-events-catalogue');
  const cfg = JSON.parse(root.getAttribute('data-agend-events-config'));
  root.setAttribute('data-agend-events-config', JSON.stringify({ ...cfg, deepLink, loginUrl: 'https://site.example/wp-login.php', ...cfgExtra }));
  window.agendApps = { restUrl: 'https://site.example/wp-json/agend-apps/v1/', ...page };
  if (storage) {
    window.sessionStorage.setItem('agend_event_checkout_selection', JSON.stringify(storage));
  }
  const requests = [];
  window.fetch = (requestUrl) => {
    const path = new URL(requestUrl).pathname;
    requests.push(path);
    let body = { success: true, data: [] };
    if (path.endsWith('/events/' + SLUG)) {
      body = { success: true, data: detail };
    } else if (path.endsWith('/events/' + SLUG + '/tickets')) {
      body = { success: true, data: tickets };
    } else if (path.endsWith('/events')) {
      body = { success: true, data: list, pagination: { page: 1, total_pages: 1, total: list.length } };
    }
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });
  };
  window.eval(purifier);
  window.eval(source);
  await settle(window);
  return { window, root, requests };
}

async function settle(window) {
  for (let i = 0; i < 10; i += 1) {
    await new Promise((resolve) => window.setTimeout(resolve, 0));
  }
}

function ticketRequests(requests) {
  return requests.filter((path) => path.endsWith('/tickets'));
}

test('should offer sign-in instead of registration when a signed-out visitor opens a members-only event', async () => {
  const { window, root, requests } = await boot({ detail: teaser, page: { signedIn: false, memberAuthMode: 'wordpress' } });
  try {
    const panel = root.querySelector('.agend-ev-detail__panel--register');
    assert.match(panel.textContent, /This event is for members\. Sign in to see the full details and register\./);
    const link = panel.querySelector('a.agend-ev-members-only__cta');
    assert.equal(link.textContent, 'Sign in to register');
    const href = new URL(link.href);
    assert.equal(href.origin + href.pathname, 'https://site.example/wp-login.php');
    assert.equal(href.searchParams.get('redirect_to'), window.location.href);
    assert.equal(root.querySelector('.agend-ev-detail__cta[data-agend-event-slug]'), null);
    assert.equal(root.querySelector('.agend-ev-detail__panel--tickets'), null);
    assert.deepEqual(ticketRequests(requests), []);
    assert.equal(root.querySelector('.agend-ev-detail__hero .agend-ev-pill--members').textContent, 'Members only');
    assert.equal(panel.querySelector('a.agend-ev-detail__calendar').getAttribute('href'), 'https://site.example/wp-json/agend-apps/v1/events/' + SLUG + '/ical');
  } finally {
    window.close();
  }
});

test('should say no membership was found when a signed-in non-member opens a members-only event', async () => {
  const { window, root, requests } = await boot({ detail: teaser, page: { signedIn: true, memberAuthMode: 'wordpress' } });
  try {
    const panel = root.querySelector('.agend-ev-detail__panel--register');
    assert.match(panel.textContent, /We couldn’t find a current membership for your account, so registration isn’t available\./);
    assert.equal(panel.querySelector('a.agend-ev-members-only__cta'), null);
    assert.deepEqual(ticketRequests(requests), []);
  } finally {
    window.close();
  }
});

test('should treat a WordPress login without a member session as signed out in credentials mode', async () => {
  const { window, root } = await boot({
    detail: teaser,
    page: { signedIn: true, loggedIn: false, memberAuthMode: 'credentials' },
    cfgExtra: { checkoutSignInUrl: 'https://site.example/member-sign-in/' },
  });
  try {
    const link = root.querySelector('a.agend-ev-members-only__cta');
    assert.equal(link.href, 'https://site.example/member-sign-in/?agend_event_signin=1');
    link.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    const saved = JSON.parse(window.sessionStorage.getItem('agend_event_checkout_selection'));
    assert.equal(new URL(saved.target).searchParams.get('agend_resume_booking'), SLUG);
  } finally {
    window.close();
  }
});

test('should show the members-only notice instead of "No tickets" when registration is resumed for a teaser', async () => {
  const url = 'https://site.example/events/?agend_resume_booking=' + SLUG;
  const { window, root, requests } = await boot({
    detail: teaser,
    url,
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    storage: { target: url, expires: Date.now() + 60000, quantities: {} },
  });
  try {
    const reg = root.querySelector('.agend-ev-reg');
    assert.ok(reg, 'the resumed booking opens the registration view');
    assert.match(reg.textContent, /We couldn’t find a current membership for your account/);
    assert.doesNotMatch(reg.textContent, /No tickets are available for this event\./);
    assert.equal(reg.querySelector('.agend-ev-reg__form'), null);
    assert.deepEqual(ticketRequests(requests), []);
  } finally {
    window.close();
  }
});

test('should keep registration and tickets for an entitled member of a members-only event', async () => {
  const { window, root, requests } = await boot({ detail: memberEvent, page: { signedIn: true, memberAuthMode: 'wordpress' } });
  try {
    const button = root.querySelector('.agend-ev-detail__cta[data-agend-event-slug]');
    assert.equal(button.textContent, 'Register Now');
    assert.equal(root.querySelector('.agend-ev-members-only'), null);
    assert.deepEqual(ticketRequests(requests), ['/wp-json/agend-apps/v1/events/' + SLUG + '/tickets']);
  } finally {
    window.close();
  }
});

test('should mark a members-only event card in the catalogue', async () => {
  const { window, root } = await boot({ detail: teaser, deepLink: '', list: [teaser, { ...base, slug: 'open-day', name: 'Open Day', member_only: false }] });
  try {
    const cards = Array.from(root.querySelectorAll('.agend-ev-card'));
    assert.equal(cards.length, 2);
    assert.equal(cards[0].querySelector('.agend-ev-pill--members').textContent, 'Members only');
    assert.equal(cards[1].querySelector('.agend-ev-pill--members'), null);
  } finally {
    window.close();
  }
});
