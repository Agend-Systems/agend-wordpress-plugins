/**
 * The Agend Directory Count following the Directory Catalogue's filtered total
 * (assets/js/directory-count.js).
 *
 * Run with: node --test agend-apps-core/tests/js/directory-count.test.mjs
 *
 * The script is a browser script that finds its boxes in the document, so it is
 * run against a stand-in window and document and read back from the box.
 *
 * The catalogue's side (assets/js/directory-catalogue.js) is an IIFE with no
 * exports, so its announce() is cut out of the source, as
 * directory-query-params.test.mjs does for queryParams(), and run against a
 * stand-in published catalogue.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../assets/js/directory-count.js', import.meta.url), 'utf8');
const catalogueScript = readFileSync(new URL('../../assets/js/directory-catalogue.js', import.meta.url), 'utf8');

function between(text, start, end) {
  const from = text.indexOf(start);
  const to = text.indexOf(end, from);
  assert.ok(from !== -1 && to !== -1, `directory-catalogue.js no longer contains the markers "${start}" and "${end}"`);

  return text.slice(from, to);
}

const announceSource = between(catalogueScript, 'function announce(', '// List / Map switch');

/**
 * The catalogue's real announce(), with the published catalogue, the document
 * and the address writer stood in. Returns the published object and the events
 * dispatched, each with the published lastPagination as it was at dispatch.
 */
function catalogueAnnouncer() {
  const published = { lastParams: null, lastPagination: null };
  const events = [];
  const fakeDocument = {
    dispatchEvent(event) {
      events.push({ type: event.type, detail: event.detail, lastPaginationAtDispatch: published.lastPagination });
    },
  };
  class FakeCustomEvent {
    constructor(type, init) {
      this.type = type;
      this.detail = init && init.detail;
    }
  }
  const announce = new Function(
    'published',
    'document',
    'CustomEvent',
    'queryParams',
    'writeAddress',
    `var writeOnNextSearch = false;\n${announceSource}\nreturn announce;`,
  )(published, fakeDocument, FakeCustomEvent, () => ({ page: 1 }), () => {});

  return { announce, published, events };
}

function load({ follow = true, catalogue = null } = {}) {
  const listeners = {};
  const number = { textContent: '1,559' };
  const label = { textContent: 'listings' };
  const box = {
    getAttribute: () => JSON.stringify({ follow, one: 'listing', other: 'listings' }),
    querySelector: (selector) => (selector === '.agend-dc__number' ? number : label),
  };
  const fakeDocument = {
    readyState: 'complete',
    documentElement: { lang: 'en-AU' },
    querySelectorAll: () => [box],
    addEventListener(name, handler) {
      listeners[name] = handler;
    },
  };
  const fakeWindow = { agendCatalogues: catalogue ? { listing: catalogue } : undefined };
  new Function('window', 'document', source)(fakeWindow, fakeDocument);
  const announce = (pagination) => listeners['agend:directory-results']({ detail: { pagination } });
  return { number, label, announce };
}

test('should show the filtered total when the catalogue announced its first page before the count started', () => {
  const { number, label } = load({ catalogue: { lastPagination: { page: 1, total: 427 } } });

  assert.equal(number.textContent, '427');
  assert.equal(label.textContent, 'listings');
});

test('should use the singular label when the catalogue already found one listing', () => {
  const { number, label } = load({ catalogue: { lastPagination: { page: 1, total: 1 } } });

  assert.equal(number.textContent, '1');
  assert.equal(label.textContent, 'listing');
});

test('should keep the server total when the catalogue has announced nothing yet', () => {
  const { number } = load({ catalogue: { lastPagination: null } });

  assert.equal(number.textContent, '1,559');
});

test('should follow results announced after the count started', () => {
  const { number, announce } = load();

  announce({ page: 1, total: 3 });

  assert.equal(number.textContent, '3');
});

test('should ignore the catalogue when the widget is not set to follow it', () => {
  const { number } = load({ follow: false, catalogue: { lastPagination: { page: 1, total: 427 } } });

  assert.equal(number.textContent, '1,559');
});

test('should keep the announced pagination on the catalogue before the results event goes out', () => {
  const { announce, published, events } = catalogueAnnouncer();
  const pagination = { page: 1, limit: 6, total: 427 };

  announce(pagination);

  assert.equal(published.lastPagination, pagination);
  assert.equal(events.length, 1);
  assert.equal(events[0].type, 'agend:directory-results');
  assert.equal(events[0].lastPaginationAtDispatch, pagination);
  assert.equal(events[0].detail.pagination, pagination);
});

test('should clear the kept pagination when the catalogue announces results without one', () => {
  const { announce, published } = catalogueAnnouncer();

  announce({ page: 1, total: 427 });
  announce(undefined);

  assert.equal(published.lastPagination, null);
});

test('should show the filtered total when the real catalogue announced before the count started', () => {
  const { announce, published } = catalogueAnnouncer();
  announce({ page: 1, limit: 6, total: 427 });

  const { number, label } = load({ catalogue: published });

  assert.equal(number.textContent, '427');
  assert.equal(label.textContent, 'listings');
});
