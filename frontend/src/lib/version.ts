/**
 * t3 — deux personnes modifient la même fiche : la version LUE part avec l'enregistrement (`If-Match`), et le serveur refuse (409,
 * `version_conflict`) si la fiche a changé depuis. À figer quand la saisie commence, jamais au moment d'envoyer.
 */
import { qualifierErreur } from '@/lib/api';

export function enteteVersion(version: string | null | undefined): { headers?: { 'If-Match': string } } {
  return version ? { headers: { 'If-Match': version } } : {};
}

export function estConflitDeVersion(e: unknown): boolean {
  const { status, code } = qualifierErreur(e);
  return status === 409 && code === 'version_conflict';
}
