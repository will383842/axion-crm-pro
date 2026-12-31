<?php

namespace App\Envoi\Temoins;

use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Opposition\FormesAdresse;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\TemoinRefuse;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dernier contrôle d'un message d'essai (`MessageAEnvoyer::$essaiTemoin`), seul à pouvoir partir AVANT le feu vert ; il continue après l'ouverture.
 *
 * Il tient, pendant le contrôle ET l'appel au serveur, le verrou de `envoi:temoins-off`, des décisions et de `envoi:temoins-on` : la sortie des
 * témoins passe avant (refus) ou après (le message était bien pour un témoin). Verrou de SESSION : aucune transaction ouverte pendant l'appel.
 * « Tout arrêter » n'attend jamais ce verrou ; il est relu ici, puis par l'adaptateur. Les points du feu vert sont lus par l'aiguilleur, dans l'appel.
 */
final class PorteTemoins
{
    /** Un message par témoin, par domaine et par jour ; par domaine, jamais plus que de témoins possibles, même si la liste change. */
    public const PLAFOND_JOUR = TemoinRefuse::PLAFOND;

    public function __construct(private readonly DepotSocle $depot) {}

    /** Essais permis aujourd'hui dans l'espace : {@see self::PLAFOND_JOUR} par domaine d'envoi inscrit (hors réseau). */
    public static function plafondDuJour(string $ws): int
    {
        return self::PLAFOND_JOUR * max(1, WorkspaceContext::run($ws, fn (): int => DB::table('envoi_domaines')
            ->where('workspace_id', $ws)->whereRaw("flux IS DISTINCT FROM 'reseau'")->count()));
    }

    /**
     * @param  Closure(): ResultatInjection  $appel  le seul appel au serveur
     *
     * @throws EnvoiRefuse rien n'est parti
     */
    public function remettre(MessageAEnvoyer $m, Closure $appel): ResultatInjection
    {
        $pris = false;
        try {
            try {
                $pris = (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', [DecisionFeuVert::cleVerrou($m->workspaceId)])->ok;
                if (! $pris) {
                    throw EnvoiRefuse::conditionNonRemplie('un geste sur le feu vert ou les témoins est en cours, relancer');
                }
                $this->exiger($m->workspaceId, $m->destinataire);
            } catch (EnvoiRefuse $e) {
                throw $e;
            } catch (Throwable $e) { // classe seulement : un message d'exception peut contenir une donnée de personne
                Log::error('envoi.essai_temoin : contrôle impossible, rien n’est parti.', ['workspace_id' => $m->workspaceId, 'erreur' => $e::class]);
                throw EnvoiRefuse::lectureImpossible('contrôle du témoin');
            }

            return $appel();
        } finally {
            if ($pris) {
                try {
                    DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [DecisionFeuVert::cleVerrou($m->workspaceId)]);
                } catch (Throwable) {
                    // Connexion perdue : le verrou l'est aussi. Ne masque pas l'issue de l'envoi.
                }
            }
        }
    }

    private function exiger(string $ws, string $adresse): void
    {
        if ($this->depot->toutArreter($ws)) {
            throw EnvoiRefuse::toutArreter();
        }
        // Après l'ouverture : seulement sous le feu vert en vigueur, celui sous lequel les témoins ont été quittés.
        if (! $this->depot->modeTemoins($ws) && ! self::sortiSousLAccordEnVigueur($ws)) {
            throw EnvoiRefuse::conditionNonRemplie('mode témoins éteint sans feu vert en vigueur');
        }
        if (! $this->depot->estTemoin($ws, $adresse)) {
            throw EnvoiRefuse::horsTemoins();
        }
        // Tous les espaces, corbeille comprise, chacun sous son contexte (RLS) : une personne connue ou opposée ailleurs l'est aussi ici.
        $espaces = WorkspaceContext::runWithoutScope('essai aux témoins : liste des espaces à interroger', fn (): array => DB::table('workspaces')->orderByRaw('deleted_at IS NOT NULL')->orderBy('id')->pluck('id')->map(strval(...))->all());
        foreach (array_unique([$ws, ...$espaces]) as $espace) {
            WorkspaceContext::run($espace, function () use ($espace, $adresse): void {
                if ($this->depot->adresseOpposee($espace, $adresse) || EnvoiAutorise::adresseOpposee($espace, $adresse)) {
                    throw EnvoiRefuse::opposition();
                }
                if (self::connueDuCrm($espace, $adresse)) {
                    throw EnvoiRefuse::conditionNonRemplie('l’adresse du témoin est aussi celle d’une fiche du CRM');
                }
            });
        }
    }

    /** Dernière décision = « accorde » ET dernière sortie des témoins (`temoins_off`) faite sous cette décision. */
    private static function sortiSousLAccordEnVigueur(string $ws): bool
    {
        return WorkspaceContext::run($ws, function () use ($ws): bool {
            $d = DB::table('envoi_feu_vert_decisions')->where('workspace_id', $ws)->orderByDesc('id')->first(['id', 'decision']);
            $sortie = json_decode((string) DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'temoins_off')->orderByDesc('id')->value('details'), true);

            return $d !== null && $d->decision === 'accorde' && is_array($sortie) && ($sortie['decision'] ?? null) === (int) $d->id;
        });
    }

    /**
     * Une adresse du CRM inscrite témoin par erreur ne reçoit rien : contact, entreprise, personne (même réduite à son empreinte), presse, santé,
     * vivier, prospect collecté, inscription à une campagne, apporteur du réseau. Fiches à la corbeille comprises. Comparée sans espaces ni alias (`x+y@`).
     */
    public static function connueDuCrm(string $ws, string $adresse): bool
    {
        $formes = FormesAdresse::sansAlias($adresse);
        $empreintes = array_map(ListeSuppression::empreinte(...), array_values(array_unique([...FormesAdresse::variantes($adresse), ...$formes])));
        $sources = [
            'contacts' => 'email', 'companies' => 'email_generic', 'personnes' => 'email', 'journalists' => 'email', 'media' => 'email',
            'health_practitioners' => 'email', 'candidates' => 'email',
        ];
        foreach ($sources as $table => $colonne) {
            // `strpos` : la condition des index `*_adresse_sans_alias` (contacts, companies).
            if (DB::table($table)->where('workspace_id', $ws)->whereRaw("strpos({$colonne}::text, '@') > 0")->whereIn(DB::raw(FormesAdresse::sansAliasSql($colonne)), $formes)->exists()) {
                return true;
            }
        }
        foreach (['personnes' => 'email_hash', 'commerciaux_collectes' => 'email_empreinte', 'envoi_inscriptions' => 'empreinte_adresse'] as $table => $colonne) {
            if (DB::table($table)->where('workspace_id', $ws)->whereIn($colonne, $empreintes)->exists()) {
                return true;
            }
        }

        // Un apporteur du réseau n'est connu que par ses empreintes, dans un autre espace.
        return GardeApporteurs::lire([$adresse])['connues'] !== [];
    }
}
