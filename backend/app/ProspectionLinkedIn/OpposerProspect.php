<?php

namespace App\ProspectionLinkedIn;

use App\Crm\Opposition\FormesAdresse;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * PONT-LINKEDIN LI-C — geste « opposition » d'un prospect, EN UNE TRANSACTION et dans l'ordre : registre LinkedIn, puis (fiche
 * rattachée avec adresse) registre manuel d'adresse — ce qui prévient le site —, puis état `ecarte` et journal. Une erreur à
 * n'importe quelle étape annule TOUT (le registre fait foi : rien d'à moitié écrit) et lève `RuntimeException` (échec fermé).
 * ENSUITE seulement, à part, l'adresse des autres contacts du même profil : un échec y est journalisé et n'annule jamais le refus ; un rejeu
 * complète. Une adresse que le registre n'accepte pas est écartée : le profil, lui, est inscrit et la ferme là où il est lu.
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
                $resultat = DB::transaction(function () use ($workspaceId, $prospectId, $cleIdempotence, $auteur): array {
                    $p = DB::table('pl_prospects')->where('workspace_id', $workspaceId)->where('id', $prospectId)->lockForUpdate()->first();
                    if ($p === null) {
                        throw new RuntimeException('Prospect introuvable.');
                    }
                    ($this->registreLinkedin ?? new RegistreOppositionLinkedin)->inscrire($workspaceId, 'https://www.linkedin.com/in/' . $p->linkedin_slug, 'opposition de la personne (file LinkedIn)', $auteur, 'prospection_linkedin');

                    $adresse = $p->contact_id === null ? null : DB::table('contacts')
                        ->where('workspace_id', $workspaceId)->where('id', $p->contact_id)->value('email');
                    if (self::acceptee($adresse) !== null) {
                        $this->inscrireAdresse($workspaceId, (string) $adresse, $auteur);
                    }

                    return ($this->depot ?? new DepotProspects)->appliquerGeste($workspaceId, $prospectId, 'opposition', $cleIdempotence, $auteur);
                });
                $this->inscrireLesAutres($workspaceId, $prospectId, $auteur);

                return $resultat;
            });
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable) {
            throw new RuntimeException('Opposition impossible à enregistrer : rien n’a été écrit.');
        }
    }

    /** L'adresse telle que le registre la prend, ou null s'il la refuse (partie locale ou domaine accentués, champ incomplet ou double). */
    private static function acceptee(mixed $adresse): ?string
    {
        try {
            return is_string($adresse) ? RegistreOppositionManuel::normaliser('adresse', $adresse) : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function inscrireAdresse(string $workspaceId, string $adresse, string $auteur): void
    {
        ($this->registreAdresse ?? new RegistreOppositionManuel)->inscrire($workspaceId, 'adresse', $adresse, 'opposition de la personne (file LinkedIn)', $auteur);
    }

    private function inscrireLesAutres(string $workspaceId, string $prospectId, string $auteur): void
    {
        foreach ($this->sansAnnuler($workspaceId, $prospectId, fn (): array => $this->autresAdresses($workspaceId, $prospectId)) ?? [] as $adresse) {
            $this->sansAnnuler($workspaceId, $prospectId, function () use ($workspaceId, $adresse, $auteur): bool {
                $this->inscrireAdresse($workspaceId, $adresse, $auteur);

                return true;
            });
        }
    }

    /**
     * Le refus est déjà enregistré : rien ici ne l'annule. Chaque étape a sa transaction ; l'erreur, qui peut citer une adresse, n'est pas recopiée.
     *
     * @template T
     *
     * @param  Closure(): T  $etape
     * @return T|null
     */
    private function sansAnnuler(string $workspaceId, string $prospectId, Closure $etape): mixed
    {
        try {
            return DB::transaction($etape);
        } catch (Throwable $e) {
            Log::warning('prospection_linkedin.opposition : refus enregistré, adresses des autres contacts à compléter', ['workspace_id' => $workspaceId, 'prospect_id' => $prospectId, 'exception' => $e::class, 'code' => (string) $e->getCode()]);

            return null;
        }
    }

    /**
     * Les adresses des AUTRES contacts du même profil, quand elles ne sont qu'à elle. Une adresse portée aussi, sous n'importe quelle écriture
     * (espace, casse, alias), par un contact sans ce profil (corbeille comprise), un journaliste d'un autre profil, une fiche ou un média (boîte
     * générale) pourrait être celle de quelqu'un d'autre : au doute, elle n'est pas inscrite, et le profil seul la ferme là où il est lu.
     *
     * @return list<string>
     */
    private function autresAdresses(string $workspaceId, string $prospectId): array
    {
        $p = DB::table('pl_prospects')->where('workspace_id', $workspaceId)->where('id', $prospectId)->first(['linkedin_slug', 'contact_id']);
        $contacts = $p === null ? [] : (new Rapprochement)->contactsDuProfil($workspaceId, (string) $p->linkedin_slug);
        $siens = '{' . implode(',', array_keys($contacts)) . '}';
        unset($contacts[(int) ($p->contact_id ?? 0)]);
        $formes = $motifs = [];
        foreach (array_unique(array_filter(array_map(self::acceptee(...), $contacts))) as $adresse) {
            $formes[$adresse] = FormesAdresse::sansAlias($adresse);
            array_push($motifs, ...array_map(FormesAdresse::motifSql(...), $formes[$adresse]));
        }
        if ($p === null || $formes === []) {
            return [];
        }
        $tableau = static fn (array $v): string => '{' . implode(',', array_map(static fn (string $x): string => '"' . addcslashes($x, '"\\') . '"', array_values(array_unique($v)))) . '}';
        [$motifs, $toutes] = [$tableau($motifs), $tableau(array_merge(...array_values($formes)))];
        // Le motif d'abord : simple, il écarte presque toutes les lignes avant la mise en forme.
        $lire = static fn (string $table, string $colonne, string $sauf = ''): string => 'SELECT f FROM (SELECT ' . FormesAdresse::sansAliasSql($colonne) . " AS f FROM {$table}
            WHERE workspace_id = ? AND lower({$colonne}::text) LIKE ANY(?::text[]){$sauf} OFFSET 0) x WHERE f = ANY(?::text[])";
        $partagees = array_column(DB::select(
            $lire('contacts', 'email', ' AND NOT id = ANY(?::bigint[])') . ' UNION ' . $lire('companies', 'email_generic') . ' UNION ' . $lire('media', 'email')
                . ' UNION ' . $lire('journalists', 'email', ' AND linkedin_slug IS DISTINCT FROM ?'), // corbeille comprise (`deleted_at` non filtré)
            [$workspaceId, $motifs, $siens, $toutes, $workspaceId, $motifs, $toutes, $workspaceId, $motifs, $toutes, $workspaceId, $motifs, $p->linkedin_slug, $toutes],
        ), 'f');

        return array_map('strval', array_keys(array_filter($formes, static fn (array $f): bool => array_intersect($f, $partagees) === [])));
    }
}
