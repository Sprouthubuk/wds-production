// Closed and drawn competitions never look live (Dec 2026): no "Live now", no countdown, no entry panel, no
// Enter / price / Free postal entry buttons. The competition page shows a result panel instead: the winner
// ("First I.", ticket and verify link) only once the API sends a published, announced result. Cards, the home
// hero, the sticky bars and the basket follow the same rule. Run: npm test (after a build).
// Live and coming-soon dates are in 2099; finished ones are fixed in December 2026.
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { basketLineIssue, isFinished, resultPhase, shortName, sortForListing } from '../src/lib/finished.ts';

const base0 = {
  strapline: 'A prize.', category: 'cars', badge: null, description: ['A prize.'], specs: [],
  ticketPrice: 14.95, totalTickets: 750, ticketsSold: 0, maxPerPerson: null, bundles: [{ qty: 3, price: 40 }],
  opensAt: null, notOpenYet: null, postalClosesAtCustom: null, postalEntryEnabled: true, eventSalesEnabled: false,
  cashAlternative: null, buildVideoUrl: null, verityRef: 'VTY-X', drawMethod: 'verity', postponement: null, preview: false, result: null,
};
const comp = (id, slug, title, over) => ({ ...base0, id, slug, title, images: [{ src: '/images/e46-clubsport-34.jpg', alt: title }], ...over });
const past = { closesAt: '2026-12-20T19:00:00+00:00', postalClosesAt: '2026-12-20T19:00:00+00:00', drawAt: '2026-12-24T19:30:00+00:00' };

const LIVE = comp(1, 'live-wheels', 'Forged Wheel Set', { status: 'live', ticketsSold: 40, badge: 'Main event',
  closesAt: '2099-12-20T19:00:00+00:00', postalClosesAt: '2099-12-20T19:00:00+00:00', drawAt: '2099-12-24T19:30:00+00:00' });
const SOON = comp(2, 'soon-seats', 'Recaro Seat Pair', { status: 'coming_soon', opensAt: '2099-12-01T09:00:00+00:00',
  notOpenYet: 'Not open yet.', closesAt: '2099-12-20T19:00:00+00:00', postalClosesAt: '2099-12-20T19:00:00+00:00', drawAt: '2099-12-24T19:30:00+00:00' });
const CLOSED = comp(3, 'closed-exhaust', 'Titanium Exhaust', { status: 'closed', ticketsSold: 300, ...past });
const UNPUB = comp(4, 'drawn-coilovers', 'Coilover Kit', { status: 'drawn', ticketsSold: 200, ...past });
const BMW = comp(5, 'bmw-e46-330ci-clubsport', 'BMW E46 330Ci Clubsport', { status: 'drawn', badge: 'Main event', ticketsSold: 612, ...past,
  result: { drawId: 7, drawnAt: '2026-12-24T19:31:05+00:00', publishedAt: '2026-12-24T19:45:00+00:00', winner: 'Kieran S.', ticket: '0104',
    livestreamUrl: 'https://www.instagram.com/p/draw-video/', verifyUrl: 'https://wdscompetitions.co.uk/verify/7', note: null } });
const STALE = comp(6, 'stale-live', 'Carbon Bonnet', { status: 'live', ticketsSold: 90,
  closesAt: '2026-12-01T19:00:00+00:00', postalClosesAt: '2026-12-01T19:00:00+00:00', drawAt: '2026-12-02T19:30:00+00:00' });
const ALL = [CLOSED, BMW, LIVE, UNPUB, STALE, SOON];
const FINISHED = [CLOSED, BMW, UNPUB, STALE];

let list = ALL;
const send = (res, status, body) => { res.writeHead(status, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(body)); };
let api, site, base;
before(async () => {
  api = createServer((req, res) => {
    const path = req.url.split('?')[0];
    if (path === '/api/competitions') return send(res, 200, { data: list });
    const c = ALL.find((x) => path === `/api/competitions/${x.slug}`);
    if (c) return send(res, 200, { data: c });
    if (path === '/api/upcoming') return send(res, 200, { data: null });
    if (path === '/api/winners') return send(res, 200, { data: [] });
    return send(res, 404, { message: 'Not found.' });
  });
  await new Promise((r) => api.listen(0, '127.0.0.1', r));
  const port = 5500 + Math.floor(Math.random() * 300);
  base = `http://127.0.0.1:${port}`;
  site = spawn(process.execPath, [fileURLToPath(new URL('../dist/server/entry.mjs', import.meta.url))], {
    env: { ...process.env, TZ: 'America/New_York', API_URL: `http://127.0.0.1:${api.address().port}`, HOST: '127.0.0.1', PORT: String(port) },
    stdio: 'ignore',
  });
  for (let i = 0; i < 100; i++) {
    try { await fetch(`${base}/robots.txt`); return; } catch { await new Promise((r) => setTimeout(r, 100)); }
  }
  throw new Error('site did not start');
});
after(() => { site?.kill(); api?.close(); });

/** The page without the site header and footer: their "Enter now" and "Free postal entry" links are site-wide, not for one competition. */
const body = (html) => html.replace(/<header class="site-header".*?<\/header>/s, '').replace(/<footer.*?<\/footer>/s, '')
  .replace(/<a href="\/competitions"[^>]*>Enter now<\/a>/g, ''); // the mobile menu's site-wide button
const page = async (path) => {
  const res = await fetch(base + path, { redirect: 'manual' });
  assert.equal(res.status, 200, path);
  return (await res.text()).replace(/<!--.*?-->/gs, '').replace(/&#39;/g, "'").replace(/&amp;/g, '&');
};
const chips = (html) => [...html.matchAll(/<span class="chip[^"]*"[^>]*>\s*<span class="dot"[^>]*><\/span>([^<]*)<\/span>/g)].map((m) => m[1].trim());
const meta = (html) => html.match(/<meta name="description" content="([^"]*)"/)?.[1] ?? '';
const ENTER = />\s*(Enter now|Enter free|Enter ·|Free postal entry|Add to basket)/;
/** The cards on a page, by title. */
const cards = (html) => Object.fromEntries(html.split('<article class="card comp"').slice(1).map((s) => [s.match(/<h3[^>]*><a[^>]*>([^<]+)</)?.[1], s.split('</article>')[0]]));

function assertFinished(full, label) {
  const html = body(full);
  assert.deepEqual(chips(html), [label], 'chip');
  assert.ok(!html.includes('Live now'), 'no Live now');
  assert.ok(!html.includes('data-countdown'), 'no countdown');
  assert.ok(!html.includes('data-entry-panel'), 'no entry panel');
  assert.ok(!html.includes('data-notify'), 'no notify panel');
  assert.ok(!ENTER.test(html), 'no Enter / Free postal entry button');
  assert.ok(!html.includes('Prefer not to pay'), 'no free route line');
  assert.ok(!html.includes('Get first access'), 'no first-access button on the page');
  assert.ok(full.includes('>Enter now<'), 'the header keeps its Enter now (something else is live)');
  assert.ok(!/ left</.test(html), 'no "left"');
  assert.ok(html.includes('data-result-panel'), 'result panel');
  assert.ok(!meta(html).startsWith('Win the'), 'meta description');
}

test('live: Live now, the entry panel, no result panel', async () => {
  const html = await page(`/competitions/${LIVE.slug}`);
  assert.deepEqual(chips(html), ['Live now']);
  assert.ok(html.includes('data-entry-panel'));
  assert.ok(!html.includes('data-result-panel'));
  assert.ok(meta(html).startsWith('Win the'));
});

test('coming soon: Coming soon, no entry panel, no result panel', async () => {
  const html = await page(`/competitions/${SOON.slug}`);
  assert.deepEqual([...new Set(chips(html))], ['Coming soon']);
  assert.ok(!html.includes('data-entry-panel'));
  assert.ok(!html.includes('data-result-panel'));
});

test('closed: Entries closed, when the winner will be drawn, nothing about a winner', async () => {
  const html = await page(`/competitions/${CLOSED.slug}`);
  assertFinished(html, 'Entries closed');
  assert.ok(html.includes('Entries closed 20 December 2026.'), 'closed date (UK)');
  assert.ok(html.includes('The winner will be drawn live on 24 December 2026 at 7:30pm on Instagram @wds_competitions.'), 'draw line');
  assert.ok(!html.includes('Winner:'), 'no winner');
  assert.ok(html.includes('300 tickets sold'), 'sold, worded as final');
  assert.ok(/Closed 20 December/.test(html.match(/data-key-terms[^>]*>(.*?)<\/p>/s)?.[1] ?? ''), 'key terms say Closed');
  assert.ok(html.includes('>Entries closed</a>') && html.includes('href="#result"'), 'sticky bar');
  assert.ok(/closed/i.test(meta(html)), 'meta says closed');
});

test('drawn, result not published yet: shown as closed, no winner', async () => {
  const html = await page(`/competitions/${UNPUB.slug}`);
  assertFinished(html, 'Entries closed');
  assert.ok(html.includes('The winner will be drawn live on'));
  assert.ok(!html.includes('Winner:') && !html.includes('/verify/'), 'nothing about a winner or the draw');
});

test('drawn and published: Drawn, the winner as first name and initial, ticket, verify and watch links', async () => {
  const html = await page(`/competitions/${BMW.slug}`);
  assertFinished(html, 'Drawn');
  assert.ok(html.includes('Winner: Kieran S. · Ticket #0104 · Drawn live 24 December 2026'), 'winner line');
  assert.ok(html.includes('href="/verify/7"') && html.includes('Verify this draw'), 'verify link');
  assert.ok(html.includes('href="https://www.instagram.com/p/draw-video/"') && html.includes('Watch the draw'), 'livestream link');
  assert.ok(html.includes('612 tickets sold'));
  assert.ok(html.includes('Drawn · see the result'), 'sticky bar');
  assert.ok(/drawn/i.test(meta(html)) && meta(html).includes('Kieran S.'), 'meta says drawn');
});

test('closesAt in the past with status still "live" renders as closed', async () => {
  const html = await page(`/competitions/${STALE.slug}`);
  assertFinished(html, 'Entries closed');
});

test('home and /competitions: live and coming soon first, finished cards say Drawn / Entries closed and never Enter', async () => {
  for (const path of ['/', '/competitions']) {
    const html = body(await page(path));
    const c = cards(html);
    for (const f of FINISHED) {
      assert.ok(c[f.title], `${path}: ${f.title} card`);
      assert.ok(!ENTER.test(c[f.title]), `${path}: no Enter on ${f.title}`);
      assert.ok(!c[f.title].includes('data-countdown'), `${path}: no countdown on ${f.title}`);
      assert.ok(c[f.title].includes(f === BMW ? 'Drawn' : 'Entries closed'), `${path}: ${f.title} label`);
      assert.ok(c[f.title].includes(`/competitions/${f.slug}#result`), `${path}: links to the result`);
    }
    assert.ok(c[BMW.title].includes('Kieran S.') && !c[CLOSED.title].includes('Winner'), `${path}: winner only when published`);
    assert.ok(ENTER.test(c[LIVE.title]), `${path}: the live card still has Enter`);
    const order = Object.keys(c);
    assert.ok(order.indexOf(LIVE.title) < order.indexOf(BMW.title) && order.indexOf(SOON.title) < order.indexOf(CLOSED.title), `${path}: live first`);
    if (path === '/competitions') {
      assert.ok(html.indexOf('Recently drawn') > html.indexOf(LIVE.title) && html.indexOf('Recently drawn') < html.indexOf(`>${BMW.title}<`), 'Recently drawn heading');
    }
  }
  const home = await page('/');
  const hero = home.split('<section class="hero')[1]?.split('</section>')[0] ?? '';
  assert.ok(hero.includes(LIVE.title.replace(/^BMW\s+/i, '')) && !hero.includes('Clubsport'), 'the hero features the live competition');
  const bar = home.split('class="sticky-bar"')[1] ?? '';
  assert.ok(bar.includes(LIVE.title), 'the sticky bar is for the live competition');
});

test('nothing live or coming soon: the home hero shows the most recent drawn competition as Drawn, with its winner', async () => {
  list = FINISHED;
  try {
    const home = await page('/');
    const hero = home.split('<section class="hero')[1]?.split('</section>')[0] ?? '';
    assert.ok(hero.includes('Clubsport'), 'the drawn BMW is featured');
    assert.ok(hero.includes('Drawn') && hero.includes('Kieran S.') && hero.includes('#0104'), 'Drawn, with the winner');
    assert.ok(!home.includes('data-entry-panel') && !home.includes('Live now') && !home.includes('data-countdown'), 'nothing live');
    assert.ok(!ENTER.test(body(home)), 'no Enter on the page (hero, cards, sticky bar)');
    assert.ok(!home.includes('>Enter now<'), 'the header and mobile menu offer first access, not Enter now');
    const bar = home.split('class="sticky-bar"')[1] ?? '';
    assert.ok(bar.includes('Drawn · see the result'), 'sticky bar');
    const comps = await page('/competitions');
    assert.ok(comps.includes('Recently drawn') && !ENTER.test(body(comps)) && !comps.includes('>Enter now<'), '/competitions');
  } finally {
    list = ALL;
  }
});

test('the rules: finished, phase, first name and initial, ordering, and a finished competition in the basket', () => {
  const now = Date.parse('2026-12-27T12:00:00Z');
  assert.equal(isFinished(LIVE, now), false);
  assert.equal(isFinished(SOON, now), false);
  for (const f of FINISHED) assert.equal(isFinished(f, now), true, f.slug);
  assert.equal(isFinished({ ...STALE, preview: true }, now), false, 'a draft preview is never finished');
  assert.equal(resultPhase(BMW), 'drawn');
  assert.equal(resultPhase(UNPUB), 'closed');
  assert.equal(resultPhase(CLOSED), 'closed');
  assert.equal(shortName('Kieran S.'), 'Kieran S.');
  assert.equal(shortName('Kieran  Smith'), 'Kieran S.');
  assert.equal(shortName('Kieran de la Smith'), 'Kieran S.');
  assert.equal(shortName('Kieran'), 'Kieran');
  assert.deepEqual(sortForListing(ALL, now).map((c) => c.slug), [LIVE.slug, SOON.slug, CLOSED.slug, BMW.slug, UNPUB.slug, STALE.slug]);

  const closed = basketLineIssue({ open: false, state: 'closed', message: 'Titanium Exhaust is closed for entries.' }, 'Titanium Exhaust');
  assert.deepEqual(closed, { unavailable: true, text: 'Entries have closed for Titanium Exhaust, so it can no longer be entered. Remove it to continue.' });
  assert.equal(basketLineIssue({ open: false, state: 'unavailable', message: 'This competition is no longer available.' }, 'X').unavailable, true);
  assert.equal(basketLineIssue({ open: false, state: 'not_open_yet', message: 'Not open yet.' }, 'X').unavailable, false, 'coming soon stays in the basket');
  assert.equal(basketLineIssue({ open: true, state: 'open', message: null }, 'X'), null);
});
