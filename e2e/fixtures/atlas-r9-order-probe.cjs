const { request } = require('playwright');
const path = require('path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const BASE = 'http://192.168.178.66:8081';
const COMPOSE_DIR = path.resolve(__dirname, '..', '..', '..');
const occ = (...a) => execFileSync('docker', ['compose','exec','-T','-u','www-data','nextcloud','php','occ',...a], { cwd: COMPOSE_DIR, encoding: 'utf8' });
(async () => {
  const ctx = await request.newContext({ baseURL: BASE, storageState: path.join(process.cwd(), '.auth', 'storage-state.json') });
  // 1) spec order: settings page GET FIRST (caches empty inbound_email_* in web APCu)
  const page = await ctx.get(`${BASE}/apps/ticketcheck/settings/inbound-mail`);
  const token = ((await page.text()).match(/data-requesttoken="([^"]+)"/) || [])[1];
  // 2) THEN occ-set the four keys (CLI APCu only — web APCu still holds empty)
  occ('config:app:set','ticketcheck','inbound_email_enabled','--value=yes');
  occ('config:app:set','ticketcheck','inbound_email_address','--value=inbound@atlas.invalid');
  occ('config:app:set','ticketcheck','inbound_email_webhook_token','--value=tok-order');
  occ('config:app:set','ticketcheck','inbound_email_webhook_signing_secret','--value=sec-order');
  // 3) signed POST
  const body = JSON.stringify({ from:'P <p@x>', to:'inbound@atlas.invalid', subject:'ATLAS-ORDER', text:'', html:'<p>hi</p>', 'message-id':'<p3@x>', headers:'Message-ID: <p3@x>\r\n' });
  const ts = String(Math.floor(Date.now()/1000));
  const sig = crypto.createHmac('sha256','sec-order').update(`${ts}.${body}`).digest('hex');
  const r = await ctx.post(`${BASE}/index.php/apps/ticketcheck/inbound-email/webhook`, {
    headers: { 'X-Webhook-Token':'tok-order','X-Webhook-Timestamp':ts,'X-Webhook-Signature':sig,'Content-Type':'application/json', requesttoken: token },
    data: body,
  });
  console.log('webhook:', r.status(), (await r.text()).slice(0,200));
})();
