<?php

namespace App\Envoi\Reponses;

use App\Crm\Ingest\ContactUpserter;
use App\Crm\Ingest\IngestOutcome;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Desinscription\VerrouDuRefus;
use App\Envoi\Imap\InscriptionsDuRetour;
use App\Envoi\Registre\CleEmpreinteAbsente;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Lecture et gestes sur les réponses (R12). Aucun envoi ici : « répondre » part par {@see EnvoiReponse}, qui réserve et confirme son départ ici.
 * Un geste humain « stop » met l'adresse à l'écart (`EnregistrerOpposition` puis ses effets), sans rien effacer.
 * Chaque geste prend un verrou consultatif PAR RÉPONSE : deux gestes simultanés se suivent.
 *
 * @phpstan-type Qui array{campagne_id: string|null, campagne_nom: string|null, prenom: string|null, nom: string|null, organisation: string|null}
 * @phpstan-type LigneReponse object{id: int, recue_le: string, expediteur_chiffre: string, objet_chiffre: string, extrait_chiffre: string, contact_id: int|null, boite_id: string|null, empreinte_expediteur: string, classement: string, sug_classement: string, sug_confiance: int|string, auteur: string, evenement_id: int, emp_evt: string|null, emp_dest: string|null, rattachee: bool, doute_leve: bool|null}
 */
final class ServiceReponses
{
    /** Message de l'exception levée quand un classement « stop » est corrigé : une opposition ne se lève jamais depuis l'écran. */
    public const STOP_DEFINITIF = 'stop_definitif';

    /** Geste « fiche » : confiance qui note que son auteur a levé le doute sur l'adresse d'origine ({@see RefusDeRepondre}). */
    public const DOUTE_LEVE = 0;

    /** Journal des commandes : ce départ a été confirmé, il est peut-être parti. */
    private const CONFIRMEE = 'reponse_confirmee';

    /** Une réponse partie depuis moins longtemps, d'un collègue, retient celle qu'on écrit. */
    public const MINUTES_COLLEGUE = 10;

    private const MINUTES_SANS_CONFIRMATION = 10;

    /** Attente la plus longue d'un verrou pendant une réservation ou une confirmation. */
    private const ATTENTE_MAX = '1s';

    /** Réservé aux tests : niveau de transaction englobante toléré (celui de RefreshDatabase). Ignoré hors APP_ENV=testing. */
    public static int $niveauTolere = 0;

    private const PERSONNE_INCONNUE = ['campagne_id' => null, 'campagne_nom' => null, 'prenom' => null, 'nom' => null, 'organisation' => null];

    public const CLASSEMENTS = ['interesse', 'pas_maintenant', 'question', 'refus', 'stop', 'absence'];

    public function __construct(
        private readonly EnregistrerOpposition $opposition,
        private readonly ContactUpserter $contacts,
        private readonly EffetsClassement $effets = new EffetsClassement,
        private readonly EchangesEnvoyes $echanges = new EchangesEnvoyes,
    ) {}

    private const BASE = <<<'SQL'
        SELECT r.id, r.recue_le, r.expediteur_chiffre, r.objet_chiffre, r.extrait_chiffre, r.empreinte_expediteur,
               e.id AS evenement_id, e.statut, e.boite, e.empreinte_expediteur AS emp_evt, e.empreinte_destinataire AS emp_dest,
               CASE WHEN c.geste = 'annulation' THEN COALESCE(s.classement, 'a_rattacher') ELSE c.classement END AS classement,
               CASE WHEN c.geste = 'annulation' THEN 'classificateur' ELSE c.auteur END AS auteur,
               COALESCE(s.classement, 'a_rattacher') AS sug_classement, COALESCE(s.confiance, 0) AS sug_confiance,
               f.contact_id, f.doute_leve,
               (e.statut = 'rattache' OR f.contact_id IS NOT NULL
                OR EXISTS (SELECT 1 FROM envoi_rattachements t WHERE t.workspace_id = r.workspace_id AND t.evenement_id = e.id)) AS rattachee,
               (SELECT b.id FROM envoi_boites b WHERE b.workspace_id = r.workspace_id AND (b.adresse = e.boite OR b.id::text = e.boite) ORDER BY b.cree_le LIMIT 1) AS boite_id
        FROM envoi_reponses r
        JOIN envoi_evenements e ON e.id = r.evenement_id AND e.workspace_id = r.workspace_id
        JOIN LATERAL (SELECT geste, classement, auteur FROM envoi_reponses_classements
                      WHERE reponse_id = r.id AND geste IN ('classement', 'annulation') ORDER BY id DESC LIMIT 1) c ON true
        LEFT JOIN LATERAL (SELECT classement, confiance FROM envoi_reponses_classements
                      WHERE reponse_id = r.id AND geste = 'classement' AND auteur = 'classificateur' ORDER BY id DESC LIMIT 1) s ON true
        LEFT JOIN LATERAL (SELECT contact_id, (auteur_id IS NOT NULL AND confiance = 0) AS doute_leve FROM envoi_reponses_classements
                      WHERE reponse_id = r.id AND geste = 'fiche' ORDER BY id DESC LIMIT 1) f ON true
        WHERE r.workspace_id = ? AND
        SQL . ' ' . ValidationsExpediteur::SQL_REPONSE;

    /** @return array{data: array<array<string, mixed>>, meta: array<string, int>, par_file: array<string, int>, par_classement: array<string, int>} */
    public function lister(string $ws, string $file, ?string $classement, ?string $recherche, int $page, int $parPage, ?int $contactId = null): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $file, $classement, $recherche, $page, $parPage, $contactId): array {
            $filtre = self::filtreFile($file);
            [$condContact, $paramsContact] = self::filtreContact($ws, $contactId === null ? null : [$contactId]);
            $params = [$ws, ...$paramsContact];
            $sql = 'SELECT * FROM (' . self::BASE . ') x WHERE ' . $filtre . $condContact;
            if ($classement !== null) {
                $sql .= ' AND classement = ?';
                $params[] = $classement;
            }
            if ($recherche !== null && trim($recherche) !== '') {
                $sql .= ' AND empreinte_expediteur = ?'; // adresse EXACTE seulement : jamais de recherche floue sur des adresses
                $params[] = ListeSuppression::empreinte($recherche);
            }
            $total = (int) DB::selectOne("SELECT count(*) AS n FROM ({$sql}) y", $params)->n;
            /** @var list<LigneReponse> $lignes */
            $lignes = DB::select($sql . ' ORDER BY recue_le DESC, id DESC LIMIT ? OFFSET ?', [...$params, $parPage, ($page - 1) * $parPage]);
            $compte = DB::selectOne(
                'SELECT count(*) FILTER (WHERE ' . self::filtreFile('a_traiter') . ') AS a_traiter,
                        count(*) FILTER (WHERE ' . self::filtreFile('a_rattacher') . ') AS a_rattacher,
                        count(*) FILTER (WHERE ' . self::filtreFile('traitees') . ') AS traitees
                 FROM (' . self::BASE . ') x WHERE true' . $condContact,
                [$ws, ...$paramsContact],
            );

            $classes = DB::select(
                'SELECT classement, count(*) AS n FROM (' . self::BASE . ') x WHERE ' . $filtre . $condContact . ' GROUP BY classement',
                [$ws, ...$paramsContact],
            );

            $fiches = $this->fiches($ws, $lignes);
            $visees = $this->viseesParLot($ws, $lignes); // lues une fois pour le « qui » et pour l'état des STOP
            $qui = $visees === null ? [] : $this->quiParLot($ws, $lignes, $visees);
            $etats = $this->extensionsStop($ws, array_values(array_filter($lignes, static fn ($l): bool => $l->auteur === 'humain' && $l->classement === 'stop')), $visees);

            return [
                'data' => array_map(fn ($l): array => $this->resume($ws, $l, $fiches, $qui) + (isset($etats[$l->id]) ? ['extension_stop' => $etats[$l->id]] : []), $lignes),
                'meta' => ['page' => $page, 'par_page' => $parPage, 'total' => $total, 'pages' => (int) ceil($total / $parPage)],
                'par_file' => ['a_traiter' => (int) $compte->a_traiter, 'a_rattacher' => (int) $compte->a_rattacher, 'traitees' => (int) $compte->traitees],
                // Décompte par classe dans la file demandée (filtre de l'écran) : ajout, le contrat existant n'est pas touché.
                'par_classement' => array_column(array_map(fn ($c): array => [(string) $c->classement, (int) $c->n], $classes), 1, 0),
            ];
        });
    }

    /** La file « à traiter » de l'écran, pour sa tuile : même définition que la liste. */
    public static function aTraiter(string $ws): int
    {
        return WorkspaceContext::run($ws, fn (): int => (int) DB::selectOne(
            'SELECT count(*) AS n FROM (' . self::BASE . ') x WHERE ' . self::filtreFile('a_traiter'),
            [$ws],
        )->n);
    }

    /**
     * Réponses qu'une PERSONNE doit encore lire (« à traiter » + « à rattacher ») : nourrit le frein humain de la chauffe.
     * Celles classées par règles (absence, refus, STOP sans équivoque : confiance réservée) n'y comptent pas ; elles restent
     * listées, filtrables par classe, et rien n'est effacé.
     */
    public static function nonTraitees(string $ws): int
    {
        return WorkspaceContext::run($ws, fn (): int => (int) DB::selectOne(
            'SELECT count(*) AS n FROM (' . self::BASE . ') x WHERE (' . self::filtreFile('a_traiter') . ' OR ' . self::filtreFile('a_rattacher') . ')
             AND NOT (auteur = \'classificateur\' AND sug_confiance = ' . ClasseurReponses::CONFIANCE_REGLES . ' AND classement IN (\'absence\', \'refus\', \'stop\'))',
            [$ws],
        )->n);
    }

    /**
     * Effets d'un classement par règles (réponse déjà stockée, dans la transaction du stockage) : STOP strict = adresse à l'écart
     * (opposition), refus = arrêt de la séquence, absence = relance repoussée. Aucune tâche, rien d'effacé, aucun envoi.
     */
    public function appliquerReglesAuto(string $ws, int $id, string $classement): void
    {
        WorkspaceContext::run($ws, function () use ($ws, $id, $classement): void {
            $l = $this->ligne($ws, $id);
            if ($l === null) {
                return;
            }
            if ($classement === 'stop') {
                foreach ($this->aOpposer($ws, $l) as $empreinte) {
                    $this->opposer($ws, $empreinte);
                }
            }
            $this->effets->appliquer($ws, $l, $classement, false);
        });
    }

    /**
     * Lot 3 F11 — restreint la file aux réponses de ces contacts (l'écran : un seul), par les trois chemins de rattachement : l'id d'injection de l'événement,
     * le DERNIER rattachement manuel de l'événement, le dernier geste « fiche ». Espace posé sur chaque table : un contact d'un autre
     * espace ne rend rien. Sans contact : aucune condition (comportement inchangé).
     *
     * @param  list<int>|null  $contacts
     * @return array{0: string, 1: list<string>} condition à suffixer (commence par « AND ») et ses paramètres
     */
    private static function filtreContact(string $ws, ?array $contacts, bool $sansRepli = false): array
    {
        if ($contacts === null) {
            return ['', []];
        }
        $messages = 'JOIN envoi_messages m ON m.workspace_id = %1$s.workspace_id AND m.id_injection = %1$s.id_injection::text
                     JOIN envoi_inscriptions i ON i.workspace_id = m.workspace_id AND i.id = m.inscription_id' . ($sansRepli ? ' AND NOT i.repli_generique' : '');
        $sql = ' AND (x.contact_id = ANY(?::bigint[])
            OR x.evenement_id IN (SELECT e.id FROM envoi_evenements e ' . sprintf($messages, 'e') . ' WHERE e.workspace_id = ? AND i.contact_id = ANY(?::bigint[]))
            OR x.evenement_id IN (SELECT t.evenement_id FROM envoi_rattachements t ' . sprintf($messages, 't') . '
                                  WHERE t.workspace_id = ? AND i.contact_id = ANY(?::bigint[])
                                    AND t.id = (SELECT max(t2.id) FROM envoi_rattachements t2 WHERE t2.workspace_id = t.workspace_id AND t2.evenement_id = t.evenement_id)))';

        $ids = '{' . implode(',', $contacts) . '}';

        return [$sql, [$ids, $ws, $ids, $ws, $ids]];
    }

    private static function filtreFile(string $file): string
    {
        return match ($file) {
            'traitees' => "auteur = 'humain'",
            'a_rattacher' => "auteur <> 'humain' AND NOT rattachee",
            default => "auteur <> 'humain' AND rattachee",
        };
    }

    /** @return array<string, mixed>|null */
    public function lire(string $ws, int $id): ?array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $id): ?array {
            $l = $this->ligne($ws, $id);
            if ($l === null) {
                return null;
            }

            $recu = ['id' => 'r' . $l->id, 'sens' => 'recu', 'de' => Crypt::decryptString($l->expediteur_chiffre), 'le' => self::iso($l->recue_le),
                'objet' => Crypt::decryptString($l->objet_chiffre), 'corps' => Crypt::decryptString($l->extrait_chiffre)];
            [$envoyes, $complet] = $this->echangesEnvoyes($ws, $l, $recu['de']);

            return [
                'reponse' => $this->resume($ws, $l) + ['extension_stop' => $this->extensionsStop($ws, [$l])[$l->id]],
                'fil' => collect([$recu, ...$envoyes])->sortBy('le')->values()->all(),
                'fil_complet' => $complet,
                'suggestions_rattachement' => $l->rattachee ? [] : (new SuggestionsRattachement)->pour($ws, $recu['de']),
            ];
        });
    }

    /**
     * Les messages déjà envoyés dans cette conversation. Illisibles : la réponse reste lisible (point de reprise), le fil se dit incomplet.
     *
     * @param  LigneReponse  $l
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function echangesEnvoyes(string $ws, object $l, string $de): array
    {
        try {
            return DB::transaction(function () use ($ws, $l, $de): array {
                $boite = DB::table('envoi_boites')->where('workspace_id', $ws)->where('id', $l->boite_id)->value('adresse');

                return $this->echanges->pour($ws, $l->id, $this->effets->conversation($ws, $l), $de, is_string($boite) ? $boite : 'Boîte d’envoi');
            });
        } catch (\Throwable $e) {
            report($e);

            return [[], false];
        }
    }

    /** Ce qu'est devenu l'envoi de cette clé de rejeu : `parti`, `en_cours`, `abandonne`, `autre_contenu` ; null : jamais vu. Lecture seule. */
    public function envoiDejaVu(string $ws, int $id, string $cleRejeu, string $corps): ?string
    {
        return WorkspaceContext::run($ws, static fn (): ?string => EchangesEnvoyes::issue($ws, $id, $cleRejeu, $corps));
    }

    /**
     * Réserve le départ d'une réponse : contrôle d'opposition et départ `en_cours` dans la MÊME transaction, sous les verrous des refus de
     * cette personne ({@see VerrouDuRefus}). N'envoie rien. À appeler, puis
     * {@see self::confirmerDepart()} juste avant l'injection : un STOP arrivé pendant la réservation attend son tour, et ne se voit que là.
     *
     * @param  bool  $uneSeuleALaFois  refuse aussi le MÊME texte déjà parti, ou peut-être parti, sous une autre clé (page rechargée après une réponse perdue) ou en
     *                                 réponse à un autre message de la même adresse ({@see EchangesEnvoyes::memeTexte()}), et tout texte tant qu'une autre réponse est en route ({@see self::autreReponse()})
     * @return array{0: string, 1: ?string} [`reserve`, clé du départ], ou [issue déjà connue de cette clé | `deja_envoye` | `reponse_en_cours` | `collegue_a_repondu` | code de `RefusDeRepondre::PHRASES`, null]
     *
     * @throws \LogicException appelée dans une transaction déjà ouverte
     */
    public function reserverDepart(string $ws, string $userId, int $id, string $cleRejeu, string $corps, bool $uneSeuleALaFois = false): array
    {
        return $this->sousVerrou($ws, $id, function () use ($ws, $userId, $id, $cleRejeu, $corps, $uneSeuleALaFois): array {
            $a = $this->destinataire($ws, $id, verrouiller: true);
            if ($a === null) {
                return [RefusDeRepondre::ILLISIBLE, null];
            }
            if ($uneSeuleALaFois) {
                $this->abandonnerJamaisConfirmes($ws, $id, $a);
            }
            $issue = EchangesEnvoyes::issue($ws, $id, $cleRejeu, $corps);
            if ($issue !== null && $issue !== 'abandonne') {
                return [$issue, null];
            }
            $jumeau = $uneSeuleALaFois ? EchangesEnvoyes::memeTexte($ws, $id, $corps, $a) : null;
            if ($jumeau !== null) {
                return [$jumeau === 'parti' ? 'deja_envoye' : 'en_cours', null];
            }
            $autre = $uneSeuleALaFois ? $this->autreReponse($ws, $id, $userId) : null;
            if ($autre !== null) {
                return [$autre, null];
            }
            $refus = $this->refusDeRepondre($ws, $id, verrouiller: true);
            $l = $this->ligne($ws, $id);
            if ($refus !== null || $l === null) {
                return [$refus ?? RefusDeRepondre::ILLISIBLE, null];
            }
            $cles = EchangesEnvoyes::essais($id, $cleRejeu);
            $libre = array_values(array_diff($cles, DB::table('envoi_departs')->where('workspace_id', $ws)->whereIn('cle_depart', $cles)->pluck('cle_depart')->all()))[0] ?? null;
            if ($libre === null) {
                return ['abandonne', null];
            }
            DB::table('envoi_departs')->insert(['workspace_id' => $ws, 'user_id' => $userId, 'cle_depart' => $libre, 'empreinte_message' => EchangesEnvoyes::empreinteTexte($cles[0], $corps),
                'empreinte_destinataire' => $a]);
            EchangesEnvoyes::noterTexte($ws, $libre, $corps);

            return ['reserve', $libre];
        }) ?? [RefusDeRepondre::ILLISIBLE, null];
    }

    /** L'issue du même texte vers cette personne ({@see EchangesEnvoyes::memeTexte()}). Lecture seule. */
    public function memeTexte(string $ws, int $id, string $corps): ?string
    {
        return WorkspaceContext::run($ws, fn (): ?string => ($a = $this->destinataire($ws, $id)) === null ? null : EchangesEnvoyes::memeTexte($ws, $id, $corps, $a));
    }

    /**
     * Les départs sans issue qui retiendraient ce texte : tous ceux de cette réponse, et le même texte, à la casse et aux espaces près, vers la même adresse. Lecture seule.
     *
     * @return list<\stdClass> `cle_depart`, `empreinte_message`, `normalise`, `maj_le` (l'essai)
     */
    public function sansIssue(string $ws, int $id, string $corps): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $id, $corps): array {
            $a = $this->destinataire($ws, $id);

            return array_values(DB::table('envoi_departs')->where('workspace_id', $ws)->where('issue', 'en_cours')->whereRaw("starts_with(cle_depart, 'reponse-')")
                ->where(static fn (Builder $q) => $q->whereRaw('starts_with(cle_depart, ?)', [EchangesEnvoyes::cleReponse($id, '')])->orWhere('empreinte_destinataire', $a ?? ''))->orderBy('id')
                ->get(['cle_depart', 'empreinte_message', 'maj_le', EchangesEnvoyes::normaliseDe('envoi_departs')])->filter(static fn (\stdClass $d): bool => str_starts_with((string) $d->cle_depart, EchangesEnvoyes::cleReponse($id, '')) || EchangesEnvoyes::presqueCeTexte($d, $corps))->all());
        });
    }

    /**
     * L'empreinte, au registre, de l'adresse à qui cette réponse serait envoyée ; null : illisible.
     *
     * @param  bool  $verrouiller  un seul départ à la fois se réserve, se confirme ou s'abandonne pour cette adresse, quel que soit le message auquel on répond
     */
    private function destinataire(string $ws, int $id, bool $verrouiller = false): ?string
    {
        try {
            $l = $this->ligne($ws, $id);
            $a = $l === null ? null : EmpreinteRegistre::calculer($ws, Crypt::decryptString($l->expediteur_chiffre));
        } catch (DecryptException|CleEmpreinteAbsente) {
            return null;
        }
        if ($a !== null && $verrouiller) {
            VerrouDuRefus::prendre('envoi_reponse_vers|' . $ws . '|' . $a);
        }

        return $a;
    }

    /** Les départs de cette réponse, toutes clés confondues. */
    private function departs(string $ws, int $id): Builder
    {
        return DB::table('envoi_departs')->where('workspace_id', $ws)->whereRaw('starts_with(cle_depart, ?)', [EchangesEnvoyes::cleReponse($id, '')]);
    }

    /**
     * Une autre réponse est en route pour cette personne ; à lire sous le verrou de la réponse. Issue inconnue : bloque jusqu'à être connue. Partie
     * depuis peu, d'un collègue : il n'a pas pu la lire avant d'écrire. Le complément de la même personne passe. Horloge de la base, qui date `maj_le`.
     */
    private function autreReponse(string $ws, int $id, string $userId): ?string
    {
        if ($this->departs($ws, $id)->where('issue', 'en_cours')->exists()) {
            return 'reponse_en_cours';
        }

        return $this->departs($ws, $id)->where('issue', 'parti')->where('user_id', '<>', $userId)
            ->whereRaw('maj_le > now() - make_interval(mins => ?)', [self::MINUTES_COLLEGUE])->exists() ? 'collegue_a_repondu' : null;
    }

    /**
     * Processus arrêté entre la réservation et la confirmation : rien n'est parti (l'appel vient après), et rien ne partira (`confirmerDepart` refuse un
     * départ abandonné, sous le même verrou d'adresse). Sans cela, il bloquerait la conversation, ou ce texte vers cette adresse, pour toujours.
     */
    private function abandonnerJamaisConfirmes(string $ws, int $id, string $destinataire): void
    {
        DB::table('envoi_departs')->where('workspace_id', $ws)->where(static fn (Builder $q) => $q->whereRaw('starts_with(cle_depart, ?)', [EchangesEnvoyes::cleReponse($id, '')])
            ->orWhere(static fn (Builder $q) => $q->where('empreinte_destinataire', $destinataire)->whereRaw("starts_with(cle_depart, 'reponse-')")))->where('issue', 'en_cours')->whereRaw('maj_le < now() - make_interval(mins => ?)', [self::MINUTES_SANS_CONFIRMATION])
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('envoi_journal_commandes as j')->where('j.workspace_id', $ws)->where('j.commande', self::CONFIRMEE)->whereColumn('j.cle_idempotence', 'envoi_departs.cle_depart'))
            ->update(['issue' => 'abandonne', 'motif_abandon' => 'jamais_confirme']);
    }

    /**
     * Dernier regard sur un départ réservé, juste avant l'injection. Un refus arrivé depuis l'emporte : le départ est abandonné, rien ne part.
     * `null` ne se rend qu'UNE fois par départ : la confirmation est notée au journal des commandes (ajout seul).
     *
     * @return string|null null : il peut partir ; `deja_confirme` : il est peut-être déjà parti ; sinon le code de `RefusDeRepondre::PHRASES`
     *
     * @throws \LogicException appelée dans une transaction déjà ouverte
     */
    public function confirmerDepart(string $ws, int $id, string $cleDepart): ?string
    {
        $rendu = $this->sousVerrou($ws, $id, function () use ($ws, $id, $cleDepart): string {
            $this->destinataire($ws, $id, verrouiller: true);
            $depart = DB::table('envoi_departs')->where('workspace_id', $ws)->where('cle_depart', $cleDepart)->where('issue', 'en_cours');
            if (! str_starts_with($cleDepart, EchangesEnvoyes::cleReponse($id, '')) || ! $depart->exists()) {
                return RefusDeRepondre::ILLISIBLE;
            }
            if (DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', self::CONFIRMEE)->where('cle_idempotence', $cleDepart)->exists()) {
                return 'deja_confirme';
            }
            $refus = $this->refusDeRepondre($ws, $id, verrouiller: true);
            if ($refus !== null) {
                $depart->update(['issue' => 'abandonne', 'motif_abandon' => $refus]);

                return $refus;
            }
            DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => self::CONFIRMEE, 'auteur' => 'systeme', 'cle_idempotence' => $cleDepart]);

            return 'confirme';
        }) ?? RefusDeRepondre::ILLISIBLE;

        return $rendu === 'confirme' ? null : $rendu;
    }

    /**
     * Une transaction à elle, sous le verrou de la réponse, qui n'attend jamais longtemps : un STOP peut attendre la fin de celle-ci.
     *
     * @template T
     *
     * @param  \Closure(): T  $geste
     * @return T|null null : un verrou s'est fait trop attendre, rien n'est écrit
     */
    private function sousVerrou(string $ws, int $id, \Closure $geste): mixed
    {
        if (DB::transactionLevel() > (app()->environment('testing') ? self::$niveauTolere : 0)) {
            throw new \LogicException('Un départ ne se réserve ni ne se confirme dans une transaction déjà ouverte : ses verrous y resteraient, et le STOP avec eux.');
        }
        try {
            return WorkspaceContext::run($ws, fn (): mixed => DB::transaction(function () use ($ws, $id, $geste): mixed {
                DB::statement("SET LOCAL lock_timeout = '" . self::ATTENTE_MAX . "'");
                $this->verrou($ws, $id);

                return $geste();
            }));
        } catch (QueryException $e) {
            if ($e->getCode() !== '55P03') {
                throw $e;
            }

            return null;
        }
    }

    /** Pourquoi on ne peut pas écrire à cette personne ({@see RefusDeRepondre}) ; null : rien ne s'y oppose. Lecture seule. */
    public function refusDeRepondre(string $ws, int $id, bool $verrouiller = false): ?string
    {
        return WorkspaceContext::run($ws, fn (): ?string => ($l = $this->ligne($ws, $id)) === null
            ? RefusDeRepondre::ILLISIBLE : (new RefusDeRepondre($this->effets))->motif($ws, $l, fn (array $personnes): array => $this->adressesDesPersonnes($ws, $personnes), fn (): array => $this->maillons($ws, $l), $verrouiller));
    }

    /**
     * Les réponses reçues avant celle-ci dans la même conversation, rattachements à la main compris.
     *
     * @param  LigneReponse  $l
     * @return list<LigneReponse>
     */
    private function maillons(string $ws, object $l): array
    {
        $injection = $this->injectionDe($ws, $l);
        $ids = $injection === null ? [] : (new InscriptionsDuRetour)->maillons($ws, $injection);

        return $ids === [] ? [] : array_values(DB::select('SELECT * FROM (' . self::BASE . ') x WHERE id = ANY(?::bigint[])', [$ws, '{' . implode(',', $ids) . '}']));
    }

    /**
     * Le message auquel cette réponse répond : dit par la relève, sinon rattaché à la main.
     *
     * @param  LigneReponse  $l
     */
    private function injectionDe(string $ws, object $l): ?string
    {
        $injection = DB::table('envoi_evenements')->where('workspace_id', $ws)->where('id', $l->evenement_id)->value('id_injection')
            ?? DB::table('envoi_rattachements')->where('workspace_id', $ws)->where('evenement_id', $l->evenement_id)->orderByDesc('id')->value('id_injection');

        return is_string($injection) && $injection !== '' ? $injection : null;
    }

    /**
     * Les adresses (empreintes) des réponses liées à l'une de ces fiches : celle qui a répondu, celle à qui on avait écrit. Jamais l'adresse
     * générale d'une entreprise, ni par le message qu'elle a reçu au nom de cette personne : elle ne parle pas pour elle. Mais une
     * adresse où l'une de ces fiches a été inscrite en son nom (inscription ordinaire) est la sienne, même générale, quel que soit le message
     * auquel elle répond.
     *
     * @param  list<int>  $contacts
     * @return list<string>
     */
    private function adressesDesPersonnes(string $ws, array $contacts): array
    {
        if ($contacts === []) {
            return [];
        }
        $empreintes = [];
        [$cond, $params] = self::filtreContact($ws, $contacts, sansRepli: true);
        foreach (DB::select('SELECT DISTINCT emp_evt, emp_dest FROM (' . self::BASE . ') x WHERE true' . $cond, [$ws, ...$params]) as $l) {
            array_push($empreintes, (string) $l->emp_evt, (string) $l->emp_dest);
        }

        $empreintes = array_filter(array_map(trim(...), $empreintes));
        $inscrites = static fn (bool $repli, string $colonne, array $valeurs): array => DB::table('envoi_inscriptions')->where('workspace_id', $ws)
            ->where('repli_generique', $repli)->whereIn($colonne, $valeurs)->pluck('empreinte_adresse')->map(static fn ($e): string => trim((string) $e))->all();

        return array_values(array_unique([...array_diff($empreintes, $inscrites(true, 'empreinte_adresse', array_values($empreintes))), ...$inscrites(false, 'contact_id', $contacts)]));
    }

    /** @return array<string, mixed>|null  null = réponse inconnue de cet espace */
    public function resumeDe(string $ws, int $id): ?array
    {
        return WorkspaceContext::run($ws, fn (): ?array => ($l = $this->ligne($ws, $id)) === null ? null : $this->resume($ws, $l));
    }

    /**
     * Ce qu'il faut pour écrire à la personne, lu de la réponse reçue et d'elle seule. `sur` : l'adresse enregistrée est bien celle qui a écrit.
     *
     * @return array{a: string, sur: bool, objet: string, boite: object{id: string, adresse: string, etat: string}|null, injection: ?string, contact_id: ?int, entreprise_id: ?int}|null
     */
    public function pourEcrire(string $ws, int $id): ?array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $id): ?array {
            $l = $this->ligne($ws, $id);
            if ($l === null) {
                return null;
            }
            /** @var object{id: string, adresse: string, etat: string}|null $boite */
            $boite = $l->boite_id === null ? null : DB::table('envoi_boites')->where('workspace_id', $ws)->where('id', $l->boite_id)->first(['id', 'adresse', 'etat']);
            $inscription = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->whereIn('id', $this->effets->conversation($ws, $l))->orderBy('id')->first(['contact_id', 'entreprise_id']);
            $contact = $l->contact_id ?? $inscription?->contact_id;
            $entreprise = $l->contact_id === null ? $inscription?->entreprise_id : DB::table('contacts')->where('workspace_id', $ws)->where('id', $l->contact_id)->select(['company_id', 'deleted_at'])->value('company_id');
            $a = Crypt::decryptString($l->expediteur_chiffre);

            return ['a' => $a, 'sur' => DepartReponse::memeAdresse($a, (string) $l->emp_evt), 'objet' => Crypt::decryptString($l->objet_chiffre), 'boite' => $boite,
                'injection' => $this->injectionDe($ws, $l), 'contact_id' => $contact === null ? null : (int) $contact, 'entreprise_id' => $entreprise === null ? null : (int) $entreprise];
        });
    }

    /** @return LigneReponse|null */
    private function ligne(string $ws, int $id): ?object
    {
        return DB::selectOne('SELECT * FROM (' . self::BASE . ') x WHERE id = ?', [$ws, $id]);
    }

    /**
     * Les fiches liées à ces réponses, en une requête.
     *
     * @param  list<LigneReponse>  $lignes
     * @return array<int, \stdClass> contact => prénom, nom, organisation
     */
    private function fiches(string $ws, array $lignes): array
    {
        // Une fiche effacée reste reliée (on ne retombe pas sur le nom d'une autre personne) mais n'est plus nommée.
        return DB::table('contacts as c')
            ->leftJoin('companies as o', fn ($j) => $j->on('o.id', '=', 'c.company_id')->whereNull('o.deleted_at'))
            ->where('c.workspace_id', $ws)->whereIn('c.id', array_filter(array_column($lignes, 'contact_id')))
            ->select(['c.id', 'o.denomination'])
            ->selectRaw('CASE WHEN c.deleted_at IS NULL THEN c.first_name END AS first_name, CASE WHEN c.deleted_at IS NULL THEN c.last_name END AS last_name')
            ->get()->keyBy('id')->all();
    }

    /**
     * Les inscriptions visées par ces réponses (point de reprise). null : illisibles.
     *
     * @param  list<LigneReponse>  $lignes
     * @return array<int, list<string>>|null
     */
    private function viseesParLot(string $ws, array $lignes): ?array
    {
        if ($lignes === []) {
            return [];
        }
        try {
            return DB::transaction(fn (): array => $this->effets->inscriptionsParLot($ws, $lignes));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Qui a répondu, lu de ses envois, en un nombre borné de requêtes. La campagne est celle du message auquel on répond (à défaut, de
     * cette adresse). Le nom et l'organisation ne sont dits que si l'adresse qui écrit est celle à qui on avait écrit : un collègue ou un
     * tiers ne prend pas le nom du destinataire, et une adresse générale ne nomme personne. Plusieurs possibles : on ne devine pas.
     * Illisible : rien n'est dit, et les réponses restent lisibles.
     *
     * @param  list<LigneReponse>  $lignes
     * @param  array<int, list<string>>  $visees  de {@see self::viseesParLot()}
     * @return array<int, Qui> par réponse
     */
    private function quiParLot(string $ws, array $lignes, array $visees): array
    {
        if ($lignes === []) {
            return [];
        }
        try {
            return DB::transaction(function () use ($ws, $lignes, $visees): array {
                $inscriptions = DB::table('envoi_inscriptions as i')
                    ->leftJoin('envoi_sequences as s', fn ($j) => $j->on('s.id', '=', 'i.sequence_id')->on('s.workspace_id', '=', 'i.workspace_id'))
                    ->leftJoin('envoi_campagnes as k', fn ($j) => $j->on('k.id', '=', 's.campagne_id')->on('k.workspace_id', '=', 's.workspace_id'))
                    ->leftJoin('contacts as c', fn ($j) => $j->on('c.id', '=', 'i.contact_id')->on('c.workspace_id', '=', 'i.workspace_id')->whereNull('c.deleted_at'))
                    ->leftJoin('companies as o', fn ($j) => $j->on('o.id', '=', 'i.entreprise_id')->on('o.workspace_id', '=', 'i.workspace_id')->whereNull('o.deleted_at'))
                    ->where('i.workspace_id', $ws)->whereIn('i.id', array_unique(array_merge(...array_values($visees))))
                    ->get(['i.id', 'i.empreinte_adresse', 'i.repli_generique', 'k.id as campagne_id', 'k.nom as campagne_nom', 'c.first_name', 'c.last_name', 'o.denomination'])
                    ->keyBy('id');
                $qui = [];
                foreach ($lignes as $l) {
                    $toutes = $inscriptions->only($visees[(int) $l->id] ?? []);
                    $de = Crypt::decryptString($l->expediteur_chiffre);
                    $siennes = $toutes->filter(static fn (object $i): bool => DepartReponse::memeAdresse($de, (string) $i->empreinte_adresse));
                    $nommees = $siennes->filter(static fn (object $i): bool => ! $i->repli_generique);
                    $qui[(int) $l->id] = [
                        'campagne_id' => self::seule($toutes, 'campagne_id'),
                        'campagne_nom' => self::seule($toutes, 'campagne_nom'),
                        'prenom' => self::seule($nommees, 'first_name'),
                        'nom' => self::seule($nommees, 'last_name'),
                        'organisation' => self::seule($siennes, 'denomination'),
                    ];
                }

                return $qui;
            });
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * La valeur que toutes ces lignes partagent ; null dès qu'elles diffèrent.
     *
     * @param  Collection<array-key, \stdClass>  $lignes
     */
    private static function seule(Collection $lignes, string $champ): ?string
    {
        $valeurs = $lignes->pluck($champ)->unique()->values();

        return $valeurs->count() === 1 && $valeurs[0] !== null ? (string) $valeurs[0] : null;
    }

    /**
     * @param  LigneReponse  $l
     * @param  array<int, \stdClass>|null  $fiches  déjà lues pour toute la liste
     * @param  array<int, Qui>|null  $qui  de même
     * @return array<string, mixed> forme `ReponseResume` du contrat
     */
    private function resume(string $ws, object $l, ?array $fiches = null, ?array $qui = null): array
    {
        $fiche = $l->contact_id === null ? null : (($fiches ?? $this->fiches($ws, [$l]))[$l->contact_id] ?? null);
        if ($qui === null) {
            $visees = $this->viseesParLot($ws, [$l]);
            $qui = $visees === null ? [] : $this->quiParLot($ws, [$l], $visees);
        }
        $envoi = $qui[(int) $l->id] ?? self::PERSONNE_INCONNUE;

        return [
            'id' => (string) $l->id,
            'recue_le' => self::iso($l->recue_le),
            'campagne_id' => $envoi['campagne_id'],
            'campagne_nom' => $envoi['campagne_nom'],
            'destinataire_id' => $l->contact_id === null ? null : (string) $l->contact_id,
            'boite_id' => (string) ($l->boite_id ?? 'inconnue'),
            'de' => Crypt::decryptString($l->expediteur_chiffre),
            // La fiche reliée à la main l'emporte, même sans organisation : on ne mêle pas deux personnes.
            'prenom' => $fiche === null ? $envoi['prenom'] : $fiche->first_name,
            'nom' => $fiche === null ? $envoi['nom'] : $fiche->last_name,
            'organisation' => $fiche === null ? $envoi['organisation'] : $fiche->denomination,
            'objet' => Crypt::decryptString($l->objet_chiffre),
            'extrait' => Crypt::decryptString($l->extrait_chiffre),
            'classement' => $l->classement,
            'suggestion' => ['classement' => $l->sug_classement, 'confiance' => (int) $l->sug_confiance],
            'traitee' => $l->auteur === 'humain',
        ];
    }

    /**
     * Classement HUMAIN. « stop » : opposition d'abord (idempotente), puis la ligne de classement.
     * Rejouer le même geste ne crée ni seconde opposition ni seconde ligne ; un rejeu de « stop » refait les effets.
     *
     * `$touteOrganisation` (STOP seulement) : l'entreprise liée à la réponse n'est plus à démarcher (`NePasDemarcher`, sans date de fin),
     * dans la même transaction ; aucune autre personne n'est opposée. Vaut aussi pour un STOP déjà classé. Impossible : le STOP est
     * gardé et `resume_crm.extension_organisation` le dit.
     *
     * Corriger depuis « Traitées » : permis, sauf si le classement courant est « stop » et le nouveau ne l'est pas.
     *
     * @return array<string, mixed>|null
     *
     * @throws \DomainException `stop_definitif` (aucune ligne écrite) ; la route RR-6B le traduit en 409
     */
    public function classer(string $ws, string $userId, int $id, string $classement, bool $creerTache = false, bool $touteOrganisation = false): ?array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $userId, $id, $classement, $creerTache, $touteOrganisation): ?array {
            $l = $this->ligne($ws, $id);
            if ($l === null) {
                return null;
            }
            if ($l->auteur === 'humain' && $l->classement === 'stop' && $classement !== 'stop') {
                throw new \DomainException(self::STOP_DEFINITIF);
            }
            if ($classement === 'stop') {
                foreach ($this->aOpposer($ws, $l, 'stop_ecran') as $empreinte) {
                    $this->opposer($ws, $empreinte);
                }
            }
            // Ligne de classement, puis arrêts, puis tâche : une seule transaction (rien d'écrit si la tâche échoue ; le rejeu refait tout).
            $extension = null;
            $tache = DB::transaction(function () use ($ws, $userId, $id, $classement, $creerTache, $touteOrganisation, $l, &$extension): ?string {
                $this->verrou($ws, $id);
                $courant = $this->courant($ws, $id);
                if ($courant !== null && $courant['geste'] === 'classement' && $courant['auteur'] === 'humain' && $courant['classement'] === 'stop' && $classement !== 'stop') {
                    throw new \DomainException(self::STOP_DEFINITIF); // course : un « stop » posé entre-temps
                }
                $rejeu = $courant !== null && $courant['geste'] === 'classement' && $courant['auteur'] === 'humain' && $courant['classement'] === $classement;
                if (! $rejeu) {
                    DB::table('envoi_reponses_classements')->insert([
                        'workspace_id' => $ws, 'reponse_id' => $id, 'geste' => 'classement', 'classement' => $classement,
                        'confiance' => 100, 'auteur' => 'humain', 'auteur_id' => $userId, 'cree_le' => now(),
                    ]);
                }
                if ($touteOrganisation && $classement === 'stop') {
                    $extension = $this->etendre($ws, $l);
                }

                if ($rejeu && $classement === 'absence') {
                    return null; // déjà repoussée : un rejeu plus tard repousserait encore
                }
                $tache = $this->effets->appliquer($ws, $l, $classement, $creerTache);
                // Après les effets : arrêter d'abord ferait perdre à la tâche les inscriptions retrouvées par l'adresse.
                $this->retenirLaPersonneReliee($ws, $id);

                return $tache;
            });

            return $this->resumeDe($ws, $id) + [
                'resume_crm' => ['classement' => $classement, 'le' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                    'lien' => '/envoi/reponses/' . $id, 'tache' => $tache, 'opposition' => $classement === 'stop']
                    + ($extension === null ? [] : ['extension_organisation' => $extension]),
            ];
        });
    }

    /**
     * L'entreprise qu'un STOP étendu viserait. Plusieurs possibles : on ne devine pas.
     *
     * @param  array<int, string>  $entreprises  fiche => SIREN
     * @return array{0: string, 1: int|null, 2: string} [possible | entreprise_inconnue | sans_siren, fiche, SIREN]
     */
    private static function cible(array $entreprises): array
    {
        if (count($entreprises) !== 1) {
            return ['entreprise_inconnue', null, ''];
        }
        $siren = (string) reset($entreprises);

        return [preg_match('/^[0-9]{9}$/D', $siren) === 1 ? 'possible' : 'sans_siren', array_key_first($entreprises), $siren];
    }

    /**
     * L'entreprise de la réponse n'est plus à démarcher.
     *
     * @param  LigneReponse  $l
     * @return string enregistree | entreprise_inconnue | sans_siren
     */
    private function etendre(string $ws, object $l): string
    {
        [$etat, , $siren] = self::cible($this->effets->entreprises($ws, $l));
        if ($etat !== 'possible') {
            return $etat;
        }
        NePasDemarcher::exclureSansFin($ws, $siren);

        return 'enregistree';
    }

    /**
     * Ce que l'écran dit AVANT le geste : même issue que `etendre`, aucune écriture, un nombre borné de requêtes. `exclue` : aujourd'hui,
     * STOP ou liste du site. État illisible : `inconnu`, jamais « non exclue », et les réponses restent lisibles (point de reprise).
     *
     * @param  list<LigneReponse>  $lignes
     * @param  array<int, list<string>>|null  $visees  déjà lues pour la liste (peut couvrir plus de réponses)
     * @return array<int, array{etat: string, exclue: bool|null, organisation: string|null}> par réponse
     */
    private function extensionsStop(string $ws, array $lignes, ?array $visees = null): array
    {
        if ($lignes === []) {
            return [];
        }
        try {
            return DB::transaction(function () use ($ws, $lignes, $visees): array {
                $entreprises = $this->effets->entreprisesParLot($ws, $lignes, $visees);
                $cibles = array_map(static fn ($l): array => self::cible($entreprises[$l->id] ?? []), array_column($lignes, null, 'id'));
                $noms = DB::table('companies')->where('workspace_id', $ws)->whereIn('id', array_filter(array_column($cibles, 1)))->get(['id', 'denomination', 'deleted_at'])->keyBy('id');
                $sirens = array_values(array_unique(array_column(array_filter($cibles, static fn (array $c): bool => $c[0] === 'possible'), 2)));
                $stops = NePasDemarcher::stopsEnVigueur($sirens);
                $exclues = NePasDemarcher::exclues($ws, $sirens);

                return array_map(static fn (array $c): array => [
                    'etat' => $c[0] === 'possible' && isset($stops[$c[2]]) ? 'enregistree' : $c[0],
                    'exclue' => $c[0] === 'possible' && isset($exclues[$c[2]]),
                    'organisation' => $c[1] === null ? null : $noms->get($c[1])?->denomination,
                ], $cibles);
            });
        } catch (\Throwable $e) {
            report($e);

            return array_fill_keys(array_column($lignes, 'id'), ['etat' => 'inconnu', 'exclue' => null, 'organisation' => null]);
        }
    }

    /**
     * Annule le classement HUMAIN courant (ajout d'une ligne `annulation`, rien n'est effacé ni défait : arrêts, tâches et avis restent).
     *
     * @return array{0: string, 1: ?array<string, mixed>} [état, résumé] : ok | inconnue | pas_traitee | stop_definitif
     */
    public function annuler(string $ws, string $userId, int $id): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $userId, $id): array {
            if ($this->ligne($ws, $id) === null) {
                return ['inconnue', null];
            }

            $etat = DB::transaction(function () use ($ws, $userId, $id): string {
                $this->verrou($ws, $id);
                $courant = $this->courant($ws, $id);
                if ($courant === null || $courant['geste'] !== 'classement' || $courant['auteur'] !== 'humain') {
                    return 'pas_traitee';
                }
                if ($courant['classement'] === 'stop') {
                    return 'stop_definitif';
                }
                DB::table('envoi_reponses_classements')->insert([
                    'workspace_id' => $ws, 'reponse_id' => $id, 'geste' => 'annulation', 'classement' => $courant['classement'],
                    'confiance' => 100, 'auteur' => 'humain', 'auteur_id' => $userId, 'cree_le' => now(),
                ]);

                // Le classement redevient la suggestion : au doute, on retient.
                $this->retenirLaPersonneReliee($ws, $id);

                return 'ok';
            });

            return $etat === 'ok'
                ? ['ok', ($this->resumeDe($ws, $id) ?? []) + ['message' => 'Classement annulé. Les arrêts et les tâches déjà créés sont conservés.']]
                : [$etat, null];
        });
    }

    /**
     * Réponse reliée à une fiche ou rattachée à un envoi à la main, et qui n'est pas (ou plus) une « absence » : la personne reliée
     * et ses collègues attendent. Aucune adresse n'est opposée ici. À appeler sous le verrou, après la ligne de classement.
     */
    private function retenirLaPersonneReliee(string $ws, int $id): void
    {
        $l = $this->ligne($ws, $id);
        if ($l === null || $l->classement === 'absence') {
            return;
        }
        if ($l->contact_id !== null || DB::table('envoi_rattachements')->where('workspace_id', $ws)->where('evenement_id', $l->evenement_id)->exists()) {
            $this->effets->rattachementManuel($ws, $l, $l->classement, $l->contact_id);
        }
    }

    /**
     * Dernière ligne COURANTE (classement ou annulation) de la réponse ; à lire sous le verrou.
     *
     * @return array{geste: string, classement: string, auteur: string}|null
     */
    private function courant(string $ws, int $id): ?array
    {
        $l = DB::table('envoi_reponses_classements')->where('workspace_id', $ws)->where('reponse_id', $id)->whereIn('geste', ['classement', 'annulation'])->orderByDesc('id')->first(['geste', 'classement', 'auteur']);

        return $l === null ? null : ['geste' => (string) $l->geste, 'classement' => (string) $l->classement, 'auteur' => (string) $l->auteur];
    }

    /**
     * Les adresses qu'un STOP ferme : qui a écrit, à qui on avait écrit et, après une de nos réponses, toutes celles de la conversation. Dans un seul ordre : deux STOP
     * qui se croisent prennent leurs verrous de la même façon. Conversation coupée : celles déjà connues avant la coupure.
     *
     * @param  LigneReponse  $l
     * @param  string|null  $journal  motif sous lequel noter une coupure ; null : la relève l'a déjà notée
     * @return list<string>
     */
    private function aOpposer(string $ws, object $l, ?string $journal = null): array
    {
        // Le message répond à l'une de NOS réponses : `emp_dest` n'est plus la première adresse. Un message rattaché à la main à l'envoi d'un collègue, lui, n'oppose pas le collègue.
        $injection = DB::table('envoi_evenements')->where('workspace_id', $ws)->where('id', $l->evenement_id)->value('id_injection');
        $fermes = is_string($injection) ? (new InscriptionsDuRetour)->aOpposer($ws, $injection) : null;
        $conversation = $fermes !== null && $fermes['suite'] ? $fermes['adresses'] : [];
        $empreintes = array_values(array_unique(array_filter(array_map(static fn (mixed $e): string => trim((string) $e), [$l->emp_evt, $l->emp_dest, ...$conversation]))));
        sort($empreintes);
        if ($journal !== null && is_string($injection) && ($fermes['coupee'] ?? false)) {
            InscriptionsDuRetour::noterCoupure($ws, $injection, $journal, count($empreintes));
        }

        return $empreintes;
    }

    /** Un lien par adresse (réutilisé au rejeu) → UNE opposition, mise à l'écart sans effacement. */
    private function opposer(string $ws, string $empreinte): void
    {
        (new OpposerAdresse($this->opposition))->executer($ws, $empreinte, EnregistrerOpposition::CANAL_REPONSE);
    }

    /** @return array{0: string, 1: ?array<string, mixed>}  [état, résultat] : ok | inconnue | inconnue_injection | deja */
    public function rattacher(string $ws, string $userId, int $id, string $injection): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $userId, $id, $injection): array {
            $l = $this->ligne($ws, $id);
            if ($l === null) {
                return ['inconnue', null];
            }
            // Même règle que le déclencheur de base : l'identifiant du registre vit dans l'une OU l'autre table, pour cet espace.
            $connue = DB::table('envoi_injections_smtp')->where('workspace_id', $ws)->where('id_injection', $injection)->exists()
                || DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('id_injection', $injection)->exists();
            if (! $connue) {
                return ['inconnue_injection', null];
            }
            $ecrit = DB::transaction(function () use ($ws, $userId, $id, $injection, $l): bool {
                $this->verrou($ws, $id);
                $relue = $this->ligne($ws, $id) ?? $l; // un collègue a pu classer entre-temps
                if ($relue->rattachee === true) {
                    return false;
                }
                try {
                    DB::transaction(fn () => DB::table('envoi_rattachements')->insert([
                        'workspace_id' => $ws, 'evenement_id' => $l->evenement_id, 'id_injection' => $injection,
                        'empreinte_destinataire' => $l->emp_evt, 'decide_par' => 'utilisateur:' . $userId,
                    ]));
                } catch (QueryException) {
                    return false; // l'index unique a refusé un second rattachement
                }
                // Même transaction : pas de rattachement gardé sans ses relances retenues.
                $this->effets->rattachementManuel($ws, $relue, $relue->classement);

                return true;
            });

            return $ecrit ? ['ok', $this->resumeDe($ws, $id) + ['resume_crm' => null]] : ['deja', null];
        });
    }

    /**
     * Fiche existante (même adresse) renvoyée telle quelle, sans modification. Sinon création par le service CRM
     * (base légale : intérêt légitime B2B, art. 14 — provenance gardée), dans une organisation DÉJÀ connue.
     *
     * `$leverDoute` : cette personne confirme répondre bien que l'adresse d'origine soit introuvable. Noté seulement si ce doute existe
     * (`DOUTE_LEVE`, avec son auteur) ; une réponse déjà reliée garde alors sa fiche. Rejouable. Fiche et doute se lisent sous le verrou :
     * si un collègue vient de relier ailleurs, son choix est gardé et le doute n'est pas levé (personne n'a confirmé pour cette fiche-là).
     * Demandé, `doute_leve` le dit : vrai seulement si le doute est levé au nom de cette personne et qu'aucun autre refus n'est arrivé entre-temps.
     *
     * @return array{0: string, 1: ?array<string, mixed>} [état, résultat] : ok | inconnue | organisation_inconnue
     */
    public function creerFiche(string $ws, string $userId, int $id, string $prenom, string $nom, ?string $organisation, string $provenance, bool $leverDoute = false, ?int $entrepriseId = null): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $userId, $id, $prenom, $nom, $organisation, $provenance, $leverDoute, $entrepriseId): array {
            $avant = $this->ligne($ws, $id);
            if ($avant === null) {
                return ['inconnue', null];
            }
            $email = mb_strtolower(trim(Crypt::decryptString($avant->expediteur_chiffre)));

            return DB::transaction(function () use ($ws, $userId, $id, $prenom, $nom, $organisation, $provenance, $leverDoute, $entrepriseId, $email, $avant): array {
                $this->verrou($ws, $id);
                $l = $this->ligne($ws, $id) ?? $avant;
                $refus = $leverDoute ? $this->refusDeRepondre($ws, $id) : null;
                $doute = $refus === 'origine_introuvable' && $l->contact_id === $avant->contact_id;
                $contactId = $leverDoute && $l->contact_id !== null ? $l->contact_id : DB::table('contacts')->where('workspace_id', $ws)->where('email', $email)->orderBy('id')->value('id');
                if ($contactId === null) {
                    // L'entreprise choisie à l'écran l'emporte sur son nom : deux homonymes ne se confondent pas.
                    $societes = DB::table('companies')->where('workspace_id', $ws);
                    $societe = match (true) {
                        $entrepriseId !== null => $societes->where('id', $entrepriseId)->whereNull('deleted_at')->value('id'),
                        $organisation !== null => $societes->whereRaw('lower(denomination) = ?', [mb_strtolower(trim($organisation))])->orderBy('id')->value('id'),
                        default => null,
                    };
                    if ($societe === null) {
                        return ['organisation_inconnue', null];
                    }
                    $r = $this->contacts->upsert(
                        $ws,
                        (int) $societe,
                        ListeSuppression::empreinte($email),
                        null,
                        $email,
                        $prenom,
                        $nom,
                        null,
                        'legitimate_interest_b2b',
                        discoverySource: 'envoi_reponse',
                    );
                    if ($r === null) {
                        return ['organisation_inconnue', null];
                    }
                    $contactId = $r[0];
                    if ($r[1] === IngestOutcome::CREATED) {
                        DB::update(
                            'UPDATE contacts SET metadata = metadata || ?::jsonb WHERE id = ? AND workspace_id = ?',
                            [json_encode(['provenance' => mb_substr($provenance, 0, 200)], JSON_THROW_ON_ERROR), $contactId, $ws],
                        );
                    }
                }
                $courant = DB::table('envoi_reponses_classements')->where('reponse_id', $id)->where('geste', 'classement')->orderByDesc('id')->first();
                $deja = DB::table('envoi_reponses_classements')->where('reponse_id', $id)->where('geste', 'fiche')->orderByDesc('id')->value('contact_id');
                if ($courant !== null && ($doute || (int) $deja !== (int) $contactId)) {
                    DB::table('envoi_reponses_classements')->insert([
                        'workspace_id' => $ws, 'reponse_id' => $id, 'geste' => 'fiche', 'classement' => $courant->classement,
                        'confiance' => $doute ? self::DOUTE_LEVE : 100, 'auteur' => 'humain', 'auteur_id' => $userId, 'contact_id' => $contactId, 'cree_le' => now(),
                    ]);
                }

                // Rejeu d'une « absence » sur la même fiche : la relance est déjà repoussée.
                if (! ($l->classement === 'absence' && (int) $deja === (int) $contactId)) {
                    $this->effets->rattachementManuel($ws, $l, $l->classement, (int) $contactId);
                }

                // Le dernier geste, relu : sa propre confirmation, notée à l'instant ou déjà avant (rejeu) ; jamais celle d'un collègue.
                $aSonNom = $leverDoute && in_array($refus, [null, 'origine_introuvable'], true) && ($g = DB::table('envoi_reponses_classements')->where('reponse_id', $id)
                    ->where('geste', 'fiche')->orderByDesc('id')->first(['auteur_id', 'confiance'])) !== null && $g->auteur_id === $userId && (int) $g->confiance === self::DOUTE_LEVE;

                return ['ok', $this->resumeDe($ws, $id) + ['resume_crm' => null] + ($leverDoute ? ['doute_leve' => $aSonNom] : [])];
            });
        });
    }

    private function verrou(string $ws, int $id): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_reponse|' . $ws . '|' . $id]);
    }

    private static function iso(mixed $v): string
    {
        return Carbon::parse((string) $v)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
