<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Creation\DateDepart;
use App\Envoi\Creation\ValidationCampagne;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\CampagneRefusee;
use App\Envoi\JourEnvoi;
use App\Envoi\Resultats\FaitsCampagnes;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Support\LectureBornee;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Lecture du suivi des campagnes (R09) : liste, calendrier, fiche, destinataires. LECTURE SEULE, aucune écriture.
 * Les compteurs viennent de `CompteursCampagne` (L6-A, lecture seule) : une requête pour toute la page de la liste, une pour la fiche.
 * Une campagne sans séquence (ou d'un autre espace) a des compteurs à 0 ; la liste nominative est dans `DestinatairesCampagne`.
 * Les gestes rendent la forme `CampagneSuivi` avec des zéros (`exposer` sans compteurs).
 */
final class LectureCampagnes
{
    public const PAR_PAGE_MAX = 100;

    public const CALENDRIER_JOURS_MAX = 62;

    /** Délai de chaque requête du calcul des tableaux de la fiche : au-delà, ils sont « non lus » et le reste de la fiche s'affiche. */
    private const DELAI_TABLEAUX_MS = 5000;

    public const STATUTS = ['brouillon', 'a_valider', 'programmee', 'en_cours', 'en_pause', 'terminee', 'arretee'];

    /** Pas encore validée : la date saisie n'est qu'un brouillon. */
    private const SANS_DATE = ['brouillon', 'a_valider'];

    /** U1 : domaine des boîtes choisies (nul s'il n'est pas unique), dans la MÊME requête que la campagne. */
    private const DOMAINE_DES_BOITES = "(SELECT CASE WHEN count(b.id) = count(*) AND count(DISTINCT lower(split_part(b.adresse, '@', 2))) = 1 THEN min(lower(split_part(b.adresse, '@', 2))) END
        FROM unnest(envoi_campagnes.boites) AS u(id) LEFT JOIN envoi_boites b ON b.id = u.id AND b.workspace_id = envoi_campagnes.workspace_id) AS domaine_boites";

    /** U1 : domaine de la première boîte déjà prise par la séquence de la campagne. */
    private const DOMAINE_DE_LA_SEQUENCE = "(SELECT lower(split_part(b.adresse, '@', 2)) FROM envoi_sequences s
        JOIN envoi_inscriptions i ON i.sequence_id = s.id AND i.workspace_id = s.workspace_id JOIN envoi_boites b ON b.id = i.boite_id AND b.workspace_id = i.workspace_id
        WHERE s.workspace_id = envoi_campagnes.workspace_id AND s.campagne_id = envoi_campagnes.id ORDER BY i.inscrite_le, i.id LIMIT 1) AS domaine_sequence";

    public function __construct(private readonly int $delaiTableauxMs = self::DELAI_TABLEAUX_MS) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>, par_statut: array<string, int>} */
    public function liste(string $ws, ?string $statut, ?string $recherche, int $page, int $parPage): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $statut, $recherche, $page, $parPage): array {
            $base = fn () => DB::table('envoi_campagnes')->where('workspace_id', $ws)
                ->when($recherche !== null && $recherche !== '', fn ($q) => $q->whereRaw("nom ILIKE ? ESCAPE '\\'", ['%' . addcslashes((string) $recherche, '%_\\') . '%']));
            $parStatut = array_fill_keys(self::STATUTS, 0);
            foreach ($base()->selectRaw('statut, count(*) AS n')->groupBy('statut')->get() as $l) {
                $parStatut[$l->statut] = (int) $l->n;
            }
            $total = array_sum($parStatut);
            $lignes = $base()->when($statut !== null, fn ($q) => $q->where('statut', $statut))
                ->selectRaw(self::COLONNES_FREIN)->selectRaw(self::DOMAINE_DES_BOITES)->selectRaw(self::DOMAINE_DE_LA_SEQUENCE)
                ->orderByDesc('cree_le')->orderBy('id')->offset(($page - 1) * $parPage)->limit($parPage)->get();
            $filtre = $statut === null ? $total : $parStatut[$statut];

            $compteurs = (new CompteursCampagne)->pourListe($ws, array_values(array_map(static fn (\stdClass $l): string => (string) $l->id, $lignes->all())), true);
            $blocages = (new RaisonBlocage)->pour($ws, array_values($lignes->all()));

            $domaines = $this->domaines($ws, array_values($lignes->all()));

            return [
                'data' => array_values($lignes->map(fn ($c) => self::exposer($c, $compteurs[$c->id] ?? null, $blocages[$c->id] ?? null, $domaines[$c->id]))->all()),
                'meta' => ['page' => $page, 'par_page' => $parPage, 'total' => $filtre, 'pages' => (int) ceil($filtre / $parPage)],
                'par_statut' => $parStatut,
            ];
        });
    }

    /**
     * Une ligne par jour et par campagne. `envoyes` : messages partis ce jour-là (Paris). `prevus` : les mêmes, plus ceux dont l'échéance tombe ce
     * jour-là ; une échéance dépassée part au plus tôt, donc aujourd'hui. Une campagne en pause n'a plus d'échéance prévue. `prevus` nul : départ
     * daté, sans personne inscrite, donc sans nombre connu.
     *
     * @return list<array<string, mixed>>
     */
    public function calendrier(string $ws, CarbonImmutable $du, CarbonImmutable $au): array
    {
        [$debut, $fin] = [$du->startOfDay(), $au->addDay()->startOfDay()];
        // La date saisie est un texte : la base dégrossit au jour près, `DateDepart` tranche.
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_campagnes')->where('workspace_id', $ws)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('envoi_prevu_le', '>=', $debut)->where('envoi_prevu_le', '<', $fin))
                ->orWhere(fn ($q) => $q->whereNull('envoi_prevu_le')->whereNotIn('statut', self::SANS_DATE)
                    ->whereRaw("left(saisie->'contenu'->>'debut_le', 10) BETWEEN ? AND ?", [$du->subDay()->format('Y-m-d'), $au->addDay()->format('Y-m-d')])))
            ->get(['id', 'nom', 'statut', 'envoi_prevu_le', 'saisie'])
            ->map(fn ($c) => ['le' => DateDepart::deCampagne($c), 'c' => $c])->filter(fn (array $l): bool => $l['le'] >= $debut && $l['le'] < $fin)
            ->sortBy([['le', 'asc'], ['c.id', 'asc']])
            ->map(fn (array $l) => ['jour' => CarbonImmutable::instance($l['le'])->setTimezone(config('app.timezone'))->format('Y-m-d'), 'campagne_id' => $l['c']->id, 'nom' => $l['c']->nom, 'statut' => $l['c']->statut, 'prevus' => null, 'envoyes' => 0])
            ->all());
        $connus = [];
        foreach ($this->messagesParJour($ws, $du, $au) as $m) {
            $connus[$m['jour'] . '|' . $m['campagne_id']] = $m;
        }
        foreach ($lignes as $l) {
            $connus[$l['jour'] . '|' . $l['campagne_id']] ??= $l;
        }
        ksort($connus, SORT_STRING);

        return array_values($connus);
    }

    /** @return list<array{jour: string, campagne_id: string, nom: string, statut: string, prevus: int, envoyes: int}> */
    private function messagesParJour(string $ws, CarbonImmutable $du, CarbonImmutable $au): array
    {
        $aujourdhui = JourEnvoi::de()->format('Y-m-d');
        $lignes = CompteursCampagne::lire($ws, <<<'SQL'
            WITH mouvements AS (
                SELECT i.sequence_id, (m.maj_le AT TIME ZONE 'Europe/Paris')::date AS jour, 1 AS envoye
                FROM envoi_messages m JOIN envoi_inscriptions i ON i.workspace_id = m.workspace_id AND i.id = m.inscription_id
                WHERE m.workspace_id = ?::uuid AND m.statut = 'envoye'
                UNION ALL
                SELECT i.sequence_id, GREATEST((i.prochaine_echeance AT TIME ZONE 'Europe/Paris')::date, ?::date), 0
                FROM envoi_inscriptions i JOIN envoi_campagnes a ON a.workspace_id = i.workspace_id AND a.sequence_id = i.sequence_id AND a.statut IN ('programmee', 'en_cours')
                WHERE i.workspace_id = ?::uuid AND i.statut = 'active' AND i.prochaine_echeance IS NOT NULL
            )
            SELECT c.id, c.nom, c.statut, x.jour::text AS jour, count(*)::int AS prevus, sum(x.envoye)::int AS envoyes
            FROM mouvements x JOIN envoi_campagnes c ON c.workspace_id = ?::uuid AND c.sequence_id = x.sequence_id
            WHERE x.jour BETWEEN ?::date AND ?::date GROUP BY c.id, c.nom, c.statut, x.jour
            SQL, [$ws, $aujourdhui, $ws, $ws, $du->format('Y-m-d'), $au->format('Y-m-d')]);

        return array_map(static fn (\stdClass $l): array => ['jour' => (string) $l->jour, 'campagne_id' => (string) $l->id, 'nom' => (string) $l->nom,
            'statut' => (string) $l->statut, 'prevus' => (int) $l->prevus, 'envoyes' => (int) $l->envoyes], $lignes);
    }

    /**
     * Messages à l'adresse générale de cette campagne (forme `RepliCompteurs`) : personnes inscrites par ce repli, messages partis, réponses.
     *
     * @param  array<string, mixed>  $n  sortie de `CompteursCampagne`
     * @return array{actif: bool, inscrits: int, envoyes: int, reponses: int, ecartes_plafond: int, plafond_jour: int}
     */
    private function repli(string $ws, ?string $sequence, array $n): array
    {
        $l = $sequence === null ? null : DB::selectOne(
            "SELECT count(*) AS inscrits,
                    COALESCE(sum((SELECT count(*) FROM envoi_messages m WHERE m.workspace_id = i.workspace_id AND m.inscription_id = i.id AND m.statut = 'envoye')), 0) AS envoyes,
                    count(*) FILTER (WHERE EXISTS (SELECT 1 FROM envoi_inscriptions_evenements e WHERE e.workspace_id = i.workspace_id AND e.inscription_id = i.id AND e.evenement = 'reponse')) AS reponses
               FROM envoi_inscriptions i WHERE i.workspace_id = ? AND i.sequence_id = ? AND i.repli_generique",
            [$ws, $sequence],
        );

        return [
            'actif' => RepliGenerique::ouvert($ws), 'inscrits' => (int) ($l->inscrits ?? 0), 'envoyes' => (int) ($l->envoyes ?? 0), 'reponses' => (int) ($l->reponses ?? 0),
            'ecartes_plafond' => (int) ($n['preparation']['repli']['ecartes_plafond'] ?? 0),
            'plafond_jour' => RepliGenerique::plafondJour($ws, app(DepotSocle::class)->plafondEspace($ws)),
        ];
    }

    /** @return array<string, mixed> forme `lireCampagne` du contrat */
    public function fiche(string $ws, string $id): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $id): array {
            $c = DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', $id)
                ->selectRaw(self::COLONNES_FREIN)->selectRaw(self::DOMAINE_DES_BOITES)->selectRaw(self::DOMAINE_DE_LA_SEQUENCE)->first() ?? throw CampagneRefusee::introuvable();
            $n = (new CompteursCampagne)->pourListe($ws, [$id], true)[$id];
            $blocage = (new RaisonBlocage)->pour($ws, [$c])[$c->id] ?? null;
            // Les tableaux sont facultatifs : la fiche, et ses boutons Pause et Arrêter, ne dépendent pas d'eux.
            $faits = LectureBornee::tenter($this->delaiTableauxMs, 'fiche de campagne : tableaux', fn (): array => (new FaitsCampagnes)->lire($ws, [$id]));

            return [
                'maintenant' => CarbonImmutable::now()->toIso8601ZuluString(),
                'campagne' => self::exposer($c, $n, $blocage, $this->domaines($ws, [$c])[$c->id]),
                'sequence' => $faits === null || $c->sequence_id === null ? [] : self::parMessage($faits, (string) $c->saisie),
                'derniers_evenements' => [],
                'compteurs' => self::compteurs($n) + ['repli' => $this->repli($ws, $c->sequence_id === null ? null : (string) $c->sequence_id, $n)],
                'preparation' => $n['preparation'] === null ? null : $n['preparation']
                    + (in_array($c->statut, RaisonBlocage::STATUTS, true) && AppartenanceCible::supprimee($ws, (string) $c->cible) ? ['cible_supprimee' => true] : []),
                'bilan' => $this->bilan($ws, $id, (int) $n['touches']),
                'cible_figee' => CibleFigee::lire($ws, $id),
                // Faux : les trois tableaux sont vides parce que non lus, pas parce qu'ils sont à zéro.
                'tableaux_lus' => $faits !== null,
                'par_boite' => $faits === null ? [] : $this->parBoite($ws, $faits, self::boites($c->boites)),
                'par_jour' => $faits === null ? [] : self::parJour($faits),
                'ab' => null,
                'fin_prevue_le' => null,
            ];
        });
    }

    /** @return array<string, mixed>|null « Visés, Retenus, Partis, Écartés » ; à appeler dans le contexte d'espace */
    private function bilan(string $ws, string $id, int $partis): ?array
    {
        $m = DB::table('envoi_campagnes_materialisations')->where('workspace_id', $ws)->where('campagne_id', $id)->first(['etat', 'compteurs']);

        return $m === null ? null : BilanCampagne::depuis((array) json_decode((string) $m->compteurs, true), (string) $m->etat, $partis);
    }

    /**
     * Les boîtes choisies, puis celles qui ont servi (la boîte d'une inscription est figée), d'après le calcul partagé avec l'écran
     * Résultats (`FaitsCampagnes`). Envois et refus à l'envoi : messages ; réponses, rebonds et plaintes : personnes.
     *
     * @param  list<array{campagne: string, boite: ?string, etape: int, genre: string, jour: ?string, parti: ?string, n: int}>  $faits
     * @param  list<string>  $choisies
     * @return list<array{boite_id: string, adresse: string, envoyes: int, reponses: int, rebonds: int, plaintes: int, refus: int}>
     */
    private function parBoite(string $ws, array $faits, array $choisies): array
    {
        $nombres = FaitsCampagnes::sommer($faits, 'boite');
        ksort($nombres, SORT_STRING);
        $ids = array_values(array_unique([...$choisies, ...array_map('strval', array_keys($nombres))]));
        $adresses = $ids === [] ? [] : DB::table('envoi_boites')->where('workspace_id', $ws)->whereIn('id', $ids)->pluck('adresse', 'id')->all();
        $sortie = [];
        foreach ($ids as $b) {
            if (isset($adresses[$b])) {
                $n = $nombres[$b] ?? [];
                $sortie[] = ['boite_id' => $b, 'adresse' => (string) $adresses[$b], 'envoyes' => $n['envoye'] ?? 0, 'reponses' => $n['reponse'] ?? 0,
                    'rebonds' => ($n['rebond_dur'] ?? 0) + ($n['rebond_mou'] ?? 0), 'plaintes' => $n['plainte'] ?? 0, 'refus' => $n['refus_envoi'] ?? 0];
            }
        }

        return $sortie;
    }

    /**
     * Une ligne par message de la suite saisie.
     *
     * @param  list<array{campagne: string, boite: ?string, etape: int, genre: string, jour: ?string, parti: ?string, n: int}>  $faits
     * @return list<array<string, int|string>>
     */
    private static function parMessage(array $faits, string $saisie): array
    {
        $contenu = (array) (((array) json_decode($saisie, true))['contenu'] ?? []);
        $nombres = FaitsCampagnes::sommer($faits, 'etape');
        $sortie = [];
        foreach ((array) ($contenu['sequence'] ?? []) as $e) {
            if (! is_array($e) || ! isset($e['etape'], $e['message_id'])) {
                continue;
            }
            $n = $nombres[(string) $e['etape']] ?? [];
            $sortie[] = ['etape' => (int) $e['etape'], 'message_id' => (string) $e['message_id'], 'delai_jours' => (int) ($e['delai_jours'] ?? 0),
                'envoyes' => $n['envoye'] ?? 0, 'reponses' => $n['reponse'] ?? 0, 'rebonds' => ($n['rebond_dur'] ?? 0) + ($n['rebond_mou'] ?? 0),
                'refus' => $n['refus_envoi'] ?? 0];
        }

        return $sortie;
    }

    /**
     * Les messages partis chacun des sept derniers jours (Paris), zéros compris ; vide tant que rien n'est jamais parti.
     *
     * @param  list<array{campagne: string, boite: ?string, etape: int, genre: string, jour: ?string, parti: ?string, n: int}>  $faits
     * @return list<array{jour: string, envoyes: int}>
     */
    private static function parJour(array $faits): array
    {
        $nombres = FaitsCampagnes::sommer($faits, 'jour');
        if (array_sum(array_column($nombres, 'envoye')) === 0) {
            return [];
        }
        $sortie = [];
        for ($j = 6, $fin = JourEnvoi::de(); $j >= 0; $j--) {
            $jour = $fin->modify("-{$j} days")->format('Y-m-d');
            $sortie[] = ['jour' => $jour, 'envoyes' => $nombres[$jour]['envoye'] ?? 0];
        }

        return $sortie;
    }

    /**
     * U1 : campagnes en cours (programmées, en cours, en pause) qui partent de ce domaine.
     *
     * @return list<array{id: string, nom: string, statut: string, public: string, repli: bool}>
     */
    public function duDomaine(string $ws, string $domaine): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $domaine): array {
            $lignes = array_values(DB::table('envoi_campagnes')->where('workspace_id', $ws)->whereIn('statut', ['programmee', 'en_cours', 'en_pause'])
                ->select('*')->selectRaw(self::DOMAINE_DES_BOITES)->selectRaw(self::DOMAINE_DE_LA_SEQUENCE)->orderByDesc('cree_le')->orderBy('id')->get()->all());
            $domaines = $this->domaines($ws, $lignes);
            $sortie = [];
            foreach ($lignes as $c) {
                if ($domaines[$c->id]['nom'] === mb_strtolower($domaine)) {
                    $sortie[] = ['id' => (string) $c->id, 'nom' => (string) $c->nom, 'statut' => (string) $c->statut,
                        'public' => (string) ((array) json_decode($c->cible, true))['libelle'], 'repli' => $domaines[$c->id]['origine'] === 'repli'];
                }
            }

            return $sortie;
        });
    }

    /**
     * U1 : le domaine de chaque campagne, dans l'ordre que suit le séquenceur (`SourceExpeditionDb::domainePourInscription`) : boîtes
     * choisies ; sinon boîte déjà prise par la séquence ; sinon premier domaine prêt (lu une seule fois, et seulement s'il en faut un).
     * Nom nul : indéterminé, réseau, ou campagne close. À appeler dans le contexte d'espace.
     *
     * @param  list<\stdClass>  $lignes  avec les colonnes `domaine_boites` et `domaine_sequence`
     * @return array<string, array{nom: ?string, origine: string}>
     */
    private function domaines(string $ws, array $lignes): array
    {
        $premier = false; // pas encore lu
        $sortie = [];
        foreach ($lignes as $c) {
            if (self::boites($c->boites) !== []) {
                [$nom, $origine] = [$c->domaine_boites, 'boites'];
            } elseif ($c->domaine_sequence !== null) {
                [$nom, $origine] = [$c->domaine_sequence, 'sequence'];
            } else {
                [$nom, $origine] = [null, 'repli'];
                if (! in_array($c->statut, ['terminee', 'arretee'], true)) {
                    if ($premier === false) {
                        $pret = app(SourceExpeditionDb::class)->domainesPrets($ws, 'prospection')[0] ?? null;
                        $premier = $pret === null ? null : mb_strtolower($pret);
                    }
                    $nom = $premier;
                }
            }
            // Le réseau part de son propre flux : ni boîte ni repli de prospection.
            if (isset(((array) json_decode((string) $c->saisie, true))['contenu']['reseau'])) {
                [$nom, $origine] = [null, 'reseau'];
            }
            $sortie[(string) $c->id] = ['nom' => $nom === null ? null : (string) $nom, 'origine' => $origine];
        }

        return $sortie;
    }

    /**
     * Forme `compteurs` du contrat : les clés historiques sont reliées aux définitions de L6-A (`partis` = touches, `ont_repondu` = reponses,
     * `desinscrits` = oppositions, contactées ou non : les désinscriptions DE la campagne sont `desinscriptions`, `exclus` = exclus_preparation, `en_file` = actives) ; `en_pause_absence` reste 0 (l'état n'existe pas) ;
     * `limite_refus` reste 0 (hors périmètre). `suivi_ouvertures` n'est PAS exposé : la garde `aucune-ouverture-envoi` interdit ce mot dans les contrats (ESCALADE, voir L6-B.md) ; `ouverts` nul suffit à dire « non suivi ».
     *
     * @param  array<string, mixed>  $n  sortie de `CompteursCampagne`
     * @return array<string, mixed>
     */
    private static function compteurs(array $n): array
    {
        return [
            'en_file' => $n['actives'], 'partis' => $n['touches'], 'refuses' => $n['refuses'], 'ont_repondu' => $n['reponses'], 'exclus' => $n['exclus_preparation'],
            'desinscrits' => $n['oppositions'], 'arretes_entreprise' => $n['arretes_entreprise'], 'en_pause_absence' => 0,
            'taux_refus' => $n['taux_refus'], 'limite_refus' => 0, 'taux_desinscription' => $n['taux_desinscription'],
            'inscrits' => $n['inscrits'], 'envoyes' => $n['envoyes'], 'touches' => $n['touches'], 'ouverts' => $n['ouverts'],
            'reponses' => $n['reponses'], 'rebonds_durs' => $n['rebonds_durs'], 'rebonds_mous' => $n['rebonds_mous'], 'oppositions' => $n['oppositions'],
            'desinscriptions' => $n['desinscriptions'], 'arretes_campagne' => $n['arretes_campagne'], 'exclus_preparation' => $n['exclus_preparation'], 'issues' => $n['issues'],
        ];
    }

    /** Nombre de pauses que le frein par campagne a posées (`envoi_campagnes` doit être la table interrogée). */
    public const PAUSES_FREIN_SQL = "(SELECT count(*) FROM envoi_campagnes_journal j WHERE j.workspace_id = envoi_campagnes.workspace_id AND j.campagne_id = envoi_campagnes.id
        AND j.transition = 'en_cours>en_pause' AND j.motif LIKE '" . FreinsCampagne::PREFIXE . "%')";

    /** Lu dans la MÊME instruction que la campagne : la liste garde son nombre constant de requêtes. */
    private const COLONNES_FREIN = 'envoi_campagnes.*, ' . self::PAUSES_FREIN_SQL . ' AS pauses_frein,
        (SELECT jsonb_build_object(\'motif\', j.motif, \'le\', j.cree_le) FROM envoi_campagnes_journal j
            WHERE j.workspace_id = envoi_campagnes.workspace_id AND j.campagne_id = envoi_campagnes.id ORDER BY j.id DESC LIMIT 1) AS dernier_journal,
        (SELECT j.cree_le FROM envoi_campagnes_journal j WHERE j.workspace_id = envoi_campagnes.workspace_id AND j.campagne_id = envoi_campagnes.id
            AND j.transition = \'a_valider>programmee\' ORDER BY j.id DESC LIMIT 1) AS validee_le';

    /** Existence vérifiée (404 sinon). */
    public function existe(string $ws, string $id): void
    {
        WorkspaceContext::run($ws, fn () => DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', $id)->exists()) || throw CampagneRefusee::introuvable();
    }

    /**
     * @param  array<string, mixed>|null  $compteurs  sortie de `CompteursCampagne` ; absente = zéros (les gestes rendent toujours la forme)
     * @param  array{code: string, message: string}|null  $blocage  sortie de `RaisonBlocage` (B8-A) ; absent = null (les gestes ne le calculent pas)
     * @param  array{nom: ?string, origine: string}|null  $domaine  sortie de `domaines` ; absente des réponses aux gestes
     * @return array<string, mixed> forme `CampagneSuivi` du contrat
     */
    public static function exposer(\stdClass $c, ?array $compteurs = null, ?array $blocage = null, ?array $domaine = null): array
    {
        $cible = (array) json_decode($c->cible, true);
        $le = in_array($c->statut, self::SANS_DATE, true) ? null : DateDepart::deCampagne($c);
        if ($le !== null && $le <= CarbonImmutable::now()) {
            $le = null;   // date passée (campagne commencée ou jamais lancée) : ce n'est plus un « prochain » départ
        }

        return [
            'id' => $c->id, 'nom' => $c->nom, 'statut' => $c->statut,
            'cible' => ['type' => $cible['type'], 'reference' => $cible['reference'], 'libelle' => $cible['libelle'], 'total' => 0],
            // `envoyes` compte des messages (relances comprises), `touches` et `total` des personnes : seuls ces deux-là se comparent.
            'envoyes' => (int) ($compteurs['envoyes'] ?? 0), 'touches' => (int) ($compteurs['touches'] ?? 0), 'total' => (int) ($compteurs['inscrits'] ?? 0), 'reponses' => (int) ($compteurs['reponses'] ?? 0), 'reponses_interessees' => (int) ($compteurs['reponses_interessees'] ?? 0),
            'prochain_envoi_le' => $le === null ? null : CarbonImmutable::instance($le)->utc()->toIso8601ZuluString(),
            'cree_le' => CarbonImmutable::parse($c->cree_le)->utc()->toIso8601ZuluString(),
            'boites' => self::boites($c->boites), 'etapes' => (int) $c->nb_etapes,
            'envoi_ferme' => ! (bool) config('envoi.reel_actif'), 'version' => (int) $c->version, 'blocage' => $blocage,
            // Le motif n'est montré que tant que la pause du frein tient ; le décompte reste (fenêtre « Reprendre »).
            'frein' => self::frein($c), 'pauses_frein' => (int) ($c->pauses_frein ?? 0),
            // Fin du délai d'annulation : la préparation attend jusque-là, « Lancer » aussi.
            'annulable_jusqua' => $c->statut !== 'programmee' || ! isset($c->validee_le) ? null
                : CarbonImmutable::parse((string) $c->validee_le)->addMinutes(ValidationCampagne::ANNULATION_MINUTES)->utc()->toIso8601ZuluString(),
        ] + ($domaine === null ? [] : ['domaine' => $domaine]);
    }

    /**
     * @return ?array{code: string, message: string, le: string} nul hors `en_pause`, après une pause humaine, et sans les colonnes du frein (gestes)
     */
    private static function frein(\stdClass $c): ?array
    {
        if ($c->statut !== 'en_pause' || ! isset($c->dernier_journal)) {
            return null;
        }
        $j = (array) json_decode((string) $c->dernier_journal, true);
        $frein = FreinsCampagne::lire((string) $j['motif']);

        return $frein === null ? null : $frein + ['le' => CarbonImmutable::parse((string) $j['le'])->utc()->toIso8601ZuluString()];
    }

    /** @return list<string> */
    private static function boites(string $pg): array
    {
        $interieur = trim($pg, '{}');

        return $interieur === '' ? [] : explode(',', $interieur);
    }
}
