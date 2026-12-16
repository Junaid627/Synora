import { get } from '../api.js';
import { state, on } from '../state.js';
import { html, mount, $, avatar, relTime, icon, fmtDuration } from '../ui.js';
import { go } from '../router.js';

export async function dashboardView(root) {
  mount(root, html`<div class="page"><h2>Hello, ${state.me.display_name.split(' ')[0]} 👋</h2><div class="sub">Here is what is happening in your workspace.</div>
    <div class="grid g4" id="stats">${[1, 2, 3, 4].map(() => html`<div class="card glass"><div class="skeleton" style="height:64px"></div></div>`)}</div>
    <div class="grid g2 mt-3"><div class="card glass"><h5 class="mb-3">Recent chats</h5><div id="recent"></div></div>
    <div class="card glass"><h5 class="mb-3">Recent calls</h5><div id="calls"></div></div></div></div>`);
  const [convs, calls, contacts, ai] = await Promise.all([get('/conversations'), get('/calls'), get('/contacts'), get('/ai/status')]);
  const missed = calls.calls.filter((c) => c.status === 'missed').length;
  const online = contacts.contacts.filter((c) => c.user.presence === 'online').length;
  const stat = (v, l, ic, href) => html`<a class="card glass stat" href="${href}" style="color:inherit;text-decoration:none"><div class="d-flex justify-content-between"><span class="v">${v}</span><span style="font-size:1.5rem;color:var(--accent2)">${icon(ic)}</span></div><span class="l">${l}</span></a>`;
  mount($('#stats', root), html`${stat(state.sync.unread_messages || 0, 'Unread messages', 'chat-dots', '#/chat')}${stat(online + ' / ' + contacts.contacts.length, 'Contacts online', 'people', '#/contacts')}${stat(missed, 'Missed calls', 'telephone-x', '#/calls')}${stat(contacts.incoming.length, 'Contact requests', 'person-plus', '#/contacts')}`);
  const recent = convs.conversations.slice(0, 5);
  mount($('#recent', root), recent.length ? html`${recent.map((c) => html`<div class="list-item" data-id="${c.id}">${avatar(c.peer || { display_name: c.title }, 40)}<div class="meta"><div class="t">${c.title}</div><div class="s">${c.last_message ? (c.last_message.deleted ? 'Message deleted' : c.last_message.body || c.last_message.type) : 'No messages yet'}</div></div>${c.unread ? html`<span class="badge-x">${c.unread}</span>` : ''}</div>`)}` : html`<div class="empty">${icon('chat-square-text')}<span>No chats yet. Add a contact to start.</span></div>`);
  root.querySelectorAll('#recent .list-item').forEach((el) => { el.onclick = () => go('/chat/' + el.dataset.id); });
  const rc = calls.calls.slice(0, 5);
  mount($('#calls', root), rc.length ? html`${rc.map((c) => html`<div class="list-item">${avatar(c.peer || {}, 40)}<div class="meta"><div class="t">${c.peer?.display_name}</div><div class="s">${icon(c.direction === 'outgoing' ? 'telephone-outbound' : 'telephone-inbound')} ${c.type} · ${c.status.replace('_', ' ')}${c.duration_seconds ? ' · ' + fmtDuration(c.duration_seconds) : ''}</div></div><span class="hint">${relTime(c.created_at)}</span></div>`)}` : html`<div class="empty">${icon('telephone')}<span>No calls yet.</span></div>`);
  const a = ai.status;
  $('.sub', root).insertAdjacentHTML('afterend', html`<div class="mb-3 status-line"><span class="chip ${a.online ? 'ok' : 'bad'}">${icon('stars')} AI assistant ${a.online ? 'online' : 'offline'}</span><span class="chip ${a.live_translation ? 'ok' : 'warn'}">${icon('translate')} Live translation ${a.live_translation ? 'available' : 'unavailable'}</span></div>`.s);
  return on('sync', () => {});
}
