// ATLAS round 9b — SF-9 sweep live probe: two parallel POST /tickets/{id} (updatePost)
// exercising the newly-mapped generic-catch path. Under true overlap the loser
// gets retryable 409 (was opaque 400). Read-back must equal one of the values.
const { request } = require('playwright');
const path = require('path');

const BASE = (process.env.E2E_BASE || 'http://192.168.178.66:8081').replace(/\/$/, '');
const TICKET = process.env.PROBE_TICKET || '841';
const [A, B] = ['probe-title-A', 'probe-title-B'];

(async () => {
  const ctx = await request.newContext({
    baseURL: BASE,
    storageState: path.join('/home/alex/Development/nextcloud-dev/nextcloud/apps/ticketcheck/.auth', 'storage-state.json'),
  });
  const page = await ctx.get(`${BASE}/apps/ticketcheck/tickets/${TICKET}`);
  const html = await page.text();
  const token = (html.match(/data-requesttoken="([^"]+)"/) || [])[1];
  if (!token) { console.error('FAIL: no requesttoken'); process.exit(2); }
  const headers = { requesttoken: token, 'OCS-APIRequest': 'true' };
  const [r1, r2] = await Promise.all([
    ctx.put(`${BASE}/apps/ticketcheck/tickets/${TICKET}`, { headers, data: { title: A } }),
    ctx.put(`${BASE}/apps/ticketcheck/tickets/${TICKET}`, { headers, data: { title: B } }),
  ]);
  const b1 = await r1.text(); const b2 = await r2.text();
  const after = await ctx.get(`${BASE}/apps/ticketcheck/api/tickets/${TICKET}`, { headers: { ...headers, Accept: 'application/json' } });
  let final = null;
  try { const body = await after.json(); final = body.title || JSON.stringify(body).slice(0,200); } catch { final = 'unparsed:' + after.status(); }
  console.log(JSON.stringify({ r1: r1.status(), r2: r2.status(), b1: b1.slice(0,120), b2: b2.slice(0,120), final }));
  // revert title
  const rev = await ctx.put(`${BASE}/apps/ticketcheck/tickets/${TICKET}`, { headers, data: { title: "tkcwx718a09ab10 main" } });
  console.log('revert:', rev.status());
  const acceptable = (s) => s === 200 || s === 409;
  const ok = acceptable(r1.status()) && acceptable(r2.status()) && [A, B].includes(final);
  console.log(ok ? 'PROBE OK' : 'PROBE FAIL');
  process.exit(ok ? 0 : 1);
})();
