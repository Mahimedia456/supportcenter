export class ApiError extends Error {
  constructor(message, status) { super(message); this.status = status; }
}
async function request(action, {session, body, query = {}, signal} = {}) {
  const params = new URLSearchParams({action, ...query});
  const response = await fetch('/api/support?' + params, {
    method: body ? 'POST' : 'GET',
    headers: {Accept:'application/json', ...(body ? {'Content-Type':'application/json'} : {}), ...(session ? {Authorization:'Bearer ' + session.accessToken} : {})},
    body: body ? JSON.stringify(body) : undefined,
    signal, cache:'no-store'
  });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    const raw = Array.isArray(data.message) ? data.message.join(', ') : data.message || data.error || 'Request failed';
    throw new ApiError(String(raw).slice(0, 240), response.status);
  }
  return data;
}
function verifiedSession(s) {
  if (!s?.accessToken || !s?.refreshToken || !s?.user?.id || !['atomos','angelbird'].includes(s?.workspace?.slug)) {
    throw new Error('Unexpected authentication response');
  }
  return s;
}
// Session lives only in memory; customer data and tokens are never persisted in browser storage.
export function createClient(onExpired) {
  let session = null, refreshing = null, generation = 0;
  const current = () => session;
  async function login(email,password) {
    const next = verifiedSession(await request('login',{body:{email:email.trim().toLowerCase(),password}}));
    generation++; session = next; return next;
  }
  async function renew() {
    if (!session) throw new ApiError('Please sign in',401);
    if (!refreshing) {
      const previous = session;
      const epoch = generation;
      refreshing = request('refresh',{body:{refreshToken:previous.refreshToken}})
        .then(verifiedSession).then(next => {
          if (epoch !== generation || !session) throw new ApiError('Session ended',401);
          if (next.user.id !== previous.user.id || next.workspace.slug !== previous.workspace.slug || next.workspace.id !== previous.workspace.id) throw new ApiError('Session identity changed',401);
          session = next;
          return next;
        }).catch(e => {
          if (epoch === generation && (e.status === 401 || e.status === 403)) {session = null; onExpired?.();}
          throw e;
        }).finally(() => {refreshing = null;});
    }
    return refreshing;
  }
  async function authed(action, query, signal) {
    if (!session) throw new ApiError('Please sign in',401);
    const observed = session;
    try { return await request(action, {session:observed,query,signal}); }
    catch(e) {
      if (e.status !== 401) throw e;
      if (!session) throw e;
      if (session.accessToken === observed.accessToken) await renew();
      return request(action,{session,query,signal});
    }
  }
  async function period(days,signal) {
    const expected = session?.workspace.slug;
    const result = await authed('period',{period:String(days)},signal);
    const report = result.report;
    if (result.workspace !== expected || result.period !== String(days) || result.snapshotStatus !== 'ready' || !result.version || report?.meta?.workspace !== expected || report?.meta?.syncedAt !== result.version || report?.meta?.snapshotStatus !== 'ready' || !Array.isArray(report?.tickets) || !Array.isArray(report?.fields) || !Array.isArray(report?.forms)) throw new Error('Published period could not be verified');
    return {report,version:result.version};
  }
  async function conversation(id,signal) {
    const expected = session?.workspace.slug;
    const result = await authed('conversation',{ticketId:String(id)},signal);
    if (result.workspace !== expected || Number(result.ticketId) !== Number(id) || result.snapshotStatus !== 'ready' || !Array.isArray(result.comments) || Number(result.commentCount) !== result.comments.length) throw new Error('Conversation is incomplete or could not be verified');
    return result;
  }
  async function logout() {
    const previous = session;
    generation++; session=null;
    if (previous) await request('logout',{session:previous,body:{refreshToken:previous.refreshToken}}).catch(()=>{});
  }
  return {login, period, conversation, logout, current};
}
