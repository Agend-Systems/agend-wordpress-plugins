/**
 * The jobs board telling this site that Apply was clicked, without ever
 * getting in the way of the application itself.
 * Run with: node --test agend-apps-core/tests/js/jobs-apply-clicks.test.cjs
 */
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const source = readFileSync(join(__dirname, '../../assets/js/jobs-catalogue.js'), 'utf8');
const cfg = { detail: { emailApply: true, applyLabel: 'Apply now' } };
const ID = '11111111-2222-3333-4444-555555555555';
const job = { id: ID, title: 'SMSF Accountant', application_url: 'https://careers.example.test/apply', application_email: 'jobs@example.test' };
const endpoint = `https://example.test/wp-json/agend-apps/v1/jobs/${ID}/apply-click`;

function board(t, { beacon = () => true, fetch = async () => ({}), restUrl = 'https://example.test/wp-json/agend-apps/v1/' } = {}) {
  const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://example.test/careers/' });
  t.after(() => dom.window.close());
  const errors = [];
  dom.window.addEventListener('error', (event) => { event.preventDefault(); errors.push(event.message); });
  const beacons = [];
  const fetches = [];
  const window = { agendApps: { restUrl, nonce: 'n' }, addEventListener() {}, location: dom.window.location };
  const navigator = beacon ? { sendBeacon: (...args) => { beacons.push(args); return beacon(...args); } } : {};
  const send = (...args) => { fetches.push(args); return fetch(...args); };
  new Function('window', 'document', 'navigator', 'fetch', source)(window, dom.window.document, navigator, send);
  const click = (link, type = 'click', init = {}) => {
    dom.window.document.body.appendChild(link);
    return link.dispatchEvent(new dom.window.MouseEvent(type, { bubbles: true, cancelable: true, ...init }));
  };
  return { api: window.agendJobsBoard, beacons, fetches, errors, click };
}

const links = (node) => [...node.querySelectorAll('a')];

for (const layout of ['applyAction', 'applyBox']) {
  test(`${layout}: should count a click on the application link and leave the link alone`, (t) => {
    const { api, beacons, fetches, click } = board(t);
    const [apply] = links(api[layout](job, cfg));
    assert.equal(click(apply), true, 'the browser still follows the link');
    assert.equal(apply.href, 'https://careers.example.test/apply');
    assert.deepEqual(beacons, [[endpoint]]);
    assert.equal(fetches.length, 0);
  });

  test(`${layout}: should count a click when the job is applied for by email`, (t) => {
    const { api, beacons, click } = board(t);
    const [apply] = links(api[layout]({ ...job, application_url: '' }, cfg));
    assert.match(apply.href, /^mailto:/);
    assert.equal(click(apply), true);
    assert.deepEqual(beacons, [[endpoint]]);
  });
}

test('should count a click on the "or email" address beside the button', (t) => {
  const { api, beacons, click } = board(t);
  const [, mail] = links(api.applyBox(job, cfg));
  assert.match(mail.href, /^mailto:/);
  assert.equal(click(mail), true);
  assert.equal(beacons.length, 1);
});

test('should count a middle click and a new-tab click, and not a right click', (t) => {
  const middle = board(t);
  middle.click(links(middle.api.applyAction(job, cfg))[0], 'auxclick', { button: 1 });
  assert.equal(middle.beacons.length, 1);

  const newTab = board(t);
  newTab.click(links(newTab.api.applyAction(job, cfg))[0], 'click', { ctrlKey: true });
  assert.equal(newTab.beacons.length, 1);

  const right = board(t);
  right.click(links(right.api.applyAction(job, cfg))[0], 'auxclick', { button: 2 });
  assert.equal(right.beacons.length, 0);
});

test('should send one message a job when Apply is clicked twice', (t) => {
  const { api, beacons, click } = board(t);
  const box = links(api.applyBox(job, cfg));
  click(box[0]);
  click(box[0]);
  click(box[1]);
  assert.equal(beacons.length, 1);
  click(links(api.applyBox({ ...job, id: '99999999-2222-3333-4444-555555555555' }, cfg))[0]);
  assert.equal(beacons.length, 2);
});

test('should use a request that outlives the page when there is no beacon or it is refused', (t) => {
  for (const beacon of [null, () => false]) {
    const { api, fetches, click } = board(t, { beacon });
    assert.equal(click(links(api.applyAction(job, cfg))[0]), true);
    assert.deepEqual(fetches, [[endpoint, { method: 'POST', keepalive: true, credentials: 'omit' }]]);
  }
});

test('should let the visitor through when every way of counting fails', async (t) => {
  const failures = [
    { beacon: () => { throw new Error('blocked'); } },
    { beacon: null, fetch: () => { throw new Error('blocked'); } },
    { beacon: null, fetch: () => Promise.reject(new Error('offline')) },
  ];
  for (const failure of failures) {
    const { api, errors, click } = board(t, failure);
    assert.equal(click(links(api.applyAction(job, cfg))[0]), true);
    assert.deepEqual(errors, [], 'nothing reaches the page as an error');
  }
  await new Promise((resolve) => setTimeout(resolve, 0));
});

test('should build the address when the site has plain permalinks', (t) => {
  const { api, beacons, click } = board(t, { restUrl: 'https://example.test/?rest_route=/agend-apps/v1/' });
  click(links(api.applyAction(job, cfg))[0]);
  assert.deepEqual(beacons, [[`https://example.test/?rest_route=/agend-apps/v1/jobs/${ID}/apply-click`]]);
});

test('should count nothing when the listing has closed', (t) => {
  const { api } = board(t);
  assert.equal(links(api.applyAction({ ...job, expires_at: '2020-01-01T00:00:00Z' }, cfg)).length, 0);
});
