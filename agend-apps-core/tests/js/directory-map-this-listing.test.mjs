/**
 * The Agend Map's "This listing" view (assets/js/directory-map.js): one office
 * is centred at street level, several are fitted, and a pin without usable
 * coordinates is ignored.
 *
 * Run with: node --test agend-apps-core/tests/js/directory-map-this-listing.test.mjs
 *
 * The script is an IIFE with no exports, so the functions under test are cut
 * out of its source by name.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const script = readFileSync(new URL('../../assets/js/directory-map.js', import.meta.url), 'utf8');

function cutFunction(source, name) {
  const start = source.indexOf(`  function ${name}(`);
  assert.notEqual(start, -1, `${name} not found in directory-map.js`);
  let depth = 0;
  for (let i = source.indexOf('{', start); i < source.length; i += 1) {
    if (source[i] === '{') depth += 1;
    if (source[i] === '}') {
      depth -= 1;
      if (depth === 0) return source.slice(start, i + 1);
    }
  }
  throw new Error(`${name} has no closing brace`);
}

const zoom = script.match(/^  var THIS_LISTING_ZOOM = [^;]+;$/m);
assert.ok(zoom, 'THIS_LISTING_ZOOM not found in directory-map.js');

const { thisListingView, followsCatalogue } = new Function(
  `${zoom[0]}\n${cutFunction(script, 'validPoint')}\n${cutFunction(script, 'thisListingView')}\n${cutFunction(script, 'followsCatalogue')}\nreturn { thisListingView, followsCatalogue };`,
)();

test('only a catalogue map follows or drives a catalogue', () => {
  assert.equal(followsCatalogue({}), true);
  assert.equal(followsCatalogue({ thisListing: { name: 'A', pins: [] } }), false);
});

test('the init path gates catalogue listeners on followsCatalogue', () => {
  const results = script.indexOf("addEventListener('agend:directory-results'");
  const view = script.indexOf("addEventListener('agend:directory-view'");
  const move = script.indexOf("map.on('moveend'");
  for (const at of [results, view, move]) {
    assert.notEqual(at, -1);
    assert.ok(script.slice(at, at + 400).includes('followsCatalogue(cfg)'), 'listener not gated');
  }
});

test('one located office is centred at street level', () => {
  const view = thisListingView([{ latitude: -33.5, longitude: 151.25 }]);
  assert.deepEqual(view.centre, [-33.5, 151.25]);
  assert.equal(view.zoom, 15);
  assert.equal(view.bounds, undefined);
});

test('several offices are fitted to their bounds', () => {
  const view = thisListingView([
    { latitude: -33.5, longitude: 151.25 },
    { latitude: '-37.8', longitude: '144.9' },
  ]);
  assert.deepEqual(view.bounds, [[-33.5, 151.25], [-37.8, 144.9]]);
  assert.equal(view.centre, undefined);
});

test('pins without usable coordinates are ignored', () => {
  const view = thisListingView([
    { latitude: null, longitude: null },
    { latitude: 'x', longitude: 1 },
    { latitude: 95, longitude: 1 },
    { latitude: 10, longitude: 20 },
  ]);
  assert.deepEqual(view.centre, [10, 20]);
});

test('no located office gives no view', () => {
  assert.equal(thisListingView([]), null);
  assert.equal(thisListingView(undefined), null);
  assert.equal(thisListingView([{ latitude: null, longitude: null }]), null);
});
