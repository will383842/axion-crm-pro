<?php

namespace App\ProspectionLinkedIn;

use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * PONT-LINKEDIN LI-C — geste « opposition » d'un prospect, EN UNE TRANSACTION et dans l'ordre : registre LinkedIn, puis (fiche
 * rattachée avec adresse) registre manuel d'adresse — ce qui prévient le site —, puis état `ecarte` et journal. Une erreur à
 * n'importe quelle étape annule TOUT (le registre fait foi : rien d'à moitié écrit) et lève `RuntimeException` (échec fermé).
 * Rien n'est supprimé ; la fiche et le journal restent. Aucun appel vers LinkedIn.
 */
final class OpposerProspect
{
    public function __construct(
        private readonly ?RegistreOppositionLinkedin $registreLinkedin = null,
        private readonly ?RegistreOppositionManuel $registreAdresse = null,
        private readonly ?DepotProspects $depot = null,
    ) {}

    /**
     * @return array{etat: string, sans_effet: bool, rejeu: bool}
     *
     * @throws RuntimeException prospect introuvable, ou une étape a échoué (tout est annulé)
     */
    public function opposer(string $workspaceId, string $prospectId, string $cleIdempotence, string $auteur): array
    {
        try {
            return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $prospectId, $cleIdempotence, $auteur): array {
                return DB::transaction(function () use ($workspaceId, $prospectId, $cleIdempotence, $auteur): array {
                    $p = DB::table('pl_prospects')->where('workspace_id', $workspaceId)->where('id', $prospectId)->lockForUpdate()->first();
                    if ($p === null) {
                        throw new RuntimeException('Prospect introuvable.');
                    }
                    ($this->registreLinkedin ?? new RegistreOppositionLinkedin)->inscrire($workspaceId, 'https://www.linkedin.com/in/' . $p->linkedin_slug, 'opposition de la personne (file LinkedIn)', $auteur, 'prospection_linkedin');

                    $adresse = $p->contact_id === null ? null : DB::table('contacts')
                        ->where('workspace_id', $workspaceId)->where('id', $p->contact_id)->value('email');
                    if (is_string($adresse) && str_contains($adresse, '@')) {
                        ($this->registreAdresse ?? new RegistreOppositionManuel)->inscrire($workspaceId, 'adresse', $adresse, 'opposition de la personne (file LinkedIn)', $auteur);
                    }
                    foreach ($this->autresAdresses($workspaceId, (string) $p->linkedin_slug, $p->contact_id === null ? null : (int) $p->contact_id) as $autre) {
                        ($this->registreAdresse ?? new RegistreOppositionManuel)->inscrire($workspaceId, 'adresse', $autre, 'opposition de la personne (file LinkedIn)', $auteur);
                    }

                    return ($this->depot ?? new DepotProspects)->appliquerGeste($workspaceId, $prospectId, 'opposition', $cleIdempotence, $auteur);
                });
            });
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable) {
            throw new RuntimeException('Opposition impossible à enregistrer : rien n’a été écrit.');
        }
    }

    /**
     * Les adresses des AUTRES contacts du même profil, quand elles ne sont qu'à elle. Une adresse portée aussi par un contact sans ce profil
     * (corbeille comprise), un journaliste d'un autre profil, une fiche ou un média (boîte générale) pourrait être celle de quelqu'un d'autre :
     * au doute, elle n'est pas inscrite, et le profil seul la ferme là où il est lu.
     *
     * @return list<string>
     */
    private function autresAdresses(string $workspaceId, string $slug, ?int $sauf): array
    {
        $contacts = (new Rapprochement)->contactsDuProfil($workspaceId, $slug);
        $siens = array_keys($contacts);
        unset($contacts[$sauf]);
        $adresses = [];
        foreach ($contacts as $email) {
            $adresse = mb_strtolower(trim((string) $email));
            if (str_contains($adresse, '@')) {
                $adresses[$adresse] = $adresse;
            }
        }
        $partagee = static fn (string $a): bool => (bool) DB::selectOne(
            'SELECT EXISTS (SELECT 1 FROM contacts WHERE workspace_id = ? AND email = ?::citext AND NOT id = ANY(?::bigint[]))
            OR EXISTS (SELECT 1 FROM companies WHERE workspace_id = ? AND lower(btrim(email_generic)) = ?)
            OR EXISTS (SELECT 1 FROM media WHERE workspace_id = ? AND lower(btrim(email::text)) = ?)
            OR EXISTS (SELECT 1 FROM journalists WHERE workspace_id = ? AND lower(btrim(email::text)) = ? AND linkedin_slug IS DISTINCT FROM ?) AS oui',
            [$workspaceId, $a, '{' . implode(',', $siens) . '}', $workspaceId, $a, $workspaceId, $a, $workspaceId, $a, $slug],
        )->oui;

        return array_values(array_filter($adresses, static fn (string $a): bool => ! $partagee($a)));
    }
}
