// REAL-browser end-to-end test of translated voice (Phase 9.2): two Chromium users, a real WebRTC call, the real PHP site,
// the real worker, real eSpeak voices, real Web Audio playback (measured, not heard). Run (see tests/README.md):
//   PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8080 -t public public/dev-router.php   (+ .env with AI_WORKER_URL / AI_WORKER_KEY)
//   node tests/e2e/voice-e2e.mjs
// The speech RECOGNISER in this test is the 'echo' test engine (the real Whisper model is not available in CI);
// everything after recognition (translation call, voice synthesis, streaming, playback, volumes, mode switching) is real.
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { spawn, execFileSync } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const BASE = process.env.BASE || 'http://127.0.0.1:8080';
const ROOT = new URL('../../', import.meta.url).pathname;
let pass = 0, fail = 0;
const ck = (name, got, want) => { const ok = JSON.stringify(got) === JSON.stringify(want); ok ? pass++ : fail++; console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${name}${ok ? '' : `  (expected ${JSON.stringify(want)}, got ${JSON.stringify(got)})`}`); };
const truthy = (name, v) => ck(name, !!v, true);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function until(fn, ms = 20000, step = 250) { const end = Date.now() + ms; for (;;) { const v = await fn(); if (v) return v; if (Date.now() > end) return null; await sleep(step); } }

// ---------- environment: a real speech file for the fake microphone, mock Ollama, the worker ----------
const dir = mkdtempSync(join(tmpdir(), 'voice-e2e-'));
const wav = join(dir, 'speech.wav');
const phrase = 'السلام علیکم، آپ کیسے ہیں؟ مجھے کل ایک اہم میٹنگ میں جانا ہے۔ ';
execFileSync('espeak-ng', ['-v', 'ur', '-s', '150', '-w', wav, phrase + phrase + phrase]);
const env = Object.fromEntries(execFileSync('cat', [ROOT + '.env']).toString().split('\n').filter((l) => l.includes('=') && !l.startsWith('#')).map((l) => [l.split('=')[0], l.slice(l.indexOf('=') + 1)]));
const procs = [];
procs.push(spawn('python3', [ROOT + 'ai-service/tests/mock_ollama.py', '11434'], { stdio: 'ignore' }));
procs.push(spawn('python3', ['-W', 'ignore', 'tests/e2e_server.py'], { cwd: ROOT + 'ai-service', stdio: 'inherit',
  env: { ...process.env, WORKER_KEY: env.AI_WORKER_KEY, WORKER_PORT: env.AI_WORKER_URL.split(':').pop(), PHP_API_URL: BASE + '/api/v1', HEARTBEAT_SECONDS: '2', OLLAMA_URL: 'http://127.0.0.1:11434', ALLOWED_MODELS: 'qwen3:latest', ALLOWED_ORIGINS: 'http://127.0.0.1,http://localhost' } }));

// Records what really reaches Web Audio and which messages the worker sent (installed before any page script runs).
const INSTRUMENT = () => {
  window.__aud = { scheduled: 0, peak: 0, gains: [], headers: [], notices: [] };
  const AB = window.AudioBufferSourceNode.prototype.start;
  window.AudioBufferSourceNode.prototype.start = function (...a) {
    try { const d = this.buffer.getChannelData(0); let p = 0; for (let i = 0; i < d.length; i += 50) p = Math.max(p, Math.abs(d[i])); window.__aud.peak = Math.max(window.__aud.peak, p); window.__aud.scheduled += this.buffer.duration; } catch { /* ignore */ }
    return AB.apply(this, a);
  };
  const CG = window.AudioContext.prototype.createGain;
  window.AudioContext.prototype.createGain = function () { const g = CG.call(this); window.__aud.gains.push(g); return g; };
  const WS = window.WebSocket;
  window.WebSocket = function (...a) {
    const ws = new WS(...a);
    if (String(a[0]).includes('/live')) ws.addEventListener('message', (e) => { if (typeof e.data === 'string') { try { const j = JSON.parse(e.data); if (j.type === 'audio') window.__aud.headers.push(j); if (j.type === 'notice') window.__aud.notices.push(j.text); } catch { /* ignore */ } } });
    return ws;
  };
  window.WebSocket.prototype = WS.prototype; Object.assign(window.WebSocket, { CONNECTING: 0, OPEN: 1, CLOSING: 2, CLOSED: 3 });
};

const browser = await chromium.launch({ args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', `--use-file-for-fake-audio-capture=${wav}`, '--autoplay-policy=no-user-gesture-required'] });
const mk = async () => {
  const ctx = await browser.newContext({ permissions: ['microphone'] });
  await ctx.route(/cdn\.jsdelivr\.net|fonts\.g/, (r) => r.abort());
  const page = await ctx.newPage();
  await page.addInitScript(INSTRUMENT);
  page.on('pageerror', (e) => console.log('  [page error]', e.message));
  await page.goto(BASE + '/');
  return page;
};
const api = (page, method, path, body) => page.evaluate(async ([m, p, b]) => {
  const csrf = (await (await fetch('api/v1/auth/csrf', { credentials: 'same-origin' })).json()).csrf;
  const r = await fetch('api/v1' + p, { method: m, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: b ? JSON.stringify(b) : undefined });
  return r.json();
}, [method, path, body]);
const aud = (page) => page.evaluate(() => ({ scheduled: window.__aud.scheduled, peak: window.__aud.peak, headers: window.__aud.headers.map((h) => h.voice), lastGain: window.__aud.gains.at(-1)?.gain.value, notices: window.__aud.notices }));
const remoteVol = (page) => page.evaluate(() => document.querySelector('#remote')?.volume);

try {
  const admin = await mk(), pa = await mk(), pb = await mk();
  ck('admin login', (await api(admin, 'POST', '/auth/login', { identifier: 'admin@example.com', password: 'Admin12345' })).ok, true);
  const sfx = String(Date.now()).slice(-6);
  const ids = {};
  for (const [p, n] of [[pa, 'ea'], [pb, 'eb']]) {
    ck(`register ${n}`, (await api(p, 'POST', '/auth/register', { username: `${n}${sfx}`, email: `${n}${sfx}@example.com`, password: 'Skype-T3st-Pw1', display_name: n })).ok, true);
    ids[n] = (await api(p, 'GET', '/auth/me')).user.id;
  }
  await api(pa, 'POST', '/contacts/request', { user_id: ids.eb });
  const cid = (await api(pb, 'GET', '/contacts')).incoming[0].contact_id; await api(pb, 'POST', `/contacts/${cid}/accept`);
  const conv = (await api(pa, 'POST', '/conversations/direct', { user_id: ids.eb })).conversation_id;
  await api(admin, 'PUT', '/admin/settings', { 'ai.voice_enabled': false });
  // A speaks Urdu and listens with captions; B speaks English and chose Translated AI Voice + captions into English.
  await api(pa, 'PUT', '/settings', { ai_speech_consent: true, spoken_language: 'ur', target_language: 'en', ai_translation_mode: 'captions', original_audio_volume: 100, original_duck_volume: 20 });
  await api(pb, 'PUT', '/settings', { ai_speech_consent: true, spoken_language: 'en', target_language: 'en', ai_translation_mode: 'captions_voice', original_audio_volume: 100, original_duck_volume: 20, translated_audio_volume: 100 });
  await pa.reload(); await pb.reload(); await sleep(1500);
  const st = await until(async () => { const s = (await api(pa, 'GET', '/ai/status')).status; return s.worker.online && s.voice_engine ? s : null; }, 40000);
  truthy('worker online with a working voice engine', st);

  console.log('== the call');
  await pa.evaluate(async (c) => { const m = await import('/assets/js/call.js'); m.startCallWith(c, 'audio'); }, conv);
  truthy('B sees the incoming call', await until(() => pb.$('#acc'), 30000));
  await pb.click('#acc');
  truthy('call connected for both (remote audio flowing)', await until(async () => (await Promise.all([pa, pb].map((p) => p.evaluate(() => { const v = document.querySelector('#remote'); return !!v?.srcObject?.getAudioTracks().some((t) => t.readyState === 'live'); })))).every(Boolean), 40000));

  console.log('== voice is OFF by default (admin switch)');
  await pb.click('#btr');
  await until(() => pb.$('#livestat .chip'), 15000);
  await sleep(1500);
  ck('voice radio is disabled', await pb.$eval('input[name=tm][value=voice]', (e) => e.disabled), true);
  truthy('panel explains why', (await pb.textContent('#tpanel')).includes('administrator has not turned on translated AI voice'));
  ck('original voice stays at 100% (voice not really available)', await remoteVol(pb), 1);
  truthy('captions still shown as the fallback', await until(async () => (await pb.$$('#captions .cap')).length > 0, 30000));
  const before = await aud(pb);
  ck('no AI voice audio was played', before.scheduled, 0);

  console.log('== admin switches voice ON; B gets translated voice');
  ck('admin enables', (await api(admin, 'PUT', '/admin/settings', { 'ai.voice_enabled': true })).ok, true);
  await pb.click('#tclose'); await pb.click('#btr');             // re-open: refreshes /ai/status
  await until(async () => { const e = await pb.$('input[name=tm][value=voice]'); return e && !(await e.evaluate((x) => x.disabled)); }, 20000);
  ck('voice radio enabled', await pb.$eval('input[name=tm][value=voice]', (e) => e.disabled), false);
  // the socket was opened while voice was off: the page must reconnect by itself to pick up the new permission
  await pb.click('#tclose');
  truthy('B hears real synthesised speech in the call', await until(async () => (await aud(pb)).scheduled > 0.5, 90000));
  const after = await aud(pb);
  truthy('audio is not silence (peak amplitude)', after.peak > 0.05);
  ck('voice used is the English voice', after.headers.at(-1), 'espeak-en');
  ck('original voice lowered to 20% while the AI speaks', await remoteVol(pb), 0.2);
  truthy('captions shown together with the voice', (await pb.$$('#captions .cap')).length > 0);
  ck('A (captions mode) keeps the original at 100%', await remoteVol(pa), 1);
  ck('the AI voice is never sent to A (no audio for A)', (await aud(pa)).scheduled, 0);

  console.log('== change things mid-call (no hang-up)');
  await pb.click('#btr');
  await pb.fill('#tvol', '40'); await pb.dispatchEvent('#tvol', 'input');
  await pb.waitForFunction(() => true, null, { timeout: 1000 }).catch(() => {}); await pb.waitForTimeout(400);   // let the gain node update (was a timing flake)
  ck('translated voice volume applies live', Math.abs((await aud(pb)).lastGain - 0.4) < 0.001, true);
  await pb.fill('#dvol', '35'); await pb.dispatchEvent('#dvol', 'input');
  ck('original-voice slider applies live (35%)', await remoteVol(pb), 0.35);
  await pb.fill('#dvol', '20'); await pb.dispatchEvent('#dvol', 'input'); await pb.dispatchEvent('#dvol', 'change');
  // captions off while keeping the voice
  await pb.uncheck('#cv');
  await until(async () => (await pb.$eval('#captions', (e) => e.hidden)), 8000);
  ck('captions can be turned off (voice only): caption box hidden', await pb.$eval('#captions', (e) => e.hidden), true);
  ck('...original still at 20%', await remoteVol(pb), 0.2);
  await pb.check('#cv');
  ck('captions can be turned back on', await until(async () => !(await pb.$eval('#captions', (e) => e.hidden)), 8000) !== null, true);
  // target language -> Arabic: new voice
  const n0 = (await aud(pb)).headers.length;
  await pb.selectOption('#target', 'ar');
  await sleep(500);
  const opts = await pb.$$eval('#voice option', (o) => o.map((x) => x.value));
  ck('voice list now shows only Arabic voices', opts.filter(Boolean), ['espeak-ar']);
  truthy('next phrase is spoken in the Arabic voice', await until(async () => (await aud(pb)).headers.slice(n0).includes('espeak-ar'), 90000));
  // mode: captions only -> silent, original back to 100%
  await pb.click('input[name=tm][value=captions]');
  await until(async () => (await remoteVol(pb)) === 1, 8000);
  ck('captions mode: original voice back to 100%', await remoteVol(pb), 1);
  await sleep(1500); const s1 = (await aud(pb)).scheduled; await sleep(9000);
  ck('captions mode: AI voice stops completely', ((await aud(pb)).scheduled - s1) < 0.01, true);
  // original only
  await pb.click('input[name=tm][value=off]');
  ck('original mode: 100% original', await until(async () => (await remoteVol(pb)) === 1, 8000) !== null, true);
  // back to translated voice with the English target
  await pb.selectOption('#target', 'en');
  await pb.click('input[name=tm][value=voice]');
  ck('voice mode again: original at 20%', await until(async () => (await remoteVol(pb)) === 0.2, 60000) !== null, true);
  const s2 = (await aud(pb)).scheduled;
  truthy('...and the AI speaks again', await until(async () => (await aud(pb)).scheduled > s2 + 0.3, 90000));
  ck('pure voice mode hides captions (voice active)', await pb.$eval('#captions', (e) => e.hidden), true);
  ck('call is still connected the whole time', await pb.evaluate(() => !!document.querySelector('#callui')), true);

  await api(admin, 'PUT', '/admin/settings', { 'ai.voice_enabled': false });     // leave the site the way a fresh install is
  console.log('== never listens to itself');
  const notices = (await aud(pb)).notices;
  ck('no busy/loop notices', notices.filter((t) => /busy/i.test(t)).length, 0);
} catch (e) {
  fail++; console.log('  FAIL (exception)', e.message);
} finally {
  await browser.close();
  procs.forEach((p) => p.kill());
}
console.log(`\nPASSED: ${pass}   FAILED: ${fail}`);
process.exit(fail ? 1 : 0);
