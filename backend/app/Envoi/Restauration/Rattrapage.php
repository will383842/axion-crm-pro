<?php

namespace App\Envoi\Restauration;

use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Imap\BoitesFourreTout;
use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\JourEnvoi;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\TirageEvenements;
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
    /** @var list<string> phrases sans donnée personnelle */
    private array $trous = [];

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
        private readonly TirageEvenements $tirage,
        private readonly ClientServeurEnvoiHmac $client,
    ) {}

    /**
     * @param  bool  $machineEntiere  le disque entier est revenu en arrière : le journal hors base a l'air complet mais ne l'est pas
     * @return array{trous: list<string>, compte: array<string, int>, ouvert: bool}
     */
    public function executer(DateTimeImmutable $sauvegardeLe, string $auteur, bool $ecarter, bool $machineEntiere = false): array
    {
        $this->trous = $machineEntiere ? ['toute la machine est revenue en arrière : le journal hors base a perdu la même période que la base'] : [];
        $this->nonRejoues = [];
        $this->compte = ['lignes_reprises' => 0, 'departs_retrouves' => 0, 'departs_sans_inscription' => 0, 'boites_relues' => 0, 'stop_sans_message_opposes' => 0, 'evenements_serveur' => 0];
        $espaces = $this->espaces();
        foreach ($espaces as $ws) {
            if (! $this->depot->toutArreter($ws)) {
                $this->arret->armer($ws, $auteur);
            }
        }
        $this->rejouerJournal($sauvegardeLe);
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
        $ouvert = $this->trous === [] || $ecarter;
        foreach ($espaces as $ws) {
            $this->depot->journaliser($ws, 'restauration_rattrapage', $auteur, ['sauvegarde_le' => $sauvegardeLe->format('c'), 'trous' => $this->trous, 'ecarter' => $ecarter] + $this->compte);
        }
        Log::warning('[ENVOI] rattrapage après restauration.', ['trous' => count($this->trous), 'ouvert' => $ouvert] + $this->compte);
        if ($ouvert) {
            $this->temoin->constater($auteur);
        }

        return ['trous' => $this->trous, 'compte' => $this->compte, 'ouvert' => $ouvert];
    }

    private function rejouerJournal(DateTimeImmutable $sauvegardeLe): void
    {
        $depuis = $sauvegardeLe->modify('-' . ReleveImap::FENETRE_RATTRAPAGE_JOURS . ' days');
        $debut = null;
        $departs = [];
        $lignesPerdues = 0;
        $illisibles = $this->journal->lire(function (string $type, array $d, DateTimeImmutable $le) use ($depuis, &$debut, &$departs, &$lignesPerdues): void {
            if ($type === 'debut') {
                $debut ??= $le;
            }
            if ($le < $depuis) {
                return;
            }
            if ($type === 'depart') {
                $departs[(string) ($d['tentative'] ?? '')] = [$d, $le];
            } elseif ($type === 'refus') {
                unset($departs[(string) ($d['tentative'] ?? '')]);
            } elseif ($type === 'ligne' && ! $this->tenter(fn () => $this->rejouerLigne((string) $d['table'], (array) $d['ligne']))) {
                $lignesPerdues++;
            }
        });
        if ($debut === null || $debut > $sauvegardeLe) {
            $this->trous[] = 'journal hors base absent ou commencé après la sauvegarde : des messages partis et des désinscriptions par le lien peuvent manquer';
        }
        if ($illisibles > 0) {
            $this->trous[] = "journal hors base : {$illisibles} ligne(s) illisible(s)";
        }
        if ($lignesPerdues > 0) {
            $this->trous[] = "{$lignesPerdues} opposition(s) du journal non reprise(s)";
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

    /** @param  array<string, mixed>  $l */
    private function rejouerLigne(string $table, array $l): void
    {
        if ($table === 'envoi_oppositions') {
            [$ws, $empreinte] = [(string) $l['workspace_id'], trim((string) $l['empreinte_adresse'])];
            $connue = WorkspaceContext::run($ws, fn (): bool => DB::table($table)->where('workspace_id', $ws)->where('empreinte_adresse', $empreinte)->exists());
            $this->opposer->executer($ws, $empreinte, (string) $l['canal']); // avec tous ses effets
            $this->compte['lignes_reprises'] += $connue ? 0 : 1;

            return;
        }
        unset($l['id'], $l['import_id']); // l'import lui-même peut avoir disparu avec la base
        if ($table === 'opt_out') { // aucune unicité en base
            $cles = array_intersect_key($l, array_flip(['scope', 'email_hash', 'phone', 'phone_hash']));
            $n = DB::table($table)->where($cles)->exists() ? 0 : DB::table($table)->insertOrIgnore($l);
        } else {
            $inserer = fn (): int => DB::table($table)->insertOrIgnore($l);
            $n = isset($l['workspace_id']) ? WorkspaceContext::run((string) $l['workspace_id'], $inserer) : $inserer();
        }
        $this->compte['lignes_reprises'] += $n;
    }

    /**
     * Rend au registre un message parti. Le séquenceur le reconnaît ensuite par son chemin ordinaire (« déjà parti ») : il conclut et passe à
     * l'étape suivante sans rappeler le serveur. Même identifiant d'injection : les rebonds et les réponses se rattachent.
     *
     * @param  array<string, mixed>  $d
     */
    private function rejouerDepart(array $d, DateTimeImmutable $le): void
    {
        [$ws, $cle, $ins, $message, $depart] = [(string) $d['ws'], (string) $d['cle'], (object) $d['inscription'], (array) $d['message'], (array) $d['depart']];
        $inscrite = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $ins->id)->exists();
        DB::table('envoi_injections_locales')->insertOrIgnore($d['injection'] ?? ['workspace_id' => $ws, 'cle_idempotence' => $cle, 'adaptateur' => 'smtp']);
        $id = (string) ($d['injection']['id_injection'] ?? DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('cle_idempotence', $cle)->value('id_injection'));
        // Clé déjà reprise sous un autre identifiant : celui du message PARTI est ajouté à côté, c'est lui que citent les rebonds.
        DB::table('envoi_injections_locales')->insertOrIgnore(['workspace_id' => $ws, 'cle_idempotence' => $cle . '~parti', 'id_injection' => $id, 'adaptateur' => $d['injection']['adaptateur'] ?? 'smtp']);
        if ($inscrite) {
            DB::table('envoi_messages')->insertOrIgnore($message);
            DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $d['rang'])->whereIn('statut', ['reserve', 'reporte'])
                ->update(['statut' => 'reserve', 'refus' => null, 'message_id' => $message['message_id'], 'in_reply_to' => $message['in_reply_to'], 'maj_le' => $message['maj_le']]);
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
     * Trou accepté par un humain : toute personne à qui l'espace a écrit, ou a pu écrire pendant le trou, est mise à l'écart pour de bon.
     * Rien n'est effacé ; la source « restauration » distingue ces lignes d'une vraie opposition.
     */
    private function ecarter(string $ws): int
    {
        return WorkspaceContext::run($ws, function () use ($ws): int {
            $empreintes = DB::table('envoi_liens_desinscription')->where('workspace_id', $ws)->select('empreinte_adresse')
                ->union(DB::table('envoi_inscriptions as i')->where('i.workspace_id', $ws)->select('i.empreinte_adresse')
                    ->where(fn ($q) => $q->where(fn ($a) => $a->where('i.statut', 'active')->where('i.prochaine_echeance', '<=', now()->format('c')))
                        ->orWhereExists(fn ($m) => $m->selectRaw('1')->from('envoi_messages as m')->whereColumn('m.inscription_id', 'i.id'))))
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
