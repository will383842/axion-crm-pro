<?php

namespace App\Envoi\Desinscription;

use App\Crm\Doublons\VerrousContacts;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Outbound\OppositionSortante;
use App\Crm\Outbound\TransmissionsSortantes;
use App\Envoi\Temoins\LienEssai;
use App\Services\Dedup\DeduplicationService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Enregistre l'opposition liée à une inscription. IDEMPOTENT : la contrainte
 * UNIQUE (lien) fait qu'un rejeu ne crée ni seconde opposition, ni second
 * comptage dans la liste de suppression, ni second événement sortant.
 *
 * L'opposition MET À L'ÉCART, elle n'efface rien (règle S8). Elle est acquise
 * dès que la transaction est validée ; les effets aval (file, arrêt par
 * entreprise, événement sortant) sont rejoués par un rejeu du jeton tant qu'ils ne sont pas
 * terminés.
 */
final class EnregistrerOpposition
{
    public function __construct(
        private readonly TerminerEffetsOpposition $effets,
        private readonly DeduplicationService $dedup,
    ) {}

    public const CANAL_PAGE = 'page';

    public const CANAL_ONE_CLICK = 'one_click';

    /** STOP classé par un humain sur une réponse reçue (R12) : le registre ne prétend pas que le lien a été cliqué. */
    public const CANAL_REPONSE = 'reponse';

    /** STOP ou plainte relevé dans la boîte (RR-3A) : le registre ne prétend ni un clic ni un geste humain. */
    public const CANAL_RELEVE = 'releve';

    /** Lecture seule : l'opposition de cette inscription est-elle déjà acquise ? */
    public function dejaEnregistree(string $workspaceId, string $reference): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => DB::table('envoi_oppositions as o')
            ->join('envoi_liens_desinscription as l', 'l.id', '=', 'o.lien_id')
            ->where('o.workspace_id', $workspaceId)->where('l.workspace_id', $workspaceId)
            ->where('l.reference', $reference)->exists());
    }

    /** @return bool false si la référence est inconnue de cet espace */
    public function executer(string $workspaceId, string $reference, string $canal): bool
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $reference, $canal): bool {
            $inscription = DB::table('envoi_liens_desinscription')->where('workspace_id', $workspaceId)->where('reference', $reference)->first();
            if ($inscription === null) {
                return false;
            }
            $essai = LienEssai::cle($workspaceId, $reference, (string) $inscription->empreinte_adresse);
            if ($essai !== null) { // essai aux témoins : la réception est notée, personne n'est opposé
                LienEssai::noterReception($workspaceId, $essai, $canal);

                return true;
            }

            VerrousContacts::rejouer(fn () => DB::transaction(function () use ($inscription, $workspaceId, $canal): void {
                VerrouDuRefus::prendre(VerrouDuRefus::adresse($workspaceId, (string) $inscription->empreinte_adresse));
                $inseree = DB::affectingStatement(
                    'INSERT INTO envoi_oppositions (workspace_id, lien_id, empreinte_adresse, canal)
                     VALUES (?, ?, ?, ?) ON CONFLICT (lien_id) DO NOTHING',
                    [$workspaceId, $inscription->id, $inscription->empreinte_adresse, $canal],
                );
                if ($inseree !== 1) {
                    return;
                }
                $portee = InscriptionsEnvoi::porteeReelle($workspaceId, (string) $inscription->empreinte_adresse, (string) $inscription->portee);
                // Jamais l'adresse en clair : l'empreinte seule (décision du 2026-08-18).
                $empreinte = (string) $inscription->empreinte_adresse;
                // Liste de suppression (blocage des envois) ET opt_out (même geste que CrmCampagneRetours : raison `unsubscribe`).
                // Le réseau n'est pas un univers d'`email_suppressions` : son `opt_out`, lu par `StatutOpposition`, suffit à tout bloquer.
                if ($portee !== 'reseau') {
                    ListeSuppression::inscrireEmpreinte($empreinte, ListeSuppression::MANUEL, 'desinscription_lien', $portee, ['canal' => $canal]);
                }
                $this->dedup->addOptOutParEmpreinte($empreinte, null, 'desinscription_lien', 'unsubscribe', [$portee]);
                RecalculCible::empreinte($workspaceId, $empreinte);
                if ($portee === 'reseau') {
                    // Même transaction que le changement ; un échec ne la défait pas, `TerminerEffetsOpposition` reprend.
                    (new OppositionSortante)->signalerSansBloquer($empreinte, $portee, 'desinscription_lien', $canal);
                }
                if ($portee === 'business') { // MC-08 : ses transmissions d'apporteur, dans la transaction du geste (`TerminerEffetsOpposition` reprend)
                    (new TransmissionsSortantes)->signalerSansBloquer(PersonneDuRefus::parEmpreinte($empreinte), 'desinscription_lien', $canal);
                }
            }), VerrousContacts::STOP_PERDU);

            $opposition = DB::table('envoi_oppositions')->where('workspace_id', $workspaceId)->where('lien_id', $inscription->id)->first();
            if ($opposition !== null) {
                $this->effets->pour($workspaceId, (int) $opposition->id);
            }

            return true;
        });
    }
}
