/**
 * Built-in catalogue detail: heading settings must leave the description and
 * the other detail sections intact. Run with node --test on this file.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const source = readFileSync(new URL('../../assets/js/events-catalogue.js', import.meta.url), 'utf8');
const purifier = readFileSync(new URL('../../assets/js/vendor/purify.min.js', import.meta.url), 'utf8');
const markup = JSON.parse(readFileSync(new URL('../fixtures/events-catalogue-render.json', import.meta.url), 'utf8')).defaults;
const event = {
  id: 'event-1',
  slug: 'conference',
  name: 'Annual Conference',
  description: '<h2>Our own heading</h2><p>About the event.</p>',
  speakers: [{ name: 'Alex' }],
  gallery_images: ['https://example.test/one.jpg'],
  sponsors: [{ name: 'Sponsor' }],
};

async function render(aboutHeading, detail = event) {
  const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://site.example/events/', runScripts: 'outside-only' });
  const { window } = dom;
  window.document.body.innerHTML = markup;
  const root = window.document.querySelector('.agend-events-catalogue');
  const cfg = JSON.parse(root.getAttribute('data-agend-events-config'));
  root.setAttribute('data-agend-events-config', JSON.stringify({ ...cfg, deepLink: event.slug, aboutHeading }));
  window.agendApps = { restUrl: 'https://site.example/wp-json/agend-apps/v1/' };
  window.fetch = (url) => Promise.resolve({
    ok: true,
    status: 200,
    json: () => Promise.resolve(new URL(url).pathname.endsWith('/events/' + event.slug)
      ? { success: true, data: detail }
      : { success: true, data: [] }),
  });
  window.eval(purifier);
  window.eval(source);
  for (let i = 0; i < 10; i += 1) {
    await new Promise((resolve) => window.setTimeout(resolve, 0));
  }
  return { window, root };
}

for (const [name, setting, title] of [
  ['legacy config', undefined, 'About This Event'],
  ['default', { show: true, title: 'About This Event' }, 'About This Event'],
  ['off', { show: false, title: 'Hidden heading' }, null],
  ['custom text', { show: true, title: 'Programme <Overview> & Details' }, 'Programme <Overview> & Details'],
  ['translated default', { show: true, title: 'À propos de cet événement' }, 'À propos de cet événement'],
  ['empty text', { show: true, title: '' }, 'About This Event'],
  ['whitespace-only text', { show: true, title: ' \t\n\r ' }, 'About This Event'],
  ['padded custom text', { show: true, title: ' \tProgramme Overview\n ' }, 'Programme Overview'],
]) {
  test(`should honour ${name} while preserving the rest of the detail`, async () => {
    const { window, root } = await render(setting);
    try {
      const sections = root.querySelectorAll('.agend-ev-detail__main > .agend-ev-detail__section');
      assert.equal(sections.length, 4);
      const heading = sections[0].querySelector('h3.agend-ev-detail__section-title');
      assert.equal(heading?.textContent ?? null, title);
      assert.equal(sections[0].querySelector('.agend-ev-detail__body-text').innerHTML, event.description);
      assert.equal(heading?.children.length ?? 0, 0);
      assert.deepEqual(Array.from(sections).slice(1).map((section) => section.querySelector('h3').textContent), ['Presenters', 'Gallery', 'Sponsors']);
    } finally {
      window.close();
    }
  });
}

test('should omit the description section when the description is empty', async () => {
  const { window, root } = await render({ show: true, title: 'About This Event' }, { ...event, description: '' });
  try {
    assert.equal(root.querySelector('.agend-ev-detail__body-text'), null);
    assert.deepEqual(Array.from(root.querySelectorAll('h3.agend-ev-detail__section-title')).map((heading) => heading.textContent), ['Presenters', 'Gallery', 'Sponsors']);
  } finally {
    window.close();
  }
});
