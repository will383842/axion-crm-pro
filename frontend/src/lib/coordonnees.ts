/** Une note de démarche ne doit contenir ni adresse e-mail ni numéro : on le repère, sans bloquer. */
const ADRESSE = /[^\s@]+@[^\s@]+\.[a-z]{2,}/i;
/** Numéro français (0X ou +33), ou tout numéro écrit avec un indicatif « + ». Les dates et les montants n'en sont pas. */
const NUMERO = /(?<!\d)0[1-9](?:[ .-]?\d{2}){4}(?!\d)|\+\d(?:[ .()-]{0,2}\d){7,14}/;

export function contientCoordonnees(texte: string): boolean {
  return ADRESSE.test(texte) || NUMERO.test(texte);
}
