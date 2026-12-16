import { get, put, post, del, postBlob } from '../api.js';
import { LiveSession, speakSample } from '../live.js';
import { state } from '../state.js';
import { getPref, setPref } from '../theme.js';
import { html, raw, mount, $, $$, toast, errMsg, icon, avatar, confirmDialog, fmtDay, fmtTime, esc } from '../ui.js';
import { audioConstraints, videoConstraints, applySink, beep, listDevices, sinkSupported } from '../media-prefs.js';
import { go } from '../router.js';

export const MODE_OPTIONS = [
  ['off', 'Original Voice', 'Hear the other person normally. No AI translation.', 'volume-up'],
  ['captions', 'Original Voice + Live Captions', 'Hear the original voice and read translated captions.', 'badge-cc'],
  ['voice', 'Translated AI Voice', 'Hear an AI voice speaking the translation. The original voice is lowered (default 20%).', 'soundwave'],
];

export function settingsView(root, { query }) {
  const TABS = [['account', 'Account'], ['privacy', 'Privacy'], ['notifications', 'Notifications'], ['calls', 'Calls & devices'], ['translation', 'Live translation'], ['appearance', 'Appearance'], ['security', 'Security']];
  let tab = TABS.some(([k]) => k === query.tab) ? query.tab : (query.tab === 'general' ? 'privacy' : 'account');
  let devStop = null;
  const draw = () => {
    const s = state.settings; const langs = state.config.languages;
    const voices = (state.aiStatus?.voices || []).filter((v) => v.lang === s.target_language);           // only voices that really work, for the language I listen in
    const canVoice = !!state.aiStatus?.voice_translation && voices.length > 0;
    const voiceWhy = !state.aiStatus ? 'Checking…' : !state.aiStatus.live_translation ? 'The AI worker is offline.' : !state.aiStatus.voice_engine ? 'No voice engine is working on the AI worker yet (run ai-service\\scripts\\install-voices.ps1).' : !state.aiStatus.voice_enabled ? 'The administrator has not turned on translated AI voice in calls yet.' : !voices.length ? 'No voice is installed for this language (Roman Urdu has no spoken voice; choose Urdu).' : '';
    mount(root, html`<div class="page"><h2>Settings</h2><div class="sub">Account, privacy, notifications, calls, translation and appearance. Everything is saved to your account.</div>
      <div class="tabs">${TABS.map(([k, l]) => html`<button class="tab ${tab === k ? 'active' : ''}" data-tab="${k}">${l}</button>`)}</div><div id="body" style="max-width:720px"></div></div>`);
    $$('[data-tab]', root).forEach((b) => { b.onclick = () => { devStop?.(); devStop = null; tab = b.dataset.tab; draw(); }; });
    const body = $('#body', root);
    const sw = (key, label, hint) => html`<label class="switch"><span><b>${label}</b><div class="hint">${hint}</div></span><input type="checkbox" data-s="${key}" ${s[key] ? 'checked' : ''}></label>`;
    const sel = (key, label, opts, hint = '') => html`<div class="field"><label>${label}</label><select class="select" data-s="${key}">${opts.map(([v, l]) => html`<option value="${v}" ${String(s[key]) === v ? 'selected' : ''}>${l}</option>`)}</select>${hint ? html`<div class="hint">${hint}</div>` : ''}</div>`;
    if (tab === 'account') {
      const u = state.me;
      mount(body, html`<div class="card glass mb-3"><div class="d-flex align-items-center gap-3">${avatar(u, 56)}<div style="flex:1;min-width:0"><b>${u.display_name}</b><div class="hint">@${u.username} · member since ${fmtDay(u.created_at || new Date().toISOString())}</div></div><a class="btn-x ghost sm" href="#/profile">${icon('person')} Edit profile</a></div></div>
        <div class="card glass mb-3"><h6 class="mb-1">E-mail address</h6><div class="hint mb-2">${u.email} ${u.email_verified ? html`<span class="chip ok">verified</span>` : html`<span class="chip warn">not verified</span>`}</div>
          <form id="em"><div class="field"><label>New e-mail address</label><input class="input" type="email" name="email" autocomplete="email" maxlength="190"><div class="err" data-err="email"></div></div>
          <div class="field"><label>Current password</label><input class="input" type="password" name="password" autocomplete="current-password"><div class="err" data-err="password"></div></div>
          <button class="btn-x sm">Change e-mail</button></form></div>
        <div class="card glass"><h6 class="mb-1">Availability, name, photo and time zone</h6><div class="hint mb-2">These are on your profile page.</div><a class="btn-x ghost sm" href="#/profile">${icon('person-gear')} Open profile</a></div>`);
      $('#em', root).addEventListener('submit', async (ev) => {
        ev.preventDefault(); $$('.err', root).forEach((n) => { n.textContent = ''; });
        try { const r = await post('/profile/email', Object.fromEntries(new FormData(ev.target))); state.me = r.user; toast(r.message, 'success'); draw(); }
        catch (e) { $$('.err', root).forEach((n) => { n.textContent = e.errors?.[n.dataset.err] || ''; }); if (!Object.keys(e.errors || {}).length) toast(errMsg(e), 'error'); }
      });
    } else if (tab === 'privacy') {
      mount(body, html`<div class="card glass">${sw('show_last_seen', 'Show my last seen', 'Let contacts see when you were last online.')}${sw('show_online_status', 'Show when I am online', 'When off, you always appear offline to other people (you still receive everything).')}${sw('show_read_receipts', 'Send read receipts', 'Let people know when you have read their messages.')}${sw('discoverable', 'Let people find me in search', 'When off, only your existing contacts can find you. Add people by sending the request yourself.')}
        ${sel('allow_calls_from', 'Who can call me', [['contacts', 'My contacts'], ['nobody', 'Nobody (do not disturb for calls)']], 'Messages are not affected.')}
        ${sw('ai_speech_consent', 'Allow AI to process my speech', 'Needed for live captions and translated voice in calls. Audio is processed locally by your own AI worker and is not stored.')}</div>
        <div class="card glass mt-3"><h6 class="mb-1">Blocked people</h6><div class="hint mb-2">Blocked people cannot message or call you.</div><a class="btn-x ghost sm" href="#/contacts?tab=blocked">${icon('slash-circle')} Manage blocked list</a></div>`);
    } else if (tab === 'notifications') {
      const perm = 'Notification' in window ? Notification.permission : 'unsupported';
      mount(body, html`<div class="card glass">${sw('notifications_enabled', 'Browser notifications', 'Show a notification when something happens while this tab is in the background.')}${sw('notify_messages', 'New messages', 'Notify (and play a sound) for new messages.')}${sw('notify_preview', 'Show message text in notifications', 'When off, notifications only say that you have new messages.')}${sw('notify_calls', 'Incoming calls', 'Show a browser notification for incoming calls.')}${sw('notify_sound', 'Sounds', 'Play a soft sound for new messages and a ringtone for incoming calls.')}</div>
        <div class="card glass mt-3"><h6 class="mb-1">Browser permission: <span class="chip ${perm === 'granted' ? 'ok' : 'warn'}">${perm}</span></h6>
          <div class="hint mb-2">${perm === 'denied' ? 'Notifications are blocked for this site. Allow them in the browser address-bar settings.' : perm === 'unsupported' ? 'This browser does not support notifications.' : 'Your browser asks once; you can change it any time.'}</div>
          <div class="d-flex gap-2 flex-wrap"><button class="btn-x ghost sm" id="perm">${icon('bell')} Allow browser notifications</button><button class="btn-x ghost sm" id="ntest">${icon('play-circle')} Send a test</button></div></div>`);
      $('#perm', root).onclick = async () => { if (!('Notification' in window)) return toast('Not supported in this browser', 'error'); const r = await Notification.requestPermission(); toast(r === 'granted' ? 'Notifications enabled' : 'Permission not granted', r === 'granted' ? 'success' : 'error'); draw(); };
      $('#ntest', root).onclick = () => {
        if (state.settings.notify_sound !== false) beep('message');
        if ('Notification' in window && Notification.permission === 'granted') new Notification(state.config.app_name || 'Synora', { body: 'This is how a notification looks.' }); else toast('This is a test. Allow browser notifications to see pop-ups.');
      };
    } else if (tab === 'calls') {
      mount(body, html`<div class="card glass mb-3"><h6 class="mb-1">Devices</h6><div class="hint mb-2">Choose what Synora uses in calls. If a saved device is not connected, the default one is used.</div>
          <div id="devs"><div class="hint">Looking for devices…</div></div>
          <div class="d-flex gap-2 flex-wrap mt-2"><button class="btn-x ghost sm" id="devgrant">${icon('mic')} Allow access to show device names</button><button class="btn-x ghost sm" id="devtest">${icon('play-circle')} Test microphone and camera</button><button class="btn-x ghost sm" id="spktest">${icon('volume-up')} Test speaker</button></div>
          <div id="devtestbox" class="mt-3" hidden><div class="hint mb-1">Microphone level (speak)</div><div class="meter mb-3"><i id="devlvl"></i></div><video id="campre" class="campre" autoplay playsinline muted hidden></video></div></div>
        <div class="card glass mb-3"><h6 class="mb-1">Audio and video</h6>${sw('echo_cancellation', 'Echo cancellation', 'Recommended, especially without headphones.')}${sw('noise_suppression', 'Noise suppression', 'Reduces background noise from your microphone.')}${sw('auto_gain', 'Automatic volume', 'Keeps your voice at an even level.')}
          ${sel('video_quality', 'Video quality', [['auto', 'Automatic (720p)'], ['hd', 'High (1080p, needs a fast connection)'], ['sd', 'Low (360p, saves data)']])}</div>
        <div class="card glass">${sw('call_start_muted', 'Join calls with my microphone muted', 'You can unmute with the microphone button.')}${sw('call_start_camera_off', 'Start video calls with my camera off', 'You can turn it on during the call.')}</div>
        <div class="hint mt-2">Device and quality changes apply to your next call. In a call you can change the speaker from the translate panel.</div>`);
      const fill = async () => {
        const d = await listDevices().catch(() => null); const box = $('#devs', root); if (!box) return;
        if (!d) { mount(box, html`<div class="hint">This browser cannot list devices.</div>`); return; }
        const opts = (list, saved, none) => `<option value="">System default</option>` + list.map((x, i) => `<option value="${esc(x.deviceId)}" ${x.deviceId === saved ? 'selected' : ''}>${esc(x.label || `${none} ${i + 1}`)}</option>`).join('') + (saved && !list.some((x) => x.deviceId === saved) ? `<option value="${esc(saved)}" selected>Saved device (not connected here)</option>` : '');
        box.innerHTML = `<div class="field"><label>Microphone</label><select class="select" data-s="mic_device_id">${opts(d.audioinput, s.mic_device_id, 'Microphone')}</select></div>
          <div class="field"><label>Camera</label><select class="select" data-s="camera_device_id">${opts(d.videoinput, s.camera_device_id, 'Camera')}</select></div>
          ${sinkSupported() ? `<div class="field"><label>Speaker</label><select class="select" data-s="speaker_device_id">${opts(d.audiooutput, s.speaker_device_id, 'Speaker')}</select></div>` : '<div class="hint">Speaker selection is not supported by this browser (Safari and some mobile browsers); the system output is used.</div>'}`;
        $$('[data-s]', box).forEach((el) => el.addEventListener('change', () => save({ [el.dataset.s]: el.value })));
        $('#devgrant', root).hidden = d.labelled;
      };
      fill();
      navigator.mediaDevices?.addEventListener?.('devicechange', fill);
      $('#devgrant', root).onclick = async () => { try { (await navigator.mediaDevices.getUserMedia({ audio: true })).getTracks().forEach((t) => t.stop()); await fill(); } catch { toast('Permission was not granted.', 'error'); } };
      let stream = null; let raf = 0; let actx = null;
      devStop = () => { cancelAnimationFrame(raf); stream?.getTracks().forEach((t) => t.stop()); stream = null; actx?.close().catch(() => {}); actx = null; navigator.mediaDevices?.removeEventListener?.('devicechange', fill); };
      $('#devtest', root).onclick = async (ev) => {
        const tbtn = ev.currentTarget;
        if (stream) { devStop(); $('#devtestbox', root).hidden = true; tbtn.lastChild.textContent = ' Test microphone and camera'; navigator.mediaDevices?.addEventListener?.('devicechange', fill); return; }
        try { stream = await navigator.mediaDevices.getUserMedia({ audio: audioConstraints(state.settings), video: videoConstraints({ ...state.settings, video_quality: 'sd' }) }); }
        catch { try { stream = await navigator.mediaDevices.getUserMedia({ audio: audioConstraints(state.settings) }); } catch { toast('Could not open the microphone. Check the browser permission.', 'error'); return; } }
        await fill(); $('#devtestbox', root).hidden = false; tbtn.lastChild.textContent = ' Stop test';
        const v = $('#campre', root); if (stream.getVideoTracks().length) { v.srcObject = stream; v.hidden = false; } else v.hidden = true;
        actx = new (window.AudioContext || window.webkitAudioContext)(); const an = actx.createAnalyser(); an.fftSize = 512; actx.createMediaStreamSource(stream).connect(an); const buf = new Uint8Array(an.fftSize);
        const loop = () => { an.getByteTimeDomainData(buf); let m = 0; for (const b of buf) m = Math.max(m, Math.abs(b - 128)); const l = $('#devlvl', root); if (l) l.style.width = Math.min(100, m / 64 * 100) + '%'; raf = requestAnimationFrame(loop); };
        loop();
      };
      $('#spktest', root).onclick = async () => {
        const wav = (() => { const r = 22050; const n = r * 0.5; const b = new DataView(new ArrayBuffer(44 + n * 2)); const w = (o, t) => { for (let i = 0; i < t.length; i++) b.setUint8(o + i, t.charCodeAt(i)); };
          w(0, 'RIFF'); b.setUint32(4, 36 + n * 2, true); w(8, 'WAVEfmt '); b.setUint32(16, 16, true); b.setUint16(20, 1, true); b.setUint16(22, 1, true); b.setUint32(24, r, true); b.setUint32(28, r * 2, true); b.setUint16(32, 2, true); b.setUint16(34, 16, true); w(36, 'data'); b.setUint32(40, n * 2, true);
          for (let i = 0; i < n; i++) b.setInt16(44 + i * 2, Math.sin(2 * Math.PI * 660 * i / r) * 9000 * Math.min(1, i / 800, (n - i) / 800), true); return new Blob([b], { type: 'audio/wav' }); })();
        const a = new Audio(URL.createObjectURL(wav)); a.onended = () => URL.revokeObjectURL(a.src); await applySink(a, state.settings);
        a.play().catch(() => toast('Could not play a sound on this device.', 'error'));
      };
    } else if (tab === 'appearance') {
      const cur = getPref();
      mount(body, html`<div class="card glass"><h6 class="mb-1">Theme</h6><div class="hint mb-2">Choose how Synora looks. Saved on this device and on your account, so it follows you when you sign in elsewhere.</div><div class="theme-cards">${[['dark', 'Dark', 'moon-stars'], ['light', 'Light', 'sun'], ['system', 'System', 'circle-half']].map(([k, l, i]) => html`<button type="button" class="theme-card ${cur === k ? 'sel' : ''}" data-theme-pick="${k}"><i class="bi bi-${i}"></i><span>${l}</span></button>`)}</div></div>
        <div class="card glass mt-3"><h6 class="mb-1">Captions</h6><div class="hint mb-2">How live captions look in calls.</div>
          ${sel('caption_size', 'Size', [['small', 'Small'], ['medium', 'Medium'], ['large', 'Large']])}${sel('caption_position', 'Position', [['bottom', 'Bottom (above the buttons)'], ['top', 'Top']])}
          <div class="field"><label>Background strength: <span id="cop">${s.caption_opacity}</span>%</label><input type="range" min="10" max="100" value="${s.caption_opacity}" data-s="caption_opacity" data-live="cop"></div>
          ${sw('captions_show_original', 'Show original text with captions', 'Display the speaker’s original words above the translation.')}
          <div class="captions-preview mt-2" id="cprev"><div class="cap"><div class="orig">السلام علیکم</div><div class="tr">Peace be upon you</div></div></div></div>`);
      const paintPrev = () => { const el = $('#cprev', root); if (!el) return; const g = (k) => $(`[data-s=${k}]`, body).value; el.style.setProperty('--cap-op', g('caption_opacity') / 100); el.querySelector('.cap').style.fontSize = { small: '.95rem', medium: '1.2rem', large: '1.55rem' }[g('caption_size')]; el.style.textAlign = 'center'; el.style.justifyContent = g('caption_position') === 'top' ? 'flex-start' : 'flex-end'; };
      $$('[data-s]', body).forEach((el) => { el.addEventListener('input', paintPrev); el.addEventListener('change', paintPrev); }); paintPrev();
      $$('[data-theme-pick]', body).forEach((b) => { b.onclick = () => {
        const k = b.dataset.themePick; setPref(k); state.settings.theme = k;
        $$('[data-theme-pick]', body).forEach((x) => x.classList.toggle('sel', x === b));
        put('/settings', { theme: k }).catch(() => {});
      }; });
    } else if (tab === 'translation') {
      if (state.aiStatus == null && !draw.fetching) { draw.fetching = true; get('/ai/status').then((r) => { state.aiStatus = r.status; }).catch(() => { state.aiStatus = { live_translation: false }; }).finally(() => { draw.fetching = false; draw(); }); }
      const ai = state.aiStatus;
      mount(body, html`<div class="card glass"><div class="status-line mb-3"><span class="chip ${ai?.live_translation ? 'ok' : 'warn'}">${icon('translate')} Live translation engine: ${ai?.live_translation ? 'online' : 'unavailable'}</span></div>
        <div class="hint mb-3">These preferences are saved to your account and used in every call. You can also change them during a call.</div>
        <h6 class="hint">LISTENING MODE</h6>${MODE_OPTIONS.map(([v, l, d, i]) => html`<label class="opt ${(s.ai_translation_mode === v || (v === 'voice' && s.ai_translation_mode === 'captions_voice')) ? 'sel' : ''}"><input type="radio" name="mode" value="${v}" ${(s.ai_translation_mode === v || (v === 'voice' && s.ai_translation_mode === 'captions_voice')) ? 'checked' : ''} ${v === 'voice' && !canVoice && state.aiStatus ? 'disabled' : ''}><span><b>${icon(i)} ${l}</b><small>${d}${v === 'voice' && !canVoice && voiceWhy ? ' Unavailable: ' + voiceWhy : ''}</small></span></label>`)}
        <label class="switch"><span><b>Also show captions with the AI voice</b><div class="hint">Only applies to “Translated AI Voice”.</div></span><input type="checkbox" id="cv" ${s.ai_translation_mode === 'captions_voice' ? 'checked' : ''} ${['voice', 'captions_voice'].includes(s.ai_translation_mode) ? '' : 'disabled'}></label>
        <div class="field mt-3"><label>I speak</label><select class="select" data-s="spoken_language"><option value="auto" ${s.spoken_language === 'auto' ? 'selected' : ''}>Detect automatically</option>${langs.map((l) => html`<option value="${l.code}" ${s.spoken_language === l.code ? 'selected' : ''}>${l.name} · ${l.native}</option>`)}</select></div>
        <div class="field"><label>Translate what I hear into</label><select class="select" data-s="target_language">${langs.map((l) => html`<option value="${l.code}" ${s.target_language === l.code ? 'selected' : ''}>${l.name} · ${l.native}</option>`)}</select></div>
        <div class="field"><label>AI voice for ${langName(s.target_language)}</label><div class="d-flex gap-2"><select class="select" data-s="tts_voice" ${voices.length ? '' : 'disabled'}><option value="">Best available</option>${voices.map((v) => html`<option value="${v.id}" ${s.tts_voice === v.id ? 'selected' : ''}>${v.name}</option>`)}</select><button class="btn btn-sm btn-outline-secondary" id="vprev" type="button" ${voices.length ? '' : 'disabled'}>Preview</button></div>${voices.length ? '' : html`<div class="hint">${voiceWhy || 'No voices are installed on the AI server yet.'}</div>`}</div>
        <div class="field"><label>Speech speed: <span id="spv">${s.tts_speed}</span>×</label><input type="range" min="0.5" max="2" step="0.05" value="${s.tts_speed}" data-s="tts_speed" data-live="spv"></div>
        <div class="field"><label>Original voice volume under the AI voice (default 20%): <span id="odv">${s.original_duck_volume}</span>%</label><input type="range" min="0" max="100" value="${s.original_duck_volume}" data-s="original_duck_volume" data-live="odv"></div>
        <div class="field"><label>Translated voice volume: <span id="tvv">${s.translated_audio_volume}</span>%</label><input type="range" min="0" max="100" value="${s.translated_audio_volume}" data-s="translated_audio_volume" data-live="tvv"></div>
        <div class="field"><label>Caption size</label><select class="select" data-s="caption_size">${['small', 'medium', 'large'].map((x) => html`<option ${s.caption_size === x ? 'selected' : ''}>${x}</option>`)}</select></div>
        ${sw('captions_show_original', 'Show original text with captions', 'Display the speaker’s original words above the translation.')}
        ${sw('ai_speech_consent', 'Allow AI to process my speech', 'Required so your voice can be sent to the AI translation engine during calls. Audio is not stored.')}</div>
        <div class="card glass mt-3" id="mictest"><h6 class="mb-1">${icon('mic')} Test live captions with my microphone</h6>
          <div class="hint mb-2">Speak in your language. You will see what the AI heard and its translation into your “translate into” language. Nothing is stored. Use headphones.</div>
          <div class="d-flex align-items-center gap-2 mb-2"><button class="btn-x sm" id="mtbtn">Start test</button><span class="chip" id="mtstate">idle</span><div style="flex:1;height:6px;background:rgba(255,255,255,.08);border-radius:9px;overflow:hidden"><div id="mtlevel" style="height:100%;width:0;background:var(--grad);transition:width .08s"></div></div></div>
          <label class="switch"><span><b>Also speak the translation</b><div class="hint">${state.aiStatus?.voice_engine ? 'Plays the AI voice so you can test it. Use headphones: otherwise the microphone hears the AI voice.' : 'Unavailable: ' + (voiceWhy || 'no voice engine') }</div></span><input type="checkbox" id="mtvoice" ${state.aiStatus?.voice_engine && voices.length ? '' : 'disabled'}></label>
          <div id="mtout"></div></div>`);
      wireMicTest(root);
      const vp = $('#vprev', root);
      if (vp) vp.onclick = async () => {
        vp.disabled = true;
        try {
          if (state.aiStatus?.via === 'cloud') speakSample(s.target_language, s.translated_audio_volume / 100, s.tts_speed || 1);
          else {
            const blob = await postBlob('/ai/voice/preview', { lang: s.target_language, voice: $('[data-s=tts_voice]', root).value });
            const a = new Audio(URL.createObjectURL(blob)); a.volume = Math.max(0, Math.min(1, s.translated_audio_volume / 100)); a.onended = () => URL.revokeObjectURL(a.src); await a.play();
          }
        } catch (e) { toast(errMsg(e), 'error'); }
        vp.disabled = false;
      };
      $$('[name=mode]', root).forEach((r) => { r.onchange = () => save({ ai_translation_mode: r.value === 'voice' ? ($('#cv', root).checked ? 'captions_voice' : 'voice') : r.value }).then(draw); });
      $('#cv', root).onchange = (e) => save({ ai_translation_mode: e.target.checked ? 'captions_voice' : 'voice' }).then(draw);
    } else if (tab === 'security') {
      mount(body, html`<div class="card glass"><h5>Change password</h5><form id="pw"><div class="field"><label>Current password</label><input class="input" type="password" name="current_password" autocomplete="current-password"><div class="err" data-err="current_password"></div></div><div class="field"><label>New password</label><input class="input" type="password" name="new_password" autocomplete="new-password"><div class="err" data-err="new_password"></div></div><button class="btn-x">Update password</button></form><div class="hint mt-2">Other devices will be signed out.</div></div>`);
      $('#pw', root).addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try { const r = await post('/profile/password', Object.fromEntries(new FormData(ev.target))); toast(r.message, 'success'); ev.target.reset(); $$('.err', root).forEach((n) => { n.textContent = ''; }); }
        catch (e) { $$('.err', root).forEach((n) => { n.textContent = e.errors?.[n.dataset.err] || ''; }); if (!Object.keys(e.errors || {}).length) toast(errMsg(e), 'error'); }
      });
      const sessBox = document.createElement('div'); sessBox.className = 'card glass mt-3'; body.appendChild(sessBox);
      const drawSessions = async () => {
        try {
          const list = (await get('/sessions')).sessions;
          mount(sessBox, html`<h5>Where you are signed in</h5><div class="hint mb-2">If you do not recognise a device, sign it out and change your password.</div>
            ${list.map((x) => html`<div class="sess"><i class="bi bi-${/Mobile|Android|iPhone/i.test(x.device) ? 'phone' : 'laptop'}" style="font-size:1.4rem"></i><div class="meta"><b>${x.current ? 'This device' : 'Another device'}</b><div class="hint">${x.device || 'Unknown browser'} · ${x.ip}</div><div class="hint">Active ${fmtDay(x.last_active_at)} ${fmtTime(x.last_active_at)}</div></div>${x.current ? html`<span class="chip ok">now</span>` : html`<button class="btn-x ghost sm" data-rs="${x.id}">Sign out</button>`}</div>`)}
            ${list.length > 1 ? html`<button class="btn-x ghost sm mt-2" id="rsall">${icon('box-arrow-right')} Sign out of all other devices</button>` : ''}`);
          $$('[data-rs]', sessBox).forEach((b) => { b.onclick = async () => { await del('/sessions/' + b.dataset.rs).catch((e) => toast(errMsg(e), 'error')); drawSessions(); }; });
          $('#rsall', sessBox)?.addEventListener('click', async () => { if (await confirmDialog('Sign out other devices', 'Every other device will be signed out.', 'Sign out', true)) { await post('/sessions/revoke-others').catch((e) => toast(errMsg(e), 'error')); drawSessions(); } });
        } catch (e) { mount(sessBox, html`<div class="hint">${errMsg(e)}</div>`); }
      };
      drawSessions();
    }
    $$('[data-s]', body).forEach((el) => {
      el.addEventListener(el.type === 'range' ? 'input' : 'change', () => { if (el.dataset.live) $('#' + el.dataset.live, root).textContent = el.value; });
      el.addEventListener('change', () => save({ [el.dataset.s]: el.type === 'checkbox' ? el.checked : el.type === 'range' ? +el.value : el.value }));
    });
  };
  let mic = null;
  const micStop = () => { if (mic) { mic.session.stop(); mic.stream.getTracks().forEach((t) => t.stop()); mic = null; } };
  const langName = (c) => state.config.languages.find((l) => l.code === c)?.name || c;
  function wireMicTest(root) {
    const btn = $('#mtbtn', root); if (!btn) return;
    micStop();
    const out = $('#mtout', root); const chip = $('#mtstate', root); const lvl = $('#mtlevel', root);
    const paint = (c) => {
      let el = out.querySelector(`[data-id="${CSS.escape(c.id)}"]`);
      if (!el) { el = document.createElement('div'); el.dataset.id = c.id; el.className = 'mt-2'; out.prepend(el); while (out.children.length > 4) out.lastChild.remove(); }
      el._c = { ...(el._c || {}), ...c };
      const x = el._c;
      el.innerHTML = html`<div class="hint">Heard (${langName(x.lang)})${x.stt_ms ? ` · speech ${(x.stt_ms / 1000).toFixed(1)} s` : ''}</div><div dir="auto" style="font-size:1.05rem">${x.original}</div>
        ${x.same_language ? html`<div class="hint">Same language as your target: no translation needed.</div>` : html`<div class="hint mt-1">Translation → ${langName(x.target)}${x.translate_ms ? ` · ${x.first_ms != null ? `first words ${(x.first_ms / 1000).toFixed(1)} s · ` : ''}${(x.translate_ms / 1000).toFixed(1)} s` : ''}</div><div dir="auto" style="font-size:1.05rem;font-weight:600">${x.error ? 'Translation unavailable' : x.translation || 'Translating…'}${x.partial ? raw('<span class="cursor"></span>') : ''}</div>`}`.s;
    };
    const setChip = (sess) => {
      const m = { live: sess.info.stt ? ['ok', 'listening'] : ['warn', 'speech engine loading…'], connecting: ['', 'connecting…'], reconnecting: ['warn', 'reconnecting…'], consent: ['warn', 'consent needed'], unavailable: ['bad', 'AI unavailable'], stopped: ['', 'idle'] }[sess.state] || ['', sess.state];
      chip.className = `chip ${m[0]}`; chip.textContent = m[1];
      if (sess.state === 'unavailable' && sess.reason) toast(sess.reason, 'error');
    };
    btn.onclick = async () => {
      if (mic) { micStop(); btn.textContent = 'Start test'; chip.className = 'chip'; chip.textContent = 'idle'; lvl.style.width = '0'; return; }
      if (!state.settings.ai_speech_consent) { toast('Turn on “Allow AI to process my speech” first.', 'error'); return; }
      let stream;
      try { stream = await navigator.mediaDevices.getUserMedia({ audio: audioConstraints(state.settings) }); }
      catch { toast('Allow microphone access in your browser to run the test.', 'error'); return; }
      const speakIt = !!$('#mtvoice', root)?.checked;
      const session = new LiveSession({
        test: true, track: stream.getAudioTracks()[0], getPrefs: () => ({ ...state.settings, ai_translation_mode: speakIt ? 'captions_voice' : 'captions' }),
        onCaption: paint, onUpdate: (u) => paint({ id: u.id, translation: u.translation, error: u.error, translate_ms: u.translate_ms, first_ms: u.first_ms, partial: !!u.partial }),
        onState: setChip, onLevel: (l) => { lvl.style.width = Math.min(100, l * 500) + '%'; }, onNotice: (t) => toast(t),
      });
      mic = { session, stream }; btn.textContent = 'Stop test'; session.start();
    };
  }

  async function save(patch) {
    try { const r = await put('/settings', patch); state.settings = r.settings; toast('Saved', 'success'); } catch (e) { toast(errMsg(e), 'error'); }
    return null;
  }
  draw();
  return micStop;
}
