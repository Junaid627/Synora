import { get, post, del, refreshCsrf } from '../api.js';
import { state } from '../state.js';
import { html, raw, mount, $, $$, toast, errMsg, icon, formatAi, confirmDialog, relTime, isRtlText } from '../ui.js';
import { go } from '../router.js';

const ACTIONS = [['chat', 'Chat', 'chat-dots'], ['translate', 'Translate', 'translate'], ['rewrite', 'Rewrite', 'magic'], ['email', 'Write email', 'envelope'], ['summarize', 'Summarize a chat', 'card-text']];

export async function aiView(root, { params }) {
  let convs = []; let active = null; let msgs = []; let busy = false; let action = 'chat'; let controller = null;
  mount(root, html`<div class="chat" id="chat"><aside class="chat-side"><div class="top"><h5 class="m-0">${icon('stars')} AI Assistant</h5><button class="icon-btn" id="new" title="New chat">${icon('plus-lg')}</button></div><div class="px-3 pb-2" id="status"></div><div class="list" id="list"></div></aside><section class="chat-main" id="main"></section></div>`);

  async function status() {
    try {
      const s = (await get('/ai/status')).status; state.aiStatus = s;
      mount($('#status', root), html`<span class="chip ${s.online && s.model_installed ? 'ok' : 'bad'}">${icon(s.online ? 'circle-fill' : 'x-circle')} ${s.online ? (s.model_installed ? s.model : 'model missing') : 'AI offline'}</span>${s.reason ? html`<div class="hint mt-1">${s.reason}</div>` : ''}`);
    } catch { /* ignore */ }
  }
  async function loadList() {
    convs = (await get('/ai/conversations')).conversations;
    mount($('#list', root), convs.length ? html`${convs.map((c) => html`<div class="list-item ${active?.id === c.id ? 'active' : ''}" data-id="${c.id}">${icon('chat-left-text')}<div class="meta"><div class="t">${c.title}</div><div class="s">${relTime(c.updated_at)}</div></div><button class="icon-btn" data-del="${c.id}" title="Delete chat" style="width:30px;height:30px">${icon('trash')}</button></div>`)}` : html`<div class="empty">${icon('stars')}<span>No chats yet.</span></div>`);
    $$('.list-item', root).forEach((el) => { el.onclick = (e) => { if (e.target.closest('[data-del]')) return; go('/ai/' + el.dataset.id); }; });
    $$('[data-del]', root).forEach((b) => { b.onclick = async () => { if (await confirmDialog('Delete chat', 'This conversation will be deleted permanently.', 'Delete', true)) { await del('/ai/conversations/' + b.dataset.del); if (active?.id === +b.dataset.del) { active = null; go('/ai'); } await loadList(); drawMain(); } }; });
  }

  const bubble = (m) => html`<div class="row ${m.mine ? 'mine' : ''}" style="max-width:min(88%,760px)" data-mid="${m.id ?? ''}"><div class="bubble ai-bubble ${isRtlText(m.body) ? 'rtl' : ''}">${m.mine ? html`<div class="txt">${m.body}</div>` : html`<div>${formatAi(m.body)}</div>`}</div>${m.mine ? '' : html`<div class="acts" style="display:none"></div>`}</div>`;

  function drawMain() {
    const main = $('#main', root);
    if (!active) { mount(main, html`<div class="empty" style="height:100%">${icon('stars')}<h4>Synora AI</h4><span>Ask questions, translate, rewrite messages and write emails — fast cloud AI, always online.</span><button class="btn-x mt-2" id="start">${icon('plus-lg')} New chat</button></div>`); $('#start', root).onclick = newChat; return; }
    mount(main, html`<div class="chat-head"><button class="icon-btn back-btn" id="back">${icon('arrow-left')}</button><div class="meta"><div class="t">${active.title}</div><div class="hint">Powered by Groq cloud AI</div></div></div>
      <div class="msgs" id="msgs"></div>
      <div class="composer"><div class="chips-row" id="acts">${ACTIONS.map(([k, l, i]) => html`<button class="tab ${action === k ? 'active' : ''}" data-a="${k}">${icon(i)} ${l}</button>`)}</div>
      <div id="opts"></div>
      <div class="bar"><textarea id="text" rows="1" placeholder="Message Synora AI…" maxlength="4000"></textarea><button class="icon-btn send" id="send" title="Send">${icon('send-fill')}</button></div></div>`);
    $('#back', root).onclick = () => { $('#chat', root).classList.remove('show-thread'); };
    drawMsgs(); drawOpts();
    $$('[data-a]', root).forEach((b) => { b.onclick = () => { action = b.dataset.a; $$('[data-a]', root).forEach((x) => x.classList.toggle('active', x === b)); drawOpts(); }; });
    const ta = $('#text', root);
    ta.addEventListener('input', () => { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 140) + 'px'; });
    ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(); } });
    $('#send', root).onclick = () => (busy ? controller?.abort() : send());
  }

  async function drawOpts() {
    const o = $('#opts', root); if (!o) return;
    if (action === 'translate') {
      mount(o, html`<div class="d-flex gap-2 align-items-center mb-2 flex-wrap"><span class="hint">From</span><select class="select" id="sl" style="width:auto"><option value="auto">Detect automatically (understands Roman Urdu)</option>${state.config.languages.map((l) => html`<option value="${l.code}">${l.name}</option>`)}</select><span class="hint">into</span><select class="select" id="tl" style="width:auto">${state.config.languages.map((l) => html`<option value="${l.code}" ${l.code === state.settings.target_language ? 'selected' : ''}>${l.name} · ${l.native}</option>`)}</select></div>`);
    } else if (action === 'summarize') {
      const chats = (await get('/conversations')).conversations;
      mount(o, html`<div class="d-flex gap-2 align-items-center mb-2"><span class="hint">Chat to summarize</span><select class="select" id="src" style="width:auto;max-width:60%">${chats.map((c) => html`<option value="${c.id}">${c.title}</option>`)}</select></div>${chats.length ? '' : html`<div class="hint">You have no chats to summarize yet.</div>`}`);
    } else o.innerHTML = '';
  }

  function drawMsgs() {
    const box = $('#msgs', root); if (!box) return;
    mount(box, msgs.length ? html`${msgs.map(bubble)}` : html`<div class="empty">${icon('chat-heart')}<span>Start the conversation. Try “Explain WebRTC in simple words”.</span></div>`);
    box.scrollTop = box.scrollHeight;
    $$('.row', box).forEach((row, i) => {
      const m = msgs[i]; if (m.mine) return;
      const acts = $('.acts', row); acts.style.display = '';
      mount(acts, html`<button title="Copy">${icon('clipboard')}</button>`);
      acts.firstElementChild.onclick = () => navigator.clipboard.writeText(m.body).then(() => toast('Copied', 'success'));
    });
  }

  async function open(id) {
    $('#chat', root).classList.add('show-thread');
    active = convs.find((c) => c.id === id) || { id, title: 'Chat' };
    try { msgs = (await get(`/conversations/${id}/messages?limit=60`)).messages; } catch (e) { toast(errMsg(e), 'error'); msgs = []; }
    drawMain(); loadList();
  }
  async function newChat() { const r = await post('/ai/conversations'); await loadList(); go('/ai/' + r.conversation.id); }

  async function send(retry = false) {
    const ta = $('#text', root);
    const text = retry ? '' : ta.value.trim();
    if (busy || (!retry && !text)) return;
    const body = { conversation_id: active.id, action, text };
    if (retry) body.retry = true;
    if (action === 'translate') { body.target_language = $('#tl', root)?.value; body.source_language = $('#sl', root)?.value || 'auto'; }
    if (action === 'summarize') { body.source_conversation_id = +($('#src', root)?.value || 0); if (!body.source_conversation_id) { toast('Choose a chat to summarize', 'error'); return; } body.text = text || 'Summarize this chat'; }
    busy = true; controller = new AbortController();
    const sendBtn = $('#send', root); sendBtn.innerHTML = '<i class="bi bi-stop-fill"></i>';
    if (!retry) { ta.value = ''; ta.style.height = 'auto'; msgs.push({ mine: true, body: body.text }); }
    const live = { mine: false, body: '' }; msgs.push(live); drawMsgs();
    const liveEl = $$('.row', root).pop().querySelector('.bubble');
    liveEl.innerHTML = '<div class="audio-wave"><i></i><i></i><i></i><i></i><i></i></div>';
    try {
      const token = await refreshCsrf();
      const res = await fetch('api/v1/ai/chat/stream', { method: 'POST', credentials: 'same-origin', signal: controller.signal, headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify(body) });
      if (!res.ok || !res.body) { const j = await res.json().catch(() => ({})); throw new Error(j.error || 'AI request failed'); }
      const reader = res.body.getReader(); const dec = new TextDecoder(); let buf = ''; let failed = null;
      for (;;) {
        const { value, done } = await reader.read(); if (done) break;
        buf += dec.decode(value, { stream: true });
        let i;
        while ((i = buf.indexOf('\n\n')) >= 0) {
          const chunk = buf.slice(0, i).trim(); buf = buf.slice(i + 2);
          if (!chunk.startsWith('data:')) continue;
          const ev = JSON.parse(chunk.slice(5));
          if (ev.type === 'delta') { live.body += ev.text; liveEl.innerHTML = formatAi(live.body).s + '<span class="cursor"></span>'; $('#msgs', root).scrollTop = $('#msgs', root).scrollHeight; }
          else if (ev.type === 'error') failed = ev.error;
          else if (ev.type === 'done') { live.id = ev.message.id; }
        }
      }
      if (failed) throw new Error(failed);
      drawMsgs(); loadList();
    } catch (e) {
      msgs.pop();
      if (e.name === 'AbortError') { toast('Stopped'); if (live.body) msgs.push(live); }
      else {
        drawMsgs();
        const box = $('#msgs', root);
        box.insertAdjacentHTML('beforeend', html`<div class="row" style="max-width:90%"><div class="bubble" style="border-color:var(--bad)"><div class="txt">${icon('exclamation-triangle')} ${errMsg(e)}</div><div class="foot"><button class="btn-x sm" id="retry">${icon('arrow-repeat')} Retry</button></div></div></div>`.s);
        $('#retry', root).onclick = () => { $('#retry', root).closest('.row').remove(); send(true); };
        box.scrollTop = box.scrollHeight;
      }
    } finally { busy = false; controller = null; const b = $('#send', root); if (b) b.innerHTML = '<i class="bi bi-send-fill"></i>'; status(); }
  }

  $('#new', root).onclick = newChat;
  status(); await loadList();
  if (params.id) await open(+params.id); else drawMain();
  return () => controller?.abort();
}
