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
 *  - UNE SEULE VALIDATION, faite dans la console du site avant l'émission : une valeur différente est appliquée
 *    aussitôt (`Propositions::appliquerValidee`, origine `apporteur`), l'ancienne restant lisible dans la proposition
 *    acceptée. Champ saisi, déclaré, officiel ou coordonnée opposée : proposition en attente. Rien n'est supprimé.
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

    /**
     * Format accepté par type (bornes alignées sur `Propositions` : téléphone ≤ 40, code postal ≤ 10). Un format
     * invalide est refusé en 422 par le contrôleur, jamais en 500. La page LinkedIn est une page ENTREPRISE en https.
     */
    public const FORMATS = [
        'telephone' => '/^[0-9+().\s-]{1,40}$/',
        'adresse' => '/^.{1,200}$/su',
        'code_postal' => '/^\d{5}$/',
        'ville' => '/^.{1,100}$/su',
        'page_linkedin' => '#^https://([a-z]{2,3}\.)?linkedin\.com/company/[A-Za-z0-9_%.\-]{1,150}/?$#',
    ];

    public function __construct(private readonly Propositions $propositions) {}

    /**
     * @param  array<string, mixed>  $d  complément validé par le contrôleur
     * @return string `entreprise_inconnue` | `fiche_a_la_corbeille` | `entreprise_rapprochee:<r>_rempli_<p>_proposee`
     */
    public function ingerer(string $workspaceId, array $d, DateTimeImmutable $quand): string
    {
        $siret = isset($d['siret']) ? (string) $d['siret'] : null;
        $siren = isset($d['siren']) ? (string) $d['siren'] : substr((string) $siret, 0, 9);

        // Les champs complétés sont propres à un ÉTABLISSEMENT : si un SIRET est fourni, on rapproche sur le SIRET
        // seulement (jamais de repli sur le SIREN, sinon l'adresse irait sur un autre établissement).
        $base = DB::table('companies')->where('workspace_id', $workspaceId);
        // SIREN seul : fiche active d'abord (la corbeille ne masque pas une fiche active), ordre déterministe.
        $recherche = $siret !== null
            ? (clone $base)->where('siret', $siret)->orderBy('id')
            : (clone $base)->where('siren', $siren)->orderByRaw('deleted_at IS NOT NULL')->orderBy('id');
        // Ses propositions en attente sont verrouillées AVANT elle, comme à l'acceptation humaine.
        $id = (clone $recherche)->value('id');
        if ($id !== null) {
            Propositions::verrouillerEnAttente($workspaceId, (int) $id);
        }
        $fiche = $recherche->lockForUpdate()->first();

        if (! $fiche instanceof stdClass) {
            return 'entreprise_inconnue';
        }
        if ($fiche->deleted_at !== null) {
            return 'fiche_a_la_corbeille';
        }

        $reference = (string) $d['apporteur_ref'] . ':' . (string) $d['complement_ref'];
        $proposees = 0;
        $remplis = 0;
        foreach ($d['complements'] as $complement) {
            $champ = self::TYPES[$complement['type']];
            $resultat = $this->propositions->appliquerValidee(
                $workspaceId,
                (int) $fiche->id,
                $champ,
                (string) $complement['valeur'],
                self::ORIGINE,
                $reference,
                $quand,
            );
            if ($resultat === Propositions::PROPOSEE) {
                $proposees++;
            } elseif ($resultat === Propositions::REMPLI || $resultat === Propositions::APPLIQUEE) {
                $remplis++;
            }
        }

        return 'entreprise_rapprochee:' . $remplis . '_rempli_' . $proposees . '_proposee';
    }
}
