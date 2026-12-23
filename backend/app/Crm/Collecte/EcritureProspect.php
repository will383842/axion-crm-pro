<?php

namespace App\Crm\Collecte;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

/**
 * V2-07 / V2-04 — les deux seules écritures humaines sur une fiche collectée, partagées par la correction, le rattachement et la
 * décision d'une proposition. À appeler DANS une transaction. Rien n'est effacé : la base garde chaque valeur remplacée
 * (`commerciaux_collectes_historique`) et une fiche rattachée reste entière, marquée `fusionnee_dans`.
 */
final class EcritureProspect
{
    /**
     * @param  stdClass  $verrouillee  la fiche, lue avec `lockForUpdate()` (au moins `id` et `telephone`)
     * @param  array<string, mixed>  $maj
     */
    public static function corriger(string $espace, stdClass $verrouillee, array $maj): void
    {
        $id = (string) $verrouillee->id;
        // Horloge précise (microsecondes, avance à chaque écriture) : `now()` du query builder est tronqué à la seconde.
        DB::table('commerciaux_collectes')->where('workspace_id', $espace)->where('id', $id)->update($maj + ['modifie_le' => DB::raw('clock_timestamp()')]);
        if (! array_key_exists('telephone', $maj)) {
            return;
        }
        // L'opposition suit la PERSONNE : une opposition appel/sms posée sur la fiche inscrit l'ancien ET le nouveau numéro
        // au registre de l'espace (ajout seul), pour que la collecte ne rouvre jamais l'un ou l'autre. Fermer, jamais ouvrir.
        if ($verrouillee->telephone !== $maj['telephone'] && array_intersect(['appel', 'sms'], self::canauxOpposes($espace, $id)) !== []) {
            $registre = new OppositionParCanal;
            foreach (array_filter([$verrouillee->telephone, $maj['telephone']]) as $numero) {
                try {
                    $registre->inscrireTelephone($espace, $numero, 'opposition de la fiche prospect', 'fiche');
                } catch (\InvalidArgumentException) {
                    // ancien numéro illisible : la lecture le ferme déjà (appel et sms)
                }
            }
        }
        // Un numéro déjà opposé (opt_out, registre d'envoi) ferme tout de suite appel et sms sur la fiche.
        (new OppositionParCanal)->appliquerALIngestion($espace, $id, null, $maj['telephone']);
    }

    /** @return list<string> */
    public static function canauxOpposes(string $espace, string $prospect): array
    {
        if (! Schema::hasTable('commerciaux_collectes_oppositions_canaux')) {
            return [];
        }

        return array_values(DB::table('commerciaux_collectes_oppositions_canaux')->where('workspace_id', $espace)->where('commercial_id', $prospect)
            ->orderBy('canal')->pluck('canal')->map(fn ($c) => (string) $c)->all());
    }

    /**
     * Rattache un doublon à sa fiche principale : sources et oppositions recopiées, propositions en cours suivies.
     *
     * @return 'introuvable'|'oppose'|null null = fait
     */
    public static function rattacher(string $espace, string $doublon, string $principale, ?string $par): ?string
    {
        PropositionsCommerciaux::verrouillerEspace($espace);
        // Verrou sur les deux fiches (ordre des identifiants, contre l'interblocage), puis contrôle DANS la transaction :
        // une opposition, un effacement ou un rattachement posé entre-temps arrête l'opération.
        $verrouillees = DB::table('commerciaux_collectes')->where('workspace_id', $espace)->whereIn('id', [$doublon, $principale])
            ->orderBy('id')->lockForUpdate()->get(['id', 'oppose_le', 'efface_le', 'fusionnee_dans'])->keyBy('id');
        foreach ([$doublon, $principale] as $id) {
            $f = $verrouillees->get($id);
            if ($f === null || $f->fusionnee_dans !== null) {
                return 'introuvable';
            }
            if ($f->oppose_le !== null || $f->efface_le !== null) {
                return 'oppose';
            }
        }
        DB::statement(
            'INSERT INTO commerciaux_collectes_sources (id, workspace_id, commercial_id, site_id, url, passage_id, vu_le)
             SELECT gen_random_uuid(), workspace_id, ?, site_id, url, passage_id, vu_le FROM commerciaux_collectes_sources
             WHERE workspace_id = ? AND commercial_id = ? ON CONFLICT DO NOTHING',
            [$principale, $espace, $doublon],
        );
        DB::statement(
            'INSERT INTO commerciaux_collectes_sources (id, workspace_id, commercial_id, site_id, url, vu_le)
             SELECT gen_random_uuid(), workspace_id, ?, site_id, url, first_info_at FROM commerciaux_collectes
             WHERE workspace_id = ? AND id = ? ON CONFLICT DO NOTHING',
            [$principale, $espace, $doublon],
        );
        // Oppositions par canal (PR #883) : recopiées sur la fiche principale, jamais perdues ; table absente = rien à faire.
        if (Schema::hasTable('commerciaux_collectes_oppositions_canaux')) {
            DB::statement(
                'INSERT INTO commerciaux_collectes_oppositions_canaux (workspace_id, commercial_id, canal, source, cree_le)
                 SELECT workspace_id, ?, canal, source, cree_le FROM commerciaux_collectes_oppositions_canaux
                 WHERE workspace_id = ? AND commercial_id = ? ON CONFLICT DO NOTHING',
                [$principale, $espace, $doublon],
            );
        }
        DB::table('commerciaux_collectes')->where('workspace_id', $espace)->where('id', $doublon)
            ->update(['fusionnee_dans' => $principale, 'modifie_le' => DB::raw('clock_timestamp()')]);
        PropositionsCommerciaux::suivreRattachement($espace, $doublon, $principale, $par);

        return null;
    }
}
