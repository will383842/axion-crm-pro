// Outils de navigation : vrai navigateur, vraie application, aucune réponse simulée.
const { chromium } = require('playwright'); const fs = require('fs'); const crypto = require('crypto');
const D = '/srv/recette/banc/donnees/'; const URL_APP = 'http://127.0.0.1:5180';
const decalage = () => parseInt(fs.readFileSync('/srv/recette/banc/horloge', 'utf8'), 10) * 1000;
const maintenant = () => Date.now() + decalage();
function totp(secret) { const al = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let b = ''; for (const c of secret) b += al.indexOf(c).toString(2).padStart(5, '0');
  const k = Buffer.from(b.match(/.{8}/g).map((x) => parseInt(x, 2))); const t = Buffer.alloc(8); t.writeBigUInt64BE(BigInt(Math.floor(maintenant() / 30000)));
  const h = crypto.createHmac('sha1', k).update(t).digest(); const o = h[19] & 15; return String((h.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0'); }
const comptes = JSON.parse(fs.readFileSync(D + 'comptes.json')); const code2fa = (c) => totp(comptes[c].secret);
let nav; const lancer = async () => (nav ??= await chromium.launch());
const journal = [];
async function ouvrir(compte, largeur = 1440) {
  await lancer(); const f = D + `session-${compte}.json`; const mobile = largeur < 500;
  const ctx = await nav.newContext({ baseURL: URL_APP, locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: { width: largeur, height: mobile ? 844 : 950 }, hasTouch: mobile, ignoreHTTPSErrors: true, acceptDownloads: true, storageState: compte && fs.existsSync(f) ? f : undefined });
  await ctx.addInitScript((d) => { const R = Date; const N = function (...a) { if (!new.target) return new R(R.now() + d).toString(); return a.length ? new R(...a) : new R(R.now() + d); }; N.prototype = R.prototype; N.now = () => R.now() + d; N.UTC = R.UTC; N.parse = R.parse; Object.setPrototypeOf(N, R); globalThis.Date = N; }, decalage());
  const p = await ctx.newPage(); p.setDefaultTimeout(12000);
  p.on('response', (r) => { if (r.status() >= 400 && r.url().includes('/api/')) journal.push(`${compte} ${r.status()} ${r.request().method()} ${r.url().replace(URL_APP, '')}`); });
  p.on('dialog', (d) => { console.log('CONFIRMATION NAVIGATEUR :', d.message()); d.accept(); });
  p.on('pageerror', (e) => journal.push(`${compte} EXCEPTION ${e.message}`));
  if (compte) { await p.goto('/'); await p.waitForLoadState('networkidle').catch(() => {});
    if (/login|2fa/.test(p.url())) { await p.goto('/login'); await p.getByRole('textbox', { name: 'Adresse e-mail' }).fill(comptes[compte].email); await p.getByRole('textbox', { name: 'Mot de passe' }).fill(process.env.BANC_MDP); await p.getByRole('button', { name: 'Se connecter' }).click(); await p.waitForURL((u) => !/\/login/.test(u.pathname)).catch(() => {});
      if (/2fa/.test(p.url())) { await p.waitForTimeout(500); await p.locator('main input, form input').first().fill(code2fa(compte)); await p.waitForTimeout(400); const b = p.getByRole('button', { name: /vérifier|valider|continuer/i }); if (await b.count() && /2fa/.test(p.url())) await b.first().click().catch(() => {}); await p.waitForURL((u) => !/2fa/.test(u.pathname)); }
      await p.waitForLoadState('networkidle').catch(() => {}); await ctx.storageState({ path: f }); } }
  return p; }
const aller = async (p, u) => { await p.goto(u); await p.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {}); await p.waitForTimeout(250); };
const texte = async (p, max = 3500) => (await p.locator('main').first().innerText().catch(() => p.locator('body').innerText())).replace(/\n{2,}/g, '\n').slice(0, max);
const photo = (p, n) => p.screenshot({ path: `/srv/recette/banc/photos/${n}.png`, fullPage: true });
const lignes = (n) => fs.existsSync(D + n) ? fs.readFileSync(D + n, 'utf8').trim().split('\n').filter(Boolean).map(JSON.parse) : [];
const dernierCode = async (dep) => { for (let i = 0; i < 40; i++) { const l = lignes('courriels.jsonl').slice(dep); if (l.length) { const m = l.at(-1).texte.match(/\b(\d{6,8})\b/); if (m) return m[1]; } await new Promise((r) => setTimeout(r, 250)); } throw new Error('aucun code reçu'); };
const fin = async () => { if (journal.length) console.log('--- journal\n' + [...new Set(journal)].join('\n')); await nav?.close(); };
module.exports = { ouvrir, aller, texte, photo, lignes, dernierCode, code2fa, fin, journal, maintenant, D };
