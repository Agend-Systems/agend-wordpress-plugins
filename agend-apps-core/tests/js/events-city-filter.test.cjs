/**
 * The Events widget's City filter offers the cities of the events the
 * catalogue can show (its timeframe and exclusions applied), never the
 * organisation's saved venues, so every option returns at least one event.
 * Run with node --test on this file.
 */
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const source = readFileSync(require.resolve('../../assets/js/events-catalogue.js'), 'utf8');
const purifier = readFileSync(require.resolve('../../assets/js/vendor/purify.min.js'), 'utf8');
const markup = JSON.parse(readFileSync(require.resolve('../fixtures/events-catalogue-render.json'), 'utf8')).defaults;

const NOW = Date.now();
const DAY = 24 * 60 * 60 * 1000;

function event(slug, city, offsetDays) {
  const start = new Date(NOW + offsetDays * DAY);
  return {
    id: slug,
    slug,
    name: slug,
    venue_type: 'physical',
    venue_city: city,
    start_date: start.toISOString(),
    end_date: new Date(start.getTime() + 2 * 60 * 60 * 1000).toISOString(),
  };
}

const SAVED_VENUES = [
  { id: 'v1', name: 'Old Hall', city: 'Hobart' },
  { id: 'v2', name: 'Unused Rooms', city: 'Perth' },
];

const EVENTS = [
  event('workshop', 'Adelaide', 10),
  event('forum', 'Darwin', 20),
  event('dinner', 'Adelaide', 30),
  event('last-year', 'Hobart', -200),
];

function arrayParam(params, key) {
  return params.getAll(key + '[]');
}

// Applies the scope and filters the gateway applies to GET /events, and pages
// at the gateway's own size whatever `limit` asks for.
function gateway(events, pageSize, params) {
  const now = Date.now();
  const timeframe = params.get('timeframe');
  const excludeCities = arrayParam(params, 'excludeCities');
  const cities = arrayParam(params, 'cities');
  const city = params.get('city');
  const matching = events.filter((ev) => {
    const ended = Date.parse(ev.end_date) < now;
    if (timeframe === 'upcoming' && ended) return false;
    if (timeframe === 'past' && !ended) return false;
    if (excludeCities.includes(ev.venue_city)) return false;
    if (cities.length && !cities.includes(ev.venue_city)) return false;
    if (!cities.length && city && String(ev.venue_city).toLowerCase() !== city.toLowerCase()) return false;
    return true;
  });
  const page = Number(params.get('page') || 1);
  const totalPages = Math.max(1, Math.ceil(matching.length / pageSize));
  return {
    success: true,
    data: matching.slice((page - 1) * pageSize, page * pageSize),
    meta: {
      pagination: { page, limit: pageSize, total: matching.length, total_pages: totalPages, has_next: page < totalPages, has_prev: page > 1 },
    },
  };
}

async function settle(window) {
  for (let i = 0; i < 20; i += 1) {
    await new Promise((resolve) => window.setTimeout(resolve, 0));
  }
}

async function boot({ events = EVENTS, pageSize = 20, timeframe = 'upcoming', exclusions = {}, cityMulti = false } = {}) {
  const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://site.example/events/', runScripts: 'outside-only' });
  const { window } = dom;
  window.document.body.innerHTML = markup;
  const root = window.document.querySelector('.agend-events-catalogue');
  const cfg = JSON.parse(root.getAttribute('data-agend-events-config'));
  root.setAttribute(
    'data-agend-events-config',
    JSON.stringify({
      ...cfg,
      filters: { ...cfg.filters, search: false, category: false, type: false, date: false, city: true, cityMulti },
      exclusions: { ...cfg.exclusions, ...exclusions },
      timeframe,
    }),
  );
  window.agendApps = { restUrl: 'https://site.example/wp-json/agend-apps/v1/' };
  const requests = [];
  window.fetch = (requestUrl) => {
    const url = new URL(requestUrl);
    const path = url.pathname.replace('/wp-json/agend-apps/v1', '');
    let body = { success: true, data: [] };
    if (path === '/events') {
      body = gateway(events, pageSize, url.searchParams);
    } else if (path === '/events/venues') {
      body = { success: true, data: SAVED_VENUES };
    }
    requests.push({ path, params: url.searchParams, returned: Array.isArray(body.data) ? body.data.length : 0 });
    return Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });
  };
  window.eval(purifier);
  window.eval(source);
  await settle(window);
  return { window, root, requests };
}

function cityRequests(requests) {
  return requests.filter((r) => r.path === '/events' && r.params.get('limit') === '100');
}

function catalogueRequests(requests) {
  return requests.filter((r) => r.path === '/events' && r.params.get('limit') !== '100');
}

function selectOptions(root) {
  return Array.from(root.querySelector('select.agend-ev-filter').options).map((o) => o.textContent);
}

function checkboxOptions(root) {
  return Array.from(root.querySelectorAll('.agend-ev-multiselect__option')).map((row) => ({
    value: row.querySelector('input').value,
    label: row.querySelector('.agend-ev-multiselect__optlabel').textContent,
  }));
}

async function choose(window, select, value) {
  select.value = value;
  select.dispatchEvent(new window.Event('change'));
  await settle(window);
}

test('should offer only the cities of the events in scope, never the saved venues', async (t) => {
  const { window, root, requests } = await boot();
  t.after(() => window.close());

  assert.deepEqual(selectOptions(root), ['All Cities', 'Adelaide', 'Darwin']);
  assert.equal(requests.filter((r) => r.path === '/events/venues').length, 0);
});

test('should return at least one event for every City option (AC1)', async (t) => {
  const { window, root, requests } = await boot();
  t.after(() => window.close());

  const select = root.querySelector('select.agend-ev-filter');
  const values = Array.from(select.options).map((o) => o.value).filter(Boolean);
  assert.ok(values.length > 0);
  for (const value of values) {
    await choose(window, select, value);
    const last = catalogueRequests(requests).at(-1);
    assert.deepEqual(arrayParam(last.params, 'cities'), [value]);
    assert.ok(last.returned > 0, `${value} returned no events`);
  }
});

test('should not offer a city only past events use when the timeframe is upcoming (AC2)', async (t) => {
  const { window, root, requests } = await boot();
  t.after(() => window.close());

  assert.ok(!selectOptions(root).includes('Hobart'));
  for (const request of cityRequests(requests)) {
    assert.equal(request.params.get('timeframe'), 'upcoming');
  }
});

test('should follow the catalogue timeframe, offering past cities for a past catalogue', async (t) => {
  const { window, root } = await boot({ timeframe: 'past' });
  t.after(() => window.close());

  assert.deepEqual(selectOptions(root), ['All Cities', 'Hobart']);
});

test('should offer an upcoming event city that is not a saved venue (AC3)', async (t) => {
  const { window, root } = await boot();
  t.after(() => window.close());

  assert.ok(!SAVED_VENUES.some((venue) => venue.city === 'Darwin'));
  assert.ok(selectOptions(root).includes('Darwin'));
});

test('should apply the editor exclusions to the City options and send no visitor filter', async (t) => {
  const { window, root, requests } = await boot({ exclusions: { cities: ['Darwin'], categories: ['cat-1'], venueTypes: ['virtual'] } });
  t.after(() => window.close());

  assert.deepEqual(selectOptions(root), ['All Cities', 'Adelaide']);
  const [request] = cityRequests(requests);
  assert.deepEqual(arrayParam(request.params, 'excludeCities'), ['Darwin']);
  assert.deepEqual(arrayParam(request.params, 'excludeCategories'), ['cat-1']);
  assert.deepEqual(arrayParam(request.params, 'excludeVenueTypes'), ['virtual']);
  for (const key of ['search', 'city', 'type', 'category', 'startAfter', 'startBefore']) {
    assert.equal(request.params.get(key), null, key);
  }
  assert.deepEqual(arrayParam(request.params, 'cities'), []);
});

test('should offer the same in-scope cities in the multi-select City filter', async (t) => {
  const { window, root, requests } = await boot({ cityMulti: true });
  t.after(() => window.close());

  assert.deepEqual(checkboxOptions(root), [
    { value: 'Adelaide', label: 'Adelaide' },
    { value: 'Darwin', label: 'Darwin' },
  ]);
  assert.equal(requests.filter((r) => r.path === '/events/venues').length, 0);

  for (const box of root.querySelectorAll('.agend-ev-multiselect__checkbox')) {
    box.checked = true;
    box.dispatchEvent(new window.Event('change'));
    await settle(window);
    const last = catalogueRequests(requests).at(-1);
    assert.ok(last.returned > 0, `${box.value} returned no events`);
    box.checked = false;
    box.dispatchEvent(new window.Event('change'));
    await settle(window);
  }
});

test('should merge spellings that differ only in case or spaces into one sorted option', async (t) => {
  const events = [event('a', 'darwin', 5), event('b', ' Adelaide ', 6), event('c', 'Adelaide', 7), event('d', 'ADELAIDE', 8), event('e', '', 9), event('f', null, 10)];
  const { window, root, requests } = await boot({ events, cityMulti: true });
  t.after(() => window.close());

  assert.deepEqual(
    checkboxOptions(root).map((o) => o.label),
    ['Adelaide', 'darwin'],
  );
  const adelaide = root.querySelector('.agend-ev-multiselect__checkbox[value="Adelaide"]');
  adelaide.checked = true;
  adelaide.dispatchEvent(new window.Event('change'));
  await settle(window);
  const last = catalogueRequests(requests).at(-1);
  assert.deepEqual(arrayParam(last.params, 'cities'), [' Adelaide ', 'Adelaide', 'ADELAIDE']);
  assert.equal(last.returned, 3);
});

test('should send every spelling of an option from the single City select', async (t) => {
  const events = [event('a', 'Adelaide', 5), event('b', 'adelaide ', 6)];
  const { window, root, requests } = await boot({ events });
  t.after(() => window.close());

  assert.deepEqual(selectOptions(root), ['All Cities', 'Adelaide']);
  const select = root.querySelector('select.agend-ev-filter');
  await choose(window, select, 'Adelaide');
  let last = catalogueRequests(requests).at(-1);
  assert.deepEqual(arrayParam(last.params, 'cities'), ['Adelaide', 'adelaide ']);
  assert.equal(last.returned, 2);

  await choose(window, select, '');
  last = catalogueRequests(requests).at(-1);
  assert.deepEqual(arrayParam(last.params, 'cities'), []);
  assert.equal(last.params.get('city'), null);
});

test('should read every page of in-scope events, up to the page cap', async (t) => {
  const events = [];
  for (let i = 0; i < 44; i += 1) events.push(event('e' + i, 'Adelaide', i + 1));
  events.push(event('late', 'Broome', 60));
  const paged = await boot({ events, pageSize: 20 });
  t.after(() => paged.window.close());
  assert.deepEqual(selectOptions(paged.root), ['All Cities', 'Adelaide', 'Broome']);
  assert.deepEqual(cityRequests(paged.requests).map((r) => r.params.get('page')).sort(), ['1', '2', '3']);

  const many = [];
  for (let i = 0; i < 30; i += 1) many.push(event('m' + i, 'Adelaide', i + 1));
  const capped = await boot({ events: many, pageSize: 1 });
  t.after(() => capped.window.close());
  assert.equal(cityRequests(capped.requests).length, 10);
});

test('should show a city name as text, never as markup', async (t) => {
  const name = '<img src=x onerror="window.__pwned=1">Ballarat';
  const single = await boot({ events: [event('a', name, 5)] });
  t.after(() => single.window.close());
  assert.deepEqual(selectOptions(single.root), ['All Cities', name]);
  assert.equal(single.root.querySelector('select.agend-ev-filter img'), null);

  const multi = await boot({ events: [event('a', name, 5)], cityMulti: true });
  t.after(() => multi.window.close());
  assert.deepEqual(checkboxOptions(multi.root).map((o) => o.label), [name]);
  assert.equal(multi.root.querySelector('.agend-ev-multiselect img'), null);
  assert.equal(multi.window.__pwned, undefined);
});
