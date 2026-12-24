<?php

namespace App\Crm\Collecte;

use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\JournalTelephone;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Outbound\TransmissionsSortantes;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use stdClass;

/**
 * V2-07 / V2-04 — les écritures humaines sur une fiche collectée, partagées par la correction, le rattachement, l'opposition et la
 * décision d'une proposition. À appeler DANS une transaction. Rien n'est effacé : la base garde chaque valeur remplacée
 * (`commerciaux_collectes_historique`) et une fiche rattachée reste entière, marquée `fusionnee_dans`.
 */
final class EcritureProspect
{
    /**
     * @param  stdClass  $verrouillee  la fiche, lue avec `lockForUpdate()` (au moins `id` et `telephone`)
     * @param  array<string, mixed>  $maj
     *
     * @throws DecisionRefusee 503 : opposition de l'ancien numéro impossible à contrôler, l'appelant annule tout
     */
    public static function corriger(string $espace, stdClass $verrouillee, array $maj): void
    {
        $id = (string) $verrouillee->id;
        if (array_key_exists('telephone', $maj) && $verrouillee->telephone !== $maj['telephone']) {
            // L'ancien numéro peut être opposé sans que la fiche le porte (opposition arrivée après la collecte) : posée AVANT de l'écraser.
            self::poserFermetures($espace, $id, $verrouillee->telephone, $id);
        }
        // Horloge précise (microsecondes, avance à chaque écriture) : `now()` du query builder est tronqué à la seconde.
        DB::table('commerciaux_collectes')->where('workspace_id', $espace)->where('id', $id)->update($maj + ['modifie_le' => DB::raw('clock_timestamp()')]);
        if (! array_key_exists('telephone', $maj)) {
            return;
        }
        // L'opposition suit la PERSONNE : une opposition appel/sms inscrit ses anciens numéros ET le nouveau au registre de l'espace.
        if ($verrouillee->telephone !== $maj['telephone']) {
            self::inscrireNumeros($espace, $id, [$maj['telephone']]);
        }
        // Un numéro déjà opposé (opt_out, registre d'envoi) ferme tout de suite appel et sms sur la fiche.
        (new OppositionParCanal)->appliquerALIngestion($espace, $id, null, $maj['telephone']);
    }

    /**
     * Personne opposée aux appels ou aux SMS : ses anciens numéros entrent au registre de l'espace (ajout seul), pour que la collecte n'en rouvre
     * aucun, même après un effacement. Ses numéros actuels restent sur leurs fiches, où la collecte les retrouve : chaque canal y garde son état.
     * Rien ici ne refuse une opposition : d'un numéro illisible, tout ce qui se lit est inscrit ; sans clé d'empreinte, l'anomalie est journalisée (sans le
     * numéro) et {@see NumeroOppose} retrouve ces numéros dans l'historique.
     *
     * @param  list<string|null>  $enPlus
     */
    private static function inscrireNumeros(string $espace, string $prospect, array $enPlus = []): void
    {
        $personne = OppositionParCanal::personne($espace, $prospect);
        if (array_intersect(['appel', 'sms'], $personne['canaux']) === []) {
            return;
        }
        // Ses fiches contact aussi, jamais celles d'un collègue au même numéro. Sans clé d'empreinte, la marque est quand même posée.
        EcartTelephone::marquerPorteurs(array_values(array_filter([...$personne['numeros'], ...$enPlus])), $espace, PersonneDuRefus::prospect($espace, $personne['fiches'], $personne['emails']), aInscrire: false);
        $actuels = DB::table('commerciaux_collectes')->where('workspace_id', $espace)->whereIn('telephone', $personne['numeros'])->pluck('telephone')
            ->filter(static fn (mixed $n): bool => NormaliseurTelephone::internationale((string) $n) !== null)->all(); // illisible : la collecte ne le retrouverait pas
        $registre = new OppositionParCanal;
        foreach (array_unique(array_filter([...array_diff($personne['numeros'], $actuels), ...$enPlus])) as $numero) {
            try {
                $registre->inscrireChamp($espace, $numero, 'opposition de la fiche prospect', 'fiche');
            } catch (RuntimeException $e) {
                if ($e instanceof QueryException) {
                    throw $e;
                }
                JournalTelephone::erreur('prospects.opposition: anciens numéros non inscrits au registre, clé d\'empreinte indisponible', ['workspace_id' => $espace, 'prospect_id' => $prospect], $e);

                return;
            }
        }
    }

    /**
     * Canaux fermés EFFECTIFS, pour l'écran : oppositions de la personne + ce que les registres ferment pour ses numéros (anciens et fiches rattachées compris).
     * Clé d'empreinte absente : on ne sait pas, donc appel et sms sont montrés fermés (jamais ouverts à tort).
     *
     * @return list<string>
     */
    public static function canauxFermes(string $espace, string $prospect, ?string $telephone): array
    {
        if (! self::controlePossible()) {
            $personne = OppositionParCanal::personne($espace, $prospect);
            $fermes = array_values(array_unique([...OppositionParCanal::canauxHorsNumeros($espace, $personne), ...($telephone !== null || $personne['numeros'] !== [] ? ['appel', 'sms'] : [])]));
            sort($fermes);

            return $fermes;
        }

        return (new OppositionParCanal)->canauxOpposes($espace, null, $telephone, $prospect);
    }

    /**
     * Comme {@see self::canauxFermes()}, pour plusieurs fiches (export).
     *
     * @param  list<string>  $prospects
     * @return array<string, list<string>>
     */
    public static function canauxFermesParFiche(string $espace, array $prospects): array
    {
        if (self::controlePossible()) {
            return OppositionParCanal::canauxOpposesParFiche($espace, $prospects);
        }

        return array_combine($prospects, array_map(static fn (string $id): array => self::canauxFermes($espace, $id, null), $prospects));
    }

    /**
     * Pose sur `$cible` les canaux fermés EFFECTIFS de `$source` (registres lus avec son numéro). Ajout seul : ferme, jamais n'ouvre.
     * Un numéro seulement illisible n'est pas une opposition : le poser fermerait pour toujours le numéro corrigé.
     */
    private static function poserFermetures(string $espace, string $source, ?string $telephone, string $cible): void
    {
        if ($telephone !== null || OppositionParCanal::personne($espace, $source)['numeros'] !== []) {
            self::exigerControle();
        }
        $registre = new OppositionParCanal;
        foreach ($registre->canauxOpposes($espace, null, $telephone, $source, illisibleFerme: false) as $canal) {
            $registre->enregistrer($espace, $cible, $canal, 'opposition_du_numero');
        }
    }

    /** @throws DecisionRefusee 503 : clé d'empreinte absente, l'appelant annule tout */
    public static function exigerControle(): void
    {
        if (! self::controlePossible()) {
            throw new DecisionRefusee('Contrôle des oppositions indisponible (clé d\'empreinte non configurée) : rien n\'a été modifié.', 503);
        }
    }

    /** Sans clé d'empreinte, on ne peut pas savoir si un numéro est opposé. */
    private static function controlePossible(): bool
    {
        try {
            EmpreinteTelephone::exigerCle();
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    /**
     * Pose une opposition sur un canal. La fiche est relue VERROUILLÉE : si une fusion l'a rattachée entre-temps (ou avant), l'opposition va
     * sur la fiche gardée, jamais sur le doublon masqué.
     *
     * @return string|null la fiche qui porte l'opposition ; null = fiche introuvable, ou déjà opposée ou effacée en entier
     */
    public static function opposer(string $espace, string $prospect, string $canal): ?string
    {
        $id = $prospect;
        $vues = [];
        do {
            $vues[] = $id;
            $fiche = DB::table('commerciaux_collectes')->where('workspace_id', $espace)->where('id', $id)->lockForUpdate()->first(['oppose_le', 'efface_le', 'fusionnee_dans']);
            if ($fiche === null) {
                return null;
            }
            $id = $fiche->fusionnee_dans ?? $id;
        } while (! in_array($id, $vues, true));
        if ($id === $prospect && ($fiche->oppose_le !== null || $fiche->efface_le !== null)) {
            return null;
        }
        (new OppositionParCanal)->enregistrer($espace, $id, $canal, 'fiche');
        if ($canal !== 'email') {
            self::inscrireNumeros($espace, $id);
        }
        // MC-08 : la même personne a pu être transmise par un apporteur.
        (new TransmissionsSortantes)->signalerSansBloquer(
            static function () use ($espace, $id): array {
                $personne = OppositionParCanal::personne($espace, $id);

                return [PersonneDuRefus::prospect($espace, $personne['fiches'], $personne['emails']), $personne['numeros']];
            },
            $canal === 'email' ? TransmissionsSortantes::MOTIF_REFUS_EMAIL : TransmissionsSortantes::MOTIF_REFUS_APPEL,
            'fiche_prospect',
            espace: $espace,
        );

        return $id;
    }

    /**
     * Rattache un doublon à sa fiche principale : sources et oppositions recopiées, propositions en cours suivies.
     *
     * @return 'introuvable'|'oppose'|null null = fait
     *
     * @throws DecisionRefusee 503 : opposition du numéro du doublon impossible à contrôler, l'appelant annule tout
     */
    public static function rattacher(string $espace, string $doublon, string $principale, ?string $par): ?string
    {
        PropositionsCommerciaux::verrouillerEspace($espace);
        // Verrou sur les deux fiches (ordre des identifiants, contre l'interblocage), puis contrôle DANS la transaction :
        // une opposition, un effacement ou un rattachement posé entre-temps arrête l'opération.
        $verrouillees = DB::table('commerciaux_collectes')->where('workspace_id', $espace)->whereIn('id', [$doublon, $principale])
            ->orderBy('id')->lockForUpdate()->get(['id', 'telephone', 'oppose_le', 'efface_le', 'fusionnee_dans'])->keyBy('id');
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
        // Le numéro et l'e-mail du doublon ne passent pas sur la fiche gardée : ce que les listes ferment pour eux, si.
        self::poserFermetures($espace, $doublon, $verrouillees->get($doublon)?->telephone, $principale);
        DB::table('commerciaux_collectes')->where('workspace_id', $espace)->where('id', $doublon)
            ->update(['fusionnee_dans' => $principale, 'modifie_le' => DB::raw('clock_timestamp()')]);
        self::inscrireNumeros($espace, $principale); // opposée avant la fusion : les anciens numéros des DEUX fiches
        PropositionsCommerciaux::suivreRattachement($espace, $doublon, $principale, $par);

        return null;
    }
}
