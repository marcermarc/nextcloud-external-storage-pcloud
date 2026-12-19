import { DurableObject } from 'cloudflare:workers';

const HEX = /^[0-9a-f]{64}$/;
const alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const encoder = new TextEncoder();
const hex = bytes => Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
const random = () => hex(crypto.getRandomValues(new Uint8Array(32)));
const digest = async value => hex(new Uint8Array(await crypto.subtle.digest('SHA-256', encoder.encode(value))));
const equal = (a, b) => HEX.test(a) && HEX.test(b)
  && crypto.subtle.timingSafeEqual(encoder.encode(a), encoder.encode(b));

const headers = {
  'Cache-Control': 'no-store',
  'Referrer-Policy': 'no-referrer',
  'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'self' https://my.pcloud.com",
  'X-Content-Type-Options': 'nosniff',
};
const json = (data, status = 200) => Response.json(data, { status, headers });
const error = (status = 400) => json({ error: 'Authorization failed. Start again in Nextcloud.' }, status);
const page = (title, content, status = 200, cookie = '') => new Response(
  '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
  + '<title>pCloud · Nextcloud</title><style>body{font:17px/1.5 system-ui;color:#172d45;background:#eff5fa;margin:0}'
  + 'main{max-width:29rem;margin:6vh auto;background:white;padding:2rem;border-radius:1rem;box-shadow:0 6px 32px #1231}'
  + 'h1{font-size:1.55rem;line-height:1.2}small{color:#17659a}strong{overflow-wrap:anywhere}'
  + 'input,button{font:inherit}input[type=text]{box-sizing:border-box;width:100%;margin:.5rem 0 1rem;padding:.6rem;letter-spacing:.15em}'
  + 'button{background:#05649c;color:white;border:0;border-radius:.5rem;padding:.65rem 1rem;margin-top:1rem;cursor:pointer}</style>'
  + '<main><small>pCloud · Nextcloud</small><h1>' + title + '</h1>' + content + '</main></html>',
  { status, headers: { ...headers, 'Referrer-Policy': 'same-origin', 'Content-Type': 'text/html; charset=utf-8', ...(cookie && { 'Set-Cookie': cookie }) } });
const restart = () => page('Kopplung nicht möglich',
  '<p>Öffne die Kopplung erneut aus deiner Nextcloud. Verwende denselben Browser und erlaube die Übermittlung der Herkunft für diesen Link.</p>', 403);

function validSite(site) {
  try {
    const url = new URL(site);
    return typeof site === 'string' && site.length <= 300 && site === url.origin
      && ['https:', 'http:'].includes(url.protocol) && /^[a-z0-9.:[\]-]+$/.test(url.host);
  } catch {
    return false;
  }
}

// Only the encrypted authorization code is buffered. The bearer token never enters storage.
async function codeKey(env, flow) {
  const secret = await crypto.subtle.importKey('raw', encoder.encode(env.PCLOUD_CLIENT_SECRET), 'HKDF', false, ['deriveKey']);
  return crypto.subtle.deriveKey({
    name: 'HKDF', hash: 'SHA-256', salt: encoder.encode(flow), info: encoder.encode('pcloud-pairing-v1'),
  }, secret, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
}

async function seal(env, flow, region, code) {
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const key = await codeKey(env, flow);
  const ciphertext = await crypto.subtle.encrypt({
    name: 'AES-GCM', iv, additionalData: encoder.encode(String(region)),
  }, key, encoder.encode(code));
  return { iv, ciphertext, region };
}

// One SQLite-backed Durable Object per random flow. Check and consume state
// synchronously before any await, including when two polling requests race.
export class OAuthFlow extends DurableObject {
  #read(origin) {
    const data = this.ctx.storage.kv.get('flow');
    if (!data || data.version !== 6 || data.origin !== origin || data.expires <= Date.now()) return null;
    return data;
  }

  async create(record) {
    const expires = Date.now() + 300_000;
    this.ctx.storage.kv.put('flow', { ...record, version: 6, phase: 'created', attempts: 5, expires });
    await this.ctx.storage.setAlarm(expires);
  }

  open(origin, site, proof) {
    const data = this.#read(origin);
    if (!data || data.phase !== 'created' || data.site !== site) return false;
    this.ctx.storage.kv.put('flow', { ...data, proof });
    return true;
  }

  approve(origin, proof, codeHash, nonce) {
    const data = this.#read(origin);
    if (!data || data.phase !== 'created' || !equal(data.proof, proof)) return null;
    if (!equal(data.codeHash, codeHash)) {
      if (--data.attempts === 0) data.phase = 'denied';
      this.ctx.storage.kv.put('flow', data);
      return { attempts: data.attempts, site: data.site };
    }
    this.ctx.storage.kv.put('flow', { ...data, phase: 'authorizing', nonce });
    return { approved: true };
  }

  finish(origin, proof, nonce, grant) {
    const data = this.#read(origin);
    if (!data || data.phase !== 'authorizing' || !equal(data.proof, proof) || !equal(data.nonce, nonce)) return false;
    this.ctx.storage.kv.put('flow', { ...data, phase: grant ? 'ready' : 'denied', grant });
    return true;
  }

  async poll(origin, challenge, cancel) {
    const data = this.#read(origin);
    if (!data || !equal(data.challenge, challenge)) return { status: 'invalid' };
    if (!cancel && ['created', 'authorizing'].includes(data.phase)) return { status: 'pending' };
    this.ctx.storage.kv.delete('flow');
    await this.ctx.storage.deleteAlarm();
    if (cancel || data.phase !== 'ready') return { status: 'denied' };
    return { status: 'ready', grant: data.grant };
  }

  async alarm() {
    await this.ctx.storage.deleteAll();
  }
}

async function exchange(env, flow, grant) {
  const key = await codeKey(env, flow);
  const code = await crypto.subtle.decrypt({
    name: 'AES-GCM', iv: grant.iv, additionalData: encoder.encode(String(grant.region)),
  }, key, grant.ciphertext);
  const host = grant.region === 2 ? 'eapi.pcloud.com' : 'api.pcloud.com';
  const response = await fetch('https://' + host + '/oauth2_token', {
    method: 'POST', redirect: 'manual', signal: AbortSignal.timeout(15000),
    body: new URLSearchParams({
      client_id: env.PCLOUD_CLIENT_ID, client_secret: env.PCLOUD_CLIENT_SECRET, code: new TextDecoder().decode(code),
    }),
  });
  if (!response.ok) return error(502);
  const data = await response.json();
  if (data.result !== 0 || typeof data.access_token !== 'string' || !data.access_token) return error(502);
  return json({ status: 'connected', access_token: data.access_token, locationid: grant.region });
}

function form(flow, site, attempts, cookie) {
  // Both interpolated values have already passed strict URL / hex validation.
  return page('Nextcloud mit pCloud koppeln',
    '<p>Zugriff auf dein pCloud-Konto erhält die Nextcloud unter</p><p><strong>' + site + '</strong></p>'
    + '<p>Gib nur den Code aus deiner eigenen Nextcloud ein. Brich ab, wenn dir jemand einen Code geschickt hat.</p>'
    + (attempts ? '<p role="alert">Falscher Code. Verbleibende Versuche: ' + attempts + '</p>' : '')
    + '<form action="/approve" method="post"><input type="hidden" name="flow" value="' + flow + '">'
    + '<label>Kopplungscode<input type="text" name="code" maxlength="9" placeholder="ABCD-2345" autocomplete="off" required autofocus></label>'
    + '<label><input type="checkbox" name="confirm" value="yes" required> Ich habe die Verbindung auf dieser Nextcloud selbst gestartet.</label>'
    + '<br><button>Weiter zu pCloud</button></form>', 200, cookie);
}

async function handle(request, env) {
  const url = new URL(request.url);
  if (url.protocol !== 'https:') return error();
  if (!env.PCLOUD_CLIENT_ID || !env.PCLOUD_CLIENT_SECRET) return json({ error: 'Worker configuration incomplete' }, 503);
  const route = request.method + ' ' + url.pathname;
  if (route === 'GET /health') return json({ status: 'ready', version: '0.6.0' });
  if (!['POST /start', 'GET /pair', 'POST /approve', 'GET /callback', 'POST /poll', 'POST /cancel'].includes(route)) return error(404);
  const ip = request.headers.get('CF-Connecting-IP') || 'local';
  const limit = route === 'POST /poll' ? env.POLL_LIMITER : env.LIMITER;
  if (!(await limit.limit({ key: route + ':' + ip })).success) return error(429);

  let body;
  if (request.method === 'POST') {
    const type = route === 'POST /approve' ? 'application/x-www-form-urlencoded' : 'application/json';
    if (request.headers.get('Content-Type')?.split(';')[0] !== type
        || !/^[0-9]{1,4}$/.test(request.headers.get('Content-Length') || '')
        || Number(request.headers.get('Content-Length')) > 4096) return error();
    if (route === 'POST /approve') {
      if (request.headers.get('Origin') !== url.origin) return restart();
      body = Object.fromEntries(new URLSearchParams(await request.text()));
    } else {
      body = await request.json().catch(() => null);
    }
    if (!body) return error();
    if (route === 'POST /start') {
      if (!validSite(body.site) || typeof body.challenge !== 'string' || !HEX.test(body.challenge)
          || Object.keys(body).length !== 2) return error();
      const flow = random();
      const code = Array.from(crypto.getRandomValues(new Uint8Array(8)), n => alphabet[n & 31]).join('');
      await env.FLOWS.getByName(flow).create({
        origin: url.origin, site: body.site, challenge: body.challenge, codeHash: await digest(flow + code),
      });
      return json({ flow, code: code.slice(0, 4) + '-' + code.slice(4), expires_in: 300 });
    }
  }

  const state = url.searchParams.get('state') || '';
  const flow = route === 'GET /callback' ? state.slice(0, 64) : (body?.flow ?? url.searchParams.get('flow'));
  if (typeof flow !== 'string' || !HEX.test(flow)) return error();
  const stub = env.FLOWS.getByName(flow);
  if (route === 'POST /poll' || route === 'POST /cancel') {
    if (typeof body.verifier !== 'string' || !HEX.test(body.verifier)) return error();
    const result = await stub.poll(url.origin, await digest(body.verifier), route === 'POST /cancel');
    if (result.status !== 'ready') return json({ status: result.status });
    return exchange(env, flow, result.grant);
  }

  const name = '__Host-pcloud-' + flow;
  const attributes = '; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=';
  if (route === 'GET /pair') {
    const referrer = request.headers.get('Referer') || '';
    const site = referrer.replace(/\/$/, '');
    const cookie = random();
    if (!validSite(site) || !await stub.open(url.origin, site, await digest(cookie))) return restart();
    return form(flow, site, null, name + '=' + cookie + attributes + '300');
  }

  const cookie = (request.headers.get('Cookie') || '').split(/;\s*/)
    .find(pair => pair.startsWith(name + '='))?.slice(name.length + 1);
  if (!cookie || !HEX.test(cookie)) return restart();
  const proof = await digest(cookie);
  if (route === 'POST /approve') {
    if (body.confirm !== 'yes' || typeof body.code !== 'string') return restart();
    const code = body.code.trim().toUpperCase().replace('-', '');
    const nonce = random();
    const result = await stub.approve(url.origin, proof, await digest(flow + code), nonce);
    if (!result) return restart();
    if (!result.approved) {
      if (result.attempts) return form(flow, result.site, result.attempts);
      return page('Kopplung gesperrt',
        '<p>Der Code wurde fünfmal falsch eingegeben. Starte in Nextcloud eine neue Kopplung.</p>',
        403, name + '=' + attributes + '0');
    }
    const target = new URL('https://my.pcloud.com/oauth2/authorize');
    target.search = new URLSearchParams({
      client_id: env.PCLOUD_CLIENT_ID, response_type: 'code', state: flow + nonce,
      redirect_uri: url.origin + '/callback', force_reapprove: '1',
    });
    return new Response(null, { status: 303, headers: { ...headers, Location: target.href } });
  }

  const code = url.searchParams.get('code');
  const region = url.searchParams.get('locationid');
  const success = code && code.length <= 2048 && ['1', '2'].includes(region) && !url.searchParams.has('error');
  const grant = success ? await seal(env, flow, Number(region), code) : null;
  if (!await stub.finish(url.origin, proof, state.slice(64), grant)) return restart();
  return page(success ? 'Freigabe erteilt' : 'Freigabe abgebrochen',
    '<p>Wechsle zurück zum Nextcloud-Tab. Dort siehst du den Status der Verbindung.</p>',
    200, name + '=' + attributes + '0');
}

export default {
  async fetch(request, env) {
    try {
      return await handle(request, env);
    } catch {
      // Never log provider responses, URLs, credentials or authorization codes.
      return error(502);
    }
  },
};
