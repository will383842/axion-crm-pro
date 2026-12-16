<?php

namespace App\Crm\Ingest;

use App\Crm\Propositions\Propositions;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V3-08a — `reseau_complement_entreprise` : un apporteur « complète » une entreprise (liste fermée de champs, AUCUNE personne).
 *
 *  - L'entreprise doit déjà exister (SIRET d'abord, puis SIREN) : un complément ne crée jamais de fiche.
 *    Fiche à la corbeille : rien n'est proposé ni restauré.
 *  - AUCUN ÉCRASEMENT : un champ vide est rempli, un champ renseigné et différent devient une proposition
 *    (`Propositions::proposer`, origine `apporteur`, affichée « Proposé par un apporteur »). Rien n'est supprimé.
 *  - La référence de la proposition est `apporteur:complément` (≤ 200) : le rejeu ne la double pas.
 */
final class ReseauComplementIngest
{
    public const ORIGINE = 'apporteur';

    /** Liste FERMÉE : type reçu → champ de `Propositions::CHAMPS[entreprise]`. Aucune personne, aucun identifiant. */
    public const TYPES = [
        'telephone' => 'phone',
        'adresse' => 'address',
        'code_postal' => 'postcode',
        'ville' => 'city',
        'page_linkedin' => 'linkedin_url',
    ];

    public function __construct(private readonly Propositions $propositions) {}

    /**
     * @param  array<string, mixed>  $d  complément validé par le contrôleur
     * @return string `entreprise_inconnue` | `fiche_a_la_corbeille` | `entreprise_rapprochee:<n>_proposee`
     */
    public function ingerer(string $workspaceId, array $d, DateTimeImmutable $quand): string
    {
        $siret = isset($d['siret']) ? (string) $d['siret'] : null;
        $siren = isset($d['siren']) ? (string) $d['siren'] : substr((string) $siret, 0, 9);

        $fiche = null;
        if ($siret !== null) {
            $fiche = DB::table('companies')->where('workspace_id', $workspaceId)->where('siret', $siret)->lockForUpdate()->first();
        }
        $fiche ??= DB::table('companies')->where('workspace_id', $workspaceId)->where('siren', $siren)->lockForUpdate()->first();

        if (! $fiche instanceof stdClass) {
            return 'entreprise_inconnue';
        }
        if ($fiche->deleted_at !== null) {
            return 'fiche_a_la_corbeille';
        }

        $reference = (string) $d['apporteur_ref'] . ':' . (string) $d['complement_ref'];
        $proposees = 0;
        foreach ($d['complements'] as $complement) {
            $resultat = $this->propositions->proposer(
                $workspaceId,
                Propositions::ENTREPRISE,
                (int) $fiche->id,
                self::TYPES[$complement['type']],
                (string) $complement['valeur'],
                self::ORIGINE,
                $reference,
            );
            if ($resultat === Propositions::PROPOSEE) {
                $proposees++;
            }
        }

        return 'entreprise_rapprochee:' . $proposees . '_proposee';
    }
}
