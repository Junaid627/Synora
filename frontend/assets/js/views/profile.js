import { get, put, api } from '../api.js';
import { state, emit } from '../state.js';
import { html, mount, $, avatar, toast, errMsg, icon } from '../ui.js';

export function profileView(root) {
  const u = state.me;
  const zones = (Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : ['UTC']);
  mount(root, html`<div class="page"><h2>Profile</h2><div class="sub">How other people see you.</div>
    <div class="grid g2"><div class="card glass"><div class="d-flex align-items-center gap-3 mb-3"><div id="av">${avatar(u, 84)}</div><div><button class="btn-x ghost sm" id="pick">${icon('camera')} Change photo</button><input type="file" id="file" accept="image/jpeg,image/png,image/webp,image/gif" hidden><div class="hint mt-1">JPG, PNG, WebP or GIF</div></div></div>
      <form id="f"><div class="field"><label>Display name</label><input class="input" name="display_name" value="${u.display_name}" maxlength="60"><div class="err" data-err="display_name"></div></div>
      <div class="field"><label>About</label><textarea class="input" name="bio" rows="2" maxlength="255">${u.bio}</textarea></div>
      <div class="field"><label>Availability</label><select class="select" name="availability">${[['available', 'Available'], ['away', 'Away'], ['busy', 'Busy — do not disturb'], ['invisible', 'Appear offline']].map(([v, l]) => html`<option value="${v}" ${u.availability === v ? 'selected' : ''}>${l}</option>`)}</select></div>
      <div class="field"><label>Time zone</label><select class="select" name="timezone">${zones.map((z) => html`<option ${z === u.timezone ? 'selected' : ''}>${z}</option>`)}</select></div>
      <button class="btn-x" id="save">Save changes</button></form></div>
    <div class="card glass"><h5>Account</h5><div class="hint mb-2">@${u.username}</div><div class="mb-2">${icon('envelope')} ${u.email} ${u.email_verified ? html`<span class="chip ok">verified</span>` : html`<span class="chip warn">unverified</span>`}</div><div class="hint">Your email is never shown to other users.</div></div></div></div>`);
  $('#pick', root).onclick = () => $('#file', root).click();
  $('#file', root).onchange = async (e) => {
    const f = e.target.files[0]; if (!f) return;
    const fd = new FormData(); fd.append('file', f);
    try { const r = await api('POST', '/profile/avatar', fd); state.me = r.user; mount($('#av', root), avatar(r.user, 84)); emit('me-updated'); toast('Photo updated', 'success'); } catch (er) { toast(errMsg(er), 'error'); }
  };
  $('#f', root).addEventListener('submit', async (ev) => {
    ev.preventDefault(); const f = ev.target;
    try { const r = await put('/profile', Object.fromEntries(new FormData(f))); state.me = r.user; emit('me-updated'); toast('Profile saved', 'success'); }
    catch (e) { $('[data-err=display_name]', root).textContent = e.errors?.display_name || ''; toast(errMsg(e), 'error'); }
  });
}
