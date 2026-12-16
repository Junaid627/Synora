import { get } from '../api.js';
import { html, mount, $, $$, avatar, icon, fmtDuration, relTime, toast, errMsg } from '../ui.js';
import { startCallWith } from '../call.js';

const LABEL = { ended: 'Completed', missed: 'Missed', no_answer: 'No answer', declined: 'Declined', declined_by_peer: 'Declined', ringing: 'Ringing', active: 'In progress', failed: 'Failed' };

export async function callsView(root) {
  mount(root, html`<div class="page"><h2>Call history</h2><div class="sub">Your recent audio and video calls.</div><div class="card glass" id="body"><div class="skeleton" style="height:120px"></div></div></div>`);
  const calls = (await get('/calls')).calls;
  mount($('#body', root), calls.length ? html`<div class="scroll-x"><table class="tbl"><thead><tr><th>Contact</th><th>Type</th><th>Result</th><th>Duration</th><th>When</th><th></th></tr></thead><tbody>${calls.map((c) => html`<tr>
    <td><div class="d-flex align-items-center gap-2">${avatar(c.peer || {}, 36)}<b>${c.peer?.display_name || 'Unknown'}</b></div></td>
    <td>${icon(c.direction === 'outgoing' ? 'telephone-outbound' : 'telephone-inbound')} ${c.type}</td>
    <td><span class="chip ${c.status === 'missed' ? 'bad' : c.status === 'ended' ? 'ok' : ''}">${LABEL[c.status] || c.status}</span></td>
    <td>${c.duration_seconds ? fmtDuration(c.duration_seconds) : '—'}</td><td class="hint">${relTime(c.created_at)}</td>
    <td><button class="icon-btn" data-c="${c.conversation_id}" data-t="audio" title="Call back">${icon('telephone')}</button><button class="icon-btn" data-c="${c.conversation_id}" data-t="video" title="Video call">${icon('camera-video')}</button></td></tr>`)}</tbody></table></div>`
    : html`<div class="empty">${icon('telephone')}<span>No calls yet. Start one from a chat or a contact.</span></div>`);
  $$('[data-c]', root).forEach((b) => { b.onclick = () => startCallWith(+b.dataset.c, b.dataset.t).catch((e) => toast(errMsg(e), 'error')); });
}
