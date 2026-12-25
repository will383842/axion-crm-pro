<?php

namespace App\Envoi\Restauration;

use App\Envoi\Campagnes\GestesCampagne;
use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Imap\BoitesFourreTout;
use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\JourEnvoi;
use App\Envoi\Reponses\DepartReponse;
use App\Envoi\Sequence\DepotSequences;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\JournalCommandes;
use App\Envoi\Serveur\TirageEvenements;
use App\Envoi\Temoins\RetourTemoins;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Rattrapage après restauration, REJOUABLE (tout est idempotent). Ordre voulu : journal hors base d'abord (il rend le registre des messages
 * partis, sans lequel ni une réponse ni un rebond ne se rattachent), puis boîtes IMAP, puis événements du serveur.
 * Ce qui n'a pas pu être repris est un TROU : le témoin n'est pas posé, donc la porte d'envoi reste fermée.
 */
final class Rattrapage
{
    /** Verrou de session PostgreSQL : un seul rattrapage à la fois, et aucune réouverture aux témoins pendant ce temps. */
    public const VERROU = 'envoi:restauration-rattraper';

    /** @var list<string> phrases sans donnée personnelle */
    private array $trous = [];

    /** @var list<string> trous que la mise à l'écart de personnes ne règle pas : toujours fermé */
    private array $bloquants = [];

    /** @var array<string, int> */
    private array $compte = [];

    /** @var array<string, array<string, true>> espace => empreintes des départs impossibles à rejouer */
    private array $nonRejoues = [];

    public function __construct(
        private readonly TemoinBase $temoin,
        private readonly JournalHorsBase $journal,
        private readonly DepotSocle $depot,
        private readonly ToutArreter $arret,
        private readonly OpposerAdresse $opposer,
        private readonly RejeuRefus $refus,
        private readonly DepotSequences $sequences,
        private readonly GestesCampagne $campagnes,
        private readonly TirageEvenements $tirage,
        private readonly ClientServeurEnvoiHmac $client,
        private readonly RetourTemoins $temoins,
    ) {}

    /**
     * @param  ?DateTimeImmutable  $repriseLe  non nul : l'opérateur accepte les trous restants. Toute personne connue qui a pu recevoir ou refuser est mise à
     *                                         l'écart, et l'envoi reste fermé jusqu'à cette date
     * @param  bool  $machineEntiere  le disque entier est revenu en arrière : le journal hors base a l'air complet mais ne l'est pas
     * @param  bool  $resteVerifie  l'opérateur atteste avoir revu ce qui n'est pas suivi (`CaptureRefus::NON_SUIVIES`)
     * @return array{trous: list<string>, compte: array<string, int>, ouvert: bool}
     */
    public function executer(DateTimeImmutable $sauvegardeLe, string $auteur, ?DateTimeImmutable $repriseLe = null, bool $machineEntiere = false, bool $resteVerifie = false): array
    {
        $ecarter = $repriseLe !== null;
        $this->trous = $machineEntiere ? ['toute la machine est revenue en arrière : le journal hors base a perdu la même période que la base'] : [];
        $this->bloquants = [];
        if (! $resteVerifie) {
            $this->bloquants[] = 'non suivi depuis la sauvegarde, à revoir à la main puis à attester par --reste-verifie : ' . implode(', ', array_unique(CaptureRefus::NON_SUIVIES));
        }
        $this->nonRejoues = [];
        $this->compte = ['temoins_allumes' => 0, 'campagnes_en_pause' => 0, 'sequences_en_pause' => 0, 'lignes_reprises' => 0, 'departs_retrouves' => 0, 'departs_sans_inscription' => 0, 'espaces_disparus' => 0, 'boites_relues' => 0, 'stop_sans_message_opposes' => 0, 'evenements_serveur' => 0];
        $espaces = $this->espaces();
        foreach ($espaces as $ws) {
            $this->arreter($ws, $auteur);
            $this->rallumerTemoins($ws, $auteur);
            WorkspaceContext::run($ws, fn () => $this->mettreEnPause($ws, $auteur));
        }
        $this->rejouerJournal($sauvegardeLe, $espaces);
        $relire = $this->nonRejoues === [] || $ecarter;
        if (! $relire) { // lue sans son message d'origine, une réponse serait rangée sans effet pour toujours
            $this->trous[] = 'boîtes et serveur d’envoi non relus : reprendre d’abord les messages partis ci-dessus';
        }
        foreach ($relire ? $espaces : [] as $ws) {
            WorkspaceContext::run($ws, function () use ($ws, $sauvegardeLe): void {
                $this->relireBoites($ws, $sauvegardeLe);
                $this->traiterNonRattaches($ws, $sauvegardeLe);
                $this->relireServeur($ws, $sauvegardeLe);
            });
        }
        if ($ecarter && $this->trous !== []) {
            $this->compte['personnes_ecartees'] = array_sum(array_map($this->ecarter(...), $espaces));
        }
        $ouvert = $this->bloquants === [] && ($this->trous === [] || $ecarter);
        $trous = [...$this->bloquants, ...$this->trous];
        foreach ($espaces as $ws) {
            $this->depot->journaliser($ws, JournalCommandes::RATTRAPAGE, $auteur, ['sauvegarde_le' => $sauvegardeLe->format('c'), 'trous' => $trous, 'ecarter' => $ecarter] + $this->compte);
        }
        Log::warning('[ENVOI] rattrapage après restauration.', ['trous' => count($trous), 'ouvert' => $ouvert] + $this->compte);
        if ($ouvert) {
            $this->temoin->constater($auteur, $repriseLe);
        }

        return ['trous' => $trous, 'compte' => $this->compte, 'ouvert' => $ouvert];
    }

    /**
     * « Tout arrêter », et la pause du serveur redemandée à CHAQUE passage : la base restaurée ne sait plus si elle a été posée, et
     * `envoi:reprendre` ne lève que ce que la base connaît. Serveur injoignable : un trou, le drapeau en base arrête déjà les nouveaux départs.
     */
    private function arreter(string $ws, string $auteur): void
    {
        try {
            $this->depot->toutArreter($ws) ? $this->arret->pauserServeur($ws) : $this->arret->armer($ws, $auteur);
        } catch (Throwable $e) {
            $panne = class_basename($e);
            $arme = $this->depot->toutArreter($ws);
            $arme ? $this->trous[] = "espace {$ws} : serveur d’envoi non mis en pause ({$panne})" : $this->bloquants[] = "espace {$ws} : « Tout arrêter » non armé ({$panne})";
        }
    }

    /**
     * Le mode témoins est un frein : rallumé après la sauvegarde, il serait oublié. Rallumé partout, même déjà allumé : le feu vert de la base restaurée ne
     * permet alors plus d'en sortir, il en faut un nouveau.
     */
    private function rallumerTemoins(string $ws, string $auteur): void
    {
        try {
            $this->temoins->activer($ws, $auteur, 'rattrapage après restauration de la base', 10);
            $this->compte['temoins_allumes']++;
        } catch (Throwable $e) {
            $this->bloquants[] = "espace {$ws} : mode témoins non rallumé (" . class_basename($e) . ')';
        }
    }

    /**
     * Les pauses posées après la sauvegarde sont perdues : tout ce qui est actif repart en pause, et chaque campagne se relève à la main.
     */
    private function mettreEnPause(string $ws, string $auteur): void
    {
        foreach (DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('statut', 'en_cours')->orderBy('id')->pluck('id') as $id) {
            $ok = $this->tenter(fn () => $this->campagnes->pause($ws, (string) $id, $auteur, null)); // le déclencheur met aussi sa séquence en pause
            $ok ? $this->compte['campagnes_en_pause']++ : $this->bloquants[] = "campagne {$id} : mise en pause impossible";
        }
        $actives = DB::select("SELECT s.id FROM envoi_sequences s WHERE s.workspace_id = ? AND COALESCE((SELECT g.geste FROM envoi_sequences_gestes g
            WHERE g.workspace_id = s.workspace_id AND g.sequence_id = s.id ORDER BY g.cree_le DESC, g.id DESC LIMIT 1), 'reprise') <> 'pause'
            AND EXISTS (SELECT 1 FROM envoi_sequence_etapes e WHERE e.workspace_id = s.workspace_id AND e.sequence_id = s.id) ORDER BY s.id", [$ws]);
        foreach ($actives as $s) {
            $ok = $this->tenter(fn () => $this->sequences->geste($ws, (string) $s->id, 'pause', $auteur));
            $ok ? $this->compte['sequences_en_pause']++ : $this->bloquants[] = "séquence {$s->id} : mise en pause impossible";
        }
    }

    /** @param  list<string>  $espaces */
    private function rejouerJournal(DateTimeImmutable $sauvegardeLe, array $espaces): void
    {
        $depuis = $sauvegardeLe->modify('-' . ReleveImap::FENETRE_RATTRAPAGE_JOURS . ' days');
        $debut = null;
        $departs = $inconnues = $disparus = [];
        $lignesPerdues = 0;
        $vivants = array_flip($espaces);
        $illisibles = $this->journal->lire(function (string $type, array $d, DateTimeImmutable $le) use ($depuis, $sauvegardeLe, $vivants, &$debut, &$departs, &$lignesPerdues, &$inconnues, &$disparus): void {
            if ($type === 'debut') {
                $debut ??= $le;
            }
            if ($le < $depuis) {
                return;
            }
            $ws = $d['ws'] ?? $d['ligne']['workspace_id'] ?? null;
            if ($ws !== null && ! isset($vivants[$ws])) {
                $disparus[(string) $ws] = true; // espace né après la sauvegarde : il n'existe plus, rien ne peut en partir

                return;
            }
            if ($type === 'depart') {
                $departs[(string) ($d['tentative'] ?? '')] = [$d, $le];
            } elseif ($type === 'refus') {
                unset($departs[(string) ($d['tentative'] ?? '')]);
            } elseif ($type === 'inconnue' && $le >= $sauvegardeLe) {
                $inconnues[(string) $d['table']] = true;
            } elseif ($type === 'ligne') {
                $change = false;
                $ok = $this->tenter(function () use ($d, &$change): void {
                    $change = $this->refus->rejouer((string) $d['table'], (array) $d['ligne']);
                });
                $this->compte['lignes_reprises'] += $change ? 1 : 0;
                $lignesPerdues += $ok ? 0 : 1;
            }
        }, $depuis);
        $this->compte['espaces_disparus'] = count($disparus);
        $incomplet = $this->journal->incompletLe();
        if ($inconnues !== [] || ($incomplet !== null && $incomplet >= $sauvegardeLe)) {
            $this->trous[] = 'des refus écrits depuis la sauvegarde ne sont pas au journal (' . (implode(', ', array_keys($inconnues)) ?: 'écriture impossible ce jour-là') . ')';
        }
        if ($debut === null || $debut > $sauvegardeLe) {
            $this->trous[] = 'journal hors base absent ou commencé après la sauvegarde : des messages partis et des désinscriptions par le lien peuvent manquer';
        }
        if ($illisibles > 0) {
            $this->trous[] = "journal hors base : {$illisibles} ligne(s) illisible(s)";
        }
        if ($lignesPerdues > 0) {
            $this->trous[] = "{$lignesPerdues} refus du journal non repris";
        }
        $perdus = 0;
        foreach ($departs as [$d, $le]) {
            // Un départ sans refus CERTAIN est tenu pour parti : perdre un message plutôt que l'envoyer deux fois.
            if (! $this->tenter(fn () => WorkspaceContext::run((string) $d['ws'], fn () => $this->rejouerDepart($d, $le)))) {
                $perdus++;
                $this->nonRejoues[(string) $d['ws']][(string) $d['empreinte']] = true;
            }
        }
        if ($perdus > 0) {
            $this->trous[] = "{$perdus} message(s) parti(s) non repris au registre";
        }
    }

    /**
     * Rend au registre un message parti. Le séquenceur le reconnaît ensuite par son chemin ordinaire (« déjà parti ») : il conclut et passe à
     * l'étape suivante sans rappeler le serveur. Même identifiant d'injection : les rebonds et les réponses se rattachent.
     *
     * @param  array<string, mixed>  $d
     */
    private function rejouerDepart(array $d, DateTimeImmutable $le): void
    {
        if (isset($d['reponse'])) { // réponse écrite par une personne : ni inscription ni étape
            $this->compterPlace((string) $d['ws'], (string) $d['cle'], DepartReponse::rejouer($d, $le->format('c')), $le);
            $this->compte['departs_retrouves']++;

            return;
        }
        [$ws, $cle, $ins, $message, $depart] = [(string) $d['ws'], (string) $d['cle'], (object) $d['inscription'], (array) $d['message'], (array) $d['depart']];
        $inscrite = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $ins->id)->exists();
        DB::table('envoi_injections_locales')->insertOrIgnore($d['injection'] ?? ['workspace_id' => $ws, 'cle_idempotence' => $cle, 'adaptateur' => 'smtp']);
        $id = (string) ($d['injection']['id_injection'] ?? DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('cle_idempotence', $cle)->value('id_injection'));
        // Clé déjà reprise sous un autre identifiant : celui du message PARTI est ajouté à côté, c'est lui que citent les rebonds.
        DB::table('envoi_injections_locales')->insertOrIgnore(['workspace_id' => $ws, 'cle_idempotence' => $cle . '~parti', 'id_injection' => $id, 'adaptateur' => $d['injection']['adaptateur'] ?? 'smtp']);
        if ($inscrite) {
            DB::table('envoi_messages')->insertOrIgnore($message);
            // Inscription déjà close au journal : le séquenceur n'y reviendra pas, le message est conclu ici.
            $conclu = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $ins->id)->where('statut', '<>', 'active')->exists();
            DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $d['rang'])->whereIn('statut', ['reserve', 'reporte'])
                ->update(['statut' => $conclu ? 'envoye' : 'reserve', 'id_injection' => $conclu ? $id : null, 'refus' => null, 'message_id' => $message['message_id'], 'in_reply_to' => $message['in_reply_to'], 'maj_le' => $message['maj_le']]);
        } else {
            $this->compte['departs_sans_inscription']++;
        }
        DB::table('envoi_messages_envoyes')->insertOrIgnore([
            'workspace_id' => $ws, 'message_id_empreinte' => hash('sha256', 'mid:' . trim((string) $message['message_id'], " \t\r\n<>")),
            'id_injection' => $id, 'empreinte_destinataire' => $d['empreinte'],
        ]);
        DB::table('envoi_departs')->insertOrIgnore(['issue' => 'en_cours', 'motif_abandon' => null] + $depart);
        $auRegistre = DB::table('envoi_registre_envois as r')->join('envoi_departs as d', fn ($j) => $j->on('d.workspace_id', 'r.workspace_id')->on('d.id', 'r.depart_id'))
            ->where('d.workspace_id', $ws)->where('d.cle_depart', $cle)->exists();
        if (! $auRegistre) {
            Sequenceur::inscrireAuRegistre($ins, (int) $d['rang'], $le->format('c'));
            $this->compte['departs_retrouves']++;
        }
        $this->compterPlace($ws, $cle, $id, $le);
    }

    private function compterPlace(string $ws, string $cle, string $id, DateTimeImmutable $le): void
    {
        $jour = JourEnvoi::de($le); // la place compte dans le plafond de ce jour-là
        if ($this->depot->etatInjection($ws, $cle) === null) {
            $this->depot->reserverInjection($ws, $jour, $cle, $le);
        }
        $this->depot->concluireInjection($ws, $jour, $cle, 'acceptee', $id);
    }

    private function relireBoites(string $ws, DateTimeImmutable $sauvegardeLe): void
    {
        $boites = DB::table('envoi_boites')->where('workspace_id', $ws)->orderBy('id')->pluck('id')->map(fn ($b): string => (string) $b)->all();
        if ((string) config('envoi.fourre_tout.espace') === $ws) {
            $fourreTout = BoitesFourreTout::depuisConfig();
            $boites = array_values(array_unique([...$boites, ...array_values($fourreTout->boites)]));
            if ($fourreTout->ecartees > 0) {
                $this->trous[] = "{$fourreTout->ecartees} boîte(s) fourre-tout mal configurée(s), non relue(s)";
            }
        }
        foreach ($boites as $boite) {
            try {
                app(ReleveImap::class)->rattraper($ws, $boite, $sauvegardeLe);
                $this->compte['boites_relues']++;
            } catch (Throwable $e) {
                $this->trous[] = "boîte {$boite} non relue en entier (" . class_basename($e) . ')';
            }
        }
    }

    /** Un STOP dont le message d'origine reste introuvable vaut pour son expéditeur ; une plainte ou une menace demande un humain. */
    private function traiterNonRattaches(string $ws, DateTimeImmutable $sauvegardeLe): void
    {
        $lignes = DB::table('envoi_evenements as e')->where('e.workspace_id', $ws)->where('e.statut', 'a_rattacher')
            ->whereIn('e.classe', [ClasseRetour::Desinscription->value, ClasseRetour::Hostile->value])
            ->where('e.recu_le', '>=', $sauvegardeLe->modify('-' . ReleveImap::FENETRE_RATTRAPAGE_JOURS . ' days')->format('c'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('envoi_rattachements as r')->whereColumn('r.evenement_id', 'e.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('opt_out as o')->whereRaw('o.email_hash = e.empreinte_expediteur::text'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('email_suppressions as s')->whereRaw('s.email_hash = e.empreinte_expediteur::text'))
            ->distinct()->get(['e.classe', 'e.empreinte_expediteur']);
        $restent = 0;
        foreach ($lignes as $l) {
            if ($l->classe === ClasseRetour::Desinscription->value && $this->tenter(fn () => $this->opposer->executer($ws, trim((string) $l->empreinte_expediteur), EnregistrerOpposition::CANAL_RELEVE))) {
                $this->compte['stop_sans_message_opposes']++;
            } else {
                $restent++;
            }
        }
        if ($restent > 0) {
            $this->trous[] = "espace {$ws} : {$restent} réponse(s) hostile(s) ou plainte(s) sans message retrouvé, à traiter dans la file « à rattacher »";
        }
    }

    private function relireServeur(string $ws, DateTimeImmutable $sauvegardeLe): void
    {
        foreach (DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('actif', true)->orderBy('source')->pluck('source') as $source) {
            $source = (string) $source;
            $ou = "serveur d’envoi {$source}, espace {$ws}";
            try {
                if ($this->client->tirageArrete($ws, $source)) {
                    $this->trous[] = "{$ou} : tirage arrêté, lancer envoi:tirer-evenements {$ws} --reprendre={$source}";

                    continue;
                }
                $bilan = TirageEvenements::sousVerrou($ws, $source, fn (): array => $this->tirage->rattraper($ws, $source));
                if ($bilan === null) {
                    $this->trous[] = "{$ou} : une reprise est déjà en cours";
                }
                $this->compte['evenements_serveur'] += $bilan['nouveaux'] ?? 0;
            } catch (Throwable $e) {
                $this->trous[] = "{$ou} : événements non relus (" . class_basename($e) . ')';
            }
        }
        // Relu en base et non dans le bilan du tirage : la perte est rangée, une relance ne l'annoncerait plus.
        $pertes = DB::table('envoi_evenements_serveur')->where('workspace_id', $ws)->where('event_id', 'like', 'perte:%')->where('recu_le', '>=', $sauvegardeLe->format('c'))->count();
        if ($pertes > 0) {
            $this->trous[] = "espace {$ws} : des événements du serveur d’envoi sont définitivement perdus, des rebonds peuvent manquer";
        }
    }

    /**
     * Trous acceptés par un humain : toute personne connue de la base restaurée qui a pu recevoir un message ou refuser depuis la sauvegarde, donc
     * toute personne inscrite un jour à une séquence ou porteuse d'un lien, est mise à l'écart pour de bon. Rien n'est effacé ; la source
     * « restauration » distingue ces lignes d'un vrai refus. Les personnes INCONNUES de cette base ne peuvent pas l'être : c'est la date de reprise,
     * confirmée par l'opérateur, qui garde l'envoi fermé pour elles.
     */
    private function ecarter(string $ws): int
    {
        return WorkspaceContext::run($ws, function () use ($ws): int {
            $empreintes = DB::table('envoi_liens_desinscription')->where('workspace_id', $ws)->select('empreinte_adresse')
                ->union(DB::table('envoi_inscriptions')->where('workspace_id', $ws)->select('empreinte_adresse'))
                ->pluck('empreinte_adresse')->map(fn ($e): string => trim((string) $e))->merge(array_keys($this->nonRejoues[$ws] ?? []))->unique();
            foreach ($empreintes as $e) {
                ListeSuppression::inscrireEmpreinte($e, ListeSuppression::MANUEL, 'restauration');
            }

            return $empreintes->count();
        });
    }

    /** Chaque ligne dans son point de sauvegarde : un échec est compté, jamais bloquant pour les suivantes. */
    private function tenter(\Closure $f): bool
    {
        try {
            JournalHorsBase::sansNoter(fn () => DB::transaction(static function () use ($f): void {
                $f();
            }));

            return true;
        } catch (Throwable $e) {
            Log::error('[ENVOI] rattrapage : une ligne n\'a pas pu être reprise.', ['erreur' => $e::class]); // jamais le message : il porte des valeurs

            return false;
        }
    }

    /** @return list<string> */
    private function espaces(): array
    {
        return WorkspaceContext::runWithoutScope(
            'envoi:restauration-rattraper : parcourt tous les espaces (lecture des identifiants seulement)',
            fn (): array => array_values(array_map('strval', DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id')->all())),
        );
    }
}
