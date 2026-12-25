/**
 * V1-17 — LE robot : un seul nom, le vrai. Jumeau de `backend/app/Crm/Collecte/AgentCollecte.php` : mêmes variables
 * d'environnement, mêmes valeurs par défaut (comparées par `tests/robot-honnete.test.ts`).
 */
const NOMS_EMPRUNTES = /mozilla|chrome|safari|firefox|edge|opera|google|bing/i;

function valeur(env: NodeJS.ProcessEnv, cle: string, forme: RegExp, defaut: string): string {
  const v = env[`COLLECTE_ROBOT_${cle}`] ?? '';
  return forme.test(v) ? v : defaut;
}

function nom(env: NodeJS.ProcessEnv): string {
  const n = valeur(env, 'NOM', /^[a-z][a-z0-9_-]*$/i, 'AxionCRM');
  return NOMS_EMPRUNTES.test(n) ? 'AxionCRM' : n;
}

export function userAgent(env: NodeJS.ProcessEnv = process.env): string {
  const version = valeur(env, 'VERSION', /^\d[\d.]*$/, '1.0');
  const url = valeur(env, 'URL', /^https:\/\/[^\s;()]+$/, 'https://axion-ia.com');
  const contact = valeur(env, 'CONTACT', /^[^\s;()@]+@[^\s;()@]+$/, 'contact@axion-ia.com');
  return `${nom(env)}/${version} (+${url}; ${contact})`;
}

/** Le même nom, en minuscules : cherché dans les groupes « User-agent » de robots.txt. */
export function jetonRobots(env: NodeJS.ProcessEnv = process.env): string {
  return nom(env).toLowerCase();
}
