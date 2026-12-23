<?php

namespace App\Envoi\Serveur;

use App\Envoi\Contrat\EvenementEnvoi;
use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Envoi\Imap\RegistreMessagesEnvoyesDb;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Retours\AppliquerRetour;
use App\Envoi\Serveur\Contrat\EvenementSuivi;
use App\Envoi\Serveur\Contrat\TireurEvenements;
use App\Socle\Alertes\Alerte;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * ENV-L1-EVT — tire les événements d'UNE source et les range dans `envoi_evenements_serveur`.
 * Le curseur est `max(sequence)` de l'époque mémorisée : chaque événement est écrit avec ses effets dans la MÊME
 * transaction, donc un arrêt au milieu d'un lot reprend au premier événement non traité.
 * Un rebond dur MET À L'ÉCART l'adresse (`email_suppressions`, empreinte seule, rien n'est supprimé) et nourrit les
 * freins ; en observation (K7 : 50 premiers par espace) il est seulement rangé.
 */
final class TirageEvenements
{
    public const TYPES = ['reception', 'livre', 'rebond_dur', 'rebond_mou', 'report', 'inconnu', 'alerte_config'];

    /** Lots au plus par passage : le suivant (une minute après) continue. */
    private const LOTS_MAX = 10;

    public function __construct(
        private readonly TireurEvenements $tireur,
        private readonly AppliquerRetour $freins,
        private readonly Alerte $alerte,
    ) {}

    /** @return int nombre d'événements nouveaux */
    public function tirer(string $ws, string $source): int
    {
        $nouveaux = 0;
        $configuration = 0;
        for ($lot = 0; $lot < self::LOTS_MAX; $lot++) {
            $suite = $this->tireur->tirer($ws, $source, $this->curseur($ws, $source), ClientServeurEnvoiHmac::MAX_EVENEMENTS, now()->toDateTimeImmutable()->modify('-30 days'));
            $evenements = $suite->evenements;
            usort($evenements, static fn (EvenementSuivi $a, EvenementSuivi $b): int => $a->seq <=> $b->seq);
            $duLot = 0;
            foreach ($evenements as $e) {
                if ($this->ranger($ws, $source, (string) $suite->epoque, $e)) {
                    $duLot++;
                    $configuration += $e->type === 'alerte_config' ? 1 : 0;
                }
            }
            $nouveaux += $duLot;
            if ($duLot === 0 || count($evenements) < ClientServeurEnvoiHmac::MAX_EVENEMENTS) {
                break;
            }
        }
        if ($configuration > 0) {
            $this->alerte->envoyer('Serveur d’envoi : authentification à corriger', "{$configuration} refus lié(s) à SPF, DKIM ou DMARC (source {$source}).", 'envoi', 'critique');
        }

        return $nouveaux;
    }

    private function curseur(string $ws, string $source): ?string
    {
        return WorkspaceContext::run($ws, function () use ($ws, $source): ?string {
            $epoque = DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)->value('epoque_passerelle');
            if ($epoque === null) {
                return null;
            }
            $max = DB::table('envoi_evenements_serveur')->where('workspace_id', $ws)->where('source', $source)->where('epoque', $epoque)->max('sequence');

            return $max === null ? null : (string) $max;
        });
    }

    /** @return bool faux si l'événement était déjà rangé (aucun effet rejoué) */
    private function ranger(string $ws, string $source, string $epoque, EvenementSuivi $e): bool
    {
        return WorkspaceContext::run($ws, fn (): bool => DB::transaction(function () use ($ws, $source, $epoque, $e): bool {
            // Type inconnu de la table : rangé « inconnu » plutôt que de bloquer le curseur pour toujours.
            $type = in_array($e->type, self::TYPES, true) ? $e->type : 'inconnu';
            $sha = $e->idInjection === '' ? null : (new RegistreMessagesEnvoyesDb(AdresseParEmpreinteCrm::trouver(...)))->empreinteParInjection($ws, $e->idInjection);
            $adresse = $sha === null ? null : AdresseParEmpreinteCrm::trouver($ws, $sha);
            $inseres = DB::table('envoi_evenements_serveur')->insertOrIgnore([
                'workspace_id' => $ws, 'source' => $source, 'epoque' => $epoque, 'sequence' => $e->seq, 'event_id' => $e->id,
                'type' => $type, 'id_injection' => $e->idInjection, 'observation' => $e->observation,
                'empreinte_destinataire' => $adresse === null ? null : EmpreinteRegistre::calculer($ws, $adresse),
            ]);
            if ($inseres === 0) {
                return false;
            }
            if ($type === 'rebond_dur' && ! $e->observation) {
                if ($sha !== null) {
                    ListeSuppression::inscrireEmpreinte($sha, ListeSuppression::REBOND_DUR, 'serveur-envoi:' . $source);
                }
                $this->freins->appliquer($ws, new EvenementEnvoi($e->id, 'rebond_dur', $e->idInjection, $adresse ?? ''));
            }

            return true;
        }));
    }
}
