/**
 * The Agend Directory Count following the Directory Catalogue's filtered total
 * (assets/js/directory-count.js).
 *
 * Run with: node --test agend-apps-core/tests/js/directory-count.test.mjs
 *
 * The script is a browser script that finds its boxes in the document, so it is
 * run against a stand-in window and document and read back from the box.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../assets/js/directory-count.js', import.meta.url), 'utf8');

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
