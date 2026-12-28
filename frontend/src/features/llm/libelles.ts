/** Les mots des écrans « Moteurs d’IA », « Serveurs relais » et « Rotation des accès » : jamais un code du serveur seul. */
const FOURNISSEURS: Record<string, string> = { anthropic: 'Anthropic', openai: 'OpenAI', mistral: 'Mistral', groq: 'Groq', together: 'Together' };

/** Les usages créés par `LlmUseCasesSeeder`. */
const USAGES: Record<string, { nom: string; description: string }> = {
  classify_company_axion: { nom: 'Classer une entreprise', description: 'Dit quelle offre convient à l’entreprise et où elle en est avec l’IA.' },
  sector_classification: { nom: 'Trouver le secteur', description: 'Dit le métier de l’entreprise et si elle utilise déjà l’IA.' },
  extract_team_from_page: { nom: 'Lire l’équipe sur un site', description: 'Relève les noms et les fonctions sur la page de l’entreprise.' },
  detect_email_pattern: { nom: 'Deviner la forme des adresses e-mail', description: 'Trouve comment l’entreprise écrit ses adresses e-mail.' },
  auto_tag: { nom: 'Poser des étiquettes', description: 'Pose des étiquettes sur l’entreprise, selon vos règles.' },
  extract_strategic_keywords: { nom: 'Relever les mots importants', description: 'Relève les mots importants du site de l’entreprise.' },
  summarize_signals: { nom: 'Résumer l’actualité', description: 'Résume les levées de fonds, les nouvelles et les recrutements.' },
  normalize_address: { nom: 'Mettre une adresse au propre', description: 'Réécrit une adresse postale au format officiel.' },
  classify_priority: { nom: 'Classer un contact par priorité', description: 'Dit si un contact est chaud, tiède, froid ou gelé.' },
  extract_journalists_from_page: { nom: 'Relever les journalistes', description: 'Relève les responsables d’un média sur ses pages légales.' },
};
const RELAIS: Record<string, string> = { residential: 'Résidentiel', datacenter: 'Centre de données', mobile: 'Mobile' };
const SANTE: Record<string, string> = { healthy: 'En marche', unhealthy: 'En panne', degraded: 'Ralenti', unknown: 'Inconnu' };
const ZONES: Record<string, string> = { eu: 'Europe', fr: 'France', us: 'États-Unis', uk: 'Royaume-Uni', world: 'Monde', global: 'Monde' };

const lire = (table: Record<string, string>, cle: string): string => (Object.hasOwn(table, cle) ? table[cle] ?? cle : cle);

export const nomFournisseur = (code: string): string => lire(FOURNISSEURS, code);
export const nomRelais = (code: string): string => lire(RELAIS, code);
export const nomSante = (code: string): string => lire(SANTE, code);
export const nomZone = (code: string): string => lire(ZONES, code.toLowerCase());
export const nomUsage = (code: string): string => (Object.hasOwn(USAGES, code) ? USAGES[code]?.nom ?? code : code);
export const descriptionUsage = (code: string, brute: string | null | undefined): string => (Object.hasOwn(USAGES, code) ? USAGES[code]?.description : undefined) ?? brute ?? '—';
