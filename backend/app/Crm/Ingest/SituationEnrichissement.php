<?php

namespace App\Crm\Ingest;

use App\Crm\FichesProtegees;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Propositions\Propositions;
use App\Crm\Propositions\ValeurOpposee;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\SiteFiable;
use App\Exceptions\OppositionsIllisibles;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use App\Support\LinkedinSlug;
use App\Support\MasquageCoordonnees;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * MC-06 — ce que l'écran « À valider » montre : la file, une transmission face à ses fiches candidates (avant, puis après), le journal.
 * LECTURE SEULE, dans le contexte de l'espace. L'apporteur n'apparaît nulle part ici (`NomApporteur`, une transmission à la fois) : ni
 * filtre, ni tri, ni compte par apporteur (garde MC-09).
 *
 * Les fiches sortent par leurs MODÈLES (`Company`, `Contact`) : `MasqueProvenanceTiers` ôte les origines tiers à tout autre rôle.
 */
final class SituationEnrichissement
{
    public const STATUTS = ['a_valider', 'a_arbitrer', 'validee', 'refusee', 'opposee', 'remplacee', 'annulee', 'effacee'];

    public const EN_ATTENTE = ['a_valider', 'a_arbitrer'];

    public const TYPES = ['entreprise', 'entreprise_interlocuteur', 'media'];

    /** Clé de la transmission => colonne de la fiche. */
    public const COLONNES = [
        Propositions::ENTREPRISE => ['siren' => 'siren', 'siret' => 'siret', 'denomination' => 'denomination', 'code_postal' => 'postcode', 'ville' => 'city', 'site_web' => 'website'],
        Propositions::PERSONNE => ['prenom' => 'first_name', 'nom' => 'last_name', 'fonction' => 'title', 'email' => 'email', 'telephone' => 'phone'],
    ];

    /** Un humain peut accepter la valeur transmise à la place de celle de la fiche. */
    public const ACCEPTABLES = ['entreprise.denomination', 'entreprise.code_postal', 'entreprise.ville', 'personne.fonction', 'personne.telephone'];

    public function __construct(private readonly ReseauEnrichissementIngest $reception) {}

    /**
     * @param  list<string>  $statuts
     * @param  string  $cherche  vide : pas de recherche
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function file(string $espace, array $statuts, ?string $type, int $page, int $parPage, string $cherche = ''): array
    {
        $q = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereIn('statut', $statuts);
        if ($type !== null) {
            $q->where('type', $type);
        }
        if ($cherche !== '') {
            $q->whereIn('id', self::trouvees(clone $q, $cherche));
        }
        $total = (clone $q)->count();
        $lignes = $q->orderBy('recu_le')->orderBy('id')->forPage($page, $parPage)->get(['id', 'type', 'statut', 'action_proposee', 'charge', 'candidats', 'recu_le']);
        $lignes = collect($this->reception->recomparerLaPage($espace, $lignes->all()));

        $alertes = self::alertes($espace, $lignes->all());

        return ['total' => $total, 'data' => array_values($lignes->map(static function (stdClass $l) use ($alertes): array {
            $transmis = self::transmis($l);

            return ['id' => (int) $l->id, 'type' => $l->type, 'statut' => $l->statut, 'action_proposee' => $l->action_proposee, 'recu_le' => $l->recu_le,
                'entreprise' => $transmis[Propositions::ENTREPRISE]['denomination'] ?? null,
                'personne' => self::nomTransmis($transmis),
                'candidats' => count((array) json_decode((string) $l->candidats, true)), 'alerte' => $alertes[(int) $l->id] ?? null];
        })->all())];
    }

    /** @return array<string, int> les lignes de l'espace, par statut, sans filtre ni recherche */
    public function parStatut(string $espace): array
    {
        $n = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->groupBy('statut')->selectRaw('statut, count(*) AS n')->pluck('n', 'statut')->all();

        return array_replace(array_fill_keys(self::STATUTS, 0), array_map('intval', $n));
    }

    /**
     * La personne ou l'entreprise, dans ce que la liste MONTRE ({@see self::transmis()}) et dans les lignes en attente seulement : les autres ont leur
     * contenu retiré. Ni adresse ni numéro : une recherche ne dit jamais à qui est une coordonnée.
     *
     * @return list<int>
     */
    private static function trouvees(Builder $file, string $cherche): array
    {
        $mots = array_filter(explode(' ', RapprochementApporteur::normaliserNom($cherche)), static fn (string $m): bool => $m !== '');
        if ($mots === []) {
            return [];
        }
        // Chaque mot, dans n'importe quel ordre, dans un même texte : la personne, ou l'entreprise.
        $contient = static function (?string $texte) use ($mots): bool {
            $texte = RapprochementApporteur::normaliserNom((string) $texte);

            return array_filter($mots, static fn (string $m): bool => ! str_contains($texte, $m)) === [];
        };

        return array_values($file->whereIn('statut', self::EN_ATTENTE)->get(['id', 'statut', 'charge'])->filter(static function (stdClass $l) use ($contient): bool {
            $transmis = self::transmis($l);

            return $contient(self::nomTransmis($transmis)) || $contient($transmis[Propositions::ENTREPRISE]['denomination'] ?? null);
        })->map(static fn (stdClass $l): int => (int) $l->id)->all());
    }

    /**
     * `effacement_dans_le_carnet` : une personne de ce carnet a demandé son effacement, sous un autre nom. L'humain confirme que ce n'est pas elle, ou refuse.
     *
     * @param  array<int, stdClass>  $lignes
     * @return array<int, string> par ligne encore en attente
     */
    private static function alertes(string $espace, array $lignes): array
    {
        $carnets = [];
        foreach ($lignes as $l) {
            $charge = in_array($l->statut, self::EN_ATTENTE, true) ? (array) json_decode((string) $l->charge, true) : [];
            if (is_string($charge['carnet_ref'] ?? null) && is_array($charge['personne'] ?? null)) {
                $carnets[(int) $l->id] = $charge['carnet_ref'];
            }
        }
        $touches = ReseauEnrichissementIngest::carnetsAvecEffacement($espace, array_values(array_unique($carnets)));

        return array_map(static fn (): string => EnrichissementRefuse::EFFACEMENT_DANS_LE_CARNET, array_filter($carnets, static fn (string $c): bool => in_array($c, $touches, true)));
    }

    /** @return ?array<string, mixed> `null` : pas dans cet espace */
    public function detail(string $espace, int $id): ?array
    {
        $l = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)
            ->first(['id', 'type', 'statut', 'action_proposee', 'charge', 'candidats', 'lot_id', 'recu_le', 'decidee_le']);
        if (! $l instanceof stdClass) {
            return null;
        }
        $l = $this->reception->recomparer($espace, $l); // ce que la validation compare aussi, au moment du clic
        $transmis = self::transmis($l);
        $candidats = AppliquerEnrichissement::candidats($l->candidats) ?? [Propositions::ENTREPRISE => [], Propositions::PERSONNE => []];
        $entreprises = Company::query()->withTrashed()->where('workspace_id', $espace)->whereIn('id', array_keys($candidats[Propositions::ENTREPRISE]))
            ->get(['id', 'metadata', 'field_origins', 'deleted_at', ...array_values(self::COLONNES[Propositions::ENTREPRISE])]);
        // Effacée à sa demande, une personne ne se montre plus, même comme candidate. La validation, elle, la relit et refuse.
        $personnes = Contact::query()->withTrashed()->where('workspace_id', $espace)->whereIn('id', array_keys($candidats[Propositions::PERSONNE]))
            ->whereRaw("NOT (deleted_at IS NOT NULL AND COALESCE(metadata ->> 'motif', '') = ?)", [MiseAEcart::MOTIF_EFFACEMENT])
            ->get(['id', 'company_id', 'field_origins', 'deleted_at', ...array_values(self::COLONNES[Propositions::PERSONNE])]);
        $enAttente = in_array($l->statut, self::EN_ATTENTE, true);
        $fermees = []; // par entreprise, lue une fois ; 0 : une nouvelle
        foreach ([0, ...$entreprises->modelKeys(), ...$personnes->pluck('company_id')->all()] as $entreprise) {
            $fermees[(int) $entreprise] ??= self::fermees($espace, (int) $entreprise ?: null, $transmis[Propositions::PERSONNE] ?? []);
        }
        $refus = $enAttente ? self::refus($espace, $entreprises->all(), $personnes->all()) : [];
        // Oppositions illisibles : ni l'une ni l'autre ne serait écrite, comme la validation, qui échouera.
        // Fiches protégées : une seule lecture des étiquettes pour toutes les candidates.
        $protegees = FichesProtegees::protegeesParmi(array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            [...$entreprises->modelKeys(), ...$personnes->pluck('company_id')->all()],
        ))));
        $rendre = static fn (string $entite, Company|Contact $m): array => ['motif' => $candidats[$entite][(int) $m->id]]
            + self::candidate($entite, $m->toArray(), $transmis[$entite] ?? [], $m instanceof Contact ? $fermees[(int) $m->company_id] ?? ['email', 'telephone'] : [], $protegees)
            // La fiche proche a-t-elle refusé ? Dit avant le clic. `null` : oppositions illisibles, on ne sait pas.
            + ['a_refuse' => $refus === null ? null : isset($refus[$entite][(int) $m->id])]
            + ($m instanceof Company ? ['coordonnees_fermees' => $enAttente ? $fermees[(int) $m->id] : []] : []);

        return [
            'id' => (int) $l->id, 'type' => $l->type, 'statut' => $l->statut, 'action_proposee' => $l->action_proposee, 'recu_le' => $l->recu_le,
            'decidee_le' => $l->decidee_le, 'lot_id' => $l->statut === 'opposee' ? null : $l->lot_id, 'empreinte' => EmpreinteSituation::de($espace, $l),
            'alerte' => self::alertes($espace, [$l])[(int) $l->id] ?? null,
            // Pour une fiche à CRÉER : l'adresse ou le numéro transmis qui ne sera pas écrit. Ni raison, ni auteur. `null` : on n'a pas pu le savoir.
            'coordonnees_fermees' => $enAttente ? $fermees[0] : [],
            'transmis' => $transmis === [] ? null : array_map(static fn (?array $v): ?array => $v === null ? null : self::masquer($v), $transmis),
            'entreprises_candidates' => array_values($entreprises->map(static fn (Company $m): array => $rendre(Propositions::ENTREPRISE, $m))->all()),
            'personnes_candidates' => array_values($personnes->map(static fn (Contact $m): array => $rendre(Propositions::PERSONNE, $m))->all()),
        ];
    }

    /**
     * Les fiches proches qui ont refusé : appels ou presse refusés sur la personne, opposition à son adresse, son profil ou le SIREN de l'entreprise.
     *
     * @param  array<int, Company>  $entreprises
     * @param  array<int, Contact>  $personnes
     * @return ?array{entreprise: array<int, true>, personne: array<int, true>} null : registre illisible
     */
    private static function refus(string $espace, array $entreprises, array $personnes): ?array
    {
        $refus = [Propositions::ENTREPRISE => [], Propositions::PERSONNE => []];
        try {
            foreach ($entreprises as $e) {
                if (ValeurOpposee::organisation($espace, $e->siren)) {
                    $refus[Propositions::ENTREPRISE][(int) $e->id] = true;
                }
            }
            if ($personnes !== []) {
                $lignes = Contact::query()->withTrashed()->where('workspace_id', $espace)->whereIn('id', array_map(static fn (Contact $c): int => (int) $c->id, $personnes))
                    ->select(['id', 'email', 'linkedin_url'])->selectRaw('(' . ValeurOpposee::CONTACT_REFUSE . ') AS refuse')->get();
                $statuts = (new StatutOpposition)->pourLignes($espace, $lignes->keyBy('id')->map(static fn (Contact $c): array => ['email' => $c->email, 'siren' => null])->all(), sansRebondsDurs: true); // un rebond n'est pas un refus
                $profils = (new StatutOpposition)->profilsOpposes($espace, array_values(array_filter($lignes->pluck('linkedin_url')->all(), static fn (?string $p): bool => $p !== null && LinkedinSlug::normalize($p) !== null)));
                foreach ($lignes as $c) {
                    if ($c->getAttribute('refuse') || ($statuts[$c->id]['opposee'] ?? false) || ($c->linkedin_url !== null && ($profils[$c->linkedin_url] ?? false))) {
                        $refus[Propositions::PERSONNE][(int) $c->id] = true;
                    }
                }
            }
        } catch (OppositionsIllisibles) {
            return null;
        }

        return $refus;
    }

    /**
     * Avant de créer ou de rattacher : ce qui ne sera pas écrit de l'adresse et du numéro, corrigés ou non. Lecture seule. La validation relit tout.
     *
     * @param  array<string, ?string>  $corrections  par clé de la transmission
     * @param  ?int  $entreprise  la candidate visée ; null : une nouvelle
     * @return list<string>
     *
     * @throws EnrichissementRefuse
     * @throws OppositionsIllisibles
     */
    public function coordonneesFermees(string $espace, int $id, array $corrections, ?int $entreprise): array
    {
        $l = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->first(['id', 'type', 'statut', 'action_proposee', 'charge', 'candidats']);
        if (! $l instanceof stdClass) {
            throw new EnrichissementRefuse(EnrichissementRefuse::INTROUVABLE);
        }
        if (! in_array($l->statut, self::EN_ATTENTE, true)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::DEJA_DECIDEE);
        }
        $personne = self::transmis($l)[Propositions::PERSONNE] ?? null;
        if ($personne === null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::PERSONNE_ABSENTE);
        }
        if ($entreprise !== null && ! isset((AppliquerEnrichissement::candidats($this->reception->recomparer($espace, $l)->candidats) ?? [])[Propositions::ENTREPRISE][$entreprise])) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CIBLE_INCONNUE);
        }

        return self::refusees($espace, $entreprise, array_replace($personne, $corrections));
    }

    /**
     * Le nom des fiches citées au journal ou par une annulation, lu MAINTENANT, jamais recopié. Une personne mise à l'écart par une demande
     * d'effacement n'a plus de nom ici : elle est absente du résultat.
     *
     * @param  array<int>  $entreprises
     * @param  array<int>  $personnes
     * @return array{entreprise: array<int, string>, personne: array<int, string>}
     */
    public static function noms(string $espace, array $entreprises, array $personnes): array
    {
        $noms = [Propositions::ENTREPRISE => [], Propositions::PERSONNE => []];
        foreach ($entreprises === [] ? [] : Company::query()->withTrashed()->where('workspace_id', $espace)->whereIn('id', array_unique($entreprises))->pluck('denomination', 'id') as $id => $nom) {
            $noms[Propositions::ENTREPRISE][(int) $id] = trim((string) $nom);
        }
        foreach ($personnes === [] ? [] : Contact::query()->withTrashed()->where('workspace_id', $espace)->whereIn('id', array_unique($personnes))
            ->whereRaw("NOT (deleted_at IS NOT NULL AND COALESCE(metadata ->> 'motif', '') = ?)", [MiseAEcart::MOTIF_EFFACEMENT])->get(['id', 'first_name', 'last_name']) as $c) {
            $noms[Propositions::PERSONNE][(int) $c->id] = trim($c->first_name . ' ' . $c->last_name);
        }

        return $noms;
    }

    /** @return array{data: list<array<string, mixed>>, total: int} décisions, les plus récentes d'abord, avec leurs gestes */
    public function journal(string $espace, int $page, int $parPage): array
    {
        $q = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereNotNull('decidee_le');
        $total = (clone $q)->count();
        $lignes = $q->orderByDesc('decidee_le')->orderByDesc('id')->forPage($page, $parPage)
            ->get(['id', 'type', 'statut', 'charge', 'lot_id', 'cible_entreprise_id', 'cible_contact_id', 'decidee_par', 'decidee_le']);
        $ecartees = $lignes->filter(static fn (stdClass $l): bool => TransmissionsDuDemandeur::estEcartee((array) json_decode((string) $l->charge, true), null))->pluck('id')->all();
        $gestes = DB::table('reseau_enrichissements_journal')->where('workspace_id', $espace)->whereIn('enrichissement_id', $lignes->pluck('id')->all())->orderBy('id')
            ->get(['enrichissement_id', 'lot_id', 'entite', 'entite_id', 'geste', 'champ', 'valeur_avant', 'valeur_apres', 'origine_avant', 'par', 'le'])->groupBy('enrichissement_id');
        $comptes = User::query()->withTrashed()->whereIn('id', [...$lignes->pluck('decidee_par')->filter()->all(), ...$gestes->flatten()->pluck('par')->filter()->all()])->pluck('name', 'id');
        $limite = now()->subDays(AnnulerLotEnrichissement::JOURS);

        $personnes = $gestes->flatten()->where('entite', Propositions::PERSONNE);
        $effacees = $personnes->isEmpty() ? [] : Contact::query()->onlyTrashed()->where('workspace_id', $espace)->whereIn('id', $personnes->pluck('entite_id')->unique()->all())
            ->whereRaw("metadata ->> 'motif' = ?", [MiseAEcart::MOTIF_EFFACEMENT])->pluck('id')->all();
        $cachee = static fn (stdClass $g): bool => $g->entite === Propositions::PERSONNE && (in_array($g->enrichissement_id, $ecartees, true) || in_array($g->entite_id, $effacees, true));

        $noms = self::noms(
            $espace,
            array_map('intval', [...$lignes->pluck('cible_entreprise_id')->filter()->all(), ...$gestes->flatten()->where('entite', Propositions::ENTREPRISE)->pluck('entite_id')->all()]),
            array_map('intval', [...$lignes->pluck('cible_contact_id')->filter()->all(), ...$personnes->pluck('entite_id')->all()]),
        );
        $nom = static fn (stdClass $l, string $entite, mixed $id): ?string => $entite === Propositions::PERSONNE && in_array($l->id, $ecartees, true) ? null : $noms[$entite][(int) $id] ?? null;

        return ['total' => $total, 'data' => array_values($lignes->map(static fn (stdClass $l): array => [
            'id' => (int) $l->id, 'type' => $l->type, 'statut' => $l->statut,
            // Ce qui a été transmis, tant qu'on peut encore le montrer (la personne visée a pu être effacée sous une autre adresse) ; puis les fiches,
            // sous leur nom d'aujourd'hui.
            'intitule' => $l->cible_contact_id !== null && ! isset($noms[Propositions::PERSONNE][(int) $l->cible_contact_id]) ? null : self::intitule(self::transmis($l)), 'entreprise_nom' => $nom($l, Propositions::ENTREPRISE, $l->cible_entreprise_id), 'contact_nom' => $nom($l, Propositions::PERSONNE, $l->cible_contact_id),
            // Sur une ligne opposée, `lot_id` marque un carnet fermé, pas un lot : le lot se lit dans ses gestes.
            'lot_id' => $l->statut === 'opposee' ? ($gestes[$l->id] ?? collect())->first()?->lot_id : $l->lot_id, 'decidee_le' => $l->decidee_le, 'decidee_par' => $comptes[$l->decidee_par] ?? null,
            'entreprise_id' => $l->cible_entreprise_id === null ? null : (int) $l->cible_entreprise_id, 'contact_id' => $l->cible_contact_id === null ? null : (int) $l->cible_contact_id,
            'annulable' => $l->statut === 'validee' && $limite->lte((string) $l->decidee_le),
            'gestes' => array_values(($gestes[$l->id] ?? collect())->map(static fn (stdClass $g): array => [
                'geste' => $g->geste, 'entite' => $g->entite, 'entite_id' => (int) $g->entite_id, 'nom' => $nom($l, $g->entite, $g->entite_id), 'champ' => $g->champ,
                // Ni l'empreinte d'une fiche créée, ni le numéro d'une proposition : ce sont des repères internes.
                // Personne mise à l'écart par une demande d'effacement : le geste reste au journal, ses valeurs ne se montrent plus.
                'valeur_avant' => $cachee($g) ? null : self::masquerColonne($g->champ, $g->valeur_avant), 'valeur_apres' => $g->geste === 'fiche_creee' || $cachee($g) ? null : self::masquerColonne($g->champ, $g->valeur_apres),
                'origine_avant' => $g->geste === 'rattachement' ? null : self::origineLisible(JournalEnrichissement::lireOrigine($g->origine_avant)[0]), 'le' => $g->le, 'par' => $comptes[$g->par] ?? null,
            ])->all()),
        ])->all())];
    }

    /** @param  array<string, ?array<string, mixed>>  $transmis */
    private static function nomTransmis(array $transmis): ?string
    {
        return trim(($transmis[Propositions::PERSONNE]['prenom'] ?? '') . ' ' . ($transmis[Propositions::PERSONNE]['nom'] ?? '')) ?: null;
    }

    /** @param  array<string, ?array<string, mixed>>  $transmis */
    private static function intitule(array $transmis): ?string
    {
        return self::nomTransmis($transmis) ?? $transmis[Propositions::ENTREPRISE]['denomination'] ?? null;
    }

    /** Téléphone et e-mail suivent la règle de masquage de tout le CRM. */
    public static function masquerColonne(?string $colonne, ?string $valeur): ?string
    {
        if (! MasquageCoordonnees::requis()) {
            return $valeur;
        }

        return match ($colonne) {
            'phone' => MasquageCoordonnees::telephone($valeur),
            'email' => MasquageCoordonnees::email($valeur),
            default => $valeur,
        };
    }

    /** @return array<string, ?array<string, mixed>> vide : opposée ou effacée (vidée ou non), ou personne mise à l'écart par une demande d'effacement */
    private static function transmis(stdClass $ligne): array
    {
        $charge = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
        if (in_array($ligne->statut, ['opposee', 'effacee'], true) || ! is_array($charge) || ! is_array($charge['entreprise'] ?? null) || TransmissionsDuDemandeur::estEcartee($charge, 0)) {
            return [];
        }
        $garder = static fn (string $entite, array $v): array => array_intersect_key($v, self::COLONNES[$entite]);

        return [Propositions::ENTREPRISE => $garder(Propositions::ENTREPRISE, $charge['entreprise']),
            Propositions::PERSONNE => is_array($charge['personne'] ?? null) ? $garder(Propositions::PERSONNE, $charge['personne']) : null];
    }

    /**
     * @param  array<string, mixed>  $valeurs  par clé de la transmission
     * @return array<string, mixed>
     */
    private static function masquer(array $valeurs): array
    {
        foreach (['email' => 'email', 'telephone' => 'phone'] as $cle => $colonne) {
            if (is_string($valeurs[$cle] ?? null)) {
                $valeurs[$cle] = self::masquerColonne($colonne, $valeurs[$cle]);
            }
        }

        return $valeurs;
    }

    /**
     * Une fiche candidate, champ par champ : avant, transmis, après une validation sans conflit accepté.
     *
     * @param  array<string, mixed>  $f  fiche SÉRIALISÉE par son modèle
     * @param  array<string, mixed>  $transmis
     * @param  list<string>  $fermees  clés transmises qui ne seront pas écrites
     * @param  array<int, true>  $protegees  les fiches protégées parmi les candidates
     * @return array<string, mixed>
     */
    private static function candidate(string $entite, array $f, array $transmis, array $fermees, array $protegees): array
    {
        $fiche = (object) $f;
        $entreprise = (int) ($entite === Propositions::ENTREPRISE ? $f['id'] : $f['company_id']);
        $origines = OriginesDesChamps::decoder($f['field_origins'] ?? null);
        $champs = [];
        foreach (self::COLONNES[$entite] as $cle => $colonne) {
            $avant = is_string($f[$colonne] ?? null) && trim($f[$colonne]) !== '' ? trim($f[$colonne]) : null;
            $nouvelle = is_string($transmis[$cle] ?? null) && trim($transmis[$cle]) !== '' ? trim($transmis[$cle]) : null;
            if ($avant === null && $nouvelle === null) {
                continue;
            }
            $effet = $nouvelle === null ? 'garde' : self::effet($fiche, $entite . '.' . $cle, $colonne, $avant, $nouvelle, $entreprise, isset($protegees[$entreprise]));
            $effet = in_array($cle, $fermees, true) && in_array($effet, ['rempli', 'conflit'], true) ? 'laisse' : $effet;
            $champs[] = ['champ' => $entite . '.' . $cle, 'avant' => self::masquerColonne($colonne, $avant), 'origine_avant' => $origines[$colonne] ?? null,
                'transmis' => self::masquerColonne($colonne, $nouvelle), 'apres' => self::masquerColonne($colonne, $effet === 'rempli' ? $nouvelle : $avant), 'effet' => $effet];
        }

        return ['id' => (int) $f['id'], 'entreprise_id' => $entreprise, 'a_la_corbeille' => $f['deleted_at'] !== null, 'protegee' => isset($protegees[$entreprise]), 'champs' => $champs];
    }

    /**
     * {@see self::refusees()} ; `null` : oppositions illisibles, on ne sait pas.
     *
     * @param  array<string, mixed>  $personne
     * @return ?list<string>
     */
    private static function fermees(string $espace, ?int $entreprise, array $personne): ?array
    {
        try {
            return self::refusees($espace, $entreprise, $personne);
        } catch (OppositionsIllisibles) {
            return null;
        }
    }

    /**
     * L'adresse ou le numéro donné qu'on n'écrira pas dans cette entreprise ({@see AppliquerEnrichissement::permises()}). Ni qui, ni pourquoi.
     *
     * @param  ?int  $entreprise  null : une nouvelle
     * @param  array<string, mixed>  $personne
     * @return list<string>
     */
    private static function refusees(string $espace, ?int $entreprise, array $personne): array
    {
        $donnees = array_filter(array_intersect_key($personne, ['email' => 1, 'telephone' => 1]), static fn (mixed $v): bool => is_string($v) && trim($v) !== '');
        $permises = $donnees === [] ? [] : AppliquerEnrichissement::permises($espace, $entreprise, $donnees);

        return array_values(array_filter(array_keys($donnees), static fn (string $cle): bool => ($permises[$cle] ?? null) === null));
    }

    /**
     * Ce que ferait la validation (mêmes règles que `AppliquerEnrichissement`) : `identique`, `rempli`, `conflit` (à accepter ou laisser en
     * proposition), `bloquant` (identifiant différent, ou SIREN qui contredit le SIRET de la fiche : la validation sera refusée), `laisse` (reste dans la file).
     */
    private static function effet(stdClass $fiche, string $champ, string $colonne, ?string $avant, string $nouvelle, int $entreprise, bool $ficheProtegee): string
    {
        $identique = $avant !== null && match ($colonne) {
            'email' => mb_strtolower($avant) === mb_strtolower($nouvelle),
            'phone' => ! Propositions::modifieeDepuis($fiche, $colonne, $nouvelle),
            default => $avant === $nouvelle,
        };
        $protege = AppliquerEnrichissement::protege($fiche, $colonne, $entreprise, $ficheProtegee);

        return match (true) {
            $identique => 'identique',
            in_array($champ, self::ACCEPTABLES, true) => $avant === null && ! $protege ? 'rempli' : 'conflit',
            in_array($colonne, ['first_name', 'last_name'], true) => 'laisse',
            $colonne === 'website' => $avant === null && ! $protege && ! SiteFiable::marqueurVerifie($fiche->metadata ?? null) && preg_match('#^https?://#i', $nouvelle) === 1 && ! QuarantaineSite::siteLibererait($entreprise, $nouvelle) ? 'rempli' : 'laisse',
            $avant !== null, $colonne === 'siren' && AppliquerEnrichissement::sirenIncoherent($fiche, $nouvelle) => 'bloquant',
            default => $protege ? 'laisse' : 'rempli',
        };
    }

    private static function origineLisible(?string $origine): ?string
    {
        return in_array($origine, ProvenanceTiers::ORIGINES, true) && ! ProvenanceTiers::lisible() ? null : $origine;
    }
}
