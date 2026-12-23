/**
 * Events widget registration: the event's attendee questions on each seat,
 * the answers in the booking request, the member pricing sign-in link and
 * unlimited tickets (SPEC-EVENTS-20261202-run-a-simple-event US-2.3, US-2.4).
 */
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const { JSDOM, VirtualConsole } = require('jsdom');

const source = readFileSync(require.resolve('../../assets/js/events-catalogue.js'), 'utf8');

const EVENT = {
  slug: 'summit',
  name: 'Annual Summit',
  start_date: '2027-03-01T09:00:00Z',
  end_date: '2027-03-01T17:00:00Z',
  timezone: 'Australia/Adelaide',
};

const FREE_TICKET = {
  ticket: { id: 'ticket-free', name: 'General' },
  pricingTiers: [{ member_price: 0, non_member_price: 0, corporate_price: 0 }],
  capacityRemaining: 10,
};

const MEMBER_PRICED_TICKET = {
  ticket: { id: 'ticket-paid', name: 'Delegate' },
  pricingTiers: [{ member_price: 79, non_member_price: 129, corporate_price: null }],
  capacityRemaining: 10,
};

function field(overrides) {
  return {
    id: overrides.field_key,
    is_required: false,
    is_active: true,
    sort_order: 0,
    options: null,
    ...overrides,
  };
}

const DIETARY = field({
  field_key: 'dietary',
  name: 'Dietary requirements',
  field_type: 'select',
  is_required: true,
  sort_order: 2,
  help_text: 'Tell the caterer about allergies.',
  options: [
    { value: 'none', label: 'None' },
    { value: 'vegetarian', label: 'Vegetarian' },
  ],
});

const ACCESS = field({
  field_key: 'access',
  name: 'Access needs',
  field_type: 'paragraph',
  sort_order: 1,
});

const SESSIONS = field({
  field_key: 'sessions',
  name: 'Sessions',
  field_type: 'checkbox_group',
  sort_order: 3,
  options: [
    { value: 'am', label: 'Morning' },
    { value: 'pm', label: 'Afternoon' },
  ],
});

const BADGE_PHOTO = field({
  field_key: 'badge_photo',
  name: 'Badge photo',
  field_type: 'image',
  sort_order: 4,
});

const RETIRED = field({
  field_key: 'retired',
  name: 'Retired question',
  field_type: 'text',
  is_active: false,
  sort_order: 0,
});

// jsdom cannot navigate; a followed sign-in link is asserted from its href.
function quietNavigation() {
  const virtualConsole = new VirtualConsole();
  virtualConsole.on('jsdomError', (error) => {
    if (!/Not implemented: navigation/.test(error.message)) console.error(error);
  });
  return virtualConsole;
}

async function build({
  fields = [],
  tickets = [FREE_TICKET],
  cartEnabled = false,
  checkoutSignInUrl,
  url = 'https://example.test/events/event/summit/',
  fieldsResponse,
  overrides = {},
} = {}) {
  const config = {
    ssrDetail: true,
    deepLink: 'summit',
    basePath: 'https://example.test/events/',
    cartEnabled,
  };
  if (checkoutSignInUrl) config.checkoutSignInUrl = checkoutSignInUrl;
  const dom = new JSDOM(`<!doctype html>
    <div class="agend-events-catalogue" data-agend-events-config='${JSON.stringify(config)}'>
      <div class="agend-ev-detail"><button data-agend-event-slug="summit">Register Now</button></div>
    </div>`, { url, runScripts: 'outside-only', virtualConsole: quietNavigation() });
  const { window } = dom;
  const calls = [];
  window.agendApps = { restUrl: '/wp-json/agend-apps/v1/', nonce: 'nonce' };
  window.fetch = (input, init = {}) => {
    const path = new URL(input, window.location.href).pathname.replace('/wp-json/agend-apps/v1', '');
    const body = init.body ? JSON.parse(init.body) : undefined;
    calls.push({ method: init.method || 'GET', path, body });
    if (overrides[path]) {
      const { status, body: reply } = overrides[path];
      return Promise.resolve({ status, json: () => Promise.resolve(reply) });
    }
    let response;
    if (path === '/events/summit') response = { data: EVENT };
    else if (path === '/events/summit/tickets') response = { data: tickets };
    else if (path === '/events/summit/attendee-fields') {
      response = fieldsResponse !== undefined ? fieldsResponse : { data: fields };
    } else if (path === '/events/summit/register') response = { data: { registrations: [{ id: 'registration-1' }] } };
    else if (path === '/cart/items') response = { data: { id: 'item-1' } };
    else response = {};
    return Promise.resolve({ status: 200, json: () => Promise.resolve(response) });
  };
  await new Promise((resolve) => window.document.addEventListener('DOMContentLoaded', resolve, { once: true }));
  window.eval(source);
  const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
  window.document.querySelector('[data-agend-event-slug]').click();
  for (let i = 0; i < 5; i++) await flush();
  return { window, document: window.document, calls, flush };
}

function addSeat(document, ticketName = 'General') {
  const row = Array.from(document.querySelectorAll('.agend-ev-reg__ticket'))
    .find((node) => node.querySelector('.agend-ev-reg__ticket-name').textContent === ticketName);
  row.querySelectorAll('.agend-ev-reg__step')[1].click();
}

function fillGuestAndAttendee(window, document, seat = 0) {
  const type = (input, value) => {
    input.value = value;
    input.dispatchEvent(new window.Event('input'));
  };
  const buyer = document.querySelectorAll('.agend-ev-reg__section .agend-ev-reg__input');
  type(buyer[0], 'Alex');
  type(buyer[2], 'alex@example.test');
  const attendee = document.querySelectorAll('.agend-ev-reg__attendee')[seat];
  type(attendee.querySelector('[data-attendee-field="firstName"]'), 'Sam');
  type(attendee.querySelector('[data-attendee-field="lastName"]'), 'Lee');
}

function choose(window, select, value) {
  select.value = value;
  select.dispatchEvent(new window.Event('change'));
}

test('should load the attendee fields for the event being booked', async (t) => {
  const { window, calls } = await build({ fields: [DIETARY] });
  t.after(() => window.close());
  assert.ok(calls.some((call) => call.path === '/events/summit/attendee-fields'));
});

test('should render every active field on each seat in its configured order with its label, help text and options', async (t) => {
  const { window, document } = await build({ fields: [SESSIONS, DIETARY, RETIRED, ACCESS] });
  t.after(() => window.close());
  addSeat(document);
  addSeat(document);

  const seats = document.querySelectorAll('.agend-ev-reg__attendee');
  assert.equal(seats.length, 2);
  for (const seat of seats) {
    const keys = Array.from(seat.querySelectorAll('.agend-ev-reg__question')).map((node) => node.getAttribute('data-field-key'));
    assert.deepEqual(keys, ['access', 'dietary', 'sessions']);
    const dietary = seat.querySelector('[data-field-key="dietary"]');
    assert.equal(dietary.querySelector('.agend-ev-reg__field-label').textContent, 'Dietary requirements *');
    assert.equal(dietary.querySelector('.agend-ev-reg__field-help').textContent, 'Tell the caterer about allergies.');
    assert.deepEqual(
      Array.from(dietary.querySelectorAll('option')).map((option) => option.textContent),
      ['Select…', 'None', 'Vegetarian'],
    );
    assert.deepEqual(
      Array.from(seat.querySelectorAll('[data-field-key="sessions"] .agend-ev-reg__choice')).map((node) => node.textContent),
      ['Morning', 'Afternoon'],
    );
    assert.equal(seat.querySelector('[data-field-key="access"] textarea') !== null, true);
  }
});

test('should fall back to a text input when the widget cannot render a field type', async (t) => {
  const { window, document } = await build({ fields: [BADGE_PHOTO] });
  t.after(() => window.close());
  addSeat(document);
  const input = document.querySelector('[data-field-key="badge_photo"] input');
  assert.equal(input.type, 'text');
});

test('should block submission with an inline message when a required field is unanswered', async (t) => {
  const { window, document, calls, flush } = await build({ fields: [DIETARY] });
  t.after(() => window.close());
  addSeat(document);
  fillGuestAndAttendee(window, document);

  document.querySelector('.agend-ev-reg__submit').click();
  await flush();

  const question = document.querySelector('[data-field-key="dietary"]');
  const inline = question.querySelector('.agend-ev-reg__field-error');
  assert.equal(inline.textContent, 'Answer this question to continue.');
  assert.notEqual(inline.style.display, 'none');
  assert.equal(question.querySelector('select').getAttribute('aria-invalid'), 'true');
  assert.equal(document.activeElement, question.querySelector('select'));
  assert.equal(document.querySelector('.agend-ev-reg__error').textContent, 'Answer the required questions for each attendee.');
  assert.equal(calls.some((call) => call.path === '/events/summit/register'), false);

  choose(window, question.querySelector('select'), 'vegetarian');
  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 3; i++) await flush();
  assert.equal(inline.style.display, 'none');
  assert.equal(calls.some((call) => call.path === '/events/summit/register'), true);
});

test('should send each seat\'s answers in the registration request', async (t) => {
  const { window, document, calls, flush } = await build({ fields: [DIETARY, SESSIONS, ACCESS] });
  t.after(() => window.close());
  addSeat(document);
  fillGuestAndAttendee(window, document);
  choose(window, document.querySelector('[data-field-key="dietary"] select'), 'none');
  const morning = document.querySelector('[data-field-key="sessions"] input[value="am"]');
  morning.checked = true;
  morning.dispatchEvent(new window.Event('change'));

  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 3; i++) await flush();

  const register = calls.find((call) => call.path === '/events/summit/register');
  assert.deepEqual(register.body.beneficiaries, [{
    beneficiary_type: 'named',
    beneficiary_name: 'Sam Lee', beneficiary_first_name: 'Sam', beneficiary_last_name: 'Lee',
    custom_fields: { dietary: 'none', sessions: ['am'] },
  }]);
});

test('should send each seat\'s answers with the cart line when the shop cart is on', async (t) => {
  const { window, document, calls, flush } = await build({ fields: [DIETARY], cartEnabled: true });
  t.after(() => window.close());
  addSeat(document);
  addSeat(document);
  const selects = document.querySelectorAll('[data-field-key="dietary"] select');
  choose(window, selects[0], 'none');
  choose(window, selects[1], 'vegetarian');

  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 3; i++) await flush();

  const add = calls.find((call) => call.path === '/cart/items');
  assert.deepEqual(add.body.attendees, [
    { beneficiary_type: 'unnamed', custom_fields: { dietary: 'none' } },
    { beneficiary_type: 'unnamed', custom_fields: { dietary: 'vegetarian' } },
  ]);
});

test('should book exactly as before when the event has no attendee fields', async (t) => {
  const { window, document, calls, flush } = await build({ fields: [] });
  t.after(() => window.close());
  addSeat(document);
  fillGuestAndAttendee(window, document);
  assert.equal(document.querySelectorAll('.agend-ev-reg__question').length, 0);

  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 3; i++) await flush();

  const register = calls.find((call) => call.path === '/events/summit/register');
  assert.deepEqual(register.body, {
    ticket_id: 'ticket-free',
    price_group: 'non_member',
    beneficiaries: [{ beneficiary_type: 'named', beneficiary_name: 'Sam Lee', beneficiary_first_name: 'Sam', beneficiary_last_name: 'Lee' }],
    buyer: { email: 'alex@example.test', first_name: 'Alex' },
  });
});

test('should book as before when the attendee fields cannot be loaded', async (t) => {
  const { window, document, calls, flush } = await build({
    fieldsResponse: { code: 'agend_apps_forbidden', message: 'Missing scope' },
  });
  t.after(() => window.close());
  addSeat(document);
  fillGuestAndAttendee(window, document);
  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 3; i++) await flush();
  assert.equal(calls.some((call) => call.path === '/events/summit/register'), true);
});

test('should show the member pricing sign-in link returning to this booking when no sign-in page is set', async (t) => {
  const login = 'https://example.test/wp-login.php?redirect_to=' + encodeURIComponent('https://example.test/events/event/summit/');
  const { window, document } = await build({ tickets: [MEMBER_PRICED_TICKET], checkoutSignInUrl: login });
  t.after(() => window.close());
  const link = document.querySelector('.agend-ev-reg__signin');
  assert.equal(link.textContent, 'Sign in for member pricing');
  assert.equal(new URL(link.href).pathname, '/wp-login.php');

  link.click();
  const redirect = new URL(new URL(link.href).searchParams.get('redirect_to'));
  assert.equal(redirect.origin, 'https://example.test');
  assert.equal(redirect.pathname, '/events/event/summit/');
  assert.equal(redirect.searchParams.get('agend_resume_booking'), 'summit');
});

test('should hide the sign-in link when it points away from the site', async (t) => {
  const { window, document } = await build({
    tickets: [MEMBER_PRICED_TICKET],
    checkoutSignInUrl: 'https://elsewhere.example/login',
  });
  t.after(() => window.close());
  assert.equal(document.querySelector('.agend-ev-reg__signin'), null);
});

test('should show no remaining count and allow the per-booking limit when a ticket is unlimited', async (t) => {
  const { window, document } = await build({
    tickets: [{ ...FREE_TICKET, isUnlimited: true, capacityRemaining: 1000000 }],
  });
  t.after(() => window.close());
  assert.equal(document.querySelector('.agend-ev-reg__ticket-cap'), null);
  const plus = document.querySelectorAll('.agend-ev-reg__step')[1];
  for (let i = 0; i < 25; i++) plus.click();
  assert.equal(document.querySelector('.agend-ev-reg__qty').textContent, '20');
});

test('should cap the quantity at the remaining capacity when a limited ticket has few places left', async (t) => {
  const { window, document } = await build({
    tickets: [{ ...FREE_TICKET, isUnlimited: false, capacityRemaining: 3 }],
  });
  t.after(() => window.close());
  assert.equal(document.querySelector('.agend-ev-reg__ticket-cap').textContent, '3 remaining');
  const plus = document.querySelectorAll('.agend-ev-reg__step')[1];
  for (let i = 0; i < 5; i++) plus.click();
  assert.equal(document.querySelector('.agend-ev-reg__qty').textContent, '3');
});

const LOGIN = 'https://example.test/wp-login.php?redirect_to=' + encodeURIComponent('https://example.test/events/event/summit/');

// The WordPress REST proxy's shape for a call the gateway refused.
function refused(status, error) {
  return {
    status,
    body: { code: 'agend_api_error', message: error.message, data: { status_code: status, body: { success: false, error } } },
  };
}

const CONSENT = field({
  field_key: 'consent',
  name: 'Photo consent',
  field_type: 'checkbox',
  is_required: true,
  sort_order: 5,
});

const NEWSLETTER = field({
  field_key: 'newsletter',
  name: 'Newsletter',
  field_type: 'toggle',
  is_required: true,
  sort_order: 6,
});

test('should require a required tick box to be ticked and accept either answer for a required toggle', async (t) => {
  const { window, document, calls, flush } = await build({ fields: [CONSENT, NEWSLETTER] });
  t.after(() => window.close());
  addSeat(document);
  fillGuestAndAttendee(window, document);

  document.querySelector('.agend-ev-reg__submit').click();
  await flush();
  const consent = document.querySelector('[data-field-key="consent"]');
  assert.equal(consent.querySelector('.agend-ev-reg__field-error').textContent, 'Tick this box to continue.');
  assert.equal(document.querySelector('[data-field-key="newsletter"] .agend-ev-reg__field-error').textContent, '');
  assert.equal(calls.some((call) => call.path === '/events/summit/register'), false);

  const box = consent.querySelector('input[type="checkbox"]');
  box.checked = true;
  box.dispatchEvent(new window.Event('change'));
  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 3; i++) await flush();
  const register = calls.find((call) => call.path === '/events/summit/register');
  assert.deepEqual(register.body.beneficiaries[0].custom_fields, { consent: true, newsletter: false });
});

test('should keep answers within the gateway limits before sending', async (t) => {
  const TAGS = field({ field_key: 'tags', name: 'Tags', field_type: 'array', sort_order: 7 });
  const { window, document, calls, flush } = await build({ fields: [ACCESS, TAGS] });
  t.after(() => window.close());
  addSeat(document);
  fillGuestAndAttendee(window, document);
  const access = document.querySelector('[data-field-key="access"] textarea');
  assert.equal(access.maxLength, 5000);
  access.value = 'x'.repeat(5001);
  access.dispatchEvent(new window.Event('input'));
  const tags = document.querySelector('[data-field-key="tags"] input');
  tags.value = Array.from({ length: 101 }, (_, i) => 'tag' + i).join(',');
  tags.dispatchEvent(new window.Event('input'));

  document.querySelector('.agend-ev-reg__submit').click();
  await flush();
  assert.equal(
    document.querySelector('[data-field-key="access"] .agend-ev-reg__field-error').textContent,
    'Keep this answer to 5000 characters or fewer.',
  );
  assert.equal(
    document.querySelector('[data-field-key="tags"] .agend-ev-reg__field-error').textContent,
    'Choose or enter no more than 100 items.',
  );
  assert.equal(calls.some((call) => call.path === '/events/summit/register'), false);
});

test('should send at most 100 answers for a seat and skip a question whose key is too long', async (t) => {
  const many = Array.from({ length: 101 }, (_, i) => field({ field_key: 'q' + i, name: 'Question ' + i, field_type: 'text', sort_order: i }));
  const longKey = field({ field_key: 'k'.repeat(101), name: 'Long key', field_type: 'text', sort_order: 200 });
  const { window, document, calls, flush } = await build({ fields: [...many, longKey] });
  t.after(() => window.close());
  addSeat(document);
  fillGuestAndAttendee(window, document);
  assert.equal(document.querySelectorAll('.agend-ev-reg__question').length, 101);
  document.querySelectorAll('.agend-ev-reg__question input').forEach((input) => {
    input.value = 'yes';
    input.dispatchEvent(new window.Event('input'));
  });
  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 3; i++) await flush();
  const register = calls.find((call) => call.path === '/events/summit/register');
  assert.equal(Object.keys(register.body.beneficiaries[0].custom_fields).length, 100);
});

test('should name the seat and mark the question when the registration is refused with a validation error', async (t) => {
  const { window, document, flush } = await build({
    fields: [DIETARY],
    overrides: {
      '/events/summit/register': refused(400, {
        code: 'VALIDATION_ERROR',
        message: 'Validation failed',
        details: { fields: { 'beneficiaries.1.custom_fields.dietary': ['Select a valid option.'] } },
      }),
    },
  });
  t.after(() => window.close());
  addSeat(document);
  addSeat(document);
  fillGuestAndAttendee(window, document, 0);
  fillGuestAndAttendee(window, document, 1);
  document.querySelectorAll('[data-field-key="dietary"] select').forEach((select) => choose(window, select, 'none'));

  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 4; i++) await flush();

  assert.equal(document.querySelector('.agend-ev-reg__error').textContent, 'General, attendee 2: Select a valid option.');
  const second = document.querySelectorAll('[data-field-key="dietary"]')[1];
  assert.equal(second.querySelector('.agend-ev-reg__field-error').textContent, 'Select a valid option.');
  assert.equal(document.querySelector('.agend-ev-reg__submit').disabled, false);
});

test('should name the seat when the cart refuses an attendee answer', async (t) => {
  const { window, document, flush } = await build({
    fields: [DIETARY],
    cartEnabled: true,
    overrides: {
      '/cart/items': refused(400, {
        code: 'VALIDATION_ERROR',
        message: 'Validation failed',
        details: { fields: { 'attendees.0.custom_fields.rsvp': ['rsvp is a reserved key.'] } },
      }),
    },
  });
  t.after(() => window.close());
  addSeat(document);
  choose(window, document.querySelector('[data-field-key="dietary"] select'), 'none');
  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 4; i++) await flush();
  assert.equal(document.querySelector('.agend-ev-reg__error').textContent, 'General, attendee 1: rsvp is a reserved key.');
});

for (const [step, path] of [['registration', '/events/summit/register'], ['payment', '/events/registrations/pay']]) {
  test(`should offer the sign-in link when guest booking is off and the ${step} is refused`, async (t) => {
    const overrides = {
      [path]: refused(403, {
        code: 'FORBIDDEN',
        message: 'Sign in to register for events.',
        details: { reason: 'guest_event_sign_in_required' },
      }),
    };
    if (path === '/events/registrations/pay') {
      overrides['/events/summit/register'] = { status: 200, body: { data: { registrations: [{ id: 'registration-1' }] } } };
    }
    const { window, document, flush } = await build({ tickets: [MEMBER_PRICED_TICKET], overrides, checkoutSignInUrl: LOGIN });
    t.after(() => window.close());
    addSeat(document, 'Delegate');
    fillGuestAndAttendee(window, document);
    document.querySelector('.agend-ev-reg__submit').click();
    for (let i = 0; i < 5; i++) await flush();

    const box = document.querySelector('.agend-ev-reg__error');
    assert.match(box.textContent, /^Sign in to book this event\./);
    const link = box.querySelector('a.agend-ev-reg__signin');
    assert.equal(link.textContent, 'Sign in to book');
    assert.equal(new URL(link.href).pathname, '/wp-login.php');
  });
}

test('should offer the sign-in link when the cart refuses a guest booking', async (t) => {
  const { window, document, flush } = await build({
    cartEnabled: true,
    checkoutSignInUrl: LOGIN,
    overrides: {
      '/cart/items': refused(403, {
        code: 'FORBIDDEN',
        message: 'Sign in to register for events.',
        details: { reason: 'guest_event_sign_in_required' },
      }),
    },
  });
  t.after(() => window.close());
  addSeat(document);
  document.querySelector('.agend-ev-reg__submit').click();
  for (let i = 0; i < 4; i++) await flush();
  assert.ok(document.querySelector('.agend-ev-reg__error a.agend-ev-reg__signin'));
});

test('should never show the unlimited capacity sentinel as a count', async (t) => {
  const { window, document } = await build({
    tickets: [{ ...FREE_TICKET, capacityRemaining: 1000000 }],
  });
  t.after(() => window.close());
  assert.equal(document.querySelector('.agend-ev-reg__ticket-cap'), null);
  assert.equal(document.body.textContent.includes('1000000'), false);
});

function terms(placeholder) {
  return field({ field_key: 'terms', name: 'Terms', field_type: 'checkbox', sort_order: 7, placeholder });
}

async function caption(t, placeholder) {
  const { window, document } = await build({ fields: [terms(placeholder)] });
  t.after(() => window.close());
  addSeat(document);
  const question = document.querySelector('[data-field-key="terms"]');
  return { window, question, box: question.querySelector('input[type="checkbox"]'), label: question.querySelector('.agend-ev-reg__check-caption') };
}

test('should show the placeholder beside the box in a label tied to the box', async (t) => {
  const { box, label, question } = await caption(t, 'I agree to the terms');
  assert.equal(label.textContent, 'I agree to the terms');
  assert.equal(label.htmlFor, box.id);
  assert.equal(label.querySelector('a'), null);
  assert.equal(question.querySelector('.agend-ev-reg__check').contains(box), true);
});

test('should show nothing beside the box when the field has no placeholder', async (t) => {
  const { label, question } = await caption(t, undefined);
  assert.equal(label, null);
  assert.equal(question.querySelector('.agend-ev-reg__check'), null);
});

test('should render an https link in the caption opening in a new tab', async (t) => {
  const { label } = await caption(t, 'I have read and agree to the [Terms and Conditions](https://example.org/terms-and-conditions/)');
  assert.equal(label.textContent, 'I have read and agree to the Terms and Conditions');
  const link = label.querySelector('a');
  assert.equal(link.textContent, 'Terms and Conditions');
  assert.equal(link.getAttribute('href'), 'https://example.org/terms-and-conditions/');
  assert.equal(link.target, '_blank');
  assert.equal(link.rel, 'noopener noreferrer');
});

test('should link a site-relative path and every link in a caption', async (t) => {
  const { label } = await caption(t, 'Read the [terms](/terms) and the [privacy policy](https://example.org/privacy).');
  const links = Array.from(label.querySelectorAll('a'));
  assert.deepEqual(links.map((link) => [link.textContent, link.getAttribute('href')]), [
    ['terms', '/terms'],
    ['privacy policy', 'https://example.org/privacy'],
  ]);
  assert.equal(label.textContent, 'Read the terms and the privacy policy.');
});

test('should link an https url containing balanced parentheses', async (t) => {
  const { label } = await caption(t, 'See the [terms](https://example.org/terms_(2026)) first');
  const link = label.querySelector('a');
  assert.equal(link.textContent, 'terms');
  assert.equal(link.getAttribute('href'), 'https://example.org/terms_(2026)');
  assert.equal(label.textContent, 'See the terms first');
});

test('should show nothing beside the box when the placeholder is only whitespace', async (t) => {
  const { label, question } = await caption(t, '   ');
  assert.equal(label, null);
  assert.equal(question.querySelector('.agend-ev-reg__check'), null);
});

test('should keep an unlinked caption exactly as typed, spaces included', async (t) => {
  const { label } = await caption(t, '  [x](javascript:x)  ');
  assert.equal(label.querySelector('a'), null);
  assert.equal(label.textContent, '  [x](javascript:x)  ');
});

test('should keep any other link target as the typed text', async (t) => {
  for (const typed of [
    '[click](javascript:alert(1))',
    '[click](http://example.org/terms)',
    '[click](mailto:someone@example.org)',
    '[click](//elsewhere.example/terms)',
    '[click](/\\elsewhere.example/terms)',
    '<b>bold</b> [click](data:text/html,hi)',
  ]) {
    const { label } = await caption(t, typed);
    assert.equal(label.querySelector('a'), null, typed);
    assert.equal(label.querySelector('b'), null, typed);
    assert.equal(label.textContent, typed);
  }
});

test('should tick the box from the caption text but not from the link', async (t) => {
  const { box, label } = await caption(t, 'I agree to the [terms](https://example.org/terms)');
  label.querySelector('a').click();
  assert.equal(box.checked, false);
  label.click();
  assert.equal(box.checked, true);
});
