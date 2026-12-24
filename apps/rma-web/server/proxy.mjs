import { gzipSync } from 'node:zlib';

const routes = Object.freeze({
  login: ['POST', '/auth/login'],
  refresh: ['POST', '/auth/refresh'],
  logout: ['POST', '/auth/logout'],
  period: ['GET', '/api/zendesk-mobile-period'],
  conversation: ['GET', '/api/zendesk-ticket-conversation']
});

function reply(res, status, body) {
  res.statusCode = status;
  res.setHeader('Content-Type', 'application/json; charset=utf-8');
  res.setHeader('Cache-Control', 'private, no-store');
  res.end(JSON.stringify(body));
}

export function destination(baseUrl, requestUrl, method) {
  const query = new URL(requestUrl, 'http://localhost').searchParams;
  const action = query.get('action');
  const route = routes[action];
  if (!route || route[0] !== method) throw Object.assign(new Error('Unsupported request'), {status: 405});
  let base;
  try { base = new URL(baseUrl); } catch { throw Object.assign(new Error('Support API is not configured'), {status: 503}); }
  if (base.protocol !== 'https:' || base.username || base.password || base.search || base.hash) {
    throw Object.assign(new Error('A valid HTTPS support API is required'), {status: 503});
  }
  const target = new URL(base.href.replace(/\/$/, '') + route[1]);
  if (action === 'period') {
    const days = query.get('period');
    if (!['30','60','90'].includes(days)) throw Object.assign(new Error('Invalid period'), {status: 400});
    target.searchParams.set('period', days);
  }
  if (action === 'conversation') {
    const ticketId = query.get('ticketId');
    if (!/^\d{1,16}$/.test(ticketId ?? '') || Number(ticketId) <= 0 || !Number.isSafeInteger(Number(ticketId))) {
      throw Object.assign(new Error('Invalid ticket ID'), {status: 400});
    }
    target.searchParams.set('ticketId', ticketId);
  }
  return { action, target };
}

async function requestBody(req) {
  if (req.body !== undefined) {
    const raw = typeof req.body === 'string' ? req.body : JSON.stringify(req.body);
    if (Buffer.byteLength(raw) > 32768) throw Object.assign(new Error('Request too large'), {status: 413});
    return raw;
  }
  const chunks = [];
  let bytes = 0;
  for await (const chunk of req) {
    bytes += Buffer.byteLength(chunk);
    if (bytes > 32768) throw Object.assign(new Error('Request too large'), {status: 413});
    chunks.push(Buffer.from(chunk));
  }
  return Buffer.concat(chunks).toString('utf8');
}

export async function proxy(req, res, baseUrl) {
  res.setHeader('Cache-Control', 'private, no-store, max-age=0');
  res.setHeader('X-Content-Type-Options', 'nosniff');
  try {
    const method = req.method || 'GET';
    const {action, target} = destination(baseUrl, req.url, method);
    const auth = req.headers.authorization;
    if (['period','conversation','logout'].includes(action) && !/^Bearer [^\s]+$/.test(auth || '')) {
      return reply(res, 401, {error:'Authentication required'});
    }

    const headers = {Accept: 'application/json', 'Cache-Control':'no-store'};
    if (auth) headers.Authorization = auth;
    let body;
    if (method === 'POST') {
      const raw = await requestBody(req);
      try {
        const input = JSON.parse(raw || '{}');
        if (action === 'login') {
          if (typeof input.email !== 'string' || typeof input.password !== 'string') throw new Error();
          body = JSON.stringify({email:input.email,password:input.password});
        } else {
          if (typeof input.refreshToken !== 'string') throw new Error();
          body = JSON.stringify({refreshToken:input.refreshToken});
        }
      } catch {
        return reply(res, 400, {error:'Invalid authentication request'});
      }
      headers['Content-Type'] = 'application/json';
    }
    const upstream = await fetch(target, {method, headers, body, redirect:'error', signal:AbortSignal.timeout(55000)});
    const raw = Buffer.from(await upstream.arrayBuffer());
    const type = upstream.headers.get('content-type') || 'application/json';
    if (!type.includes('json')) return reply(res, 502, {error:'Support API returned an unexpected response'});
    res.statusCode = upstream.status;
    res.setHeader('Content-Type', 'application/json; charset=utf-8');
    const retry = upstream.headers.get('retry-after');
    if (retry) res.setHeader('Retry-After', retry);
    if (raw.length > 1024 && String(req.headers['accept-encoding'] || '').includes('gzip')) {
      res.setHeader('Content-Encoding', 'gzip');
      res.setHeader('Vary', 'Accept-Encoding');
      return res.end(gzipSync(raw, {level: 4}));
    }
    return res.end(raw);
  } catch(e) {
    return reply(res, e.status || 502, {error: e.status ? e.message : 'Support API is unavailable or timed out'});
  }
}
