<?php

namespace App\Envoi\Serveur;

use App\Crm\Joignabilite\RecalculCible;
use App\Envoi\Conformite\InformationDonnee;
use App\Envoi\Contrat\EvenementEnvoi;
use App\Envoi\Depot\PreuveLecture;
use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Envoi\Imap\RegistreMessagesEnvoyesDb;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Retours\AppliquerRetour;
use App\Envoi\Serveur\Contrat\EvenementSuivi;
use App\Envoi\Serveur\Contrat\TireurEvenements;
use App\Envoi\Temoins\EssaiTemoins;
use App\Socle\Alertes\Alerte;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * ENV-L1-EVT — tire les événements d'UNE source et les range dans `envoi_evenements_serveur`.
 * Le curseur est `max(sequence)` de l'époque mémorisée : chaque événement est écrit avec ses effets dans la MÊME
 * transaction, donc un arrêt au milieu d'un lot reprend au premier événement non traité.
 * Un rebond dur MET À L'ÉCART l'adresse (`email_suppressions`, empreinte seule, rien n'est supprimé) et nourrit les
 * freins ; en observation (K7 : 50 premiers par espace) il nourrit les freins, mais sa mise à l'écart attend une validation
 * humaine (`envoi:rebonds-observes`). Le contrat ne donne pas la date de l'événement : un rattrapage compte les rebonds au
 * jour de réception (prudent : le frein peut serrer plus tôt, jamais plus tard).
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
        $signaux = [];
        try {
            for ($lot = 0; $lot < self::LOTS_MAX; $lot++) {
                [$recus, $nouveaux] = $this->unLot($ws, $source, false, $signaux);
                // Lot plein : il en reste, même si un autre tirage vient de ranger ce lot-ci. La mesure n'est à jour qu'à la fin.
                $fini = $recus < ClientServeurEnvoiHmac::MAX_EVENEMENTS;
                PreuveLecture::noter($ws, PreuveLecture::EVENEMENTS, $source, $fini);
                if ($fini || $nouveaux === 0) {
                    break;
                }
            }
        } finally {
            $this->signaler($ws, $source, $signaux); // même si un lot suivant échoue : ces événements ne reviendront pas
        }

        return $signaux['nouveaux'] ?? 0;
    }

    /**
     * Reprise demandée par un humain : vide TOUT le retard, sans la borne des 72 h, alors que le tirage est encore arrêté.
     * À n'appeler que sous `sousVerrou()` : deux reprises mêlées, l'époque changeant entre la lecture du curseur et l'appel,
     * sauteraient des événements en silence. L'appelant ne le débloque qu'au retour : une exception le laisse arrêté, et la relance continue où on en était.
     * L'époque mémorisée ne change que si la passerelle en a une autre. Ce que la passerelle a déjà purgé est perdu : la perte
     * est rangée (`perte:<de>-<à>`, type `inconnu`, au numéro de la borne) pour que le curseur la dépasse, et rendue.
     *
     * @return array{nouveaux: int, perdus: int}
     */
    public function rattraper(string $ws, string $source): array
    {
        $signaux = [];
        $bascule = false;
        try {
            while (true) {
                $avant = $this->curseur($ws, $source);
                try {
                    [$recus] = $this->unLot($ws, $source, true, $signaux);
                } catch (EpoqueServeurChangee $e) {
                    if ($bascule) {
                        throw ServeurEnvoiRefuse::motif('l’époque change à chaque appel (plusieurs bases derrière la même adresse ?).');
                    }
                    $bascule = true;
                    $this->memoriserEpoque($ws, $source, $e->epoque);

                    continue;
                } catch (SequenceServeurPerdue $e) {
                    if ($avant === null || $e->curseurMinimal === null || $e->curseurMinimal <= (int) $avant) {
                        throw $e;
                    }
                    $this->rangerPerte($ws, $source, (int) $avant, $e->curseurMinimal, $signaux);

                    continue;
                }
                if ($recus < ClientServeurEnvoiHmac::MAX_EVENEMENTS) {
                    break;
                }
                if ($this->curseur($ws, $source) === $avant) {
                    throw ServeurEnvoiRefuse::motif('le curseur n’avance plus.');
                }
            }
        } finally {
            $this->signaler($ws, $source, $signaux);
        }

        return ['nouveaux' => $signaux['nouveaux'] ?? 0, 'perdus' => $signaux['perdus'] ?? 0];
    }

    /**
     * @param  array<string, int>  $signaux
     * @return array{int, int} événements reçus, événements nouveaux
     */
    private function unLot(string $ws, string $source, bool $reprise, array &$signaux): array
    {
        $curseur = $this->curseur($ws, $source);
        $suite = $this->tireur->tirer($ws, $source, $curseur, ClientServeurEnvoiHmac::MAX_EVENEMENTS, now()->toDateTimeImmutable()->modify('-30 days'), $reprise);
        $evenements = $suite->evenements;
        if (! $reprise && count($evenements) >= ClientServeurEnvoiHmac::MAX_EVENEMENTS) {
            PreuveLecture::noter($ws, PreuveLecture::EVENEMENTS, $source, false); // il en reste : à dire AVANT de ranger ce lot
        }
        usort($evenements, static fn (EvenementSuivi $a, EvenementSuivi $b): int => $a->seq <=> $b->seq);
        // La passerelle numérote sans trou par espace : si la suite ne commence pas juste après le curseur (début purgé, compris
        // quand il ne reste aucun événement), ce qui manque ne viendra plus. Rangé AVANT le lot, jamais passé sous silence.
        $connu = (int) ($curseur ?? 0);
        $dernierManquant = $evenements !== [] ? $evenements[0]->seq - 1 : (ctype_digit($suite->curseurSuivant ?? '') ? (int) $suite->curseurSuivant : $connu);
        if ($dernierManquant > $connu) {
            $this->rangerPerte($ws, $source, $connu, $dernierManquant, $signaux);
        }
        $nouveaux = 0;
        foreach ($evenements as $e) {
            $signes = $this->ranger($ws, $source, (string) $suite->epoque, $e);
            if ($signes === null) {
                continue;
            }
            $nouveaux++;
            foreach (['nouveaux', ...$signes] as $signe) {
                $signaux[$signe] = ($signaux[$signe] ?? 0) + 1;
            }
        }

        return [count($evenements), $nouveaux];
    }

    /** @param array<string, int> $signaux */
    private function signaler(string $ws, string $source, array $signaux): void
    {
        // Source et espace dans le TITRE : le regroupement des alertes ne compare que lui.
        $ou = self::ou($ws, $source);
        if (($signaux['alerte_config'] ?? 0) > 0) {
            $this->alerte->envoyer("Serveur d’envoi : authentification à corriger ({$ou})", "{$signaux['alerte_config']} refus lié(s) à SPF, DKIM ou DMARC.", 'envoi', 'critique');
        }
        if (($signaux['a_rattacher'] ?? 0) > 0) {
            $this->alerte->envoyer("Rebonds durs à rattacher ({$ou})", "{$signaux['a_rattacher']} rebond(s) dur(s) sans destinataire retrouvé : comptés dans les freins, aucune adresse mise à l’écart. Liste : envoi:rebonds-observes.", 'envoi', 'attention');
        }
        if (($signaux['observation'] ?? 0) > 0) {
            $this->alerte->envoyer("Rebonds durs à valider ({$ou})", "{$signaux['observation']} rebond(s) dur(s) en observation : comptés dans les freins, mise à l’écart en attente (envoi:rebonds-observes --appliquer).", 'envoi', 'attention');
        }
    }

    /**
     * Une seule reprise à la fois par espace et par source. Verrou de SESSION PostgreSQL (pas de transaction : elle resterait
     * ouverte pendant les appels réseau, que le client refuse) ; la mort du processus le rend. Déjà pris : null, rien n'est fait.
     *
     * @template T
     *
     * @param  \Closure(): T  $f
     * @return T|null
     */
    public static function sousVerrou(string $ws, string $source, \Closure $f): mixed
    {
        $cle = [self::cleVerrou($ws, $source)];
        if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', $cle)->ok) {
            return null;
        }
        try {
            return $f();
        } finally {
            try {
                DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', $cle);
            } catch (\Throwable) {
                // Connexion perdue : le verrou l'est aussi. Ne masque pas l'erreur d'origine.
            }
        }
    }

    public static function cleVerrou(string $ws, string $source): string
    {
        return "envoi:tirage:reprise:{$ws}:{$source}";
    }

    public static function ou(string $ws, string $source): string
    {
        return "source {$source}, espace " . substr($ws, 0, 8);
    }

    private function memoriserEpoque(string $ws, string $source, string $epoque): void
    {
        WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)->update(['epoque_passerelle' => $epoque]));
    }

    /** @param array<string, int> $signaux */
    private function rangerPerte(string $ws, string $source, int $apres, int $borne, array &$signaux): void
    {
        $signaux['perdus'] = ($signaux['perdus'] ?? 0) + $borne - $apres;
        WorkspaceContext::run($ws, fn () => DB::table('envoi_evenements_serveur')->insertOrIgnore([
            'workspace_id' => $ws, 'source' => $source, 'sequence' => $borne, 'event_id' => 'perte:' . ($apres + 1) . '-' . $borne, 'type' => 'inconnu', 'id_injection' => '',
            'epoque' => DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('source', $source)->value('epoque_passerelle'),
        ]));
        $this->alerte->envoyer('Événements du serveur d’envoi définitivement perdus (' . self::ou($ws, $source) . ')', 'Numéros ' . ($apres + 1) . " à {$borne} jamais lus (purgés, ou trop anciens pour ce tirage) : des rebonds durs peuvent manquer.", 'envoi', 'critique');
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

    /** @return ?list<string> signaux de l'événement ; null s'il était déjà rangé (aucun effet rejoué) */
    private function ranger(string $ws, string $source, string $epoque, EvenementSuivi $e): ?array
    {
        return WorkspaceContext::run($ws, fn (): ?array => DB::transaction(function () use ($ws, $source, $epoque, $e): ?array {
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
                return null;
            }
            $essai = EssaiTemoins::cleDeLInjection($ws, $e->idInjection);
            // Art. 14 : livré = personne informée ; rebond = elle ne l'a pas été. Après la mise à l'écart et avant les freins, comme la relève.
            if ($type === 'rebond_dur') {
                // Un essai rejeté ne condamne pas le témoin : il ne pourrait plus jamais être servi. Les freins, eux, jouent.
                if ($sha !== null && ! $e->observation && $essai === null) {
                    ListeSuppression::inscrireEmpreinte($sha, ListeSuppression::REBOND_DUR, 'serveur-envoi:' . $source);
                    $adresse === null ? RecalculCible::empreinte($ws, $sha) : RecalculCible::adresses([$adresse]);
                }
                (new InformationDonnee)->rebond($ws, $e->idInjection);
                // Freins DÈS LE PREMIER rebond, observation comprise (décision du responsable du projet) : un frein est réversible.
                $this->freins->appliquer($ws, new EvenementEnvoi($e->id, 'rebond_dur', $e->idInjection, $adresse ?? ''));
            } elseif (in_array($e->type, ['rebond_mou', 'inconnu', 'alerte_config'], true)) { // « inconnu » : échec sans règle ; pas un type futur
                (new InformationDonnee)->rebond($ws, $e->idInjection);
            } elseif ($type === 'livre') {
                (new InformationDonnee)->livre($ws, $e->idInjection);
                if ($essai !== null) {
                    $this->noterEssaiLivre($ws, $essai);
                }
            }

            return array_keys(array_filter([
                'alerte_config' => $type === 'alerte_config',
                'a_rattacher' => $type === 'rebond_dur' && $sha === null,
                'observation' => $type === 'rebond_dur' && $sha !== null && $e->observation && $essai === null,
            ]));
        }));
    }

    /** Essai du jour arrivé chez le fournisseur du témoin : une ligne `temoins_essai_livre` par clé, datée du jour de la clé. */
    private function noterEssaiLivre(string $ws, string $cle): void
    {
        $jour = substr($cle, 7, 10);
        if (! DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'temoins_essai_livre')->where('jour', $jour)->whereRaw("details::jsonb->>'cle' = ?", [$cle])->exists()) {
            DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => 'temoins_essai_livre', 'auteur' => 'tirage', 'details' => json_encode(['cle' => $cle], JSON_THROW_ON_ERROR), 'jour' => $jour]);
        }
    }
}
