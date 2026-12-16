/** Variables d'environnement du mode démo (lot DM0-DEMO). */
interface ImportMetaEnv {
  /** `'1'` en mode démo (`--mode demo`, `.env.demo`) ; absente sinon. */
  readonly VITE_DEMO?: string;
  /** V2-31 : adresse de la console Partners (lien « Resynchroniser »). */
  readonly VITE_CONSOLE_URL?: string;
}
