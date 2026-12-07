/** Real PHP HTTP headers and server output, with test doubles for WordPress and the gateway. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

// CGI emits native PHP headers without opening a port, including in sandboxes.
async function page(viewer, surface) {
  const fixture = fileURLToPath(new URL('../fixtures/event-eligibility-http.php', import.meta.url));
  const result = spawnSync('php-cgi', [], {
    env: { ...process.env, REDIRECT_STATUS: '1', REQUEST_METHOD: 'GET', SCRIPT_FILENAME: fixture,
      QUERY_STRING: new URLSearchParams({ viewer, surface }).toString() },
    encoding: 'utf8', timeout: 5000,
  });
  assert.equal(result.error, undefined, String(result.error));
  assert.equal(result.status, 0, result.stderr);
  const boundary = result.stdout.indexOf('\r\n\r\n');
  assert.ok(boundary >= 0, result.stdout);
  const headers = new Headers();
  for (const line of result.stdout.slice(0, boundary).split('\r\n')) {
    const colon = line.indexOf(':');
    headers.append(line.slice(0, colon), line.slice(colon + 1).trim());
  }
  const html = result.stdout.slice(boundary + 4);
  assert.equal(headers.get('status'), null, `${html}\n${result.stderr}`);
  assert.doesNotMatch(html, /Fatal error|Warning:/);
  return { response: { headers }, html };
}
function privatePage(response) {
  assert.equal(response.headers.get('cache-control'), 'private, no-store');
  assert.equal(response.headers.get('x-test-do-not-cache'), 'yes');
  assert.equal(response.headers.get('x-test-cache-bypass'), 'yes');
}

test('member-specific sections and enrolment note are absent for each non-eligible visitor', async () => {
  for (const viewer of ['eligible', 'ineligible', 'signed-out', 'no-restriction', 'outage', 'eligible']) {
    const { response, html } = await page(viewer, 'both');
    privatePage(response);
    if (viewer === 'eligible') {
      assert.match(html, /id="eligible"/);
      assert.match(html, /https:\/\/example.test\/private-enrol/);
      assert.doesNotMatch(html, /id="not_eligible"/);
    } else {
      assert.match(html, /id="not_eligible"/);
      assert.doesNotMatch(html, /id="eligible"|private-enrol|Enrol now/);
    }
  }
});

test('either rule and the note alone make allowed and omitted responses uncacheable', async () => {
  for (const surface of ['rule', 'inverse', 'note']) {
    for (const viewer of ['eligible', 'ineligible', 'signed-out']) {
      const { response, html } = await page(viewer, surface);
      privatePage(response);
      if (viewer !== 'eligible') assert.doesNotMatch(html, /private-enrol/);
    }
  }
});

test('ordinary fields, other record pages and event cards do not get eligibility cache headers', async () => {
  for (const surface of ['ordinary', 'non-event', 'card']) {
    const { response } = await page('eligible', surface);
    assert.equal(response.headers.get('cache-control'), null);
    assert.equal(response.headers.get('x-test-do-not-cache'), 'no');
    assert.equal(response.headers.get('x-test-cache-bypass'), null);
  }
});


test('a personalised virtual page keeps its body out of the shared posts object cache', async () => {
  for (const viewer of ['eligible', 'ineligible']) {
    const { response, html } = await page(viewer, 'virtual');
    privatePage(response);
    assert.equal(response.headers.get('x-test-shared-body'), 'empty');
    if (viewer === 'eligible') assert.match(html, /private-enrol/);
    else assert.doesNotMatch(html, /private-enrol/);
  }
});
