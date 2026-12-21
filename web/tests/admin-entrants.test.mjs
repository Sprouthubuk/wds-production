// Admin → Entrants: summary cards link to the filtered list, one column per competition ("12 online · 1 postal"),
// rows open the customer (account) or their orders (guest), and the CSV link carries exactly the current filters.
// Admin only. Run: npm test (after a build).
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ADMIN = { id: 1, firstName: 'Jo', lastName: 'Admin', email: 'jo@example.com', isAdmin: true, isStaff: true };
const STAFF = { ...ADMIN, id: 2, isAdmin: false };
const RES = {
  summary: { entrants: 55, freeOnly: 1, freeAndPaidOnline: 1, freeAndPaidPostalOnly: 1, multiplePaid: 26, paidPostalOnly: 2, paidOnlineAndPostal: 26, paidNeverFree: 52 },
  competitions: [
    { id: 2, title: 'BMW E46', slug: 'bmw', status: 'live', free: false, entrants: 53, online: 255, postal: 1, event: 0 },
    { id: 1, title: 'Bedside engine table', slug: 'table', status: 'live', free: true, entrants: 3, online: 3, postal: 0, event: 0 },
  ],
  data: [
    { name: 'Max Multi', email: 'multi@example.com', phone: '07700 900002', hasAccount: true, userId: 7, marketing: true, tickets: 13, spent: 65, firstAt: '2026-12-10T12:00:00+00:00', lastAt: '2026-12-10T12:00:00+00:00', competitions: { 2: { online: 12, postal: 1, event: 0 } } },
    { name: 'Pat Post', email: 'post@example.com', phone: null, hasAccount: false, userId: null, marketing: false, tickets: 1, spent: 0, firstAt: '2026-12-11T09:00:00+00:00', lastAt: '2026-12-12T09:00:00+00:00', competitions: { 1: { online: 1, postal: 0, event: 0 } } },
  ],
  meta: { total: 2, perPage: 50, currentPage: 1, lastPage: 1 },
};

const send = (res, status, body) => { res.writeHead(status, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(body)); };
let api, site, base, lastQuery = '';
before(async () => {
  api = createServer((req, res) => {
    const [path, query = ''] = req.url.split('?');
    const auth = req.headers.authorization ?? '';
    if (path === '/api/me') return auth === 'Bearer admin' ? send(res, 200, { data: ADMIN }) : auth === 'Bearer staff' ? send(res, 200, { data: STAFF }) : send(res, 401, {});
    if (path === '/api/admin/entrants') { lastQuery = decodeURIComponent(query); return auth === 'Bearer admin' ? send(res, 200, RES) : send(res, 403, {}); }
    return send(res, 404, { message: 'Not found.' });
  });
  await new Promise((r) => api.listen(0, '127.0.0.1', r));
  const port = 5500 + Math.floor(Math.random() * 300);
  base = `http://127.0.0.1:${port}`;
  site = spawn(process.execPath, [fileURLToPath(new URL('../dist/server/entry.mjs', import.meta.url))], {
    env: { ...process.env, API_URL: `http://127.0.0.1:${api.address().port}`, HOST: '127.0.0.1', PORT: String(port) },
    stdio: 'ignore',
  });
  for (let i = 0; i < 100; i++) {
    try { await fetch(`${base}/robots.txt`); return; } catch { await new Promise((r) => setTimeout(r, 100)); }
  }
  throw new Error('site did not start');
});
after(() => { site?.kill(); api?.close(); });

const get = (path, cookie) => fetch(base + path, { redirect: 'manual', headers: cookie ? { cookie } : {} });

test('the Entrants page: cards, per-competition columns, row links and the menu', async () => {
  const res = await get('/admin/entrants', 'wds_admin=admin');
  assert.equal(res.status, 200);
  const html = await res.text();
  assert.ok(html.includes('href="/admin/entrants"'), 'in the admin menu');
  assert.match(html, /Customers<\/span><\/a><a href="\/admin\/entrants"[^>]*>[\s\S]*?<path[\s\S]*?Entrants<\/span>/, 'right after Customers, with an icon');
  for (const [seg, n] of [['freeOnly', 1], ['freeAndPaidOnline', 1], ['freeAndPaidPostalOnly', 1], ['multiplePaid', 26], ['paidPostalOnly', 2], ['paidOnlineAndPostal', 26], ['paidNeverFree', 52]]) {
    assert.match(html, new RegExp(`href="\\?segment=${seg}"[^>]*>[\\s\\S]*?<b[^>]*>${n}</b>`), `card ${seg}`);
  }
  assert.match(html, /href="\?competitions\[\]=2"[^>]*>[\s\S]*?<b[^>]*>53<\/b>[\s\S]*?255 online · 1 postal/, 'entrants and tickets per competition');
  assert.ok(html.includes('12 online · 1 postal'), 'per-competition cell');
  assert.ok(html.includes('data-href="/admin/customers?q=multi%40example.com"'), 'account → customer page');
  assert.ok(html.includes('data-href="/admin/orders?q=post%40example.com"'), 'guest → their orders');
  assert.ok(html.includes('href="/api/admin/entrants.csv"'), 'CSV of everything when unfiltered');
  for (const s of ['card', 'payment', 'selfie', '/verifications/']) assert.ok(!html.toLowerCase().includes(`data-${s}`), s);
});

test('filters go to the API, and the CSV link carries exactly the same filters (not the page)', async () => {
  const qs = 'competitions[]=2&competitions[]=1&match=all&route[]=postal&has=2&not=1&q=pat&from=2026-12-01&to=2026-12-12&sort=spent&dir=asc&page=2&evil=1';
  const html = await (await get(`/admin/entrants?${qs}`, 'wds_admin=admin')).text();
  assert.equal(lastQuery, 'competitions[]=2&competitions[]=1&match=all&route[]=postal&has=2&not=1&q=pat&from=2026-12-01&to=2026-12-12&sort=spent&dir=asc&page=2');
  const href = html.match(/href="(\/api\/admin\/entrants\.csv[^"]*)"/)[1].replaceAll('&amp;', '&');
  assert.equal(decodeURIComponent(href), '/api/admin/entrants.csv?competitions[]=2&competitions[]=1&match=all&route[]=postal&has=2&not=1&q=pat&from=2026-12-01&to=2026-12-12&sort=spent&dir=asc');
});

test('staff are sent away (admin only)', async () => {
  const res = await get('/admin/entrants', 'wds_admin=staff');
  assert.equal(res.status, 302);
  assert.equal(res.headers.get('location'), '/admin/event-sales');
});
