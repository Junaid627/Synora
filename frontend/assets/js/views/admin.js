import { get, post, put } from '../api.js';
import { html, mount, $, $$, toast, errMsg, icon, relTime, confirmDialog, debounce, modal, fmtDay, fmtTime } from '../ui.js';
import { state } from '../state.js';

function chart(canvas, series, color) {
  const dpr = window.devicePixelRatio || 1; const w = canvas.clientWidth; const h = canvas.clientHeight;
  canvas.width = w * dpr; canvas.height = h * dpr;
  const g = canvas.getContext('2d'); if (!g) return; g.scale(dpr, dpr); g.clearRect(0, 0, w, h);
  const max = Math.max(3, ...series.map((p) => p.count)); const pad = 26; const bw = (w - pad * 2) / series.length;
  g.font = '11px system-ui'; g.fillStyle = '#8b90ab'; g.textAlign = 'center';
  series.forEach((p, i) => {
    const bh = ((h - 52) * p.count) / max; const x = pad + i * bw + bw * 0.18; const y = h - 26 - bh;
    const grad = g.createLinearGradient(0, y, 0, y + bh); grad.addColorStop(0, color); grad.addColorStop(1, 'rgba(124,92,255,.15)');
    g.fillStyle = grad; g.beginPath(); if (g.roundRect) g.roundRect(x, y, bw * 0.64, Math.max(bh, 2), 6); else g.rect(x, y, bw * 0.64, Math.max(bh, 2)); g.fill();
    g.fillStyle = '#e9ebf8'; g.fillText(p.count, x + bw * 0.32, y - 6);
    g.fillStyle = '#8b90ab'; g.fillText(p.date.slice(5), x + bw * 0.32, h - 8);
  });
}

const ROLE_LABEL = { user: 'User', moderator: 'Moderator', admin: 'Administrator' };
const pager = (page, pages, attr) => (pages > 1 ? html`<div class="d-flex gap-2 align-items-center mt-3"><button class="btn-x ghost sm" ${attr}="${page - 1}" ${page <= 1 ? 'disabled' : ''}>${icon('chevron-left')} Previous</button><span class="hint">Page ${page} of ${pages}</span><button class="btn-x ghost sm" ${attr}="${page + 1}" ${page >= pages ? 'disabled' : ''}>Next ${icon('chevron-right')}</button></div>` : '');

export async function adminView(root, { query }) {
  const isAdmin = state.me.role === 'admin';
  const TABS = [['overview', 'Overview'], ['users', 'Users'], ['reports', 'Reports'], ...(isAdmin ? [['settings', 'Settings'], ['audit', 'Audit log'], ['security', 'Security']] : [])];
  let tab = TABS.some(([k]) => k === query.tab) ? query.tab : 'overview';
  const draw = () => {
    mount(root, html`<div class="page"><h2>${isAdmin ? 'Admin panel' : 'Moderation'}</h2><div class="sub">${isAdmin ? 'Platform health, users, moderation, security and settings.' : 'Users and reports. You are signed in as a moderator.'}</div><div class="tabs">${TABS.map(([k, l]) => html`<button class="tab ${tab === k ? 'active' : ''}" data-tab="${k}">${l}</button>`)}</div><div id="body"></div></div>`);
    $$('[data-tab]', root).forEach((b) => { b.onclick = () => { tab = b.dataset.tab; draw(); }; });
    ({ overview, users, reports, settings, audit, security })[tab]($('#body', root)).catch((e) => toast(errMsg(e), 'error'));
  };

  async function overview(body) {
    const d = await get('/admin/stats'); const t = d.totals;
    const stat = (v, l, i) => html`<div class="card glass stat"><div class="d-flex justify-content-between"><span class="v">${v}</span><span style="color:var(--accent2);font-size:1.4rem">${icon(i)}</span></div><span class="l">${l}</span></div>`;
    mount(body, html`<div class="grid g4">${stat(t.users, 'Registered users', 'people')}${stat(t.online_users, 'Online now', 'broadcast')}${stat(t.active_24h, 'Active (24 h)', 'activity')}${stat(t.messages, 'Messages', 'chat-dots')}${stat(t.calls, 'Total calls', 'telephone')}${stat(t.calls_active, 'Calls in progress', 'record-circle')}${stat(t.reports_open, 'Open reports', 'flag')}${stat(t.ai_jobs_24h, 'AI requests (24 h)', 'stars')}</div>
      <div class="grid g2 mt-3"><div class="card glass"><h6>New users · 7 days</h6><canvas class="chart" id="c1"></canvas></div><div class="card glass"><h6>Messages · 7 days</h6><canvas class="chart" id="c2"></canvas></div><div class="card glass"><h6>Calls · 7 days</h6><canvas class="chart" id="c3"></canvas></div>
      <div class="card glass"><h6>AI services</h6><div class="status-line mt-2"><span class="chip ${d.ai.online ? 'ok' : 'bad'}">${icon('stars')} ${d.ai.via === 'cloud' ? 'Groq cloud AI' : 'Ollama'} ${d.ai.online ? 'online' : 'offline'}</span><span class="chip ${d.ai.worker.online ? 'ok' : d.ai.via === 'worker' ? 'bad' : ''}">${icon('pc-display')} AI worker ${d.ai.worker.online ? 'online · v' + d.ai.worker.version : d.ai.via === 'worker' ? 'offline' : d.ai.via === 'cloud' ? 'not needed (cloud)' : 'not used (direct Ollama)'}</span><span class="chip ${d.ai.model_installed ? 'ok' : 'warn'}">${d.ai.model}</span><span class="chip ${d.ai.live_translation ? 'ok' : 'warn'}">${icon('translate')} Live translation ${d.ai.live_translation ? 'online' : 'unavailable'}</span></div>${d.ai.reason ? html`<div class="hint mt-2">${d.ai.reason}</div>` : ''}</div></div>`);
    chart($('#c1', root), d.series.users, '#7c5cff'); chart($('#c2', root), d.series.messages, '#2dd4ff'); chart($('#c3', root), d.series.calls, '#e7c98a');
  }

  async function users(body) {
    let page = 1;
    mount(body, html`<div class="d-flex gap-2 flex-wrap mb-3"><input class="input" id="q" placeholder="Search name, username or e-mail…" style="max-width:340px"><select class="select" id="fs" style="width:auto"><option value="">All statuses</option><option value="active">Active</option><option value="suspended">Suspended</option></select><select class="select" id="fr" style="width:auto"><option value="">All roles</option><option value="user">Users</option><option value="moderator">Moderators</option><option value="admin">Administrators</option></select></div><div class="card glass scroll-x" id="tbl"></div><div id="pg"></div>`);
    const load = async () => {
      const qs = new URLSearchParams({ q: $('#q', root).value, status: $('#fs', root).value, role: $('#fr', root).value, page });
      const d = await get('/admin/users?' + qs);
      mount($('#tbl', root), d.users.length ? html`<table class="tbl"><thead><tr><th>User</th><th>E-mail</th><th>Role</th><th>Status</th><th>Reports</th><th>Last seen</th><th></th></tr></thead><tbody>${d.users.map((u) => html`<tr><td><b>${u.display_name}</b><div class="hint">@${u.username}</div></td><td>${u.email}${u.verified ? '' : html` <span class="chip warn">unverified</span>`}</td><td><span class="chip ${u.role === 'admin' ? 'ok' : ''}">${ROLE_LABEL[u.role]}</span></td><td><span class="chip ${u.status === 'active' ? 'ok' : 'bad'}">${u.status}</span></td><td>${u.reports_against || '—'}</td><td class="hint">${u.last_seen_at ? relTime(u.last_seen_at) : 'never'}</td><td><button class="btn-x ghost sm" data-d="${u.id}">Manage</button></td></tr>`)}</tbody></table>` : html`<div class="empty" style="padding:2rem">${icon('people')}<span>No users match.</span></div>`);
      mount($('#pg', root), pager(d.page, d.pages, 'data-pg'));
      $$('[data-pg]', root).forEach((b) => { b.onclick = () => { page = +b.dataset.pg; load(); }; });
      $$('[data-d]', root).forEach((b) => { b.onclick = () => manage(+b.dataset.d, load); });
    };
    const reset = debounce(() => { page = 1; load(); }, 300);
    ['#q', '#fs', '#fr'].forEach((sel) => { $(sel, root).addEventListener(sel === '#q' ? 'input' : 'change', reset); });
    await load();
  }

  async function manage(id, reload) {
    const u = (await get('/admin/users/' + id)).user;
    const self = u.id === state.me.id;
    const canActOn = !self && (u.role === 'user' || (isAdmin && u.role === 'moderator'));
    const m = modal(html`<h3>${u.display_name} <span class="hint">@${u.username}</span></h3>
      <div class="hint mb-2">${u.email} · joined ${fmtDay(u.created_at)} · ${u.verified ? 'verified' : 'not verified'}</div>
      <div class="d-flex gap-2 flex-wrap mb-3"><span class="chip ${u.status === 'active' ? 'ok' : 'bad'}">${u.status}</span><span class="chip">${ROLE_LABEL[u.role]}</span><span class="chip">${u.sessions} signed-in device(s)</span><span class="chip">${u.messages} messages</span><span class="chip ${u.reports_against ? 'warn' : ''}">${u.reports_against} report(s) against</span><span class="chip">${u.reports_filed} report(s) filed</span></div>
      ${u.status === 'suspended' ? html`<div class="card glass mb-3"><b>Suspended</b>${u.suspended_reason ? html`<div class="hint">Reason: ${u.suspended_reason}</div>` : ''}</div>` : ''}
      <div class="hint mb-2">Last login: ${u.last_login_at ? fmtDay(u.last_login_at) + ' ' + fmtTime(u.last_login_at) : 'never'}${u.last_login_ip ? ' · ' + u.last_login_ip : ''}</div>
      ${u.recent_reports.length ? html`<h6 class="hint mt-3">RECENT REPORTS</h6>${u.recent_reports.map((r) => html`<div class="hint">#${r.id} · ${r.status} · ${r.reason.slice(0, 90)}</div>`)}` : ''}
      ${u.recent_activity.length ? html`<h6 class="hint mt-3">RECENT ACTIVITY</h6><div class="hint">${u.recent_activity.map((a) => a.action).join(' · ')}</div>` : ''}
      ${canActOn ? html`<div class="field mt-3"><label>${u.status === 'active' ? 'Reason for suspension (shown to the user)' : 'Note'}</label><input class="input" id="why" maxlength="255" placeholder="Optional"></div>` : ''}
      ${isAdmin && !self ? html`<div class="field"><label>Role</label><select class="select" id="role">${['user', 'moderator', 'admin'].map((r) => html`<option value="${r}" ${u.role === r ? 'selected' : ''}>${ROLE_LABEL[r]}</option>`)}</select></div>` : ''}
      <div class="actions d-flex gap-2 flex-wrap mt-3">${canActOn ? (u.status === 'active' ? html`<button class="btn-x danger sm" id="susp">Suspend</button>` : html`<button class="btn-x ok sm" id="act">Re-activate</button>`) : ''}${isAdmin ? html`<button class="btn-x ghost sm" id="so">Sign out everywhere</button>${u.verified ? '' : html`<button class="btn-x ghost sm" id="vf">Mark e-mail verified</button>`}${self ? '' : html`<button class="btn-x ghost sm" id="svrole">Save role</button>`}` : ''}<button class="btn-x ghost sm" data-close>Close</button></div>`);
    const run = (fn, ok) => async () => { try { await fn(); toast(ok, 'success'); m.close(); reload(); } catch (e) { toast(errMsg(e), 'error'); } };
    m.$('#susp')?.addEventListener('click', run(() => post(`/admin/users/${id}/status`, { status: 'suspended', reason: m.$('#why').value }), 'User suspended'));
    m.$('#act')?.addEventListener('click', run(() => post(`/admin/users/${id}/status`, { status: 'active' }), 'User re-activated'));
    m.$('#so')?.addEventListener('click', run(() => post(`/admin/users/${id}/signout`), 'Signed out of all devices'));
    m.$('#vf')?.addEventListener('click', run(() => post(`/admin/users/${id}/verify`), 'E-mail marked verified'));
    m.$('#svrole')?.addEventListener('click', run(() => post(`/admin/users/${id}/role`, { role: m.$('#role').value }), 'Role saved'));
  }

  async function reports(body) {
    let page = 1; let status = 'open';
    const load = async () => {
      const d = await get(`/admin/reports?status=${status}&page=${page}`);
      mount(body, html`<div class="d-flex gap-2 flex-wrap mb-3">${[['open', 'Open'], ['reviewed', 'Reviewed'], ['dismissed', 'Dismissed'], ['', 'All']].map(([k, l]) => html`<button class="tab ${status === k ? 'active' : ''}" data-st="${k}">${l}</button>`)}</div>
        ${d.reports.length ? html`<div class="card glass scroll-x"><table class="tbl"><thead><tr><th>Reported</th><th>By</th><th>Reason / evidence</th><th>Status</th><th></th></tr></thead><tbody>${d.reports.map((r) => html`<tr><td><b>@${r.reported}</b>${r.reported_status === 'suspended' ? html` <span class="chip bad">suspended</span>` : ''}<div class="hint">${r.total_against} report(s) in total</div></td><td>@${r.reporter}<div class="hint">${relTime(r.created_at)}</div></td><td>${r.reason}${r.message ? html`<div class="hint">“${r.message.slice(0, 160)}”</div>` : ''}${r.resolution_note ? html`<div class="hint">Note: ${r.resolution_note}${r.reviewer ? ' (@' + r.reviewer + ')' : ''}</div>` : ''}</td><td><span class="chip ${r.status === 'open' ? 'warn' : 'ok'}">${r.status}</span></td><td class="text-nowrap">${r.status === 'open' ? html`<button class="btn-x ghost sm" data-r="${r.id}">Review…</button>` : html`<button class="btn-x ghost sm" data-reopen="${r.id}">Re-open</button>`}</td></tr>`)}</tbody></table></div>${pager(d.page, d.pages, 'data-pg')}` : html`<div class="empty">${icon('shield-check')}<span>No ${status || ''} reports.</span></div>`}`);
      $$('[data-st]', body).forEach((b) => { b.onclick = () => { status = b.dataset.st; page = 1; load(); }; });
      $$('[data-pg]', body).forEach((b) => { b.onclick = () => { page = +b.dataset.pg; load(); }; });
      $$('[data-reopen]', body).forEach((b) => { b.onclick = async () => { await post('/admin/reports/' + b.dataset.reopen, { status: 'open' }).catch((e) => toast(errMsg(e), 'error')); load(); }; });
      $$('[data-r]', body).forEach((b) => { b.onclick = () => { const r = d.reports.find((x) => x.id === +b.dataset.r); decide(r, load); }; });
    };
    await load();
  }

  function decide(r, reload) {
    const canBan = r.reported_status === 'active' && (r.reported_role === 'user' || (isAdmin && r.reported_role === 'moderator'));
    const m = modal(html`<h3>Report #${r.id}</h3><div class="hint mb-2">@${r.reporter} reported @${r.reported}</div><div class="card glass mb-3">${r.reason}${r.message ? html`<div class="hint mt-1">Message: “${r.message}”</div>` : ''}</div>
      <div class="field"><label>Note (kept in the record)</label><textarea class="input" id="note" rows="2" maxlength="500"></textarea></div>
      ${canBan ? html`<label class="switch"><span><b>Also suspend @${r.reported}</b><div class="hint">They are signed out immediately. The note is shown as the reason.</div></span><input type="checkbox" id="ban"></label>` : ''}
      <div class="actions d-flex gap-2 mt-3"><button class="btn-x sm" id="rv">Mark as reviewed</button><button class="btn-x ghost sm" id="dm">Dismiss</button><button class="btn-x ghost sm" data-close>Cancel</button></div>`);
    const go2 = (st) => async () => {
      try {
        if (m.$('#ban')?.checked) await post(`/admin/users/${r.reported_user_id}/status`, { status: 'suspended', reason: m.$('#note').value || 'Violation of the rules' });
        await post('/admin/reports/' + r.id, { status: st, note: m.$('#note').value });
        toast('Report updated', 'success'); m.close(); reload();
      } catch (e) { toast(errMsg(e), 'error'); }
    };
    m.$('#rv').onclick = go2('reviewed'); m.$('#dm').onclick = go2('dismissed');
  }

  async function settings(body) {
    const s = (await get('/admin/settings')).settings;
    let ai = null; try { ai = (await get('/ai/status')).status; } catch { /* status is informational */ }
    const vc = ai?.voice_engine ? html`<span class="chip ok">${ai.voices.length} working voice${ai.voices.length === 1 ? '' : 's'}: ${[...new Set(ai.voices.map((v) => v.lang))].join(', ')}${ai.voices.some((v) => v.neural) ? ' (neural voice installed)' : ' (basic voices only)'}</span>` : html`<span class="chip warn">No working voice engine reported by the AI worker</span>`;
    mount(body, html`<div class="card glass" style="max-width:760px"><div class="field"><label>Site name</label><input class="input" id="site_name" value="${s.site_name}"></div>
      <label class="switch"><span><b>Open registration</b><div class="hint">Allow new people to create accounts.</div></span><input type="checkbox" id="registration_open" ${s.registration_open ? 'checked' : ''}></label>
      <label class="switch"><span><b>AI features</b><div class="hint">Assistant and live translation.</div></span><input type="checkbox" id="ai_enabled" ${s.ai_enabled ? 'checked' : ''}></label>
      <label class="switch"><span><b>Translated AI voice in calls</b><div class="hint">OFF by default. Turn it on only after you heard the voices in Settings → Live translation (Preview and the microphone test) and tried a real call between two devices. Live captions never need this switch.</div><div class="mt-1">${vc}</div></span><input type="checkbox" id="voice_enabled" ${s['ai.voice_enabled'] ? 'checked' : ''}></label>
      <div class="field mt-3"><label>Assistant model (empty = .env default)</label><input class="input" id="ai_chat_model" value="${s['ai.chat_model']}" placeholder="qwen3:latest"></div>
      <div class="field"><label>Languages (JSON)</label><textarea class="input" id="langs" rows="5" style="font-family:monospace;font-size:.82rem">${JSON.stringify(JSON.parse(s['ai.languages']), null, 1)}</textarea></div>
      <div class="field"><label>AI voices (JSON: id, name, language, gender)</label><textarea class="input" id="voices" rows="4" style="font-family:monospace;font-size:.82rem">${JSON.stringify(JSON.parse(s['ai.voices']), null, 1)}</textarea></div>
      <button class="btn-x" id="save">Save settings</button></div>`);
    $('#save', root).onclick = async () => {
      try {
        await put('/admin/settings', { site_name: $('#site_name', root).value, registration_open: $('#registration_open', root).checked, ai_enabled: $('#ai_enabled', root).checked, 'ai.voice_enabled': $('#voice_enabled', root).checked, 'ai.chat_model': $('#ai_chat_model', root).value, 'ai.languages': $('#langs', root).value, 'ai.voices': $('#voices', root).value });
        toast('Settings saved', 'success');
      } catch (e) { toast(e.errors?.['ai.languages'] || e.errors?.['ai.voices'] || errMsg(e), 'error'); }
    };
  }

  async function audit(body) {
    let page = 1;
    mount(body, html`<div class="d-flex gap-2 flex-wrap mb-3 align-items-center"><input class="input" id="fa" placeholder="Action (e.g. login, user_suspended)" style="max-width:260px"><input class="input" id="fu" placeholder="Username" style="max-width:200px"><a class="btn-x ghost sm" id="exp" href="#">${icon('download')} Export CSV</a></div><div class="card glass scroll-x" id="tbl"></div><div id="pg"></div>`);
    const qs = () => new URLSearchParams({ action: $('#fa', root).value, user: $('#fu', root).value, page });
    const load = async () => {
      const d = await get('/admin/audit?' + qs());
      mount($('#tbl', root), html`<table class="tbl"><thead><tr><th>When</th><th>User</th><th>Action</th><th>Details</th><th>IP</th></tr></thead><tbody>${d.logs.map((l) => html`<tr><td class="hint">${relTime(l.created_at)}</td><td>${l.user ? '@' + l.user : '—'}</td><td>${l.action}</td><td class="hint">${l.entity ? l.entity + (l.entity_id ? ' #' + l.entity_id : '') : ''}${l.details ? ' ' + JSON.stringify(l.details).slice(0, 90) : ''}</td><td class="hint">${l.ip}</td></tr>`)}</tbody></table>`);
      mount($('#pg', root), pager(d.page, d.pages, 'data-pg'));
      $$('[data-pg]', root).forEach((b) => { b.onclick = () => { page = +b.dataset.pg; load(); }; });
    };
    const reset = debounce(() => { page = 1; load(); }, 300);
    $('#fa', root).addEventListener('input', reset); $('#fu', root).addEventListener('input', reset);
    $('#exp', root).onclick = (e) => { e.currentTarget.href = 'api/v1/admin/audit/export?' + new URLSearchParams({ action: $('#fa', root).value, user: $('#fu', root).value }); };
    await load();
  }

  async function security(body) {
    const d = await get('/admin/security');
    const label = { ok: 'OK', warn: 'Check', fail: 'Fix now', info: 'Note' };
    const cls = { ok: 'ok', warn: 'warn', fail: 'bad', info: '' };
    mount(body, html`<div class="d-flex gap-2 flex-wrap mb-3"><span class="chip bad">${d.summary.fail} to fix</span><span class="chip warn">${d.summary.warn} to check</span><span class="chip ok">${d.summary.ok} OK</span><span class="chip">${d.summary.info} notes</span><button class="btn-x ghost sm" id="rerun">${icon('arrow-repeat')} Run again</button></div>
      <div class="card glass">${d.checks.map((c) => html`<div class="sess"><span class="chip ${cls[c.status]}" style="min-width:74px;justify-content:center">${label[c.status]}</span><div class="meta"><b>${c.title}</b><div class="hint" style="white-space:normal">${c.detail}</div></div></div>`)}</div>
      <div class="hint mt-2">This page checks your installation. It never shows passwords or keys.</div>`);
    $('#rerun', root).onclick = () => security(body).catch((e) => toast(errMsg(e), 'error'));
  }
  draw();
}
