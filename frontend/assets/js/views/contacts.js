import { get, post, del } from '../api.js';
import { html, mount, $, $$, avatar, toast, errMsg, lastSeen, debounce, icon, confirmDialog } from '../ui.js';
import { go } from '../router.js';
import { startCallWith } from '../call.js';

export async function startChat(userId) {
  const r = await post('/conversations/direct', { user_id: userId });
  go('/chat/' + r.conversation_id);
}

export async function contactsView(root, { query }) {
  let tab = query.tab || 'contacts';
  let data = { contacts: [], incoming: [], outgoing: [], blocked: [] };
  let results = [];
  mount(root, html`<div class="page"><h2>Contacts</h2><div class="sub">Find people, manage requests and your block list.</div><div class="tabs" id="tabs"></div><div id="body"></div></div>`);

  const load = async () => { data = await get('/contacts'); draw(); };
  const act = (fn) => async (ev) => { try { await fn(ev); await load(); } catch (e) { toast(errMsg(e), 'error'); } };

  function draw() {
    const tabs = [['contacts', 'Contacts', data.contacts.length], ['requests', 'Requests', data.incoming.length], ['discover', 'Find people', 0], ['blocked', 'Blocked', data.blocked.length]];
    mount($('#tabs', root), html`${tabs.map(([k, l, n]) => html`<button class="tab ${tab === k ? 'active' : ''}" data-tab="${k}">${l}${n ? html` <span class="badge-x" style="display:inline-grid">${n}</span>` : ''}</button>`)}`);
    $$('[data-tab]', root).forEach((b) => { b.onclick = () => { tab = b.dataset.tab; draw(); }; });
    const body = $('#body', root);
    if (tab === 'contacts') {
      mount(body, data.contacts.length ? html`<div class="people">${data.contacts.map((c) => html`<div class="pcard">${avatar(c.user, 64)}<div class="nm">${c.user.display_name}</div><div class="un">@${c.user.username}</div><div class="seen ${c.user.presence === 'online' ? 'on' : ''}">${c.user.presence === 'online' ? 'Online now' : lastSeen(c.user)}</div>
        <div class="more"><button class="icon-btn" title="Remove contact" data-rm="${c.contact_id}">${icon('person-dash')}</button><button class="icon-btn" title="Block" data-block="${c.user.id}">${icon('slash-circle')}</button></div>
        <div class="acts2"><button class="pill" data-chat="${c.user.id}">${icon('chat-dots')}Message</button><button class="pill" data-call="audio" data-u="${c.user.id}">${icon('telephone')}Audio</button><button class="pill" data-call="video" data-u="${c.user.id}">${icon('camera-video')}Video</button></div></div>`)}</div>` : html`<div class="empty">${icon('people')}<span>No contacts yet. Use “Find people” to add some.</span></div>`);
    } else if (tab === 'requests') {
      mount(body, html`<div class="section-h">Incoming requests</div>${data.incoming.length ? data.incoming.map((c) => html`<div class="prow">${avatar(c.user, 48)}<div class="meta"><b>${c.user.display_name}</b><div class="hint">@${c.user.username}</div></div><button class="btn-x ok sm" data-acc="${c.contact_id}">Accept</button><button class="btn-x ghost sm" data-rej="${c.contact_id}">Decline</button></div>`) : html`<div class="hint mb-3">No incoming requests.</div>`}
        <div class="section-h">Sent</div>${data.outgoing.length ? data.outgoing.map((c) => html`<div class="prow">${avatar(c.user, 48)}<div class="meta"><b>${c.user.display_name}</b><div class="hint">Waiting for a response</div></div><button class="btn-x ghost sm" data-rm="${c.contact_id}">Cancel</button></div>`) : html`<div class="hint">No pending requests.</div>`}`);
    } else if (tab === 'discover') {
      mount(body, html`<div class="searchbar">${icon('search')}<input class="input" id="q" placeholder="Search by name, username or exact email…" autofocus></div><div id="res"></div>`);
      const run = debounce(async () => {
        const q = $('#q', root).value.trim();
        if (q.length < 2) { mount($('#res', root), html`<div class="hint">Type at least 2 characters.</div>`); return; }
        try { results = (await get('/users/search?q=' + encodeURIComponent(q))).users; } catch (e) { toast(errMsg(e), 'error'); return; }
        mount($('#res', root), results.length ? html`${results.map((u) => html`<div class="prow">${avatar(u, 48)}<div class="meta"><b>${u.display_name}</b><div class="hint">@${u.username}</div></div>
          ${u.relation === 'none' ? html`<button class="btn-x sm" data-add="${u.id}">${icon('person-plus')} Add</button>` : u.relation === 'pending_in' ? html`<button class="btn-x ok sm" data-add="${u.id}">Accept request</button>` : html`<span class="chip">${u.relation.replace('_', ' ')}</span>`}</div>`)}` : html`<div class="empty">${icon('search')}<span>No users found.</span></div>`);
        $$('[data-add]', root).forEach((b) => { b.onclick = async () => { try { await post('/contacts/request', { user_id: +b.dataset.add }); toast('Request sent', 'success'); b.outerHTML = '<span class="chip ok">sent</span>'; await load(); } catch (e) { toast(errMsg(e), 'error'); } }; });
      }, 350);
      $('#q', root).addEventListener('input', run);
    } else {
      mount(body, data.blocked.length ? html`${data.blocked.map((c) => html`<div class="prow">${avatar(c.user, 48)}<div class="meta"><b>${c.user.display_name}</b><div class="hint">Blocked</div></div><button class="btn-x ghost sm" data-unblock="${c.user.id}">Unblock</button></div>`)}` : html`<div class="empty">${icon('slash-circle')}<span>You have not blocked anyone.</span></div>`);
    }
    const on = (sel, fn) => $$(sel, body).forEach((b) => { b.onclick = act(() => fn(b)); });
    on('[data-chat]', (b) => startChat(+b.dataset.chat));
    on('[data-call]', async (b) => { const r = await post('/conversations/direct', { user_id: +b.dataset.u }); await startCallWith(r.conversation_id, b.dataset.call); });
    on('[data-rm]', async (b) => { if (await confirmDialog('Remove', 'Remove this contact or cancel the request?', 'Remove', true)) await del('/contacts/' + b.dataset.rm); });
    on('[data-acc]', (b) => post(`/contacts/${b.dataset.acc}/accept`));
    on('[data-rej]', (b) => post(`/contacts/${b.dataset.rej}/reject`));
    on('[data-block]', async (b) => { if (await confirmDialog('Block user', 'They will not be able to message or call you.', 'Block', true)) await post('/contacts/block', { user_id: +b.dataset.block }); });
    on('[data-unblock]', (b) => post('/contacts/unblock', { user_id: +b.dataset.unblock }));
  }
  await load();
  const t = setInterval(() => { if (!document.hidden && tab !== 'discover') get('/contacts').then((d) => { data = d; draw(); }).catch(() => {}); }, 8000);
  return () => clearInterval(t);
}
