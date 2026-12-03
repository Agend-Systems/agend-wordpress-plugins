/**
 * A ticket restricted to a group carries `audience: { label, eligible }`. The
 * registration view locks a ticket the viewer is known not to be eligible for,
 * shows a signed-out visitor who it is for and how to sign in, keeps a ticket
 * buyable when eligibility is unknown, and turns the gateway's
 * `audience_restricted` refusal into a message naming the ticket. Run with
 * node --test on this file.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const source = readFileSync(new URL('../../assets/js/events-catalogue.js', import.meta.url), 'utf8');
const purifier = readFileSync(new URL('../../assets/js/vendor/purify.min.js', import.meta.url), 'utf8');
const markup = JSON.parse(readFileSync(new URL('../fixtures/events-catalogue-render.json', import.meta.url), 'utf8')).defaults;

const SLUG = 'clinical-skills-day';
const LABEL = 'People who have confirmed their eligibility for this course';
const FORM_URL = 'https://forms.example.test/eligibility';
const event = {
  id: 'event-1',
  slug: SLUG,
  name: 'Clinical Skills Day',
  member_only: false,
  start_date: '2027-03-12T22:00:00Z',
  end_date: '2027-03-13T06:00:00Z',
  timezone: 'Australia/Brisbane',
};
const memberEvent = { ...event, viewer_price_group: 'member' };
const tier = { tier: { member_price: 120, non_member_price: 180, corporate_price: null }, isActive: true };
const openTicket = { ticket: { id: 't-open', name: 'Observer' }, pricingTiers: [tier], capacityRemaining: 10, audience: null };

function restricted(audience, description = 'Complete the eligibility form at ' + FORM_URL + '. Approval takes two days.') {
  return {
    ticket: { id: 't-course', name: 'Course Place', description },
    pricingTiers: [tier],
    capacityRemaining: 8,
    audience,
  };
}

const refusals = {
  cart: {
    status: 403,
    body: {
      code: 'agend_api_error',
      message: 'This product is restricted.',
      data: { status_code: 403, body: { success: false, error: { code: 'FORBIDDEN', message: 'This product is restricted.', details: { reason: 'audience_restricted' } } } },
    },
  },
  register: {
    status: 403,
    body: {
      code: 'agend_api_error',
      message: 'This ticket is only available to a restricted group.',
      data: { status_code: 403, body: { success: false, error: { code: 'AUDIENCE_RESTRICTED', message: 'This ticket is only available to a restricted group.' } } },
    },
  },
};

async function boot({ detail = event, tickets, page = {}, cfgExtra = {}, posts = {} }) {
  const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://site.example/events/', runScripts: 'outside-only' });
  const { window } = dom;
  window.document.body.innerHTML = markup;
  const root = window.document.querySelector('.agend-events-catalogue');
  const cfg = JSON.parse(root.getAttribute('data-agend-events-config'));
  root.setAttribute('data-agend-events-config', JSON.stringify({ ...cfg, deepLink: SLUG, loginUrl: 'https://site.example/wp-login.php', ...cfgExtra }));
  window.agendApps = { restUrl: 'https://site.example/wp-json/agend-apps/v1/', ...page };
  const sent = [];
  window.fetch = (requestUrl, init = {}) => {
    const path = new URL(requestUrl).pathname;
    if ((init.method || 'GET') === 'POST') {
      sent.push(path);
      const key = path.endsWith('/cart/items') ? 'cart' : (path.endsWith('/register') ? 'register' : null);
      const reply = (key && posts[key]) || { status: 200, body: { success: true, data: {} } };
      return Promise.resolve({ ok: reply.status === 200, status: reply.status, json: () => Promise.resolve(reply.body) });
    }
    let body = { success: true, data: [] };
    if (path.endsWith('/events/' + SLUG)) {
      body = { success: true, data: detail };
    } else if (path.endsWith('/events/' + SLUG + '/tickets')) {
      body = { success: true, data: tickets };
    } else if (path.endsWith('/events')) {
      body = { success: true, data: [detail], pagination: { page: 1, total_pages: 1, total: 1 } };
    }
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });
  };
  window.eval(purifier);
  window.eval(source);
  await settle(window);
  return { window, root, sent };
}

async function settle(window) {
  for (let i = 0; i < 10; i += 1) {
    await new Promise((resolve) => window.setTimeout(resolve, 0));
  }
}

async function openRegistration(window, root) {
  root.querySelector('.agend-ev-detail__cta[data-agend-event-slug]').click();
  await settle(window);
  return root.querySelector('.agend-ev-reg');
}

function ticketRow(reg, name) {
  return Array.from(reg.querySelectorAll('.agend-ev-reg__ticket')).find((row) => row.querySelector('.agend-ev-reg__ticket-name').textContent === name);
}

test('should lock a ticket the viewer is not eligible for and show how to become eligible', async () => {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [openTicket, restricted({ label: LABEL, eligible: false })],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
  });
  try {
    const reg = await openRegistration(window, root);
    const locked = ticketRow(reg, 'Course Place');
    assert.ok(locked.classList.contains('agend-ev-reg__ticket--locked'));
    assert.equal(locked.querySelector('.agend-ev-reg__stepper'), null, 'no quantity control on a locked ticket');
    assert.equal(locked.querySelector('.agend-ev-audience').textContent, LABEL + '. You are not eligible for this ticket yet.');
    const link = locked.querySelector('.agend-ev-reg__ticket-desc a');
    assert.equal(link.getAttribute('href'), FORM_URL, 'the full stop after the address is not part of the link');
    assert.equal(link.getAttribute('rel'), 'noopener noreferrer');
    assert.match(locked.querySelector('.agend-ev-reg__ticket-desc').textContent, /Approval takes two days\./);
    assert.ok(ticketRow(reg, 'Observer').querySelector('.agend-ev-reg__stepper'), 'the open ticket stays buyable');
    assert.ok(reg.querySelector('.agend-ev-reg__submit'));
  } finally {
    window.close();
  }
});

test('should never render ticket description markup as live HTML', async () => {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL, eligible: false }, '<p>Apply <a href="javascript:alert(1)">here</a><img src=x onerror="alert(2)"> or <a href="' + FORM_URL + '">online</a></p>')],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
  });
  try {
    const reg = await openRegistration(window, root);
    const desc = reg.querySelector('.agend-ev-reg__ticket-desc');
    assert.equal(desc.querySelector('[onerror]'), null);
    const hrefs = Array.from(desc.querySelectorAll('a')).map((a) => a.getAttribute('href'));
    assert.ok(!hrefs.some((href) => href && href.startsWith('javascript:')));
    assert.ok(hrefs.includes(FORM_URL));
  } finally {
    window.close();
  }
});

test('should say so instead of offering Continue when every ticket is locked', async () => {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL, eligible: false })],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    cfgExtra: { cartEnabled: true },
  });
  try {
    const reg = await openRegistration(window, root);
    assert.equal(reg.querySelector('.agend-ev-reg__submit'), null);
    assert.equal(
      reg.querySelector('.agend-ev-reg__none-available').textContent,
      'You are not eligible for any ticket for this event yet. Each ticket’s description explains how to become eligible.'
    );
  } finally {
    window.close();
  }
});

test('should keep a restricted ticket buyable when the gateway does not report eligibility', async () => {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL })],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
  });
  try {
    const reg = await openRegistration(window, root);
    const row = ticketRow(reg, 'Course Place');
    assert.ok(!row.classList.contains('agend-ev-reg__ticket--locked'));
    assert.ok(row.querySelector('.agend-ev-reg__stepper'));
    assert.equal(row.querySelector('.agend-ev-audience').textContent, LABEL);
    assert.equal(reg.querySelector('.agend-ev-reg__none-available'), null);
  } finally {
    window.close();
  }
});

test('should leave an eligible viewer\'s ticket buyable with its label shown quietly', async () => {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL, eligible: true })],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
  });
  try {
    const reg = await openRegistration(window, root);
    const row = ticketRow(reg, 'Course Place');
    assert.ok(row.querySelector('.agend-ev-reg__stepper'));
    assert.ok(row.querySelector('.agend-ev-audience--eligible'));
    assert.equal(row.querySelector('.agend-ev-reg__ticket-desc'), null);
  } finally {
    window.close();
  }
});

test('should ask a signed-out visitor to sign in for a restricted ticket', async () => {
  const { window, root } = await boot({
    tickets: [restricted({ label: LABEL, eligible: null })],
    page: { signedIn: false, memberAuthMode: 'wordpress' },
  });
  try {
    const reg = await openRegistration(window, root);
    const row = ticketRow(reg, 'Course Place');
    assert.equal(row.querySelector('.agend-ev-reg__stepper'), null);
    assert.equal(row.querySelector('.agend-ev-audience').textContent, LABEL + '. Sign in with an eligible account to buy this ticket.');
    const link = reg.querySelector('.agend-ev-audience-signin a.agend-ev-members-only__cta');
    assert.equal(link.textContent, 'Sign in to register');
    assert.equal(new URL(link.href).searchParams.get('redirect_to'), window.location.href);
    assert.equal(reg.querySelector('.agend-ev-reg__none-available').textContent, 'These tickets are only for eligible accounts. Sign in to buy one.');
  } finally {
    window.close();
  }
});

test('should name the ticket when the cart refuses it as audience_restricted', async () => {
  const { window, root, sent } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL })],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    cfgExtra: { cartEnabled: true },
    posts: { cart: refusals.cart },
  });
  try {
    const reg = await openRegistration(window, root);
    ticketRow(reg, 'Course Place').querySelectorAll('.agend-ev-reg__step')[1].click();
    reg.querySelector('.agend-ev-reg__submit').click();
    await settle(window);
    assert.deepEqual(sent, ['/wp-json/agend-apps/v1/cart/items']);
    assert.equal(
      reg.querySelector('.agend-ev-reg__error').textContent,
      'Your account is not eligible for Course Place yet (' + LABEL + '). The ticket description explains how to become eligible.'
    );
  } finally {
    window.close();
  }
});

test('should name the ticket when registration is refused as AUDIENCE_RESTRICTED', async () => {
  const { window, root, sent } = await boot({
    detail: memberEvent,
    tickets: [restricted(undefined)],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    posts: { register: refusals.register },
  });
  try {
    const reg = await openRegistration(window, root);
    ticketRow(reg, 'Course Place').querySelectorAll('.agend-ev-reg__step')[1].click();
    reg.querySelector('.agend-ev-reg__attendee input[type="text"]').value = 'Alex Placeholder';
    reg.querySelector('.agend-ev-reg__attendee input[type="text"]').dispatchEvent(new window.Event('input'));
    reg.querySelector('.agend-ev-reg__submit').click();
    await settle(window);
    assert.deepEqual(sent, ['/wp-json/agend-apps/v1/events/' + SLUG + '/register']);
    assert.equal(
      reg.querySelector('.agend-ev-reg__error').textContent,
      'Your account is not eligible for Course Place yet. The ticket description explains how to become eligible.'
    );
  } finally {
    window.close();
  }
});

test('should mark restricted tickets in the detail Tickets panel', async () => {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [openTicket, restricted({ label: LABEL, eligible: false })],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
  });
  try {
    const notes = Array.from(root.querySelectorAll('.agend-ev-detail__panel--tickets .agend-ev-audience')).map((node) => node.textContent);
    assert.deepEqual(notes, [LABEL + '. You are not eligible for this ticket yet.']);
  } finally {
    window.close();
  }
});
