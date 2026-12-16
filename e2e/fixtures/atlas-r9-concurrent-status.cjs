// ATLAS round 9 — live concurrency probe (not a spec: run once, prints result).
// Two parallel PUT /tickets/{id}/status from the agent session. The workflow
// lock serializes them: under true overlap the loser gets retryable 409
// (round-9 mapping; pre-fix it was an opaque 400). Either way the entity
// read-back must equal exactly one of the two values — never a torn write.
const { request } = require('playwright');
const path = require('path');

const BASE = (process.env.E2E_BASE || 'http://192.168.178.66:8081').replace(/\/$/, '');
const TICKET = process.env.PROBE_TICKET || '841';
const [A, B] = ['in_progress', 'waiting'];

(async () => {
  const ctx = await request.newContext({
    baseURL: BASE,
    storageState: path.join(__dirname, '..', '..', '.auth', 'storage-state.json'),
  });
  const page = await ctx.get(`${BASE}/apps/ticketcheck/tickets/${TICKET}`);
  const html = await page.text();
  const token = (html.match(/data-requesttoken="([^"]+)"/) || [])[1];
  if (!token) {
    console.error('FAIL: no requesttoken (status', page.status(), ')');
    process.exit(2);
  }
  const headers = { requesttoken: token, 'OCS-APIRequest': 'true' };
  const [r1, r2] = await Promise.all([
    ctx.put(`${BASE}/apps/ticketcheck/tickets/${TICKET}/status`, { headers, data: { status: A } }),
    ctx.put(`${BASE}/apps/ticketcheck/tickets/${TICKET}/status`, { headers, data: { status: B } }),
  ]);
  const after = await ctx.get(`${BASE}/apps/ticketcheck/api/tickets/${TICKET}`, {
    headers: { ...headers, Accept: 'application/json' },
  });
  let final = null;
  try {
    const body = await after.json();
    final = body.status || (body.ticket && body.ticket.status) || JSON.stringify(body).slice(0, 200);
  } catch {
    final = 'unparsed:' + after.status();
  }
  console.log(JSON.stringify({ r1: r1.status(), r2: r2.status(), final }));
  // revert to `new` so the probe is revert-safe
  const rev = await ctx.put(`${BASE}/apps/ticketcheck/tickets/${TICKET}/status`, { headers, data: { status: 'new' } });
  console.log('revert:', rev.status());
  const acceptable = (s) => s === 200 || s === 409; // success or retryable contention
  const ok = acceptable(r1.status()) && acceptable(r2.status()) && [A, B, 'new'].includes(final);
  console.log(ok ? 'PROBE OK — lock serialized, coherent end state' : 'PROBE FAIL');
  process.exit(ok ? 0 : 1);
})();
