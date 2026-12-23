/**
 * V1-29 — les droits qu'un faux `/auth/me` doit renvoyer pour que le menu soit COMPLET (tous les droits que
 * lit le registre, plus ceux du propriétaire, que lisent les boutons). Dérivé du registre lui-même : une entrée neuve n'oblige pas à retoucher chaque test.
 */
import { permissionsDe } from '@/features/origines/droits';
import { ENTREES_REGISTRE } from '@/components/layout/navigationRegistre';

export const TOUS_LES_DROITS: string[] = [...new Set([...permissionsDe({ roles: ['owner'] }), ...ENTREES_REGISTRE.flatMap((e) => (e.permission === undefined ? [] : [e.permission]))])];
