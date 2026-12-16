const { request } = require('playwright');
const path = require('path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const BASE = 'http://192.168.178.66:8081';
const COMPOSE_DIR = path.resolve(__dirname, '..', '..', '..');
const dc = (...a) => execFileSync('docker', ['compose','exec','-T',...a], { cwd: COMPOSE_DIR, encoding: 'utf8' });
const occ = (...a) => dc('-u','www-data','nextcloud','php','occ',...a);
(async () => {
  const ctx = await request.newContext({ baseURL: BASE, storageState: path.join(process.cwd(), '.auth', 'storage-state.json') });
  occ('config:app:set','ticketcheck','inbound_email_enabled','--value=yes');
  occ('config:app:set','ticketcheck','inbound_email_address','--value=inbound@atlas.invalid');
  occ('config:app:set','ticketcheck','inbound_email_webhook_token','--value=tok-order2');
  occ('config:app:set','ticketcheck','inbound_email_webhook_signing_secret','--value=sec-order2');
  dc('nextcloud','apache2ctl','-k','graceful'); // drop APCu appconfig snapshots in web children
  const page = await ctx.get(`${BASE}/apps/ticketcheck/settings/inbound-mail`);
  const token = ((await page.text()).match(/data-requesttoken="([^"]+)"/) || [])[1];
  const body = JSON.stringify({ from:'P <p@x>', to:'inbound@atlas.invalid', subject:'ATLAS-ORDER2', text:'', html:'<p>hi</p>', 'message-id':'<p4@x>', headers:'Message-ID: <p4@x>\r\n' });
  const ts = String(Math.floor(Date.now()/1000));
  const sig = crypto.createHmac('sha256','sec-order2').update(`${ts}.${body}`).digest('hex');
  const r = await ctx.post(`${BASE}/index.php/apps/ticketcheck/inbound-email/webhook`, {
    headers: { 'X-Webhook-Token':'tok-order2','X-Webhook-Timestamp':ts,'X-Webhook-Signature':sig,'Content-Type':'application/json', requesttoken: token },
    data: body,
  });
  console.log('webhook:', r.status(), (await r.text()).slice(0,200));
})();
