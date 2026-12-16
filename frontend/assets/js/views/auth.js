import { post, get, refreshCsrf, setCsrf } from '../api.js';
import { state } from '../state.js';
import { html, mount, $, toast, errMsg } from '../ui.js';
import { go } from '../router.js';

import { getPref, setPref } from '../theme.js';

// The platform is Synora; its built-in AI assistant is called Synora AI.
const logo = html`<div class="brand"><img class="brand-logo" src="assets/img/synora-logo.png" alt="${state.config.app_name || 'Synora'}"></div>`;

function shell(inner) {
  const root = $('#app');
  mount(root, html`<button class="icon-btn auth-theme glass" id="themebtn" type="button" title="Switch light / dark"></button><div class="auth-wrap"><div class="auth-col"><div class="auth-card glass">${logo}${inner}</div>
    <section class="auth-about" aria-label="About Synora"><h2>Synora: calls and chat without language barriers</h2>
    <ul><li><i class="bi bi-camera-video"></i> Free HD video and voice calls</li><li><i class="bi bi-chat-dots"></i> Chats, voice messages and file sharing</li>
    <li><i class="bi bi-translate"></i> Live captions translated into Urdu, Roman Urdu, English, Arabic and Chinese</li><li><i class="bi bi-stars"></i> AI assistant: chat, translate, rewrite, write emails, summarise</li></ul></section></div></div>`);
  const btn = $('#themebtn', root);
  const paint = () => { btn.innerHTML = `<i class="bi bi-${document.documentElement.dataset.theme === 'light' ? 'moon-stars' : 'sun'}"></i>`; };
  btn.onclick = () => { setPref(document.documentElement.dataset.theme === 'light' ? 'dark' : 'light'); paint(); };
  paint();
  return root;
}
function fieldErrors(root, e) {
  root.querySelectorAll('.err').forEach((n) => { n.textContent = ''; });
  Object.entries(e.errors || {}).forEach(([k, v]) => { const n = root.querySelector(`[data-err="${k}"]`); if (n) n.textContent = v; });
}
async function submit(btn, root, fn) {
  btn.disabled = true;
  try { await fn(); } catch (e) { fieldErrors(root, e); const g = root.querySelector('[data-err="_"]'); if (g) g.textContent = Object.keys(e.errors || {}).length ? '' : errMsg(e); } finally { btn.disabled = false; }
}

export function loginView() {
  const root = shell(html`<p class="sub">Free video calls, chat and live Urdu translation. Sign in to continue.</p>
    <form id="f" novalidate>
      <div class="field"><label>Email or username</label><input class="input" name="identifier" autocomplete="username" autofocus><div class="err" data-err="_"></div></div>
      <div class="field"><label>Password</label><input class="input" type="password" name="password" autocomplete="current-password"></div>
      <button class="btn-x w-100" style="width:100%" id="go">Sign in</button>
      <div id="unverified" class="hint mt-3" hidden>Email not verified. <a href="#" id="resend">Resend verification email</a></div>
    </form>
    <div class="d-flex justify-content-between mt-4 hint"><a href="#/forgot">Forgot password?</a>${state.config.registration_open ? html`<a href="#/register">Create account</a>` : ''}</div>`);
  const f = $('#f', root);
  f.addEventListener('submit', (ev) => {
    ev.preventDefault();
    submit($('#go', root), root, async () => {
      try {
        const r = await post('/auth/login', { identifier: f.identifier.value, password: f.password.value });
        setCsrf(r.csrf);
        location.hash = '#/dashboard'; location.reload();
      } catch (e) { if (e.code === 'email_unverified') $('#unverified', root).hidden = false; throw e; }
    });
  });
  $('#resend', root).onclick = async (ev) => {
    ev.preventDefault();
    await post('/auth/resend', { email: f.identifier.value }).catch(() => {});
    toast('If that account needs verification, a new email was sent.', 'success');
  };
}

export function registerView() {
  const root = shell(html`<h1>Create your account</h1><p class="sub">Free, private and AI-powered.</p>
    <form id="f" novalidate>
      <div class="field"><label>Full name</label><input class="input" name="display_name" autocomplete="name"><div class="err" data-err="display_name"></div></div>
      <div class="field"><label>Username</label><input class="input" name="username" autocomplete="username"><div class="err" data-err="username"></div></div>
      <div class="field"><label>Email</label><input class="input" type="email" name="email" autocomplete="email"><div class="err" data-err="email"></div></div>
      <div class="field"><label>Password</label><input class="input" type="password" name="password" autocomplete="new-password"><div class="hint">At least 8 characters with a letter and a number.</div><div class="err" data-err="password"></div></div>
      <div class="err" data-err="_"></div>
      <button class="btn-x" style="width:100%" id="go">Create account</button>
    </form>
    <div class="mt-4 hint">Already registered? <a href="#/login">Sign in</a></div>`);
  const f = $('#f', root);
  f.addEventListener('submit', (ev) => {
    ev.preventDefault();
    submit($('#go', root), root, async () => {
      const r = await post('/auth/register', Object.fromEntries(new FormData(f)));
      if (r.verified) { location.hash = '#/dashboard'; location.reload(); return; }
      mount(root.querySelector('.auth-card'), html`${logo}<h1>Check your email</h1><p class="sub">${r.message}</p><a class="btn-x" href="#/login">Back to sign in</a>`);
    });
  });
}

export function forgotView() {
  const root = shell(html`<h1>Reset your password</h1><p class="sub">We will email you a secure reset link.</p>
    <form id="f"><div class="field"><label>Email</label><input class="input" type="email" name="email" autofocus><div class="err" data-err="_"></div></div>
    <button class="btn-x" style="width:100%" id="go">Send reset link</button></form><div class="mt-4 hint"><a href="#/login">Back to sign in</a></div>`);
  const f = $('#f', root);
  f.addEventListener('submit', (ev) => {
    ev.preventDefault();
    submit($('#go', root), root, async () => { const r = await post('/auth/forgot', { email: f.email.value }); toast(r.message, 'success'); });
  });
}

export function resetView({ query }) {
  const root = shell(html`<h1>Choose a new password</h1><p class="sub">Your other devices will be signed out.</p>
    <form id="f"><div class="field"><label>New password</label><input class="input" type="password" name="password" autocomplete="new-password" autofocus><div class="err" data-err="password"></div></div>
    <div class="err" data-err="_"></div><button class="btn-x" style="width:100%" id="go">Update password</button></form>`);
  const f = $('#f', root);
  f.addEventListener('submit', (ev) => {
    ev.preventDefault();
    submit($('#go', root), root, async () => { await post('/auth/reset', { token: query.token || '', password: f.password.value }); toast('Password updated. Please sign in.', 'success'); go('/login'); });
  });
}

export async function verifyView({ query }) {
  const root = shell(html`<h1>Verifying…</h1><div class="loader-ring mt-3"></div>`);
  try {
    const r = await post('/auth/verify', { token: query.token || '' });
    mount($('.auth-card', root), html`${logo}<h1>Email verified</h1><p class="sub">${r.message}</p><a class="btn-x" href="#/login">Sign in</a>`);
  } catch (e) {
    mount($('.auth-card', root), html`${logo}<h1>Link problem</h1><p class="sub">${errMsg(e)}</p><a class="btn-x" href="#/login">Back to sign in</a>`);
  }
}
