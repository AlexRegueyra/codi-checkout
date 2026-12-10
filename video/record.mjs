// Records the demo video: drives a real browser window through the store while recording it,
// with Spanish captions. The person only uses their phone (scan QR / type their number).
//
//   DRY=1 node record.mjs     # local store + local backend, payments simulated (no money)
//   node record.mjs           # public demo, real payments
//
// Writes out/raw.webm and out/cuts.json (waiting periods to trim); see make-video.sh.
import { chromium } from 'playwright';
import { execSync } from 'node:child_process';
import fs from 'node:fs';

const DRY = !!process.env.DRY;
const BASE = process.env.BASE || (DRY ? 'http://localhost:8080' : 'https://codi-demo-18-224-99-9.sslip.io');
const MAIL = process.env.MAIL || (DRY ? 'http://localhost:8025' : `${BASE}/correos/`);
const ADMIN_USER = process.env.ADMIN_USER || (DRY ? 'admin' : 'jurado');
const ADMIN_PASS = process.env.ADMIN_PASS || (DRY ? 'admin' : '');
const REPO = 'https://github.com/AlexRegueyra/codi-checkout';
const W = 1280, H = 720;

fs.mkdirSync('out', { recursive: true });
const cuts = [];
const log = (...a) => console.log(new Date().toLocaleTimeString(), ...a);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const browser = await chromium.launch({ headless: !process.env.HEADED }); // headless: the window manager can't resize it
const context = await browser.newContext({
  viewport: { width: W, height: H }, locale: 'es-MX',
  recordVideo: { dir: 'out', size: { width: W, height: H } },
});
const t0 = Date.now();
const now = () => (Date.now() - t0) / 1000;

// Captions + visible cursor + blurred phone inputs, on every page.
await context.addInitScript(() => {
  const css = `
    #__cap{position:fixed;left:50%;bottom:28px;transform:translateX(-50%);z-index:2147483647;max-width:88%;
      background:rgba(17,17,17,.88);color:#fff;font:600 21px/1.35 system-ui,sans-serif;padding:10px 20px;border-radius:14px;
      text-align:center;box-shadow:0 8px 30px rgba(0,0,0,.3);transition:opacity .3s;pointer-events:none}
    #__cap:empty{opacity:0}
    #__cur{position:fixed;z-index:2147483647;width:22px;height:22px;margin:-11px 0 0 -11px;border-radius:50%;
      background:rgba(255,80,40,.55);border:2px solid #fff;pointer-events:none;transition:transform .1s}
    #codi-split-phones input,.codi-push strong{filter:blur(7px)}
    #codi-checkout-status{outline:4px solid #ff5028;outline-offset:2px;border-radius:4px}
    #codi-pending-bar{bottom:96px!important}`;
  const boot = () => {
    if (document.getElementById('__cap')) return;
    const st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
    const cap = document.createElement('div'); cap.id = '__cap';
    cap.textContent = sessionStorage.getItem('__cap') || '';
    document.body.appendChild(cap);
    const cur = document.createElement('div'); cur.id = '__cur'; document.body.appendChild(cur);
    addEventListener('mousemove', (e) => { cur.style.left = e.clientX + 'px'; cur.style.top = e.clientY + 'px'; }, true);
    addEventListener('mousedown', () => { cur.style.transform = 'scale(.7)'; }, true);
    addEventListener('mouseup', () => { cur.style.transform = ''; }, true);
  };
  window.__cap = (t) => { sessionStorage.setItem('__cap', t); const c = document.getElementById('__cap'); if (c) c.textContent = t; };
  if (document.readyState === 'loading') addEventListener('DOMContentLoaded', boot); else boot();
});

// Narration: one audio clip per scene; each scene lasts at least as long as its clip.
const FFMPEG = process.env.FFMPEG || 'ffmpeg';
const narration = JSON.parse(fs.readFileSync('narration.json', 'utf8'));
const clipLen = (id) => {
  const info = execSync(`"${FFMPEG}" -i audio/${id}.mp3 2>&1 || true`).toString();
  const m = info.match(/Duration: (\d+):(\d+):([\d.]+)/);
  return m ? +m[1] * 3600 + +m[2] * 60 + +m[3] : 0;
};
const scenes = Object.fromEntries(narration.scenes.map((x) => [x.id.slice(0, 2), { ...x, len: clipLen(x.id) }]));
const marks = [];
let sceneEnd = 0;

const page = await context.newPage();
let currentCap = '';
const applyCap = () => page.evaluate((t) => window.__cap && window.__cap(t), currentCap).catch(() => {});
page.on('domcontentloaded', applyCap); // captions follow across origins (e.g. the mail viewer)
const cap = async (text) => { log('📝', text); currentCap = text; await applyCap(); };
const settle = async () => { while (now() < sceneEnd + 0.35) await sleep(50); };
// Starts scene NN: waits for the previous narration to finish, shows its caption, marks the time.
async function scene(n) {
  await settle();
  const sc = scenes[n];
  marks.push([sc.id, now()]);
  sceneEnd = now() + sc.len;
  await cap(sc.text);
}
const slowScroll = async (px, ms = 1500) => {
  const steps = 30;
  for (let i = 0; i < steps; i++) { await page.mouse.wheel(0, px / steps); await sleep(ms / steps); }
};
const go = async (url) => { await page.goto(url, { waitUntil: 'domcontentloaded' }); await sleep(600); };
const click = async (loc) => { await loc.scrollIntoViewIfNeeded(); await loc.hover(); await sleep(350); await loc.click(); };

// Wait for something that depends on a person (a payment). The middle of the wait gets cut.
async function waitFor(label, fn, { keepStart = 3, keepEnd = 3, timeout = 15 * 60_000 } = {}) {
  const start = now();
  keepStart = Math.max(keepStart, sceneEnd - start + 0.5); // never cut while the voice is talking
  log('⏳', label);
  await fn(timeout);
  const end = now();
  if (end - start > keepStart + keepEnd + 1) cuts.push([start + keepStart, end - keepEnd]);
  log('✅', label, `(${Math.round(end - start)}s)`);
}

// Real run: open the same payment page in the person's own browser so they can scan the QR.
function showToUser() {
  if (DRY) return;
  log('👉 Abriendo la página de pago en tu navegador para que escanees:', page.url());
  execSync(`xdg-open "${page.url()}" >/dev/null 2>&1 &`);
}
const PHONE_FILE = process.env.PHONE_FILE || `${process.env.HOME}/codi-phone.txt`;
const realPhone = () => fs.readFileSync(PHONE_FILE, 'utf8').replace(/\D/g, '');
if (!DRY && realPhone().length !== 10) throw new Error(`Pon tu celular (10 dígitos) en ${PHONE_FILE}`);

function orderIdFromUrl() {
  const m = page.url().match(/order-received[=/](\d+)/);
  return m && m[1];
}

// DRY mode: pay through the local backend simulator.
function simulate(orderId, query = '') {
  const run = (php) => execSync(`docker compose run --rm --entrypoint php cli -d memory_limit=1G /usr/local/bin/wp eval '${php}'`,
    { cwd: '..', stdio: ['ignore', 'pipe', 'ignore'] }).toString().trim().split('\n').pop();
  const charge = run(`echo wc_get_order(${orderId})->get_meta("_codi_charge_id");`);
  execSync(`curl -s -X POST "http://localhost:8787/simulate/pay/${charge}${query}"`);
}

async function buy(productName) {
  await go(BASE);
  const esc = productName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  await click(page.getByRole('button', { name: new RegExp(`Agregar al carrito: .${esc}`) }).first());
  await sleep(1500);
  await click(page.getByRole('link', { name: 'Pagar', exact: true }).first());
  await page.waitForLoadState('domcontentloaded');
  await sleep(1200);
  const type = async (loc, text, delay) => { await loc.fill(''); await loc.pressSequentially(text, { delay }); };
  await type(page.getByLabel(/correo electrónico/i).first(), 'ana@ejemplo.com', 45);
  await type(page.getByLabel(/^Nombre/).first(), 'Ana', 60);
  await type(page.getByLabel(/^Apellidos/).first(), 'López', 60);
  await sleep(600);
  const codi = page.getByLabel(/Paga con CoDi/i).first();
  if (await codi.count()) await codi.check().catch(() => {});
  await slowScroll(500, 1200);
  await click(page.getByRole('button', { name: /realizar el pedido/i }).first());
  await page.waitForURL(/order-received/, { timeout: 60_000 });
  await sleep(1500);
  return orderIdFromUrl();
}

const paidText = page.getByText('¡Pago completo!', { exact: false });

try {
  await go(BASE);
  await scene('01');                                  // the problem
  await sleep(1500);
  await slowScroll(450, 3000);
  await scene('02');                                  // CoDi + what we built
  await slowScroll(-450, 3000);

  await scene('03');                                  // buy, choose CoDi
  const guia = await buy('Guía PDF');
  await page.locator('.codi-qr').first().scrollIntoViewIfNeeded();
  await scene('04');                                  // scan the QR (real payment)
  showToUser();
  await waitFor('pago de la Guía', async (timeout) => {
    if (DRY) { await sleep(4000); simulate(guia); }
    await paidText.waitFor({ timeout });
  });
  await scene('05');                                  // confirmed
  await sleep(1500);

  await scene('06');                                  // download by email
  await go(MAIL);
  await sleep(1500);
  const msg = page.locator('.message, a, tr').filter({ hasText: 'ana@ejemplo.com' })
    .filter({ hasText: /en camino|complet/i }).first();
  if (await msg.count()) await click(msg);
  await sleep(2000);
  const dl = page.frameLocator('iframe').first().getByText(/Descargas|Descargar/i).first();
  if (await dl.count().catch(() => 0)) await dl.scrollIntoViewIfNeeded().catch(() => {});

  await scene('07');                                  // split the bill
  const pizza = await buy('Pizza para compartir');
  await click(page.locator('#codi-split summary').first());
  await sleep(600);
  await scene('08');                                  // one phone, one QR
  const phone = page.locator('#codi-split-phones input').first();
  await phone.pressSequentially(DRY ? '5512345678' : realPhone(), { delay: 80 }); // blurred on screen
  await sleep(600);
  await click(page.getByRole('button', { name: /dividir el pago/i }).first());
  await page.waitForSelector('.codi-parts', { timeout: 60_000 });
  await page.locator('.codi-parts').scrollIntoViewIfNeeded();
  await scene('09');                                  // each pays their share
  showToUser();
  await waitFor('los dos pagos de la pizza', async (timeout) => {
    if (DRY) { await sleep(3000); simulate(pizza, '?part=1'); }
    await page.locator('.codi-part.is-paid').first().waitFor({ timeout });
    if (DRY) { await sleep(3000); simulate(pizza, '?part=2'); }
    await paidText.waitFor({ timeout });
  }, { keepStart: 3, keepEnd: 4 });
  await sleep(1500);

  await scene('10');                                  // for the store owner
  await go(`${BASE}/wp-login.php`);
  await page.locator('#user_login').pressSequentially(ADMIN_USER, { delay: 40 });
  if (ADMIN_PASS) {
    await page.locator('#user_pass').fill(ADMIN_PASS);
    await click(page.locator('#wp-submit'));
    await page.waitForURL(/wp-admin/);
  } else {
    await waitFor('que escribas la contraseña del usuario jurado', async (timeout) => {
      await page.locator('#user_pass').click();
      await page.waitForURL(/wp-admin/, { timeout });
    }, { keepStart: 1, keepEnd: 1 });
  }
  await go(`${BASE}/wp-admin/admin.php?page=wc-settings&tab=checkout&section=codi`);
  await click(page.locator('#codi-test-connection'));
  await page.getByText(/Conectado/).first().waitFor({ timeout: 20_000 });
  await sleep(1200);
  await slowScroll(500, 2000);

  await scene('11');                                  // live status on each order
  await go(`${BASE}/wp-admin/admin.php?page=wc-orders&action=edit&id=${pizza}`);
  await page.locator('#codi-checkout-status').scrollIntoViewIfNeeded().catch(() => {});

  await scene('12');                                  // how it's built
  await go(REPO);
  await sleep(2500);
  await slowScroll(900, 6000);
  await scene('13');                                  // closing
  await slowScroll(-900, 2500);
  await settle();
  await sleep(1200);
} catch (e) {
  console.error('❌', e.message);
  await page.screenshot({ path: 'out/error.png' }).catch(() => {});
  process.exitCode = 1;
} finally {
  const video = page.video();
  await context.close();
  await browser.close();
  if (video) fs.renameSync(await video.path(), 'out/raw.webm');
  fs.writeFileSync('out/cuts.json', JSON.stringify(cuts));
  fs.writeFileSync('out/marks.json', JSON.stringify(marks));
  log('🎬 out/raw.webm', `(${Math.round(now())}s)`, 'recortes:', JSON.stringify(cuts.map((c) => c.map(Math.round))));
}
