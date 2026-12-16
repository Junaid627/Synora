// Phase 10 real-browser test: every settings group is editable in the UI, saved in the database (skype_app), enforced, applied in calls,
// and survives logout/login and a brand-new browser. Needs the PHP site, MariaDB (mysql CLI), Playwright Chromium and local Bootstrap in BS.
import { createRequire } from 'node:module';
import { readFileSync, mkdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
const { chromium } = createRequire(import.meta.url)('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8080';
const BS = process.env.BS || '/tmp/bs/node_modules';
const OUT = process.env.SHOTS || '/home/claude/shots/phase10'; mkdirSync(OUT, { recursive: true });
let pass = 0, fail = 0;
const ck = (n, g, w) => { const ok = JSON.stringify(g) === JSON.stringify(w); ok ? pass++ : fail++; console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${n}${ok ? '' : `  (got ${JSON.stringify(g)}, want ${JSON.stringify(w)})`}`); };
const truthy = (n, v) => ck(n, !!v, true);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function until(fn, ms = 15000, step = 250) { const end = Date.now() + ms; for (;;) { const v = await fn(); if (v) return v; if (Date.now() > end) return null; await sleep(step); } }
const sql = (q) => execFileSync('mysql', ['-uroot', '-N', 'skype_app', '-e', q]).toString().trim();
sql('DELETE FROM rate_limits');
const browser = await chromium.launch({ args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required'] });
const mk = async (w = 1280, h = 800, extra = {}) => {
  const ctx = await browser.newContext({ viewport: { width: w, height: h }, permissions: ['microphone', 'camera', 'notifications'], ...extra });
  await ctx.route(/cdn\.jsdelivr\.net/, (r) => {
    const m = new URL(r.request().url()).pathname.match(/npm\/(@?[^@/]+(?:\/[^@/]+)?)@[^/]+\/(.*)$/);
    try { const p = `${BS}/${m[1]}/${m[2]}`; const e = p.split('.').pop(); r.fulfill({ body: readFileSync(p), contentType: { css: 'text/css', js: 'text/javascript', woff2: 'font/woff2', woff: 'font/woff' }[e] || 'application/octet-stream' }); } catch { r.abort(); }
  });
  await ctx.addInitScript(() => {
    window.__notes = []; window.__ctx = 0;
    const N = window.Notification; window.Notification = function (t, o) { window.__notes.push({ t, body: o?.body }); }; window.Notification.permission = 'granted'; window.Notification.requestPermission = async () => 'granted';
    const AC = window.AudioContext; window.AudioContext = function (...a) { window.__ctx++; return new AC(...a); }; window.AudioContext.prototype = AC.prototype;
  });
  const page = await ctx.newPage(); page.errs = [];
  page.on('pageerror', (e) => { page.errs.push(e.message); console.log('  [page error]', e.message); });
  return page;
};
const api = (page, method, path, body) => page.evaluate(async ([m, p, b]) => {
  const csrf = (await (await fetch('api/v1/auth/csrf', { credentials: 'same-origin' })).json()).csrf;
  const r = await fetch('api/v1' + p, { method: m, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: b ? JSON.stringify(b) : undefined });
  return { status: r.status, ...(await r.json().catch(() => ({}))) };
}, [method, path, body]);
const go = async (p, hash) => { await p.evaluate((h) => { location.hash = h; }, hash); await sleep(600); };
const setC = async (p, sel, on) => { const c = await p.$(sel); if ((await c.isChecked()) !== on) await c.click(); await sleep(250); };
const sfx = String(Date.now()).slice(-6);
const login = async (p, ident, pw = 'Skype-T3st-Pw1') => { await p.goto(BASE + '/#/login'); await p.waitForSelector('input[name=identifier]'); await p.fill('input[name=identifier]', ident); await p.fill('input[name=password]', pw); await p.click('#go'); return !!(await until(() => p.$('.rail'), 15000)); };
try {
  const A = await mk(), B = await mk();
  await A.goto(BASE + '/'); await B.goto(BASE + '/');
  ck('register A', (await api(A, 'POST', '/auth/register', { username: 'pa' + sfx, email: `pa${sfx}@example.com`, password: 'Skype-T3st-Pw1', display_name: 'Aisha P10' })).ok, true);
  ck('register B', (await api(B, 'POST', '/auth/register', { username: 'pb' + sfx, email: `pb${sfx}@example.com`, password: 'Skype-T3st-Pw1', display_name: 'Bilal P10' })).ok, true);
  const ib = (await api(B, 'GET', '/auth/me')).user.id;
  await api(A, 'POST', '/contacts/request', { user_id: ib }); const cid = (await api(B, 'GET', '/contacts')).incoming[0].contact_id; await api(B, 'POST', `/contacts/${cid}/accept`);
  const conv = (await api(A, 'POST', '/conversations/direct', { user_id: ib })).conversation_id;
  await A.reload(); await B.reload(); await A.waitForSelector('.rail'); await B.waitForSelector('.rail');

  console.log('== every settings tab renders without errors (desktop)');
  for (const t of ['account', 'privacy', 'notifications', 'calls', 'translation', 'appearance', 'security']) {
    await A.goto(BASE + '/#/settings?tab=' + t); await A.reload(); await A.waitForSelector('#body .card', { timeout: 10000 }).catch(() => {});
    ck(`tab ${t} has content`, (await A.$$('#body .card')).length > 0, true);
  }
  ck('no page errors while opening tabs', A.errs, []);

  console.log('== change settings through the UI');
  await A.goto(BASE + '/#/settings?tab=privacy'); await A.reload(); await A.waitForSelector('[data-s=show_online_status]');
  await setC(A, '[data-s=show_last_seen]', false); await setC(A, '[data-s=show_read_receipts]', false); await setC(A, '[data-s=discoverable]', false);
  await A.selectOption('[data-s=allow_calls_from]', 'nobody'); await sleep(400);
  await go(A, '#/settings?tab=notifications'); await A.waitForSelector('[data-s=notify_sound]');
  await setC(A, '[data-s=notify_sound]', false); await setC(A, '[data-s=notify_preview]', false);
  await go(A, '#/settings?tab=calls'); await A.waitForSelector('[data-s=echo_cancellation]'); await sleep(800);
  await setC(A, '[data-s=noise_suppression]', false); await setC(A, '[data-s=call_start_muted]', true); await setC(A, '[data-s=call_start_camera_off]', true);
  await A.selectOption('[data-s=video_quality]', 'hd'); await sleep(300);
  const micOpts = await A.$$eval('[data-s=mic_device_id] option', (o) => o.map((x) => x.value).filter(Boolean));
  truthy('microphone list shows the (fake) device', micOpts.length > 0);
  if (micOpts.length) await A.selectOption('[data-s=mic_device_id]', micOpts[0]);
  const camOpts = await A.$$eval('[data-s=camera_device_id] option', (o) => o.map((x) => x.value).filter(Boolean));
  truthy('camera list shows the (fake) device', camOpts.length > 0);
  if (camOpts.length) await A.selectOption('[data-s=camera_device_id]', camOpts[0]);
  await sleep(500);
  await A.click('#devtest'); truthy('microphone/camera test opens the preview', await until(() => A.$eval('#campre', (v) => !v.hidden && v.videoWidth > 0).catch(() => false), 10000));
  truthy('microphone level meter moves', await until(() => A.$eval('#devlvl', (e) => parseFloat(e.style.width) > 0).catch(() => false), 10000));
  await A.click('#devtest');
  await go(A, '#/settings?tab=appearance'); await A.waitForSelector('[data-theme-pick]');
  await A.click('[data-theme-pick=light]'); await A.selectOption('[data-s=caption_position]', 'top'); await A.selectOption('[data-s=caption_size]', 'large');
  await A.$eval('[data-s=caption_opacity]', (e) => { e.value = 40; e.dispatchEvent(new Event('input', { bubbles: true })); e.dispatchEvent(new Event('change', { bubbles: true })); }); await sleep(700);
  await go(A, '#/settings?tab=translation'); await A.waitForSelector('[data-s=target_language]');
  await A.selectOption('[data-s=target_language]', 'ur'); await A.selectOption('[data-s=spoken_language]', 'ro-ur').catch(() => {}); await sleep(500);
  await A.$eval('[data-s=original_duck_volume]', (e) => { e.value = 35; e.dispatchEvent(new Event('input', { bubbles: true })); e.dispatchEvent(new Event('change', { bubbles: true })); }); await sleep(600);
  await go(A, '#/settings?tab=account');
  await A.fill('#em input[name=email]', `pa2${sfx}@example.com`); await A.fill('#em input[name=password]', 'WrongPass1'); await A.click('#em .btn-x'); await sleep(700);
  truthy('wrong password blocks e-mail change', (await A.textContent('#em')).toLowerCase().includes('incorrect'));
  await A.fill('#em input[name=password]', 'Skype-T3st-Pw1'); await A.click('#em .btn-x'); await sleep(900);
  ck('e-mail changed in the database', sql(`SELECT email FROM users WHERE username='pa${sfx}'`), `pa2${sfx}@example.com`);

  console.log('== saved in the database (skype_app)');
  const row = sql(`SELECT show_last_seen,show_read_receipts,discoverable,allow_calls_from,notify_sound,notify_preview,noise_suppression,call_start_muted,call_start_camera_off,video_quality,theme,caption_position,caption_size,caption_opacity,target_language,original_duck_volume,mic_device_id<>'' FROM user_settings WHERE user_id=(SELECT id FROM users WHERE username='pa${sfx}')`).split('\t');
  ck('row values', row, ['0', '0', '0', 'nobody', '0', '0', '0', '1', '1', 'hd', 'light', 'top', 'large', '40', 'ur', '35', '1']);

  console.log('== persists after logout / login and in a brand-new browser');
  await A.click('#logout'); await until(() => A.$('input[name=identifier]'));
  truthy('login with the NEW e-mail address works', await login(A, `pa2${sfx}@example.com`));
  const s1 = (await api(A, 'GET', '/settings')).settings;
  ck('settings after re-login', [s1.theme, s1.allow_calls_from, s1.video_quality, s1.caption_position, s1.notify_sound, s1.original_duck_volume], ['light', 'nobody', 'hd', 'top', false, 35]);
  ck('light theme applied after login', await A.evaluate(() => document.documentElement.dataset.theme), 'light');
  const A2 = await mk(); truthy('login on a second, empty browser', await login(A2, 'pa' + sfx));
  ck('theme follows the account to the new browser', await A2.evaluate(() => document.documentElement.dataset.theme), 'light');

  console.log('== privacy is enforced');
  await api(B, 'PUT', '/settings', { show_online_status: false });
  await go(A, '#/contacts'); await A.click('[data-tab=contacts]'); await sleep(600);
  truthy('B hidden: A sees B as not online', await until(async () => !(await A.textContent('.pcard')).includes('Online now'), 8000));
  await api(B, 'PUT', '/settings', { show_online_status: true });
  ck('A is not discoverable: B search finds nobody', (await api(B, 'GET', '/users/search?q=pa' + sfx)).users.length, 0);
  ck('allow_calls_from=nobody: B cannot call A', (await api(B, 'POST', '/calls/start', { conversation_id: conv, type: 'audio' })).status, 403);
  await api(A, 'PUT', '/settings', { allow_calls_from: 'contacts', discoverable: true });
  ck('discoverable again: found', (await api(B, 'GET', '/users/search?q=pa' + sfx)).users.length, 1);

  console.log('== call preferences are applied');
  await api(A, 'PUT', '/settings', { notify_sound: false, call_start_muted: true, call_start_camera_off: true });
  await A.reload(); await B.reload(); await A.waitForSelector('.rail'); await B.waitForSelector('.rail'); await go(A, '#/dashboard'); await go(B, '#/dashboard');
  await A.evaluate(() => { window.__ctx = 0; });
  await B.evaluate(async (c) => { const m = await import('/assets/js/call.js'); m.startCallWith(c, 'video'); }, conv);
  truthy('A sees the incoming call', await until(() => A.$('#acc'), 30000));
  ck('sounds off: no ringtone audio context was created', await A.evaluate(() => window.__ctx), 0);
  await A.click('#acc');
  truthy('A joined muted with camera off (buttons show it)', await until(async () => (await A.$('#bmic.off')) && (await A.$('#bcam.off')), 20000));
  ck('A mic/cam tracks really disabled', await A.evaluate(() => { const v = document.querySelector('#local'); const s = v?.srcObject; return s ? [s.getAudioTracks().every((t) => !t.enabled), s.getVideoTracks().every((t) => !t.enabled)] : 'no stream'; }), [true, true]);
  truthy('caption container uses top position and 40% strength', await A.evaluate(() => { const c = document.querySelector('#captions'); return !!c && c.classList.contains('top') && c.classList.contains('large') && c.style.getPropertyValue('--cap-op') === '0.4'; }));
  await A.click('#bmic'); truthy('A can unmute', await until(async () => !(await A.$('#bmic.off')), 5000));
  await B.click('#bend'); await until(async () => !(await A.$('#bend')), 15000);

  console.log('== notification preferences');
  await api(A, 'PUT', '/settings', { notify_sound: true, notify_preview: true, notify_messages: true, notifications_enabled: true });
  await A.reload(); await A.waitForSelector('.rail'); await go(A, '#/dashboard');
  const hide = () => { Object.defineProperty(document, 'hidden', { configurable: true, get: () => true }); window.__notes.length = 0; };
  await A.evaluate(hide);
  await api(B, 'POST', `/conversations/${conv}/messages`, { body: 'preview text 1' });
  truthy('message notification shows the text (preview on)', await until(() => A.evaluate(() => window.__notes.some((n) => n.body.includes('preview text 1'))), 20000));
  await api(A, 'PUT', '/settings', { notify_preview: false }); await A.reload(); await A.waitForSelector('.rail'); await A.evaluate(hide);
  await api(B, 'POST', `/conversations/${conv}/messages`, { body: 'secret text 2' });
  truthy('preview off: generic text only', await until(() => A.evaluate(() => window.__notes.length > 0), 20000));
  ck('preview off: the message text is NOT in the notification', await A.evaluate(() => window.__notes.some((n) => n.body.includes('secret text 2'))), false);
  await api(A, 'PUT', '/settings', { notify_messages: false }); await A.reload(); await A.waitForSelector('.rail'); await A.evaluate(hide);
  await api(B, 'POST', `/conversations/${conv}/messages`, { body: 'third' }); await sleep(7000);
  ck('new-message notifications off: nothing shown', await A.evaluate(() => window.__notes.length), 0);

  console.log('== sessions: sign out other devices');
  const list = (await api(A, 'GET', '/sessions')).sessions;
  truthy('two devices are listed (A and A2)', list.length >= 2 && list.filter((x) => x.current).length === 1);
  await go(A, '#/settings?tab=security'); await A.waitForSelector('#rsall', { timeout: 10000 }); await A.click('#rsall'); await A.click('.dialog .btn-x:not(.ghost)').catch(() => {}); await sleep(1000);
  ck('second browser is signed out', (await api(A2, 'GET', '/auth/me')).user, null);
  truthy('this browser stays signed in', (await api(A, 'GET', '/auth/me')).user !== null);

  console.log('== phone layout of every settings tab');
  const P = await mk(375, 667, { isMobile: true, hasTouch: true, deviceScaleFactor: 2 }); await login(P, 'pb' + sfx);
  const bad = [];
  for (const t of ['account', 'privacy', 'notifications', 'calls', 'translation', 'appearance', 'security']) {
    await go(P, '#/settings?tab=' + t); await sleep(700);
    const ov = await P.evaluate(() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - innerWidth);
    if (ov > 1) bad.push(t + ':' + ov);
    if (['calls', 'privacy', 'appearance'].includes(t)) await P.screenshot({ path: `${OUT}/phone-${t}.png` });
  }
  ck('no tab overflows sideways on a phone', bad, []);
  ck('phone: the tab bar can be scrolled sideways', await P.$eval('.tabs', (e) => e.scrollWidth >= e.clientWidth), true);
  await go(A, '#/settings?tab=calls'); await sleep(900); await A.screenshot({ path: `${OUT}/desktop-calls.png` });
  await go(A, '#/settings?tab=appearance'); await sleep(600); await A.screenshot({ path: `${OUT}/desktop-appearance.png` });
  await go(A, '#/settings?tab=privacy'); await sleep(600); await A.screenshot({ path: `${OUT}/desktop-privacy.png` });
} finally { await browser.close(); }
console.log(`\n${pass} passed, ${fail} failed`); process.exit(fail ? 1 : 0);
