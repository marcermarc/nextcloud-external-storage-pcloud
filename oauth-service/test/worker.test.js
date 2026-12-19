import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { createHash, randomBytes } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { Miniflare, convertV4MiniflareOptions } from 'miniflare';

const config = JSON.parse(readFileSync('wrangler.json', 'utf8'));
const base = 'https://oauth.example';
const site = 'https://cloud.example';
const requests = [];
const runtime = new Miniflare(convertV4MiniflareOptions({
  modules: true, scriptPath: config.main, compatibilityDate: config.compatibility_date,
  durableObjects: { FLOWS: { className: 'OAuthFlow', useSQLite: true } },
  ratelimits: Object.fromEntries(config.ratelimits.map(({ name, ...rule }) => [name, rule])),
  bindings: { PCLOUD_CLIENT_ID: 'app', PCLOUD_CLIENT_SECRET: 'demo' },
  outboundService: async request => {
    const params = new URLSearchParams(await request.text());
    requests.push({ url: request.url, params, method: request.method });
    return Response.json(params.get('code') === 'bad'
      ? { result: 2000, error: 'sensitive details' }
      : { result: 0, access_token: 'private-token' });
  },
}));
after(() => runtime.dispose());

const get = (path, headers = {}) => runtime.dispatchFetch(base + path, { redirect: 'manual', headers });
const post = (path, data) => runtime.dispatchFetch(base + path, {
  method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data),
});

async function start(target = site) {
  const verifier = randomBytes(32).toString('hex');
  const challenge = createHash('sha256').update(verifier).digest('hex');
  const response = await post('/start', { site: target, challenge });
  assert.equal(response.status, 200);
  assert.equal(response.headers.get('Cache-Control'), 'no-store');
  const { flow, code, expires_in } = await response.json();
  assert.match(flow, /^[a-f0-9]{64}$/);
  assert.match(code, /^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/);
  assert.equal(expires_in, 300);
  const poll = async (path = '/poll', proof = verifier) => (await post(path, { flow, verifier: proof })).json();
  const url = '/pair?flow=' + flow;
  const pair = await get(url, { Referer: target + '/' });
  assert.equal(pair.status, 200);
  const html = await pair.text();
  assert.ok(html.includes('<strong>' + target + '</strong>'));
  assert.ok(!html.includes(code) && !html.includes(verifier));
  assert.match(pair.headers.get('Set-Cookie'), /^__Host-pcloud-.*; Path=\/; Secure; HttpOnly; SameSite=Lax/);
  const cookie = pair.headers.get('Set-Cookie').split(';')[0];
  const approve = (input = code, confirm = 'yes', origin = base, proof = cookie) => runtime.dispatchFetch(base + '/approve', {
    method: 'POST', redirect: 'manual',
    headers: { Cookie: proof, Origin: origin, 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ flow, code: input, confirm }).toString(),
  });
  return { flow, code, cookie, url, poll, approve, verifier };
}

async function begin(target) {
  const pairing = await start(target);
  const auth = await pairing.approve(pairing.code.toLowerCase().replace('-', ''));
  assert.equal(auth.status, 303);
  const url = new URL(auth.headers.get('Location'));
  assert.equal(url.origin, 'https://my.pcloud.com');
  assert.equal(url.searchParams.get('redirect_uri'), base + '/callback');
  assert.equal(url.searchParams.get('client_id'), 'app');
  assert.equal(url.searchParams.get('force_reapprove'), '1');
  assert.ok(!url.href.includes(pairing.code) && !url.searchParams.has('client_secret'));
  const state = url.searchParams.get('state');
  assert.match(state, /^[a-f0-9]{128}$/);
  assert.equal(state.slice(0, 64), pairing.flow);
  const finish = (params = 'code=abc&locationid=2', cookie = pairing.cookie, value = state) =>
    get('/callback?state=' + value + '&' + params, { Cookie: cookie });
  return { ...pairing, state, finish };
}

test('two secrets suffice and the Worker rejects redirects, paths and legacy exchanges', async () => {
  assert.deepEqual(await (await get('/health')).json(), { status: 'ready', version: '0.6.0' });
  assert.equal((await post('/exchange', {})).status, 404);
  assert.equal((await get('/authorize')).status, 404);
  const challenge = 'a'.repeat(64);
  for (const body of [{ site, callback: site, challenge }, { site: site + '/nc', challenge },
    { site: 'https://user@example.com', challenge }, { site, challenge: 'short' }, { site, challenge, extra: 'a'.repeat(5000) }]) {
    assert.equal((await post('/start', body)).status, 400);
  }
  assert.equal(requests.length, 0);
});

test('EU grant is exchanged only once, after polling with the correct verifier', async () => {
  const { poll, finish, flow, verifier } = await begin('https://nc.intern:8443');
  assert.deepEqual(await poll(), { status: 'pending' });
  const result = await finish('code=abc&locationid=2&hostname=untrusted.example');
  assert.equal(result.status, 200);
  assert.equal(result.headers.get('Location'), null);
  assert.match(result.headers.get('Set-Cookie'), /Max-Age=0/);
  assert.doesNotMatch(await result.text(), /private-token|abc|demo/);
  assert.equal((await finish()).status, 403);
  assert.deepEqual(await poll('/poll', 'f'.repeat(64)), { status: 'invalid' });
  assert.equal(requests.length, 0);
  const results = await Promise.all([poll(), poll()]);
  assert.deepEqual(results.find(r => r.status === 'connected'), { status: 'connected', access_token: 'private-token', locationid: 2 });
  assert.deepEqual(results.find(r => r.status === 'invalid'), { status: 'invalid' });
  assert.equal(requests.length, 1);
  const { method, url, params } = requests[0];
  assert.equal(method, 'POST');
  assert.equal(url, 'https://eapi.pcloud.com/oauth2_token');
  assert.deepEqual(Object.fromEntries(params), { client_id: 'app', client_secret: 'demo', code: 'abc' });
  assert.deepEqual(await (await post('/poll', { flow, verifier })).json(), { status: 'invalid' });
});

test('origin, browser cookie, approval and OAuth state are all required', async () => {
  const { url, code, approve, poll } = await start();
  assert.equal((await get(url)).status, 403);
  assert.equal((await get(url, { Referer: 'https://other.example/' })).status, 403);
  assert.equal((await approve(code, 'no')).status, 403);
  assert.equal((await approve(code, 'yes', site)).status, 403);
  assert.equal((await approve(code, 'yes', base, '')).status, 403);
  assert.equal((await approve()).status, 303);
  assert.equal((await approve()).status, 403);
  const other = await begin('https://other.example');
  assert.equal((await other.finish(undefined, '')).status, 403);
  assert.equal((await other.finish(undefined, other.cookie, other.flow + 'a'.repeat(64))).status, 403);
  assert.deepEqual(await poll(), { status: 'pending' });
  assert.equal((await other.finish('code=test&locationid=1')).status, 200);
  assert.equal((await other.poll()).locationid, 1);
  assert.equal(requests.at(-1).url, 'https://api.pcloud.com/oauth2_token');
});

test('five incorrect codes lock the pairing permanently', async () => {
  const { approve, poll } = await start();
  for (let i = 4; i > 0; i--) {
    const response = await approve('0000-0000');
    assert.ok((await response.text()).includes('Versuche: ' + i));
  }
  const locked = await approve('0000-0000');
  assert.equal(locked.status, 403);
  assert.match(await locked.text(), /Kopplung gesperrt/);
  assert.match(locked.headers.get('Set-Cookie'), /Max-Age=0/);
  assert.equal((await approve()).status, 403);
  assert.deepEqual(await poll(), { status: 'denied' });
});

test('cancellation requires the verifier and invalidates a late callback', async () => {
  const { poll, finish } = await begin();
  assert.equal((await poll('/cancel', 'a'.repeat(64))).status, 'invalid');
  assert.equal((await poll()).status, 'pending');
  assert.equal((await poll('/cancel')).status, 'denied');
  assert.equal((await finish()).status, 403);
  assert.equal((await poll()).status, 'invalid');
});

test('invalid region and declined consent do not exchange any code', async () => {
  const before = requests.length;
  for (const params of ['code=x&locationid=3', 'error=access_denied&code=x&locationid=1']) {
    const { poll, finish } = await begin();
    assert.match(await (await finish(params)).text(), /abgebrochen/);
    assert.deepEqual(await poll(), { status: 'denied' });
  }
  assert.equal(requests.length, before);
});

test('provider errors are sanitized and cannot be replayed', async () => {
  const { flow, verifier, finish, poll } = await begin();
  assert.equal((await finish('code=bad&locationid=1')).status, 200);
  const result = await post('/poll', { flow, verifier });
  assert.equal(result.status, 502);
  assert.doesNotMatch(await result.text(), /demo|bad|sensitive/);
  assert.equal((await poll()).status, 'invalid');
});
