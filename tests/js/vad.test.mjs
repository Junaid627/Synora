// Run from the project root:  node --test tests/js
import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync, existsSync } from 'node:fs';
import { Segmenter, floatToInt16, rms, FRAME } from '../../public/assets/js/vad.js';

const frame = (amp, f = 440, phase = 0) => { const a = new Float32Array(FRAME); for (let i = 0; i < FRAME; i++) a[i] = amp * Math.sin(2 * Math.PI * f * (i + phase) / 16000); return a; };
const run = (frames, opts = {}) => {
  const ev = []; let audio = 0;
  const s = new Segmenter({ onStart: (id) => ev.push(['start', id]), onAudio: () => { audio++; }, onEnd: (id, n) => ev.push(['end', id, n]), ...opts });
  frames.forEach((f) => s.push(f)); s.flush();
  return { ev, audio, kinds: ev.map((e) => e[0]) };
};
const rep = (f, n) => Array.from({ length: n }, () => f);

test('silence and quiet room noise produce no utterance', () => {
  assert.deepEqual(run(rep(frame(0), 50)).kinds, []);
  assert.deepEqual(run(rep(frame(0.01), 50)).kinds, [], 'rms ~0.007 is below the speech threshold');
});

test('one phrase = one utterance with pre-roll and hangover', () => {
  const r = run([...rep(frame(0), 10), ...rep(frame(0.2), 15), ...rep(frame(0), 12)]);
  assert.deepEqual(r.kinds, ['start', 'end']);
  const frames = r.ev[1][2];
  assert.ok(frames >= 15 + 6, `speech (15) + 600 ms hangover (6) must be included, got ${frames}`);
  assert.ok(frames <= 15 + 6 + 5, 'pre-roll is bounded');
  assert.equal(r.audio, frames, 'every frame of the utterance is passed on');
});

test('a single click is ignored, two phrases make two utterances', () => {
  assert.deepEqual(run([...rep(frame(0), 5), frame(0.3), ...rep(frame(0), 20)]).kinds, []);
  const r = run([...rep(frame(0.2), 10), ...rep(frame(0), 10), ...rep(frame(0.2), 10), ...rep(frame(0), 10)]);
  assert.deepEqual(r.kinds, ['start', 'end', 'start', 'end']);
});

test('long monologue is cut every 10 s with no audio lost', () => {
  const total = 250; // 25 s
  const r = run(rep(frame(0.2), total));
  const starts = r.kinds.filter((k) => k === 'start').length;
  assert.ok(starts >= 3, `expected forced cuts, got ${starts} utterances`);
  assert.ok(r.ev.filter((e) => e[0] === 'end').every((e) => e[2] <= 101));
  assert.ok(r.audio >= total, 'continuing speech must not drop frames at the cut');
});

test('float -> int16 conversion is exact at the extremes and clips overload', () => {
  const o = floatToInt16(Float32Array.from([0, 0.5, -0.5, 1, -1, 2, -2]));
  assert.deepEqual([...o], [0, 16383, -16384, 32767, -32768, 32767, -32768]);
  assert.ok(Math.abs(rms(frame(0.5)) - 0.5 / Math.SQRT2) < 1e-3);
});

test('real synthesized speech (espeak) is detected as one utterance', { skip: !existsSync('/usr/bin/espeak-ng') }, () => {
  execFileSync('espeak-ng', ['-v', 'en', '-s', '150', '-w', '/tmp/vad-speech.wav', 'How are you today? I would like to book a meeting room for tomorrow afternoon.']);
  const buf = readFileSync('/tmp/vad-speech.wav'); const sr = buf.readUInt32LE(24);
  const pcm = new Int16Array(buf.buffer, buf.byteOffset + 44, (buf.length - 44) >> 1);
  const n = Math.floor(pcm.length * 16000 / sr); const x = new Float32Array(n);
  for (let i = 0; i < n; i++) { const p = i * sr / 16000; const a = Math.floor(p); x[i] = (pcm[a] + (pcm[Math.min(a + 1, pcm.length - 1)] - pcm[a]) * (p - a)) / 32768; }
  const frames = [...rep(frame(0), 5)]; for (let i = 0; i + FRAME <= n; i += FRAME) frames.push(x.slice(i, i + FRAME)); frames.push(...rep(frame(0), 10));
  const r = run(frames);
  assert.ok(r.kinds.filter((k) => k === 'start').length >= 1 && r.kinds.filter((k) => k === 'start').length <= 2, `got ${r.kinds}`);
  assert.ok(r.audio >= (n / FRAME) * 0.8, 'most of the speech was captured');
});

// ---- the AudioWorklet resampler, run in Node with the Web Audio globals stubbed
async function resample(rate, seconds, hz = 440) {
  const posted = []; let Proc;
  const Base = class { constructor() { this.port = { postMessage: (m) => posted.push(Float32Array.from(m)) }; } };
  // Evaluate the worklet file as a plain script with the AudioWorkletGlobalScope names provided (how a browser runs it).
  new Function('AudioWorkletProcessor', 'registerProcessor', 'sampleRate', readFileSync('public/assets/js/pcm-worklet.js', 'utf8'))(Base, (_n, c) => { Proc = c; }, rate);
  const p = new Proc(); const total = Math.floor(rate * seconds);
  for (let i = 0; i < total; i += 128) { const b = new Float32Array(128); for (let k = 0; k < 128; k++) b[k] = 0.5 * Math.sin(2 * Math.PI * hz * (i + k) / rate); p.process([[b]]); }
  return posted;
}
const freq = (frames) => { const a = frames.flatMap((f) => [...f]); let z = 0; for (let i = 1; i < a.length; i++) if (a[i - 1] < 0 && a[i] >= 0) z++; return z / (a.length / 16000); };
for (const rate of [48000, 44100, 16000, 32000]) {
  test(`worklet resamples ${rate} Hz -> 16 kHz with correct frame size, pitch and level`, async () => {
    const f = await resample(rate, 2);
    assert.ok(Math.abs(f.length - 20) <= 1, `${f.length} frames of 100 ms for 2 s`);
    assert.ok(f.every((x) => x.length === 1600));
    assert.ok(Math.abs(freq(f) - 440) < 8, `pitch ${freq(f)}`);
    const peak = Math.max(...f.slice(2).flatMap((x) => [...x].map(Math.abs)));
    assert.ok(peak > 0.45 && peak <= 0.51, `peak ${peak}`);
  });
}
