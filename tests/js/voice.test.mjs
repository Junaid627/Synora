// Phase 9.2 browser logic: VoicePlayer scheduling, echo gate, and the LiveSession voice protocol. Run: node --test tests/js
import test from 'node:test';
import assert from 'node:assert/strict';
import { VoicePlayer } from '../../public/assets/js/voice.js';
import { LiveSession } from '../../public/assets/js/live.js';
import { Segmenter, FRAME } from '../../public/assets/js/vad.js';

class FakeCtx {
  constructor() { this.currentTime = 0; this.state = 'running'; this.destination = {}; this.started = []; this.closed = false; }
  createGain() { return { gain: { value: 1 }, connect() {} }; }
  createBuffer(ch, n, rate) { const d = new Float32Array(n); return { length: n, sampleRate: rate, duration: n / rate, getChannelData: () => d }; }
  createBufferSource() { const c = this; return { buffer: null, connect() {}, start(t) { c.started.push({ t, dur: this.buffer.duration, data: this.buffer.getChannelData(0) }); this.s = true; }, stop() { this.stopped = true; }, onended: null }; }
  resume() { this.state = 'running'; return Promise.resolve(); }
  close() { this.closed = true; }
}
const pcm = (n, v = 8000) => { const a = new Int16Array(n).fill(v); return a.buffer; };
const mk = (o = {}) => { const ev = []; const p = new VoicePlayer({ Ctx: FakeCtx, onSpeaking: (on) => ev.push(on), ...o }); return { p, ev }; };

test('chunks of one phrase are scheduled back-to-back with no gap and converted to float', () => {
  const { p } = mk();
  p.begin({ id: 'a', rate: 22050 });
  p.push(pcm(22050)); p.push(pcm(11025));
  const s = p.ctx.started;
  assert.equal(s.length, 2);
  assert.ok(Math.abs(s[1].t - (s[0].t + 1)) < 1e-9, 'second chunk starts exactly when the first ends');
  assert.ok(Math.abs(s[0].data[0] - 8000 / 32768) < 1e-6, 'PCM16 -> float');
  assert.equal(p.stats.samples, 33075);
});

test('a second phrase queues behind the first and speaking events fire once', () => {
  const { p, ev } = mk();
  p.begin({ id: 'a', rate: 16000 }); p.push(pcm(16000)); p.end('a');
  p.begin({ id: 'b', rate: 16000 }); p.push(pcm(16000)); p.end('b');
  assert.ok(Math.abs(p.ctx.started[1].t - (p.ctx.started[0].t + 1)) < 1e-9);
  assert.deepEqual(ev, [true]);
});

test('a phrase that would start more than maxBacklog seconds late is skipped, not played stale', () => {
  const { p } = mk({ maxBacklog: 8 });
  p.begin({ id: 'a', rate: 16000 }); p.push(pcm(16000 * 10)); p.end('a');      // 10 s queued
  p.begin({ id: 'b', rate: 16000 }); p.push(pcm(16000)); p.end('b');
  assert.equal(p.ctx.started.length, 1);
  assert.equal(p.stats.skipped, 1);
});

test('chunks without a header, odd byte lengths and empty buffers are ignored safely', () => {
  const { p } = mk();
  p.push(pcm(100)); p.begin({ id: 'a', rate: 16000 }); p.push(new ArrayBuffer(0)); p.push(new ArrayBuffer(1));
  assert.equal(p.ctx.started.length, 0);
  p.push(new ArrayBuffer(5));          // 2 whole samples + a stray byte
  assert.equal(p.stats.samples, 2);
});

test('volume applies live and clear() stops audio and reports not speaking', () => {
  const { p, ev } = mk({ volume: 0.5 });
  p.begin({ id: 'a', rate: 16000 }); p.push(pcm(16000));
  assert.equal(p.gain.gain.value, 0.5);
  p.setVolume(2); assert.equal(p.gain.gain.value, 1);
  p.setVolume(-1); assert.equal(p.gain.gain.value, 0);
  p.clear();
  assert.deepEqual(ev, [true, false]);
  assert.equal(p.t, 0);
});

test('without Web Audio the player is unsupported but never throws', () => {
  const p = new VoicePlayer({ Ctx: null });
  p.Ctx = null;
  assert.equal(p.supported, false);
  p.begin({ id: 'a', rate: 16000 }); p.push(pcm(10)); p.clear(); p.close();
});

test('echo gate raises the speech threshold while the AI speaks', () => {
  const s = new Segmenter({ onStart() {}, onAudio() {}, onEnd() {} });
  const base = s.threshold; s.gate = 2.5;
  assert.ok(Math.abs(s.threshold - base * 2.5) < 1e-12);
  const ev = []; const g = new Segmenter({ onStart: () => ev.push('s'), onAudio() {}, onEnd: () => ev.push('e') });
  const quiet = new Float32Array(FRAME).map((_, i) => 0.02 * Math.sin(i / 5));     // above the normal threshold, below the gated one
  for (let i = 0; i < 6; i++) g.push(quiet); assert.deepEqual(ev, ['s']);
  const g2 = new Segmenter({ onStart: () => ev.push('S2'), onAudio() {}, onEnd() {} }); g2.gate = 2.5;
  for (let i = 0; i < 6; i++) g2.push(quiet); assert.ok(!ev.includes('S2'), 'leaked AI voice at low level is not treated as speech');
});

// ---- LiveSession voice protocol with a fake socket ----
class FakeWS {
  static last = null;
  constructor(url) { this.url = url; this.readyState = 1; this.sent = []; FakeWS.last = this; }
  send(x) { this.sent.push(x); }
  close() { this.readyState = 3; }
}
const live = async (prefs, tokenExtra = {}) => {
  globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => ({ ok: true, url: 'ws://x/live', token: 't', voice_ok: true, ...tokenExtra }) });
  const players = []; const speak = [];
  const s = new LiveSession({ callId: 1, track: null, getPrefs: () => prefs, WS: FakeWS, onSpeaking: (on) => speak.push(on), makePlayer: (o) => { const p = new VoicePlayer({ Ctx: FakeCtx, ...o }); players.push(p); return p; } });
  await s.start();
  return { s, ws: FakeWS.last, players, speak };
};
const text = (ws, o) => ws.onmessage({ data: JSON.stringify(o) });

test('prefs carry mode, languages, voice and speed to the worker', async () => {
  const { s, ws } = await live({ ai_translation_mode: 'captions_voice', spoken_language: 'ur', target_language: 'en', tts_voice: 'espeak-en', tts_speed: 1.2, translated_audio_volume: 80 });
  text(ws, { type: 'ready', peers: [], stt: true });
  const prefs = JSON.parse(ws.sent.find((x) => typeof x === 'string' && x.includes('"prefs"')));
  assert.deepEqual([prefs.mode, prefs.spoken, prefs.target, prefs.voice, prefs.speed], ['captions_voice', 'ur', 'en', 'espeak-en', 1.2]);
  assert.equal(s.voiceOk, true);
  s.stop();
});

test('audio header + binary chunks reach the player; audio_end closes the phrase', async () => {
  const { s, ws, players, speak } = await live({ ai_translation_mode: 'voice', spoken_language: 'ur', target_language: 'en', translated_audio_volume: 50 });
  text(ws, { type: 'ready', peers: [] });
  text(ws, { type: 'audio', id: 'u1', rate: 22050, voice: 'espeak-en', target: 'en' });
  ws.onmessage({ data: pcm(22050) });
  text(ws, { type: 'audio_end', id: 'u1' });
  assert.equal(players.length, 1);
  assert.equal(players[0].stats.samples, 22050);
  assert.equal(players[0].gain.gain.value, 0.5, 'translated voice volume applied');
  assert.deepEqual(speak, [true]);
  assert.equal(s.seg.gate, 2.5, 'echo gate is raised while the AI speaks');
  s.stop();
});

test('leaving voice mode mid-call silences the AI immediately; sendPrefs on captions mode does not create a player', async () => {
  const prefs = { ai_translation_mode: 'voice', spoken_language: 'ur', target_language: 'en' };
  const { s, ws, players, speak } = await live(prefs);
  text(ws, { type: 'ready', peers: [] });
  text(ws, { type: 'audio', id: 'u1', rate: 16000 }); ws.onmessage({ data: pcm(16000 * 5) });
  prefs.ai_translation_mode = 'captions'; s.sendPrefs();
  assert.deepEqual(speak, [true, false]);
  assert.equal(s.seg.gate, 1, 'gate relaxed again');
  s.stop();
});

test('peer joins/updates/leaves are tracked; prefs reply exposes voice_ok and speaking', async () => {
  const { s, ws } = await live({ ai_translation_mode: 'voice', spoken_language: 'ur', target_language: 'en' });
  text(ws, { type: 'ready', peers: [{ id: 2, name: 'B', spoken: 'en', target: 'ur' }] });
  assert.equal(s.peers.get(2).spoken, 'en');
  text(ws, { type: 'peer', event: 'updated', id: 2, spoken: 'ar' }); assert.equal(s.peers.get(2).spoken, 'ar');
  text(ws, { type: 'peer', event: 'left', id: 2 }); assert.equal(s.peers.has(2), false);
  text(ws, { type: 'prefs', voice_ok: true, speaking: true }); assert.equal(s.voiceOk && s.speaking, true);
  s.stop();
});

test('audio_error shows a notice and does not break the session', async () => {
  const notes = [];
  globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => ({ ok: true, url: 'ws://x/live', token: 't' }) });
  const s = new LiveSession({ callId: 1, track: null, getPrefs: () => ({ ai_translation_mode: 'voice' }), WS: FakeWS, onNotice: (t) => notes.push(t) });
  await s.start(); text(FakeWS.last, { type: 'audio_error', id: 'x' });
  assert.equal(notes.length, 1); assert.equal(s.state, 'connecting');
  s.stop();
});

// ---- microphone is captured when a PEER wants translation, even if my own mode is Original Voice ----
import { setCaptureFactory } from '../../public/assets/js/live.js';
test('mode Original Voice still captures the microphone while another person wants translation', async () => {
  let started = 0, stopped = 0;
  setCaptureFactory(async () => { started++; return { stop() { stopped++; } }; });
  const prefs = { ai_translation_mode: 'off', spoken_language: 'ur', target_language: 'en' };
  globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => ({ ok: true, url: 'ws://x/live', token: 't' }) });
  const s = new LiveSession({ callId: 1, track: {}, getPrefs: () => prefs, WS: FakeWS });
  await s.start(); const ws = FakeWS.last;
  text(ws, { type: 'ready', peers: [{ id: 2, mode: 'off' }] });
  await new Promise((r) => setTimeout(r, 5));
  assert.equal(started, 0, 'nobody wants translation: microphone not captured');
  text(ws, { type: 'peer', event: 'updated', id: 2, mode: 'voice' });
  await new Promise((r) => setTimeout(r, 5));
  assert.equal(started, 1, 'peer chose AI voice: microphone is now sent to the worker');
  text(ws, { type: 'peer', event: 'updated', id: 2, mode: 'off' });
  assert.equal(stopped, 1, 'and stops when they switch back');
  s.stop(); setCaptureFactory(null);
});
