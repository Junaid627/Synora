import { get, post, put, del, api } from '../api.js';
import { state, on as onEvent } from '../state.js';
import { html, raw, mount, $, $$, avatar, toast, errMsg, fmtTime, fmtDay, dayKey, relTime, fmtBytes, fmtDuration, lastSeen, icon, modal, confirmDialog, EMOJIS, debounce } from '../ui.js';
import { go } from '../router.js';
import { startCallWith } from '../call.js';
import { audioConstraints } from '../media-prefs.js';

function callBody(m) {
  let d = {};
  try { d = JSON.parse(m.body || '{}'); } catch { /* ignore */ }
  const kind = d.type === 'video' ? 'camera-video' : 'telephone';
  if (d.status === 'ended') return html`<div class="callmsg">${icon(kind)} ${d.type} call · ${fmtDuration(d.duration || 0)} · ${fmtTime(m.created_at)}</div>`;
  if (d.status === 'missed') return html`<div class="callmsg missed">${icon('telephone-x')} Missed ${d.type} call · ${fmtTime(m.created_at)}</div>`;
  return html`<div class="callmsg">${icon(kind)} ${d.type} call ${d.status} · ${fmtTime(m.created_at)}</div>`;
}

function fileHtml(f) {
  if (!f) return '';
  if (f.mime.startsWith('image/')) return html`<a href="${f.url}" target="_blank" rel="noopener"><img class="pic" src="${f.url}" alt="${f.name}" loading="lazy"></a>`;
  if (f.mime.startsWith('audio/') || (f.mime === 'video/webm' && /voice|\.webm$/.test(f.name) && f.name.startsWith('voice'))) return raw(`<audio controls preload="metadata" src="${f.url}"></audio>`);
  if (f.mime.startsWith('video/')) return raw(`<video controls preload="metadata" src="${f.url}"></video>`);
  return html`<a class="filebox" href="${f.url}" download="${f.name}">${icon('file-earmark-arrow-down')}<div><div>${f.name}</div><small>${fmtBytes(f.size)}</small></div></a>`;
}

function ticks(m) {
  if (!m.mine || !m.status) return '';
  return m.status === 'read' ? html`<i class="bi bi-check2-all read" title="Read"></i>` : m.status === 'delivered' ? html`<i class="bi bi-check2-all" title="Delivered"></i>` : html`<i class="bi bi-check2" title="Sent"></i>`;
}

export function messageHtml(m, { group, canReact = true, translation = null } = {}) {
  if (m.type === 'system') return html`<div class="sysmsg" data-mid="${m.id}"><b>${m.sender.display_name}</b> ${m.body}</div>`;
  if (m.type === 'call') return html`<div data-mid="${m.id}" style="display:flex;justify-content:center">${callBody(m)}</div>`;
  const rtl = /[\u0590-\u08FF]/.test(m.body || '');
  return html`<div class="row ${m.mine ? 'mine' : ''}" data-mid="${m.id}">
    ${!m.mine && group ? avatar(m.sender, 32) : ''}
    <div class="bubble ${m.deleted ? 'deleted' : ''}">
      ${!m.mine && group ? html`<div class="who">${m.sender.display_name}</div>` : ''}
      ${m.reply_to ? html`<div class="replybox"><b>${m.reply_to.sender_name}</b>${m.reply_to.body ?? (m.reply_to.type === 'text' ? 'Message deleted' : m.reply_to.type)}</div>` : ''}
      ${m.deleted ? html`<div class="txt">${icon('slash-circle')} This message was deleted</div>` : html`${fileHtml(m.file)}${m.body ? html`<div class="txt ${rtl ? 'rtl' : ''}">${m.body}</div>` : ''}${translation ? html`<div class="aitr"><small>Synora AI · translation</small><span>${translation}</span></div>` : ''}`}
      ${m.reactions.length ? html`<div class="reacts">${m.reactions.map((r) => html`<button class="${r.mine ? 'mine' : ''}" data-react="${r.emoji}">${r.emoji} ${r.count}</button>`)}</div>` : ''}
      <div class="foot">${m.edited_at ? 'edited · ' : ''}${fmtTime(m.created_at)} ${ticks(m)}</div>
    </div>
    ${m.deleted ? '' : html`<div class="acts">${canReact ? html`<button data-act="react" title="React">${icon('emoji-smile')}</button>` : ''}${m.type === 'text' && m.body ? html`<button data-act="translate" title="Translate with Synora AI">${icon('translate')}</button>` : ''}<button data-act="reply" title="Reply">${icon('reply')}</button>${m.mine && m.type === 'text' ? html`<button data-act="edit" title="Edit">${icon('pencil')}</button>` : ''}${m.mine ? html`<button data-act="delete" title="Delete">${icon('trash')}</button>` : html`<button data-act="report" title="Report">${icon('flag')}</button>`}</div>`}
  </div>`;
}

export async function chatView(root, { params }) {
  let convs = []; let active = null; let msgs = []; let lastId = 0; let since = null; let replyTo = null; let editing = null;
  let filter = ''; let polling = false; let recorder = null; let recTimer = null; let typingSent = 0;
  const offs = [];

  mount(root, html`<div class="chat" id="chat">
    <aside class="chat-side"><div class="top"><h5 class="m-0">Chats</h5><div><button class="icon-btn" id="newchat" title="New chat">${icon('pencil-square')}</button><button class="icon-btn" id="newgroup" title="New group">${icon('people')}</button></div></div>
      <div class="px-3 pb-2"><input class="input" id="filter" placeholder="Search chats…"></div><div class="list" id="list"></div></aside>
    <section class="chat-main" id="main"></section></div>`);

  async function loadList() {
    convs = (await get('/conversations')).conversations;
    drawList();
  }
  function drawList() {
    const f = filter.toLowerCase();
    const items = convs.filter((c) => !f || (c.title || '').toLowerCase().includes(f));
    mount($('#list', root), items.length ? html`${items.map((c) => html`<div class="list-item ${active?.id === c.id ? 'active' : ''}" data-id="${c.id}">
      ${c.type === 'group' ? avatar({ display_name: c.title }, 46) : avatar(c.peer || { display_name: c.title }, 46)}
      <div class="meta"><div class="t">${c.type === 'group' ? icon('people-fill') : ''} ${c.title}</div><div class="s">${c.last_message ? (c.last_message.deleted ? 'Message deleted' : (c.last_message.mine ? 'You: ' : '') + (c.last_message.type === 'call' ? 'Call' : c.last_message.type === 'system' ? 'Group update' : c.last_message.body || (c.last_message.type === 'voice' ? '🎤 Voice message' : '📎 File'))) : 'No messages yet'}</div></div>
      <div class="text-end"><div class="hint" style="font-size:.72rem">${relTime(c.last_message_at)}</div>${c.unread ? html`<span class="badge-x">${c.unread}</span>` : ''}</div></div>`)}` : html`<div class="empty">${icon('chat-square-dots')}<span>${filter ? 'No matching chats.' : 'No chats yet. Start one with the pencil button.'}</span></div>`);
    $$('.list-item', root).forEach((el) => { el.onclick = () => go('/chat/' + el.dataset.id); });
  }

  async function open(id) {
    stopRec(true);
    active = null; msgs = []; lastId = 0; since = null; replyTo = null; editing = null;
    $('#chat', root).classList.add('show-thread');
    const main = $('#main', root);
    mount(main, html`<div class="empty"><div class="loader-ring"></div></div>`);
    try {
      const d = (await get('/conversations/' + id)).conversation;
      active = d;
      const r = await get(`/conversations/${id}/messages?limit=40`);
      msgs = r.messages; since = r.server_time; lastId = msgs.length ? msgs[msgs.length - 1].id : 0;
    } catch (e) { mount(main, html`<div class="empty">${icon('exclamation-circle')}<span>${errMsg(e)}</span></div>`); return; }
    drawThread();
    drawList();
    markRead();
  }

  function head() {
    const a = active; const peer = a.peer;
    return html`<div class="chat-head"><button class="icon-btn back-btn" id="back">${icon('arrow-left')}</button>${a.type === 'group' ? avatar({ display_name: a.title }, 42) : avatar(peer, 42)}
      <div class="meta"><div class="t">${a.title}</div><div class="hint" id="subline">${a.type === 'group' ? a.members.length + ' members' : peer ? lastSeen(peer) : ''}</div></div>
      ${a.type === 'direct' && a.relation === 'accepted' ? html`<button class="icon-btn" id="acall" title="Audio call">${icon('telephone')}</button><button class="icon-btn" id="vcall" title="Video call">${icon('camera-video')}</button>` : ''}
      <button class="icon-btn ai-btn" id="aibtn" title="Synora AI">${icon('stars')}</button><button class="icon-btn" id="srch" title="Search in chat">${icon('search')}</button>${a.type === 'group' ? html`<button class="icon-btn" id="info" title="Group info">${icon('info-circle')}</button>` : ''}</div>`;
  }

  function drawThread() {
    const main = $('#main', root);
    mount(main, html`${head()}<div class="msgs" id="msgs"></div><div class="typing" id="typing"></div>
      <div class="composer"><div id="aibar"></div><div id="replying"></div><div id="emoji"></div>
        <div class="bar"><button class="icon-btn" id="emobtn" title="Emoji">${icon('emoji-smile')}</button><button class="icon-btn" id="attach" title="Attach file">${icon('paperclip')}</button><input type="file" id="file" hidden>
        <textarea id="text" rows="1" placeholder="Write a message…" maxlength="5000"></textarea>
        <button class="icon-btn" id="aiwrite" title="Improve my message with Synora AI">${icon('magic')}</button><button class="icon-btn" id="mic" title="Record voice message">${icon('mic')}</button><button class="icon-btn send" id="send" title="Send">${icon('send-fill')}</button></div></div>`);
    $('#back', root).onclick = () => { $('#chat', root).classList.remove('show-thread'); history.replaceState(null, '', '#/chat'); };
    $('#acall', root)?.addEventListener('click', () => startCallWith(active.id, 'audio'));
    $('#vcall', root)?.addEventListener('click', () => startCallWith(active.id, 'video'));
    $('#srch', root).onclick = searchDialog;
    $('#aibtn', root).onclick = (e) => { e.stopPropagation(); aiMenu(); };
    $('#aiwrite', root).onclick = () => aiRun('rewrite');
    $('#info', root)?.addEventListener('click', groupInfo);
    renderMsgs(true);
    wireComposer();
  }

  function renderMsgs(scrollEnd = false) {
    const box = $('#msgs', root); if (!box) return;
    const near = box.scrollHeight - box.scrollTop - box.clientHeight < 140;
    let prevDay = ''; const parts = [];
    for (const m of msgs) {
      const dk = dayKey(m.created_at);
      if (dk !== prevDay) { parts.push(html`<div class="day">${fmtDay(m.created_at)}</div>`); prevDay = dk; }
      parts.push(messageHtml(m, { group: active.type === 'group', translation: trans.get(m.id) }));
    }
    mount(box, msgs.length ? html`${parts}` : html`<div class="empty">${icon('chat-heart')}<span>Say hello 👋</span></div>`);
    if (scrollEnd || near) box.scrollTop = box.scrollHeight;
    $$('.row', box).forEach((row) => {
      const m = msgs.find((x) => x.id === +row.dataset.mid);
      $$('[data-act]', row).forEach((b) => { b.onclick = () => action(b.dataset.act, m, b); });
      $$('[data-react]', row).forEach((b) => { b.onclick = () => react(m, b.dataset.react); });
    });
  }

  async function react(m, emoji) { try { await post(`/messages/${m.id}/reactions`, { emoji }); await poll(); } catch (e) { toast(errMsg(e), 'error'); } }

  async function action(a, m, btn) {
    if (a === 'reply') { replyTo = m; drawReplying(); $('#text', root).focus(); }
    else if (a === 'translate') { await aiTranslate(m); }
    else if (a === 'edit') { editing = m; $('#text', root).value = m.body; $('#text', root).focus(); drawReplying(); }
    else if (a === 'delete') { if (await confirmDialog('Delete message', 'This message will be removed for everyone.', 'Delete', true)) { try { await del('/messages/' + m.id); await poll(); } catch (e) { toast(errMsg(e), 'error'); } } }
    else if (a === 'react') {
      const mm = modal(html`<h3>React</h3><div class="emoji-panel" style="grid-template-columns:repeat(8,1fr)">${['👍', '❤️', '😂', '😮', '😢', '🙏', '🔥', '🎉'].map((e) => html`<button data-e="${e}">${e}</button>`)}</div>`);
      mm.$$('[data-e]').forEach((b) => { b.onclick = () => { mm.close(); react(m, b.dataset.e); }; });
    } else if (a === 'report') {
      const mm = modal(html`<h3>Report message</h3><div class="field"><label>What is wrong?</label><textarea class="input" id="why" rows="3" maxlength="500" placeholder="Describe the problem"></textarea><div class="err" id="werr"></div></div><div class="actions"><button class="btn-x ghost" data-close>Cancel</button><button class="btn-x danger" id="go">Send report</button></div>`);
      mm.$('#go').onclick = async () => { try { await post('/reports', { reported_user_id: m.sender.id, message_id: m.id, reason: mm.$('#why').value }); mm.close(); toast('Report sent', 'success'); } catch (e) { mm.$('#werr').textContent = e.errors?.reason || errMsg(e); } };
    }
  }

  function drawReplying() {
    const el = $('#replying', root); if (!el) return;
    const t = editing ? html`${icon('pencil')} Editing message` : replyTo ? html`${icon('reply')} Replying to <b>${replyTo.sender.display_name}</b>: ${(replyTo.body || replyTo.type || '').slice(0, 60)}` : null;
    mount(el, t ? html`<div class="replying"><span style="flex:1">${t}</span><button class="icon-btn" id="cancelrep" style="width:28px;height:28px">${icon('x')}</button></div>` : '');
    $('#cancelrep', root)?.addEventListener('click', () => { replyTo = null; if (editing) $('#text', root).value = ''; editing = null; drawReplying(); });
  }

  // ---------- Synora AI inside the chat (private: nothing here is posted to the conversation) ----------
  const trans = new Map();
  const aiErr = (e) => (e.status === 503 || e.status === 502 ? 'Synora AI is not available right now. Please try again in a moment.' : e.status === 429 ? 'Too many AI requests. Please wait a moment.' : errMsg(e));
  async function aiTranslate(m) {
    if (trans.has(m.id)) { trans.delete(m.id); renderMsgs(); return; }
    toast('Translating…');
    try { const r = await post('/ai/assist', { action: 'translate', conversation_id: active.id, message_id: m.id, target_language: state.settings?.target_language }); trans.set(m.id, r.text); renderMsgs(); }
    catch (e) { toast(aiErr(e), 'error'); }
  }
  function aiBar(title, bodyHtml, actions) {
    const bar = $('#aibar', root); if (!bar) return null;
    mount(bar, html`<div class="aibar"><div class="hd">${icon('stars')} ${title}<span class="sp"></span><button class="icon-btn" id="aix" style="width:28px;height:28px">${icon('x')}</button></div>${bodyHtml}<div class="row2" id="aiacts">${actions || ''}</div></div>`);
    $('#aix', root).onclick = () => { bar.innerHTML = ''; };
    return bar;
  }
  async function aiRun(action, extra = {}) {
    const ta = $('#text', root);
    if (action === 'rewrite' && !ta.value.trim()) return toast('Type a message first, then tap the wand to improve it.');
    aiBar('Synora AI', html`<div class="out hint">Thinking…</div>`);
    try {
      const r = await post('/ai/assist', { action, conversation_id: active.id, text: action === 'rewrite' ? ta.value : undefined, ...extra });
      if (action === 'replies') {
        aiBar('Suggested replies', html``, (r.replies || []).map((t, i) => html`<button class="chipbtn" data-r="${i}">${t}</button>`));
        $$('[data-r]', root).forEach((b) => { b.onclick = () => { ta.value = r.replies[+b.dataset.r]; ta.focus(); $('#aibar', root).innerHTML = ''; }; });
      } else if (action === 'rewrite') {
        aiBar('Improved message', html`<div class="out">${r.text}</div>`, html`<button class="btn-x sm" id="aiuse">Use this</button><button class="btn-x ghost sm" id="aino">Keep mine</button>`);
        $('#aiuse', root).onclick = () => { ta.value = r.text; ta.focus(); $('#aibar', root).innerHTML = ''; };
        $('#aino', root).onclick = () => { $('#aibar', root).innerHTML = ''; };
      } else {
        aiBar(action === 'summarize' ? 'Chat summary' : 'Synora AI', html`<div class="out">${r.text}</div>`);
      }
    } catch (e) { aiBar('Synora AI', html`<div class="out err">${aiErr(e)}</div>`); }
  }
  function aiMenu() {
    document.querySelector('.aimenu')?.remove();
    const m = document.createElement('div'); m.className = 'aimenu card glass';
    m.innerHTML = `<button data-ai="summarize"><i class="bi bi-card-text"></i><span><b>Summarize this chat</b><small>Key points of the recent messages</small></span></button>
      <button data-ai="replies"><i class="bi bi-chat-quote"></i><span><b>Suggest replies</b><small>Three quick answers you can edit</small></span></button>
      <div class="ask"><input class="input" id="aiq" placeholder="Ask Synora AI about this chat…" maxlength="500"><button class="btn-x sm" data-ai="ask" style="width:auto">Ask</button></div>`;
    $('#main', root).appendChild(m);
    const close = () => { m.remove(); document.removeEventListener('click', away); };
    const away = (e) => { if (!m.contains(e.target)) close(); };
    setTimeout(() => document.addEventListener('click', away), 0);
    m.querySelectorAll('[data-ai]').forEach((b) => { b.onclick = () => {
      const a = b.dataset.ai; const q = m.querySelector('#aiq').value.trim();
      if (a === 'ask' && !q) return;
      close(); aiRun(a, a === 'ask' ? { text: q } : {});
    }; });
    m.querySelector('#aiq').addEventListener('keydown', (e) => { if (e.key === 'Enter') m.querySelector('[data-ai=ask]').click(); });
  }

  function wireComposer() {
    const ta = $('#text', root);
    const grow = () => { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 140) + 'px'; };
    ta.addEventListener('input', () => { grow(); if (Date.now() - typingSent > 3000 && ta.value.trim()) { typingSent = Date.now(); post(`/conversations/${active.id}/typing`).catch(() => {}); } });
    ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(); } });
    $('#send', root).onclick = send;
    $('#attach', root).onclick = () => $('#file', root).click();
    $('#file', root).onchange = (e) => { const f = e.target.files[0]; e.target.value = ''; if (f) upload(f, false); };
    $('#emobtn', root).onclick = () => {
      const box = $('#emoji', root);
      if (box.innerHTML) { box.innerHTML = ''; return; }
      mount(box, html`<div class="emoji-panel">${EMOJIS.map((e) => html`<button type="button">${e}</button>`)}</div>`);
      $$('.emoji-panel button', box).forEach((b) => { b.onclick = () => { const s = ta.selectionStart ?? ta.value.length; ta.setRangeText(b.textContent, s, ta.selectionEnd ?? s, 'end'); ta.focus(); }; });
    };
    $('#mic', root).onclick = toggleRec;
  }

  async function send() {
    const ta = $('#text', root); const body = ta.value.trim();
    if (!body) return;
    const btn = $('#send', root); btn.disabled = true;
    try {
      if (editing) { const r = await put('/messages/' + editing.id, { body }); const i = msgs.findIndex((m) => m.id === editing.id); if (i >= 0) msgs[i] = r.message; editing = null; }
      else { const r = await post(`/conversations/${active.id}/messages`, { body, reply_to_message_id: replyTo?.id || null }); msgs.push(r.message); lastId = Math.max(lastId, r.message.id); }
      ta.value = ''; ta.style.height = 'auto'; replyTo = null; $('#emoji', root).innerHTML = ''; drawReplying(); renderMsgs(true); loadList();
    } catch (e) { toast(errMsg(e), 'error'); } finally { btn.disabled = false; ta.focus(); }
  }

  async function upload(file, voice) {
    const fd = new FormData(); fd.append('file', file, file.name);
    if (voice) fd.append('voice', '1');
    if (replyTo) fd.append('reply_to_message_id', replyTo.id);
    const max = state.config.upload_max_mb || 20;
    if (file.size > max * 1048576) { toast(`File is larger than ${max} MB`, 'error'); return; }
    toast('Uploading…');
    try { const r = await api('POST', `/conversations/${active.id}/upload`, fd); msgs.push(r.message); lastId = Math.max(lastId, r.message.id); replyTo = null; drawReplying(); renderMsgs(true); loadList(); }
    catch (e) { toast(errMsg(e), 'error'); }
  }

  async function toggleRec() {
    if (recorder) { stopRec(false); return; }
    if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) { toast('Voice recording is not supported in this browser.', 'error'); return; }
    try {
      // Same microphone as calls (Settings > Calls and devices), not just the system default.
      const stream = await navigator.mediaDevices.getUserMedia({ audio: audioConstraints(state.settings) });
      // Level meter: a recording with no sound at all is not sent (wrong or muted microphone).
      let peak = 0; let meterCtx = null; let meterT = null;
      try {
        meterCtx = new (window.AudioContext || window.webkitAudioContext)(); const an = meterCtx.createAnalyser(); an.fftSize = 1024;
        meterCtx.createMediaStreamSource(stream).connect(an); const buf = new Float32Array(an.fftSize);
        meterT = setInterval(() => { an.getFloatTimeDomainData(buf); for (let i = 0; i < buf.length; i++) peak = Math.max(peak, Math.abs(buf[i])); }, 100);
      } catch { peak = 1; }
      const mime = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg'].find((t) => MediaRecorder.isTypeSupported(t)) || '';
      const chunks = []; const started = Date.now();
      const micName = stream.getAudioTracks()[0]?.label || 'default microphone';
      const rec = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined);
      recorder = rec;
      rec.ondataavailable = (e) => e.data.size && chunks.push(e.data);
      // Uses its own reference: stopRec() clears `recorder` before the browser fires onstop.
      rec.onstop = () => {
        stream.getTracks().forEach((t) => t.stop());
        clearInterval(meterT); meterCtx?.close().catch(() => {});
        if (rec._cancel || Date.now() - started < 600 || !chunks.length) return;
        if (peak < 0.01) { toast(`No sound came from the microphone (${micName}). Choose the right microphone in Settings > Calls and devices, or check that it is not muted.`, 'error'); return; }
        const type = (rec.mimeType || 'audio/webm').split(';')[0];
        const ext = type.includes('mp4') ? 'm4a' : type.includes('ogg') ? 'ogg' : 'webm';
        upload(new File([new Blob(chunks, { type })], `voice-${Date.now()}.${ext}`, { type }), true);
      };
      rec.start(1000); $('#mic', root).classList.add('rec'); $('#mic', root).innerHTML = '<i class="bi bi-stop-circle-fill"></i>';
      toast(`Recording with ${micName}… click again to send`);
      recTimer = setTimeout(() => stopRec(false), 120000);
    } catch { toast('Microphone permission is needed for voice messages.', 'error'); }
  }
  function stopRec(cancel) {
    clearTimeout(recTimer);
    if (recorder) { recorder._cancel = cancel; try { recorder.state !== 'inactive' && recorder.stop(); } catch { /* ignore */ } recorder = null; }
    const mic = $('#mic', root); if (mic) { mic.classList.remove('rec'); mic.innerHTML = '<i class="bi bi-mic"></i>'; }
  }

  let readTimer = null;
  function markRead() {
    clearTimeout(readTimer);
    readTimer = setTimeout(() => { if (active && lastId && !document.hidden) post(`/conversations/${active.id}/read`, { last_message_id: lastId }).then(loadList).catch(() => {}); }, 400);
  }

  async function poll() {
    if (!active || polling) return;
    polling = true;
    try {
      const r = await get(`/conversations/${active.id}/messages?after=${lastId}${since ? '&since=' + encodeURIComponent(since) : ''}`);
      since = r.server_time; let dirty = false;
      for (const m of r.messages) if (!msgs.some((x) => x.id === m.id)) { msgs.push(m); lastId = Math.max(lastId, m.id); dirty = true; }
      for (const c of r.changed || []) { const i = msgs.findIndex((x) => x.id === c.id); if (i >= 0 && JSON.stringify({ ...msgs[i], status: 0 }) !== JSON.stringify({ ...c, status: 0 })) { msgs[i] = c; dirty = true; } }
      for (const [id, st] of Object.entries(r.statuses || {})) { const m = msgs.find((x) => x.id === +id); if (m && m.status !== st) { m.status = st; dirty = true; } }
      if (dirty) renderMsgs(false);
      const t = $('#typing', root); if (t) t.textContent = r.typing?.length ? `${r.typing.join(', ')} ${r.typing.length > 1 ? 'are' : 'is'} typing…` : '';
      if (r.messages.some((m) => !m.mine)) { markRead(); loadList(); }
    } catch (e) { if (e.status === 404) { active = null; mount($('#main', root), html`<div class="empty">${icon('exclamation-circle')}<span>This conversation is no longer available.</span></div>`); } }
    finally { polling = false; }
  }

  function searchDialog() {
    const m = modal(html`<h3>Search in this chat</h3><input class="input" id="q" placeholder="Type a word or phrase…" autofocus><div id="res" class="mt-3" style="max-height:50vh;overflow:auto"></div><div class="actions"><button class="btn-x ghost" data-close>Close</button></div>`);
    const run = debounce(async () => {
      const q = m.$('#q').value.trim(); if (q.length < 2) { m.$('#res').innerHTML = ''; return; }
      try {
        const r = (await get(`/search/messages?q=${encodeURIComponent(q)}&conversation_id=${active.id}`)).messages;
        mount(m.$('#res'), r.length ? html`${r.map((x) => html`<div class="list-item"><div class="meta"><div class="s">${x.sender.display_name} · ${fmtDay(x.created_at)} ${fmtTime(x.created_at)}</div><div style="white-space:pre-wrap">${x.body}</div></div></div>`)}` : html`<div class="hint">No messages found.</div>`);
      } catch (e) { toast(errMsg(e), 'error'); }
    }, 350);
    m.$('#q').addEventListener('input', run);
  }

  async function groupInfo() {
    const d = (await get('/conversations/' + active.id)).conversation; active = d;
    const contacts = (await get('/contacts')).contacts.filter((c) => !d.members.some((m) => m.id === c.user.id));
    const m = modal(html`<h3>${d.title}</h3><h6 class="hint">${d.members.length} members</h6>${d.members.map((u) => html`<div class="list-item" style="cursor:default">${avatar(u, 38)}<div class="meta"><div class="t">${u.display_name} ${u.role === 'admin' ? html`<span class="chip">admin</span>` : ''}</div></div></div>`)}
      ${d.my_role === 'admin' && contacts.length ? html`<h6 class="hint mt-3">Add members</h6>${contacts.map((c) => html`<label class="switch"><span>${c.user.display_name}</span><input type="checkbox" value="${c.user.id}"></label>`)}<button class="btn-x sm mt-2" id="add">Add selected</button>` : ''}
      <div class="actions"><button class="btn-x danger" id="leave">Leave group</button><button class="btn-x ghost" data-close>Close</button></div>`);
    m.$('#add')?.addEventListener('click', async () => { const ids = m.$$('input:checked').map((i) => +i.value); if (!ids.length) return; try { await post(`/conversations/${active.id}/members`, { user_ids: ids }); m.close(); toast('Members added', 'success'); await open(active.id); } catch (e) { toast(errMsg(e), 'error'); } });
    m.$('#leave').onclick = async () => { if (await confirmDialog('Leave group', 'You will no longer receive messages from this group.', 'Leave', true)) { await post(`/conversations/${active.id}/leave`); m.close(); go('/chat'); loadList(); } };
  }

  $('#filter', root).addEventListener('input', (e) => { filter = e.target.value; drawList(); });
  $('#newchat', root).onclick = async () => {
    const list = (await get('/contacts')).contacts;
    const m = modal(html`<h3>New chat</h3>${list.length ? list.map((c) => html`<div class="list-item" data-u="${c.user.id}">${avatar(c.user, 40)}<div class="meta"><div class="t">${c.user.display_name}</div><div class="s">@${c.user.username}</div></div></div>`) : html`<div class="empty">${icon('people')}<span>Add contacts first.</span><a class="btn-x sm" href="#/contacts?tab=discover" data-close>Find people</a></div>`}<div class="actions"><button class="btn-x ghost" data-close>Close</button></div>`);
    m.$$('[data-u]').forEach((el) => { el.onclick = async () => { try { const r = await post('/conversations/direct', { user_id: +el.dataset.u }); m.close(); await loadList(); go('/chat/' + r.conversation_id); } catch (e) { toast(errMsg(e), 'error'); } }; });
  };
  $('#newgroup', root).onclick = async () => {
    const list = (await get('/contacts')).contacts;
    const m = modal(html`<h3>New group</h3><div class="field"><label>Group name</label><input class="input" id="title" maxlength="80"><div class="err" id="gerr"></div></div>${list.map((c) => html`<label class="switch"><span>${c.user.display_name}</span><input type="checkbox" value="${c.user.id}"></label>`)}<div class="actions"><button class="btn-x ghost" data-close>Cancel</button><button class="btn-x" id="go">Create</button></div>`);
    m.$('#go').onclick = async () => { try { const r = await post('/conversations/group', { title: m.$('#title').value, member_ids: m.$$('input:checked').map((i) => +i.value) }); m.close(); await loadList(); go('/chat/' + r.conversation_id); } catch (e) { m.$('#gerr').textContent = e.errors?.title || e.errors?.member_ids || errMsg(e); } };
  };

  offs.push(onEvent('conversations-changed', () => { loadList().catch(() => {}); poll(); }));
  const iv = setInterval(() => { if (!document.hidden) poll(); }, 2000);
  await loadList();
  if (params.id) await open(+params.id);
  return () => { clearInterval(iv); clearTimeout(readTimer); stopRec(true); offs.forEach((f) => f()); };
}
