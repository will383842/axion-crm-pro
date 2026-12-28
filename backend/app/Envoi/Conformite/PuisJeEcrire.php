<?php

namespace App\Envoi\Conformite;

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Rgpd\ApporteursDuDemandeur;
use App\Envoi\Gardes\AdressesClientes;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\DomainesReserves;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Information\MessageInformation;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Models\Workspace;
use App\Support\EligibiliteCampagne;
use App\Support\LectureBornee;
use App\Support\ListeSuppression;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * « Puis-je écrire à… ? » (lot R05). LECTURE SEULE : la porte `EnvoiAutorise::verifier` est appelée telle quelle,
 * sur la fiche de l'espace courant ; rien n'est écrit, rien n'est envoyé.
 *
 * Anti-oracle : tout ce qui est lu l'est AVEC le `workspace_id` de l'appelant. Une adresse que cet espace ne connaît pas
 * (inconnue du monde ou connue d'un autre espace seulement) reçoit donc la même réponse, construite sans rien lire
 * ailleurs. L'adresse ne sort jamais de cette classe : ni journal, ni exception, ni réponse.
 */
final class PuisJeEcrire
{
    private const DELAI_ADRESSE_GENERALE_MS = 2000;

    /** @return array{peut: bool, motif: ?string} */
    public function repondre(string $workspaceId, string $adresse, DateTimeInterface $maintenant): array
    {
        try {
            return $this->lire($workspaceId, $adresse, $maintenant);
        } catch (QueryException $e) {
            // Le message d'une QueryException contient les paramètres SQL, donc l'adresse : il part dans laravel.log et chez Sentry.
            // On ne rend qu'un message neutre, SANS l'exception d'origine en « previous » (Sentry sérialise aussi la chaîne).
            throw new RuntimeException('puis-je-ecrire : lecture impossible (' . ($e->errorInfo[0] ?? '?') . ')');
        }
    }

    /** @return array{peut: bool, motif: ?string} */
    private function lire(string $workspaceId, string $adresse, DateTimeInterface $maintenant): array
    {
        $adresse = mb_strtolower(trim($adresse));

        if (DB::table('envoi_oppositions')->where('workspace_id', $workspaceId)->where('empreinte_adresse', ListeSuppression::empreinte($adresse))->exists()) {
            return ['peut' => false, 'motif' => MotifRegroupe::OPPOSITION];
        }
        $contactId = DB::table('contacts')->where('workspace_id', $workspaceId)->whereNull('deleted_at')->where('email', $adresse)->orderBy('id')->value('id');
        $fiche = $contactId === null ? null : (new LecteurFicheDb)->lire($workspaceId, (int) $contactId);
        // m6 : la réponse est déjà « Non » ; un domaine ou un SIREN opposé DANS CET ESPACE est alors la raison à dire. Sans fiche, seul le registre
        // de l'espace est lu : les listes communes diraient ce que d'autres espaces savent de l'adresse.
        if ($fiche === null) {
            if (RegistreOppositionManuel::refuse($workspaceId, $adresse, null)) {
                return ['peut' => false, 'motif' => MotifRegroupe::OPPOSITION];
            }
            // D12 : l'adresse générale d'une entreprise de CET espace n'a pas de fiche contact ; la liste « à ne pas démarcher », elle, vaut pour
            // chaque espace. La réponse est déjà « Non » : cette lecture ne choisit que le motif, elle est donc bornée et peut échouer.
            $retenue = LectureBornee::tenter(self::DELAI_ADRESSE_GENERALE_MS, 'puis-je-ecrire : adresse générale', static function () use ($workspaceId, $adresse): bool {
                // Forme de `ImportListe` (`idx_companies_email_generic_norm`), insensible à la casse. Sous la RLS, `lower` et `btrim` (non
                // « leakproof ») n'atteignent PAS l'index : les fiches de l'espace sont relues. D'où la borne ci-dessus.
                $sirens = DB::table('companies')->where('workspace_id', $workspaceId)->whereNull('deleted_at')
                    ->whereRaw("email_generic IS NOT NULL AND email_generic <> '' AND lower(btrim(email_generic)) = ?", [$adresse])
                    ->whereNotNull('siren')->pluck('siren')->map(static fn (mixed $s): string => trim((string) $s))->all();

                return NePasDemarcher::exclues($workspaceId, array_values($sirens)) !== [];
            });

            return ['peut' => false, 'motif' => $retenue === true ? MotifRegroupe::NE_PAS_DEMARCHER : MotifRegroupe::NON_VERIFIEE];
        }
        if (RegistreOppositionManuel::refuse($workspaceId, $fiche->email, $fiche->siren)) {
            return ['peut' => false, 'motif' => MotifRegroupe::OPPOSITION];
        }
        if ($fiche->siren !== null && NePasDemarcher::exclues($workspaceId, [$fiche->siren]) !== []) {
            return ['peut' => false, 'motif' => MotifRegroupe::NE_PAS_DEMARCHER];
        }
        if ($fiche->exclusion !== null) {
            return ['peut' => false, 'motif' => MotifRegroupe::de($fiche->exclusion)];
        }

        $dejaEnvoye = DB::table('envoi_messages as m')->join('envoi_inscriptions as i', 'i.id', '=', 'm.inscription_id')
            ->where('m.workspace_id', $workspaceId)->where('i.sequence_id', '<>', MessageInformation::sequence($workspaceId))->where('i.empreinte_adresse', ListeSuppression::empreinte($adresse))->where('m.statut', 'envoye')->exists();
        // Domaine et entité expéditrice de l'espace : le premier domaine d'envoi connu et le nom de l'espace (aucun n'est envoyé).
        // Jamais un domaine réservé aux clients, ni « reseau » (V2-36d) : il est réservé au réseau d'apporteurs, la porte le refuserait en prospection.
        $domaine = (string) DB::table('envoi_domaines')->where('workspace_id', $workspaceId)
            ->whereRaw("flux IS DISTINCT FROM 'reseau'")->orderBy('nom')->pluck('nom')->first(static fn (mixed $nom): bool => ! DomainesReserves::contient((string) $nom));
        $entite = (string) Workspace::query()->whereKey($workspaceId)->value('name');

        $demande = new DemandeEnvoi(
            $workspaceId,
            $fiche->email,
            $fiche->occurrences,
            $fiche->pays,
            $fiche->siren,
            $domaine,
            $entite,
            $fiche->collecteeLe,
            $fiche->premiereInfoLe,
            $fiche->segment,
            ! $dejaEnvoye,
        );
        // Même règle qu'à la sélection et au départ : jamais de prospection à un client. Une opposition se dit d'abord.
        if (AdressesClientes::parmi($workspaceId, [$fiche->email]) !== []) {
            $opposee = EligibiliteCampagne::peutRecevoir($fiche->email, 'business') === false || EnvoiAutorise::oppositionSeule($demande) !== null;

            return ['peut' => false, 'motif' => $opposee ? MotifRegroupe::OPPOSITION : MotifRegroupe::CLIENT];
        }
        $verdict = EnvoiAutorise::verifier($demande, $maintenant);
        // Un autre espace n'apprend pas qu'une personne est apporteur : même réponse que pour une opposition.
        if ($verdict->refus === EligibiliteAdresse::HORS_PROSPECTION && ! ApporteursDuDemandeur::lisibleDepuis($workspaceId)) {
            return ['peut' => false, 'motif' => MotifRegroupe::OPPOSITION];
        }

        return ['peut' => $verdict->autorise(), 'motif' => MotifRegroupe::de($verdict->refus)];
    }
}
