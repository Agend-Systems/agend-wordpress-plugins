/**
 * A ticket restricted to a group carries `audience: { label, eligible }`. The
 * registration view locks a ticket the viewer is known not to be eligible for,
 * shows a signed-out visitor who it is for and how to sign in, keeps a ticket
 * buyable when eligibility is unknown, and turns the gateway's
 * `audience_restricted` refusal into a message naming the ticket. A
 * `[when eligible]` line splits a ticket's description into the text for a
 * viewer who is not known to be eligible and the text for one who is, and a
 * ticket locked for a member who is not eligible yet is re-checked and
 * unlocked where it sits. Run with node --test on this file.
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

async function boot({ detail = event, tickets, page = {}, cfgExtra = {}, posts = {}, url = 'https://site.example/events/', storage = null, purify = true, domParser = true }) {
  const dom = new JSDOM('<!doctype html><body></body>', { url, runScripts: 'outside-only' });
  const { window } = dom;
  window.document.body.innerHTML = markup;
  if (storage) {
    window.sessionStorage.setItem('agend_event_checkout_selection', JSON.stringify(storage));
  }
  // Every markup string the script hands to innerHTML, so a test can prove API
  // text never reaches it unsanitised.
  const htmlAssigned = [];
  const innerHTML = Object.getOwnPropertyDescriptor(window.Element.prototype, 'innerHTML');
  Object.defineProperty(window.Element.prototype, 'innerHTML', {
    configurable: true,
    get() { return innerHTML.get.call(this); },
    set(value) { htmlAssigned.push(String(value)); innerHTML.set.call(this, value); },
  });
  const root = window.document.querySelector('.agend-events-catalogue');
  const cfg = JSON.parse(root.getAttribute('data-agend-events-config'));
  root.setAttribute('data-agend-events-config', JSON.stringify({ ...cfg, deepLink: SLUG, loginUrl: 'https://site.example/wp-login.php', ...cfgExtra }));
  window.agendApps = { restUrl: 'https://site.example/wp-json/agend-apps/v1/', ...page };
  const sent = [];
  const payloads = [];
  const reads = [];
  window.fetch = (requestUrl, init = {}) => {
    const path = new URL(requestUrl).pathname;
    if ((init.method || 'GET') === 'POST') {
      sent.push(path);
      payloads.push(JSON.parse(init.body || '{}'));
      const key = path.endsWith('/cart/items') ? 'cart' : (path.endsWith('/register') ? 'register' : null);
      const reply = (key && posts[key]) || { status: 200, body: { success: true, data: {} } };
      return Promise.resolve({ ok: reply.status === 200, status: reply.status, json: () => Promise.resolve(reply.body) });
    }
    reads.push(path);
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
  if (purify) {
    window.eval(purifier);
  }
  if (!domParser) {
    // Forces stripHtml onto its parser-free fallback.
    window.DOMParser = undefined;
  }
  window.eval(source);
  await settle(window);
  return { window, root, sent, payloads, htmlAssigned, reads };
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
    assert.ok(row.querySelector('.agend-ev-reg__ticket-desc'), 'every restricted ticket shows its description');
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
    assert.equal(new URL(link.href).searchParams.get('redirect_to'), window.location.href + '?agend_resume_booking=' + SLUG);
    assert.equal(reg.querySelector('.agend-ev-reg__none-available').textContent, 'These tickets are only for eligible accounts. Sign in to buy one.');
  } finally {
    window.close();
  }
});

test('should name the ticket when the cart refuses it as audience_restricted', async () => {
  const { window, root, sent, payloads } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL })],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    cfgExtra: { cartEnabled: true },
    posts: { cart: refusals.cart },
  });
  try {
    const reg = await openRegistration(window, root);
    const row = ticketRow(reg, 'Course Place');
    row.querySelectorAll('.agend-ev-reg__step')[1].click();
    reg.querySelector('.agend-ev-reg__submit').click();
    await settle(window);
    assert.deepEqual(sent, ['/wp-json/agend-apps/v1/cart/items']);
    assert.deepEqual(payloads, [{ productType: 'event_tickets', productId: 't-course', quantity: 1 }]);
    assert.ok(row.querySelector('.agend-ev-reg__ticket-desc a'), 'the description the message points at is on screen');
    assert.equal(
      reg.querySelector('.agend-ev-reg__error').textContent,
      'Your account is not eligible for Course Place yet (' + LABEL + '). The ticket description explains how to become eligible.'
    );
  } finally {
    window.close();
  }
});

test('should name the ticket when registration is refused as AUDIENCE_RESTRICTED', async () => {
  const { window, root, sent, payloads } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL })],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    posts: { register: refusals.register },
  });
  try {
    const reg = await openRegistration(window, root);
    ticketRow(reg, 'Course Place').querySelectorAll('.agend-ev-reg__step')[1].click();
    for (const [field, value] of [['firstName', 'Alex'], ['lastName', 'Placeholder']]) {
      const input = reg.querySelector('[data-attendee-field="' + field + '"]');
      input.value = value;
      input.dispatchEvent(new window.Event('input'));
    }
    reg.querySelector('.agend-ev-reg__submit').click();
    await settle(window);
    assert.deepEqual(sent, ['/wp-json/agend-apps/v1/events/' + SLUG + '/register']);
    assert.equal(payloads[0].ticket_id, 't-course');
    assert.deepEqual(payloads[0].beneficiaries.map((b) => b.beneficiary_name), ['Alex Placeholder']);
    assert.ok(ticketRow(reg, 'Course Place').querySelector('.agend-ev-reg__ticket-desc'));
    assert.equal(
      reg.querySelector('.agend-ev-reg__error').textContent,
      'Your account is not eligible for Course Place yet (' + LABEL + '). The ticket description explains how to become eligible.'
    );
  } finally {
    window.close();
  }
});

test('should name who a restricted ticket is for in the detail Tickets panel, the same for every viewer', async () => {
  const seen = [];
  for (const [page, eligible] of [[{ signedIn: true }, false], [{ signedIn: true }, true], [{ signedIn: false }, null], [{ signedIn: false }, undefined]]) {
    const audience = { label: LABEL };
    if (eligible !== undefined) audience.eligible = eligible;
    const { window, root } = await boot({ detail: memberEvent, tickets: [openTicket, restricted(audience)], page: { ...page, memberAuthMode: 'wordpress' } });
    try {
      seen.push(Array.from(root.querySelectorAll('.agend-ev-detail__panel--tickets .agend-ev-audience')).map((node) => node.outerHTML));
    } finally {
      window.close();
    }
  }
  const expected = ['<p class="agend-ev-audience agend-ev-audience--label"><span class="agend-ev-audience__label">' + LABEL + '</span></p>'];
  seen.forEach((notes) => assert.deepEqual(notes, expected));
});

test('should render a handler-bearing description as text when DOMPurify is missing', async () => {
  const hostile = '<p>Apply via ' + FORM_URL + '</p><img src=x onerror="window.__pwned = true">';
  const { window, root, htmlAssigned } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL, eligible: false }, hostile)],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    purify: false,
  });
  try {
    const reg = await openRegistration(window, root);
    window.document.querySelectorAll('img').forEach((img) => img.dispatchEvent(new window.Event('error')));
    const desc = ticketRow(reg, 'Course Place').querySelector('.agend-ev-reg__ticket-desc');
    assert.equal(desc.querySelector('img'), null);
    assert.equal(desc.textContent, 'Apply via ' + FORM_URL);
    assert.equal(desc.querySelector('a').getAttribute('href'), FORM_URL);
    assert.equal(window.__pwned, undefined);
    assert.deepEqual(htmlAssigned.filter((html) => html.includes('onerror')), [], 'API markup never reaches innerHTML unsanitised');
  } finally {
    window.close();
  }
});

test('should link a bare web address inside a rich description without wrapping an existing link', async () => {
  const rich = '<p>Complete ' + FORM_URL + ' first, or read <a href="https://help.example.test/">the guide</a>.</p>';
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL, eligible: false }, rich)],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
  });
  try {
    const reg = await openRegistration(window, root);
    const links = Array.from(ticketRow(reg, 'Course Place').querySelectorAll('.agend-ev-reg__ticket-desc a'));
    assert.deepEqual(links.map((a) => a.getAttribute('href')), [FORM_URL, 'https://help.example.test/']);
    assert.equal(links[0].getAttribute('target'), '_blank');
    assert.equal(links[0].getAttribute('rel'), 'noopener noreferrer');
    assert.equal(links[1].querySelector('a'), null);
  } finally {
    window.close();
  }
});

test('should keep the chosen quantities when a signed-out visitor signs in from a restricted ticket', async () => {
  const { window, root } = await boot({
    tickets: [openTicket, restricted({ label: LABEL, eligible: null })],
    page: { signedIn: false, memberAuthMode: 'wordpress' },
  });
  try {
    const reg = await openRegistration(window, root);
    const plus = ticketRow(reg, 'Observer').querySelectorAll('.agend-ev-reg__step')[1];
    plus.click();
    plus.click();
    const link = reg.querySelector('.agend-ev-audience-signin a.agend-ev-members-only__cta');
    link.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    const saved = JSON.parse(window.sessionStorage.getItem('agend_event_checkout_selection'));
    assert.deepEqual(saved.quantities, { 't-open': 2 });
    assert.equal(new URL(link.href).searchParams.get('redirect_to'), saved.target, 'the login returns to the page that resumes the booking');
    assert.equal(new URL(saved.target).searchParams.get('agend_resume_booking'), SLUG);
  } finally {
    window.close();
  }
});

test('should drop a resumed quantity for a ticket that is now locked', async () => {
  const url = 'https://site.example/events/?agend_resume_booking=' + SLUG;
  const { window, root, payloads } = await boot({
    detail: memberEvent,
    tickets: [openTicket, restricted({ label: LABEL, eligible: false })],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    cfgExtra: { cartEnabled: true },
    url,
    storage: { target: url, expires: Date.now() + 60000, quantities: { 't-open': 1, 't-course': 2 } },
  });
  try {
    const reg = root.querySelector('.agend-ev-reg');
    assert.ok(reg, 'the resumed booking opens the registration view');
    assert.equal(ticketRow(reg, 'Course Place').querySelector('.agend-ev-reg__qty'), null);
    reg.querySelector('.agend-ev-reg__submit').click();
    await settle(window);
    assert.deepEqual(payloads, [{ productType: 'event_tickets', productId: 't-open', quantity: 1 }]);
  } finally {
    window.close();
  }
});

test('should not point at a description the refused ticket does not have', async () => {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL }, null)],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    cfgExtra: { cartEnabled: true },
    posts: { cart: refusals.cart },
  });
  try {
    const reg = await openRegistration(window, root);
    ticketRow(reg, 'Course Place').querySelectorAll('.agend-ev-reg__step')[1].click();
    reg.querySelector('.agend-ev-reg__submit').click();
    await settle(window);
    assert.equal(reg.querySelector('.agend-ev-reg__error').textContent, 'Your account is not eligible for Course Place yet (' + LABEL + ').');
  } finally {
    window.close();
  }
});

async function descriptionLinks(description, extra = {}) {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL, eligible: false }, description)],
    page: { signedIn: true, memberAuthMode: 'wordpress' },
    ...extra,
  });
  try {
    const reg = await openRegistration(window, root);
    const desc = ticketRow(reg, 'Course Place').querySelector('.agend-ev-reg__ticket-desc');
    return { text: desc.textContent, links: Array.from(desc.querySelectorAll('a')).map((a) => a.getAttribute('href')) };
  } finally {
    window.close();
  }
}

// Linear-time checks: each input took seconds under the old backtracking
// patterns and takes milliseconds now, so the bound is far from flaky.
const PATHOLOGICAL = 100000;
const GENEROUS_MS = 1500;

test('should link an address followed by a very long run of punctuation in linear time', async () => {
  const url = 'https://forms.example.test/eligibility' + '.'.repeat(PATHOLOGICAL) + 'x';
  const started = Date.now();
  const { text, links } = await descriptionLinks('Apply at ' + url);
  assert.ok(Date.now() - started < GENEROUS_MS, 'took ' + (Date.now() - started) + ' ms');
  assert.deepEqual(links, [url]);
  assert.equal(text, 'Apply at ' + url);
});

test('should strip tags without a sanitiser in linear time when many < have no >', async () => {
  const description = '<p>Apply first</p>' + '<'.repeat(PATHOLOGICAL) + 'x';
  const started = Date.now();
  const { text } = await descriptionLinks(description, { purify: false, domParser: false });
  assert.ok(Date.now() - started < GENEROUS_MS, 'took ' + (Date.now() - started) + ' ms');
  assert.equal(text, 'Apply first ' + '<'.repeat(PATHOLOGICAL) + 'x');
});

test('should keep a closing bracket that balances one inside the address', async () => {
  const { text, links } = await descriptionLinks('Read https://example.test/Test_(medicine). Then https://example.test/?x=[abc].');
  assert.deepEqual(links, ['https://example.test/Test_(medicine)', 'https://example.test/?x=[abc]']);
  assert.equal(text, 'Read https://example.test/Test_(medicine). Then https://example.test/?x=[abc].');
});

test('should leave a closing bracket outside the address when it has no partner inside it', async () => {
  const { text, links } = await descriptionLinks('Eligibility rules (see https://example.test/page) apply.');
  assert.deepEqual(links, ['https://example.test/page']);
  assert.equal(text, 'Eligibility rules (see https://example.test/page) apply.');
});

// -- The `[when eligible]` marker ---------------------------------------------

const BEFORE = 'Complete the eligibility form at ' + FORM_URL + ' to unlock this ticket.';
const BRING_URL = 'https://forms.example.test/what-to-bring';
const AFTER = 'You are eligible. See ' + BRING_URL + ' before the day.';
const SPLIT = BEFORE + '\n[when eligible]\n' + AFTER;
const member = { signedIn: true, memberAuthMode: 'wordpress' };

async function shownDescription(audience, description, page = member) {
  const { window, root } = await boot({ detail: page.signedIn ? memberEvent : event, tickets: [openTicket, restricted(audience, description)], page });
  try {
    const reg = await openRegistration(window, root);
    const desc = ticketRow(reg, 'Course Place').querySelector('.agend-ev-reg__ticket-desc');
    return {
      text: desc ? desc.textContent : null,
      links: desc ? Array.from(desc.querySelectorAll('a')).map((a) => a.getAttribute('href')) : [],
      view: reg.textContent,
    };
  } finally {
    window.close();
  }
}

test('should show only the text before the marker to a viewer who is not known to be eligible', async () => {
  const viewers = [
    [{ label: LABEL, eligible: false }, member],
    [{ label: LABEL }, member],
    [{ label: LABEL, eligible: null }, { signedIn: false, memberAuthMode: 'wordpress' }],
  ];
  for (const [audience, page] of viewers) {
    const { text, links, view } = await shownDescription(audience, SPLIT, page);
    assert.equal(text, BEFORE);
    assert.deepEqual(links, [FORM_URL]);
    assert.ok(!view.includes('You are eligible'), 'the text after the marker is not on screen');
    assert.ok(!/when eligible/i.test(view), 'the marker line is not on screen');
  }
});

test('should show only the text after the marker to an eligible viewer', async () => {
  const { text, links, view } = await shownDescription({ label: LABEL, eligible: true }, SPLIT);
  assert.equal(text, AFTER);
  assert.deepEqual(links, [BRING_URL]);
  assert.ok(!view.includes('Complete the eligibility form'), 'the text before the marker is not on screen');
  assert.ok(!/when eligible/i.test(view), 'the marker line is not on screen');
});

test('should read the marker in any case, with spaces around it and after any line ending', async () => {
  const description = 'Apply first.\r\n  [When Eligible]  \r\nYou are in.\n[WHEN ELIGIBLE]\nSee you there.';
  assert.equal((await shownDescription({ label: LABEL, eligible: false }, description)).text, 'Apply first.');
  assert.equal((await shownDescription({ label: LABEL, eligible: true }, description)).text, 'You are in.\nSee you there.');
});

test('should leave a description alone when the marker shares its line with other text', async () => {
  const description = 'Apply first, see [when eligible] below.\nThen wait.';
  assert.equal((await shownDescription({ label: LABEL, eligible: false }, description)).text, description);
  assert.equal((await shownDescription({ label: LABEL, eligible: true }, description)).text, description);
});

test('should show nothing after the marker for a ticket with no audience', async () => {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [{ ...openTicket, ticket: { ...openTicket.ticket, description: SPLIT } }],
    page: member,
  });
  try {
    const reg = await openRegistration(window, root);
    assert.ok(ticketRow(reg, 'Observer').querySelector('.agend-ev-reg__stepper'));
    assert.ok(!reg.textContent.includes('You are eligible'));
    assert.ok(!/when eligible/i.test(reg.textContent));
  } finally {
    window.close();
  }
});

test('should not point a locked viewer at a description that only has text after the marker', async () => {
  const { window, root } = await boot({
    detail: memberEvent,
    tickets: [restricted({ label: LABEL, eligible: false }, '[when eligible]\n' + AFTER)],
    page: member,
  });
  try {
    const reg = await openRegistration(window, root);
    assert.equal(reg.querySelector('.agend-ev-reg__ticket-desc'), null);
    assert.equal(reg.querySelector('.agend-ev-reg__none-available').textContent, 'You are not eligible for any ticket for this event yet.');
  } finally {
    window.close();
  }
});

// -- The eligibility re-check -------------------------------------------------

// Holds back the five-second re-check timers so a test runs them one at a time.
function holdRechecks(window) {
  const held = [];
  const setTimeout = window.setTimeout.bind(window);
  window.setTimeout = (fn, ms, ...rest) => (ms === 5000 ? held.push(fn) : setTimeout(fn, ms, ...rest));
  return {
    pending: () => held.length,
    async run() {
      held.shift()();
      await settle(window);
    },
  };
}

function ticketReads(reads) {
  return reads.filter((path) => path.endsWith('/tickets')).length;
}

test('should unlock a ticket where it sits once the member becomes eligible', async () => {
  const tickets = [restricted({ label: LABEL, eligible: false }, SPLIT), openTicket];
  const { window, root, reads, payloads } = await boot({ detail: memberEvent, tickets, page: member, cfgExtra: { cartEnabled: true } });
  try {
    const rechecks = holdRechecks(window);
    const reg = await openRegistration(window, root);
    const before = ticketReads(reads);
    ticketRow(reg, 'Observer').querySelectorAll('.agend-ev-reg__step')[1].click();
    assert.equal(rechecks.pending(), 1);

    await rechecks.run();
    assert.ok(ticketRow(reg, 'Course Place').classList.contains('agend-ev-reg__ticket--locked'), 'still locked while not eligible');
    assert.equal(rechecks.pending(), 1);

    tickets[0] = restricted({ label: LABEL, eligible: true }, SPLIT);
    await rechecks.run();
    const row = ticketRow(reg, 'Course Place');
    assert.ok(!row.classList.contains('agend-ev-reg__ticket--locked'));
    assert.ok(row.querySelector('.agend-ev-audience--eligible'));
    assert.equal(row.querySelector('.agend-ev-reg__ticket-desc').textContent, AFTER);
    assert.deepEqual(
      Array.from(reg.querySelectorAll('.agend-ev-reg__ticket-name')).map((node) => node.textContent),
      ['Course Place', 'Observer'],
      'the ticket keeps its place, once'
    );
    assert.equal(ticketRow(reg, 'Observer').querySelector('.agend-ev-reg__qty').textContent, '1', 'a quantity already chosen is kept');
    assert.equal(rechecks.pending(), 0, 'nothing is left to re-check');
    assert.equal(ticketReads(reads) - before, 2);

    row.querySelectorAll('.agend-ev-reg__step')[1].click();
    reg.querySelector('.agend-ev-reg__submit').click();
    await settle(window);
    assert.deepEqual(payloads.map((line) => [line.productId, line.quantity]), [['t-open', 1], ['t-course', 1]]);
  } finally {
    window.close();
  }
});

test('should bring the booking controls back when the only ticket unlocks', async () => {
  const tickets = [restricted({ label: LABEL, eligible: false }, SPLIT)];
  const { window, root } = await boot({ detail: memberEvent, tickets, page: member });
  try {
    const rechecks = holdRechecks(window);
    const reg = await openRegistration(window, root);
    assert.equal(reg.querySelector('.agend-ev-reg__submit'), null);

    tickets[0] = restricted({ label: LABEL, eligible: true }, SPLIT);
    await rechecks.run();
    assert.equal(reg.querySelector('.agend-ev-reg__none-available'), null);
    assert.deepEqual(
      Array.from(reg.querySelector('.agend-ev-reg__form').children).map((node) => node.className),
      ['agend-ev-reg__rate-note', 'agend-ev-reg__tickets', 'agend-ev-reg__section', 'agend-ev-reg__summary', 'agend-ev-reg__error', 'agend-ev-detail__cta agend-ev-reg__submit']
    );
    const submit = reg.querySelector('.agend-ev-reg__submit');
    assert.equal(submit.disabled, true, 'nothing is chosen yet');
    ticketRow(reg, 'Course Place').querySelectorAll('.agend-ev-reg__step')[1].click();
    assert.equal(submit.disabled, false);
  } finally {
    window.close();
  }
});

test('should stop polling after twelve reads and recheck on a later Gravity Forms confirmation', async () => {
  const tickets = [restricted({ label: LABEL, eligible: false }, SPLIT)];
  const { window, root, reads } = await boot({ detail: memberEvent, tickets, page: member });
  try {
    const rechecks = holdRechecks(window);
    const reg = await openRegistration(window, root);
    const before = ticketReads(reads);
    for (let i = 0; i < 12; i += 1) {
      assert.equal(rechecks.pending(), 1, 're-check ' + (i + 1) + ' is waiting');
      await rechecks.run();
    }
    assert.equal(rechecks.pending(), 0);
    assert.equal(ticketReads(reads) - before, 12);
    assert.ok(ticketRow(reg, 'Course Place').classList.contains('agend-ev-reg__ticket--locked'));
    tickets[0] = restricted({ label: LABEL, eligible: true }, SPLIT);
    const confirmation = window.document.createElement('div');
    confirmation.className = 'gform_confirmation_wrapper';
    confirmation.textContent = 'Thank you';
    reg.appendChild(confirmation);
    await settle(window);
    assert.equal(ticketReads(reads) - before, 13, 'confirmation reuses the fetch after polling has stopped');
    assert.ok(!ticketRow(reg, 'Course Place').classList.contains('agend-ev-reg__ticket--locked'));
    assert.equal(ticketRow(reg, 'Course Place').querySelector('.agend-ev-reg__ticket-desc').textContent, AFTER);

  } finally {
    window.close();
  }
});

test('should not re-check for a signed-out visitor, unknown eligibility, an eligible member or an open ticket', async () => {
  const cases = [
    [[restricted({ label: LABEL, eligible: null })], { signedIn: false, memberAuthMode: 'wordpress' }, event],
    [[restricted({ label: LABEL, eligible: null })], member, memberEvent],
    [[restricted({ label: LABEL })], member, memberEvent],
    [[restricted({ label: LABEL, eligible: true })], member, memberEvent],
    [[openTicket], member, memberEvent],
  ];
  for (const [tickets, page, detail] of cases) {
    const { window, root, reads } = await boot({ detail, tickets, page });
    try {
      const rechecks = holdRechecks(window);
      await openRegistration(window, root);
      const before = ticketReads(reads);
      assert.equal(rechecks.pending(), 0);
      await settle(window);
      assert.equal(ticketReads(reads), before);
    } finally {
      window.close();
    }
  }
});

test('should stop re-checking once the registration view is closed', async () => {
  const { window, root, reads } = await boot({ detail: memberEvent, tickets: [restricted({ label: LABEL, eligible: false })], page: member });
  try {
    const rechecks = holdRechecks(window);
    const reg = await openRegistration(window, root);
    assert.equal(rechecks.pending(), 1);
    reg.querySelector('.agend-ev-detail__back').click();
    await settle(window);
    assert.equal(root.querySelector('.agend-ev-reg'), null);
    const afterClose = ticketReads(reads);

    await rechecks.run();
    assert.equal(ticketReads(reads), afterClose, 'no read after the view is gone');
    assert.equal(rechecks.pending(), 0);
  } finally {
    window.close();
  }
});
