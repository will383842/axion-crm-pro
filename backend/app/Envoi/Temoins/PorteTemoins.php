<?php

namespace App\Envoi\Temoins;

use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\TemoinRefuse;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dernier contrôle d'un message d'essai (`MessageAEnvoyer::$essaiTemoin`), seul à pouvoir partir AVANT le feu vert.
 *
 * Il tient, pendant le contrôle ET l'appel au serveur, le verrou de `envoi:temoins-off`, des décisions et de `envoi:temoins-on` : la sortie des
 * témoins passe avant (refus) ou après (le message était bien pour un témoin). Verrou de SESSION : aucune transaction ouverte pendant l'appel.
 * « Tout arrêter » n'attend jamais ce verrou ; il est relu ici, puis par l'adaptateur. Les points du feu vert sont lus par l'aiguilleur, dans l'appel.
 */
final class PorteTemoins
{
    /** Un message par témoin et par jour ; jamais plus que de témoins possibles, même si la liste change dans la journée. */
    public const PLAFOND_JOUR = TemoinRefuse::PLAFOND;

    public function __construct(private readonly DepotSocle $depot) {}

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
        if (! $this->depot->modeTemoins($ws)) {
            throw EnvoiRefuse::conditionNonRemplie('mode témoins éteint');
        }
        if (! $this->depot->estTemoin($ws, $adresse)) {
            throw EnvoiRefuse::horsTemoins();
        }
        if ($this->depot->adresseOpposee($ws, $adresse)) {
            throw EnvoiRefuse::opposition();
        }
        if (self::connueDuCrm($ws, $adresse)) {
            throw EnvoiRefuse::conditionNonRemplie('l’adresse du témoin est aussi celle d’une fiche du CRM');
        }
    }

    /**
     * Une adresse du CRM inscrite témoin par erreur ne reçoit rien : contact, entreprise, personne, presse, santé, vivier, prospect collecté,
     * inscription à une campagne. Fiches à la corbeille comprises. Lectures par index, dans l'espace.
     */
    private static function connueDuCrm(string $ws, string $adresse): bool
    {
        $a = mb_strtolower(trim($adresse));
        $e = ListeSuppression::empreinte($a);
        $clair = ['contacts', 'personnes', 'journalists', 'media', 'health_practitioners', 'candidates'];
        $sql = array_map(static fn (string $t): string => "SELECT 1 FROM {$t} WHERE workspace_id = ? AND email = ?::citext", $clair);
        $sql[] = "SELECT 1 FROM companies WHERE workspace_id = ? AND email_generic IS NOT NULL AND email_generic <> '' AND lower(btrim(email_generic)) = ?";
        $sql[] = 'SELECT 1 FROM commerciaux_collectes WHERE workspace_id = ? AND email_empreinte = ?';
        $sql[] = 'SELECT 1 FROM envoi_inscriptions WHERE workspace_id = ? AND empreinte_adresse = ?';
        $valeurs = [];
        foreach ([...array_fill(0, count($clair) + 1, $a), $e, $e] as $v) {
            array_push($valeurs, $ws, $v);
        }

        return WorkspaceContext::run($ws, fn (): bool => DB::select('SELECT 1 WHERE EXISTS (' . implode(') OR EXISTS (', $sql) . ')', $valeurs) !== []);
    }
}
