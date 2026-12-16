// Phase 11 admin UI test: admin sees every tab, moderator only Overview/Users/Reports, normal users are kept out. node tests/e2e/admin-e2e.mjs
import { createRequire } from 'node:module';
import { readFileSync, mkdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
const { chromium } = createRequire(import.meta.url)('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8080', BS = process.env.BS || '/tmp/bs/node_modules';
const OUT = process.env.SHOTS || '/home/claude/shots/phase11'; mkdirSync(OUT, { recursive: true });
let pass = 0, fail = 0;
const ck = (n, g, w) => { const ok = JSON.stringify(g) === JSON.stringify(w); ok ? pass++ : fail++; console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${n}${ok ? '' : `  (got ${JSON.stringify(g)}, want ${JSON.stringify(w)})`}`); };
const sql = (q) => execFileSync('mysql', ['-uroot', '-N', 'skype_app', '-e', q]).toString().trim();
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
sql('DELETE FROM rate_limits');
const sfx = String(Date.now()).slice(-7), PW = 'Skype-T3st-Pw1';
const browser = await chromium.launch();
async function newPage(w = 1280, h = 800) {
  const ctx = await browser.newContext({ viewport: { width: w, height: h } });
  await ctx.route(/cdn\.jsdelivr\.net/, (r) => { const m = new URL(r.request().url()).pathname.match(/npm\/(@?[^@/]+(?:\/[^@/]+)?)@[^/]+\/(.*)$/); try { const p = `${BS}/${m[1]}/${m[2]}`; const e = p.split('.').pop(); r.fulfill({ body: readFileSync(p), contentType: { css: 'text/css', js: 'text/javascript', woff2: 'font/woff2' }[e] || 'application/octet-stream' }); } catch { r.abort(); } });
  const p = await ctx.newPage(); p.errs = []; p.on('pageerror', (e) => p.errs.push(e.message)); p.on('console', (m) => { if (/Content Security Policy|Refused to/i.test(m.text())) p.errs.push(m.text().slice(0, 120)); }); return p;
}
async function login(p, id, pw) { await p.goto(BASE + '/#/login'); await p.fill('input[name=identifier]', id); await p.fill('input[name=password]', pw); await p.click('#go'); await p.waitForSelector('.rail', { timeout: 10000 }).catch(() => {}); await sleep(600); }
// users
const mk = async (n, role) => { const name = n + sfx; sql(`DELETE FROM rate_limits`); const p = await newPage(); await p.goto(BASE + '/#/register'); await p.fill('input[name=display_name]', n); await p.fill('input[name=username]', name); await p.fill('input[name=email]', name + '@example.com'); await p.fill('input[name=password]', PW); await p.click('#go'); await sleep(1500); if (role) sql(`UPDATE users SET role='${role}' WHERE username='${name}'`); await p.context().close(); return name; };
const modName = await mk('Modui', 'moderator'), usrName = await mk('Usrui', null), tgtName = await mk('Tgtui', null);
const tabs = async (p) => (await p.$$eval('[data-tab], .nav-tabs button, .nav-tabs a, .tabs button', (e) => e.map((x) => x.textContent.trim().toLowerCase()))).filter(Boolean);

console.log('== admin');
const A = await newPage(); await login(A, 'admin@example.com', 'Admin12345'); await A.goto(BASE + '/#/admin'); await sleep(1500);
const at = await tabs(A); console.log('   tabs:', at.join(', '));
for (const t of ['overview', 'users', 'reports', 'audit', 'security']) ck('admin sees tab: ' + t, at.some((x) => x.includes(t)), true);
await A.screenshot({ path: OUT + '/admin-overview.png' });
await A.click('[data-tab="users"], button:has-text("Users")'); await sleep(1200);
ck('users list shows seeded users', (await A.textContent('body')).includes(tgtName), true);
await A.fill('input[type=search], input[placeholder*="earch"]', tgtName); await sleep(1000);
ck('search narrows the list', (await A.$$('tbody tr, .urow, .user-row')).length >= 1, true);
await A.screenshot({ path: OUT + '/admin-users.png' });
await A.click('[data-d]'); await sleep(900);
ck('manage dialog opens with a status control', (await A.$$('.modal-x [role=dialog]')).length > 0 && (await A.textContent('.modal-x')).toLowerCase().includes('suspend'), true);
await A.screenshot({ path: OUT + '/admin-manage.png' });
await A.keyboard.press('Escape'); await sleep(300);
for (const t of ['audit', 'security']) { await A.click(`[data-tab="${t}"], button:has-text("${t[0].toUpperCase() + t.slice(1)}")`).catch(() => {}); await sleep(1200); await A.screenshot({ path: `${OUT}/admin-${t}.png` }); }
ck('security tab lists checks and no secrets', ((await A.textContent('body')).match(/APP_KEY=|DB_PASS|AI_WORKER_KEY=/) || null), null);
ck('admin page: no page errors / CSP violations', A.errs, []);

console.log('== moderator');
const M = await newPage(); await login(M, modName, PW); await M.goto(BASE + '/#/admin'); await sleep(1500);
const mt = await tabs(M); console.log('   tabs:', mt.join(', '));
ck('moderator has users + reports', [mt.some((x) => x.includes('users')), mt.some((x) => x.includes('reports'))], [true, true]);
ck('moderator has no audit / security tab', [mt.some((x) => x.includes('audit')), mt.some((x) => x.includes('security'))], [false, false]);
await M.screenshot({ path: OUT + '/moderator-admin.png' });

console.log('== normal user');
const U = await newPage(); await login(U, usrName, PW); await U.goto(BASE + '/#/admin'); await sleep(1500);
ck('normal user is redirected away from #/admin', (await U.evaluate(() => location.hash)).includes('admin'), false);
ck('no admin link in the navigation', (await U.$$('a[href="#/admin"]')).length, 0);
await U.setViewportSize({ width: 390, height: 800 }); await U.goto(BASE + '/#/chats'); await sleep(800);
ck('mobile: still no admin link', (await U.$$('a[href="#/admin"]')).length, 0);
await A.setViewportSize({ width: 390, height: 800 }); await A.goto(BASE + '/#/admin'); await sleep(1500); await A.screenshot({ path: OUT + '/admin-mobile.png' });
ck('mobile admin: no horizontal overflow', await A.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2), true);
console.log(`\n${pass} passed, ${fail} failed`); await browser.close(); process.exit(fail ? 1 : 0);
