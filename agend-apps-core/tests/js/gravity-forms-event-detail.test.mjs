import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const source = readFileSync(new URL('../../assets/js/events-catalogue.js', import.meta.url), 'utf8');
const purifier = readFileSync(new URL('../../assets/js/vendor/purify.min.js', import.meta.url), 'utf8');

async function settle(window) {
  for (let i = 0; i < 5; i++) await new Promise(resolve => window.setTimeout(resolve, 0));
}

async function boot(result = '') {
  const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://example.test/events/event/course-day/', runScripts: 'outside-only' });
  const { window } = dom;
  const cfg = JSON.stringify({ ssrDetail: true, deepLink: 'course-day' });
  window.document.body.innerHTML = `<div class="agend-events-catalogue" data-agend-events-config='${cfg}'>
    <div class="agend-ev-detail">
      <details id="outer"><summary>Course</summary>
        <details id="step"><summary>Eligibility</summary><div id="form-slot">${result}</div></details>
      </details>
      <div class="agend-ev-detail__ticket" data-agend-ticket-id="course-ticket"><span>Course place</span><p class="agend-ev-audience">Eligibility required</p></div>
    </div></div>`;
  const sent = [];
  const jqueryEvents = {};
  window.jQuery = () => ({ on(events, handler) { events.split(' ').forEach(name => { jqueryEvents[name] = handler; }); } });
  window.agendApps = { restUrl: 'https://example.test/wp-json/agend-apps/v1/', restNonce: 'member-nonce', signedIn: true };
  window.fetch = async (url) => {
    sent.push(url);
    return { json: async () => ({ data: [{ ticket: { id: 'course-ticket', description: 'Complete the form.\n[when eligible]\n<a href="https://example.test/enrol">Enrol now</a><script>window.bad = true</script>' }, audience: { label: 'Eligible members', eligible: true } }] }) };
  };
  window.eval(purifier);
  window.eval(source);
  await settle(window);
  return { window, sent, jqueryEvents };
}

test('opens nested steps on a standard validation response and keeps the entered value', async () => {
  const { window, sent } = await boot('<form id="gform_4"><div class="gform_validation_errors">Required field missing</div><input value="Entered value"></form>');
  try {
    assert.equal(window.document.querySelector('#outer').open, true);
    assert.equal(window.document.querySelector('#step').open, true);
    assert.equal(window.document.querySelector('input').value, 'Entered value');
    assert.equal(sent.length, 0);
  } finally { window.close(); }
});

test('opens the standard confirmation step and refreshes the existing ticket panel immediately', async () => {
  const { window, sent } = await boot('<div class="gform_confirmation_wrapper" id="gform_confirmation_wrapper_4"><div id="gform_confirmation_message_4">Thank you</div></div>');
  try {
    assert.equal(window.document.querySelector('#step').open, true);
    assert.equal(sent.length, 1);
    assert.ok(sent[0].endsWith('/events/course-day/tickets'));
    const row = window.document.querySelector('[data-agend-ticket-id]');
    assert.ok(row.querySelector('.agend-ev-audience--eligible'));
    assert.equal(row.querySelector('a').textContent, 'Enrol now');
    assert.ok(!row.textContent.includes('Complete the form'));
    assert.equal(row.querySelector('script'), null);
    assert.equal(window.bad, undefined);
  } finally { window.close(); }
});

test('refreshes after legacy AJAX confirmation without a registration view or reload', async () => {
  const { window, sent, jqueryEvents } = await boot('<form id="gform_4"><input value="yes"></form>');
  try {
    assert.equal(sent.length, 0);
    assert.equal(typeof jqueryEvents.gform_confirmation_loaded, 'function');
    window.document.querySelector('#form-slot').innerHTML = '<div class="gform_confirmation_wrapper" id="gform_confirmation_wrapper_4">Thank you</div>';
    jqueryEvents.gform_confirmation_loaded({}, 4);
    await settle(window);
    assert.equal(window.document.querySelector('#outer').open, true);
    assert.equal(window.document.querySelector('#step').open, true);
    assert.equal(sent.length, 1);
    assert.ok(window.document.querySelector('[data-agend-ticket-id] a'));
    assert.equal(window.location.pathname, '/events/event/course-day/');
    // Repeated events and the observer must not create a fetch loop.
    jqueryEvents.gform_confirmation_loaded({}, 4);
    await settle(window);
    assert.equal(sent.length, 1);
  } finally { window.close(); }
});

test('reveals modern AJAX validation and confirmation replacements', async () => {
  const { window, sent } = await boot('<form id="gform_4"></form>');
  try {
    const slot = window.document.querySelector('#form-slot');
    slot.innerHTML = '<form id="gform_4"><div class="gform_validation_errors">Required</div><input value="Retained"></form>';
    window.document.dispatchEvent(new window.CustomEvent('gform/post_render', { detail: { formId: 4 } }));
    await settle(window);
    assert.equal(window.document.querySelector('#step').open, true);
    assert.equal(window.document.querySelector('input').value, 'Retained');
    assert.equal(sent.length, 0);
    slot.innerHTML = '<div id="gform_confirmation_message_4">Thank you</div>';
    window.document.dispatchEvent(new window.CustomEvent('gform/ajax/post_ajax_submission', { detail: { formId: 4 } }));
    await settle(window);
    assert.equal(sent.length, 1);
    assert.ok(window.document.querySelector('[data-agend-ticket-id] .agend-ev-audience--eligible'));
  } finally { window.close(); }
});
