<?php

namespace App\Crm\Ingest;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\FichesProtegees;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\FormesAdresse;
use App\Crm\Propositions\Propositions;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Sites\SiteFiable;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * MC-04 — application d'un contact transmis par un apporteur, APRÈS la décision d'un humain (plan 14 §5.1-5.3).
 * ÉTEINT : aucune route ne l'appelle (MC-06 vérifiera le rôle owner), et il refuse tant que la réception est fermée.
 *
 *  - Une transaction : ligne de file, entreprises candidates puis personnes connues verrouillées, OPPOSITION relue, écritures.
 *  - L'opposition se lit sur la transmission ET sur chaque personne RECONNUE, même non choisie (`reconnaitre()`) : même e-mail, même
 *    numéro, même carnet, ou même nom dans TOUTE entreprise candidate, choisie ou non, corbeille comprise. Créer « une autre fiche »
 *    ne contourne donc pas un refus. Une homonyme d'une entreprise non candidate n'est pas elle. Opposée : statut définitif, charge
 *    vidée, tout le carnet fermé, rien d'écrit. Aucune erreur de lecture n'est attrapée.
 *  - Un carnet = une personne : ce que ses AUTRES transmissions disent d'elle (ancienne adresse, ancien numéro) compte aussi, quel
 *    que soit leur statut (`autresDuCarnet()`). Cela ne sert qu'à l'opposition : jamais à choisir une cible ni à refuser sans refus.
 *  - COMPARER PUIS ÉCRIRE : seul un champ vide et libre est rempli. Valeur différente, champ `declared`/`manual` ou fiche
 *    protégée : PROPOSITION (`Propositions`, référence = la transmission), que le propriétaire accepte ou refuse.
 *  - Sans proposition possible (identifiants, e-mail de personne, site) : SIREN/SIRET ou e-mail différents, ou déjà portés
 *    ailleurs = refus ; site différent = laissé dans la file. Prénom et nom jamais modifiés.
 *  - Site : méthode `guess…`, donc non vérifié, en quarantaine (`QuarantaineSite`). E-mail : `email_status = unknown`.
 *  - Corbeille jamais restaurée ; média, journaliste, apporteur : refus. Aucune suppression, aucun envoi.
 *  - RETOUR ARRIÈRE (MC-05) : une ligne de journal par colonne écrite et par fiche créée, sous un même lot ; les
 *    propositions ouvertes se retrouvent par leur `reference_externe`.
 */
final class AppliquerEnrichissement
{
    public const ORIGINE = 'apporteur';

    private const TABLES = [Propositions::ENTREPRISE => 'companies', Propositions::PERSONNE => 'contacts'];

    /** Méthode de site « devinée » (préfixe `guess`) : jamais considérée comme vérifiée. */
    private const METHODE_SITE = SiteFiable::PREFIXE_DEVINE . '_apporteur';

    private const LONGUEUR_JOURNAL = 2000;

    /** Marques d'opposition posées sur la fiche elle-même (`metadata`), en plus de « ne pas appeler ». */
    private const MARQUES = ['mis_a_l_ecart_le', 'opposition_presse_le'];

    public function __construct(private readonly ReseauEnrichissementIngest $reception, private readonly Propositions $propositions) {}

    /**
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool}  $choix
     * @return string identifiant du lot (une décision = un lot)
     *
     * @throws EnrichissementRefuse
     */
    public function appliquer(string $espace, int $enrichissementId, string $par, array $choix = []): string
    {
        if (! ReseauEnrichissementIngest::ouverte()) {
            throw new EnrichissementRefuse(EnrichissementRefuse::FERME);
        }
        $lot = (string) Str::uuid();
        try {
            $applique = WorkspaceContext::run($espace, fn (): bool => DB::transaction(
                fn (): bool => $this->dansTransaction($espace, $enrichissementId, $par, $choix, $lot),
            ));
        } catch (QueryException $e) {
            // Unicité (SIREN, ou même nom dans la même entreprise, corbeille comprise) : tout est annulé, jamais de doublon.
            throw $e->getCode() === '23505' ? new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT) : $e;
        }
        if (! $applique) {
            throw new EnrichissementRefuse(EnrichissementRefuse::OPPOSEE);
        }

        return $lot;
    }

    /**
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool}  $choix
     * @return bool faux : opposée (l'état de la file est écrit, aucune fiche ne l'est)
     */
    private function dansTransaction(string $espace, int $id, string $par, array $choix, string $lot): bool
    {
        // Une décision à la fois par espace : aucun index n'interdit deux personnes à la même adresse.
        ReseauEnrichissementIngest::verrouiller($espace);
        $ligne = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->lockForUpdate()->first();
        if (! $ligne instanceof stdClass) {
            throw new EnrichissementRefuse(EnrichissementRefuse::INTROUVABLE);
        }
        if (! in_array($ligne->statut, ['a_valider', 'a_arbitrer'], true)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::DEJA_DECIDEE);
        }
        $charge = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
        $e = is_array($charge['entreprise'] ?? null) ? $charge['entreprise'] : [];
        $p = is_array($charge['personne'] ?? null) ? $charge['personne'] : null;
        $candidats = self::candidats($ligne->candidats);
        if ($ligne->type === 'media' || ! empty($e['est_media']) || $e === [] || $candidats === null || ($p !== null && self::texte($p, 'nom') === null)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::HORS_PERIMETRE); // `last_name` NOT NULL : un nom n'est jamais fabriqué
        }

        // La transmission seule d'abord : opposée, elle est vidée sans attendre qu'un humain ait arbitré.
        $carnet = self::texte($charge, 'carnet_ref');
        $transmise = self::transmise($p);
        $siren = ReseauEnrichissementIngest::siren($e);
        if (($carnet !== null && $this->reception->carnetOppose($espace, $carnet)) || $this->opposee($espace, [$siren], [$transmise])) {
            return $this->ecarter($espace, $id, $carnet);
        }

        // Verrous dans l'ordre du reste du CRM : les entreprises candidates, choisies ou non, corbeille comprise, puis les personnes. Par numéro.
        $entreprises = $candidats['entreprise'] === [] ? [] : DB::table('companies')->where('workspace_id', $espace)
            ->whereIn('id', array_keys($candidats['entreprise']))->orderBy('id')->lockForUpdate()->get(['*', 'deleted_at'])->keyBy('id')->all();
        $autres = $carnet === null ? [] : $this->autresDuCarnet($espace, $id, $carnet);
        $connues = $this->reconnaitre($espace, $p === null ? null : ['transmise' => $transmise, 'personne' => $p, 'candidats' => $candidats], $autres, array_keys($entreprises));
        if ($connues === null || $this->opposee($espace, [], [$transmise, ...array_column($autres, 'transmise'), ...self::pourOpposition($connues)])
            || $this->retiree($espace, $siren, $entreprises, $p) || $this->autreRetiree($espace, $autres, $entreprises)) {
            return $this->ecarter($espace, $id, $carnet);
        }
        $entreprise = $this->entrepriseCible($espace, $ligne, $choix, $candidats['entreprise'], $entreprises);
        if ($entreprise !== null && $this->opposee($espace, [$entreprise->siren], [])) {
            return $this->ecarter($espace, $id, $carnet);
        }
        $contact = $this->contactCible($choix, array_keys($candidats['personne']), $connues);
        if ($p !== null && $contact === null) {
            self::refuserSiCorbeille($connues);
        }

        $env = ['espace' => $espace, 'enr' => $id, 'lot' => $lot, 'par' => $par, 'reference' => (string) $ligne->subject_ref];
        if ($entreprise === null) {
            $entrepriseId = $this->creerEntreprise($env, $e);
        } else {
            $entrepriseId = (int) $entreprise->id;
            $this->completerEntreprise($env, $entreprise, $e);
        }
        $contactId = null;
        if ($p !== null) {
            $contactId = $contact === null ? $this->creerPersonne($env, $entrepriseId, $p) : $this->completerPersonne($env, $entrepriseId, $contact, $p);
            $this->provenance($env, $contactId, isset($charge['sequence']) ? (int) $charge['sequence'] : null, $ligne->information_tiers_version);
        }
        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->update([
            'statut' => 'validee', 'cible_entreprise_id' => $entrepriseId, 'cible_contact_id' => $contactId, 'lot_id' => $lot,
            'decidee_par' => $par, 'decidee_le' => now(), 'updated_at' => now(),
        ]);

        return true;
    }

    // ── L'opposition ────────────────────────────────────────────────────────

    /**
     * Adresse, SIREN, numéro (toutes écritures, toutes listes) ou marque « ne pas appeler » : un seul refus écarte la transmission.
     *
     * @param  list<?string>  $sirens
     * @param  list<stdClass>  $personnes  id, email, phone, person_key, metadata
     */
    private function opposee(string $espace, array $sirens, array $personnes): bool
    {
        foreach (array_unique(array_filter($sirens)) as $siren) {
            if ($this->reception->estOppose($espace, null, null, $siren)) {
                return true;
            }
        }
        foreach ($personnes as $x) {
            if (self::marqueeOpposee($x) || $this->reception->estOppose($espace, $x->email, $x->phone) || EcartTelephone::marquee($espace, (int) $x->id, [$x->person_key])) {
                return true;
            }
        }
        $numeros = array_values(array_filter(array_map(static fn (stdClass $x): string => trim((string) $x->phone), $personnes), static fn (string $n): bool => $n !== ''));

        return $numeros !== [] && NumeroOppose::parmi($espace, $numeros);
    }

    /** Mise à l'écart, opposition de presse ou effacement, notés sur la fiche. */
    private static function marqueeOpposee(stdClass $x): bool
    {
        $m = json_decode((string) $x->metadata, true);

        return is_array($m) && (array_intersect(self::MARQUES, array_keys($m)) !== [] || ($m['motif'] ?? null) === MiseAEcart::MOTIF_EFFACEMENT);
    }

    /**
     * Ce que les autres transmissions du même carnet disent de la personne, quel que soit leur statut (refusée et annulée comprises).
     * Une charge vidée ne porte plus de carnet : c'est alors la marque du carnet fermé qui compte.
     *
     * @return list<array{transmise: stdClass, personne: array<string, mixed>, siren: ?string, cible: ?int, validee: bool, candidats: array{entreprise: array<int, string>, personne: array<int, string>}}>
     */
    private function autresDuCarnet(string $espace, int $id, string $carnet): array
    {
        $autres = [];
        foreach (DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', '!=', $id)->whereRaw("charge->>'carnet_ref' = ?", [$carnet])
            ->orderBy('id')->get(['statut', 'charge', 'candidats', 'cible_contact_id']) as $l) {
            $charge = json_decode((string) $l->charge, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($charge['personne'] ?? null)) {
                $autres[] = ['transmise' => self::transmise($charge['personne']), 'personne' => $charge['personne'],
                    'siren' => ReseauEnrichissementIngest::siren(is_array($charge['entreprise'] ?? null) ? $charge['entreprise'] : []),
                    'cible' => $l->cible_contact_id === null ? null : (int) $l->cible_contact_id, 'validee' => $l->statut === 'validee',
                    'candidats' => self::candidats($l->candidats) ?? ['entreprise' => [], 'personne' => []]];
            }
        }

        return $autres;
    }

    /** @param  ?array<string, mixed>  $p */
    private static function transmise(?array $p): stdClass
    {
        return (object) ['id' => 0, 'email' => self::email($p), 'phone' => self::texte($p, 'telephone'), 'person_key' => CleDePersonne::pour(self::email($p)), 'metadata' => null];
    }

    /**
     * Les fiches (verrouillées, corbeille comprise) de la personne : candidates de la réception, même nom normalisé dans une entreprise
     * candidate, même e-mail ou même clé, même numéro, ou cible d'une transmission du même carnet. Même nom ailleurs : une homonyme,
     * jamais rendue. `null` : la fiche vue à une réception, ou créée par ce carnet, n'existe plus : retirée.
     *
     * @param  ?array{transmise: stdClass, personne: array<string, mixed>, candidats: array{entreprise: array<int, string>, personne: array<int, string>}}  $actuelle
     * @param  list<array{transmise: stdClass, personne: array<string, mixed>, siren: ?string, cible: ?int, validee: bool, candidats: array{entreprise: array<int, string>, personne: array<int, string>}}>  $autres
     * @param  list<int>  $entreprises  candidates de la transmission à décider
     * @return ?array<int, stdClass> `parNumero` vrai : seul le numéro la relie · `memePersonne` vrai : même nom, ou même carnet ·
     *                               `aRecreer` vrai : la décision créerait une seconde fiche à côté d'elle
     */
    private function reconnaitre(string $espace, ?array $actuelle, array $autres, array $entreprises): ?array
    {
        $cibles = array_values(array_filter(array_column($autres, 'cible')));
        $validees = array_values(array_filter(array_column(array_filter($autres, static fn (array $a): bool => $a['validee']), 'cible')));
        $sures = $elle = $cibles;
        $ids = $noms = $parActuelle = [];
        foreach ([...($actuelle === null ? [] : [$actuelle]), ...$autres] as $x) {
            $nom = self::nom($x['personne']['prenom'] ?? null, $x['personne']['nom'] ?? null);
            $vues = $this->fichesDe($espace, $x['transmise'], $nom, array_values(array_unique([...$entreprises, ...array_keys($x['candidats']['entreprise'])])));
            $sures = [...$sures, ...array_keys($x['candidats']['personne']), ...$vues['sures']];
            $ids = [...$ids, ...$vues['parNumero']];
            $noms[] = $nom;
            // Le CRM ne supprime jamais une fiche de personne, sauf pour la retirer. Un nom seulement voisin peut être quelqu'un d'autre.
            $elle = [...$elle, ...array_keys(array_filter($x['candidats']['personne'], static fn (string $motif): bool => $motif !== RapprochementApporteur::NOM_PERSONNE_PROCHE))];
            if ($actuelle !== null && $parActuelle === []) { // au premier tour seulement : ce que la transmission à décider trouve seule
                $parActuelle = [$nom => [...array_keys($x['candidats']['personne']), ...$vues['sures'], ...$vues['parNumero']]];
            }
        }
        $ids = array_values(array_unique([...$sures, ...$ids]));
        $fiches = $ids === [] ? [] : DB::table('contacts')->where('workspace_id', $espace)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['*', 'deleted_at'])->keyBy('id')->all();
        if (array_diff($elle, array_keys($fiches)) !== []) {
            return null;
        }
        foreach ($fiches as $id => $fiche) {
            $nom = self::nom($fiche->first_name, $fiche->last_name);
            $fiche->parNumero = ! in_array($id, $sures, true);
            $fiche->memePersonne = in_array($id, $cibles, true) || in_array($nom, $noms, true);
            $fiche->aRecreer = in_array($id, $validees, true) || in_array($id, $parActuelle[$nom] ?? [], true);
        }

        return $fiches;
    }

    /**
     * @param  list<int>  $entreprises
     * @return array{sures: list<int>, parNumero: list<int>}
     */
    private function fichesDe(string $espace, stdClass $transmise, string $nom, array $entreprises): array
    {
        $parNom = $entreprises === [] ? [] : self::numeros(DB::table('contacts')->where('workspace_id', $espace)->whereIn('company_id', $entreprises)->get(['id', 'first_name', 'last_name', 'deleted_at'])
            ->filter(static fn (stdClass $c): bool => self::nom($c->first_name, $c->last_name) === $nom)->all());
        $formes = $transmise->email === null ? [] : FormesAdresse::variantes($transmise->email);
        $parAdresse = $formes === [] ? [] : self::numeros(DB::table('contacts')->where('workspace_id', $espace)
            ->whereRaw('email IN (' . implode(', ', array_fill(0, count($formes), '?::citext')) . ')', $formes)->get(['id', 'deleted_at'])->all());
        $parCle = $transmise->person_key === null ? [] : self::numeros(DB::table('contacts')->where('workspace_id', $espace)->where('person_key', $transmise->person_key)->get(['id', 'deleted_at'])->all());
        $chiffres = $transmise->phone === null ? [] : ListeSuppression::variantesTelephone($transmise->phone);
        $parNumero = $chiffres === [] ? [] : self::numeros(DB::table('contacts')->where('workspace_id', $espace)->whereNotNull('phone')
            ->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') IN (" . implode(', ', array_fill(0, count($chiffres), '?')) . ')', $chiffres)->get(['id', 'deleted_at'])->all());

        return ['sures' => [...$parNom, ...$parAdresse, ...$parCle], 'parNumero' => $parNumero];
    }

    /**
     * Un numéro partagé (standard) par un collègue d'un AUTRE nom : son refus d'adresse ne vaut que pour lui, son refus d'être appelé
     * vaut pour le numéro.
     *
     * @param  array<int, stdClass>  $connues
     * @return list<stdClass>
     */
    private static function pourOpposition(array $connues): array
    {
        return array_values(array_map(static fn (stdClass $c): stdClass => $c->parNumero && ! $c->memePersonne
            ? (object) ['id' => $c->id, 'email' => null, 'phone' => $c->phone, 'person_key' => null, 'metadata' => null]
            : $c, $connues));
    }

    /**
     * Personne à la corbeille sans opposition (retirée à la main, doublon) : jamais recréée à côté. Refus réversible, rien n'est fermé.
     *
     * @param  array<int, stdClass>  $connues
     */
    private static function refuserSiCorbeille(array $connues): void
    {
        foreach ($connues as $c) {
            if ($c->deleted_at !== null && $c->aRecreer) {
                throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
            }
        }
    }

    /**
     * @param  array<int, stdClass>  $fiches
     * @return list<int>
     */
    private static function numeros(array $fiches): array
    {
        return array_values(array_map(static fn (stdClass $c): int => (int) $c->id, $fiches));
    }

    private static function nom(mixed $prenom, mixed $nom): string
    {
        return RapprochementApporteur::normaliserNom(trim((is_string($prenom) ? $prenom : '') . ' ' . (is_string($nom) ? $nom : '')));
    }

    /**
     * Registre des retraits (nom + organisme) : une personne retirée ne revient jamais, dans aucune des entreprises candidates, par leur
     * SIREN comme par leur ancre. Pas de réponse = retirée (échec fermé).
     *
     * @param  array<int, stdClass>  $entreprises
     * @param  ?array<string, mixed>  $p
     */
    private function retiree(string $espace, ?string $siren, array $entreprises, ?array $p): bool
    {
        if ($p === null) {
            return false;
        }
        $nom = [self::texte($p, 'prenom') ?? '', self::texte($p, 'nom')];
        $lire = static fn (string $appel, array $avec): bool => (DB::selectOne("SELECT {$appel} AS e", [$espace, ...$avec, ...$nom])->e ?? true) !== false;
        foreach (array_unique(array_filter([$siren, ...array_map(static fn (stdClass $f): ?string => $f->siren, array_values($entreprises))])) as $s) {
            if ($lire('contacts_retires_contient(?::uuid, ?, ?, ?)', [$s])) {
                return true;
            }
        }
        foreach ($entreprises as $f) {
            if (! empty($f->foreign_id) && $lire('contacts_retires_contient_ancre(?::uuid, ?, ?, ?, ?)', [$f->country_code, $f->foreign_id])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le registre des retraits, sous le nom et l'organisme que donnaient les autres transmissions du carnet.
     *
     * @param  list<array{transmise: stdClass, personne: array<string, mixed>, siren: ?string, cible: ?int, validee: bool, candidats: array{entreprise: array<int, string>, personne: array<int, string>}}>  $autres
     * @param  array<int, stdClass>  $entreprises
     */
    private function autreRetiree(string $espace, array $autres, array $entreprises): bool
    {
        foreach ($autres as $a) {
            $ids = array_keys($a['candidats']['entreprise']);
            $siennes = $ids === [] ? [] : DB::table('companies')->where('workspace_id', $espace)->whereIn('id', $ids)->get(['id', 'siren', 'country_code', 'foreign_id', 'deleted_at'])->keyBy('id')->all();
            if (self::texte($a['personne'], 'nom') !== null && $this->retiree($espace, $a['siren'], $entreprises + $siennes, $a['personne'])) {
                return true;
            }
        }

        return false;
    }

    /** Rien de nominatif n'est gardé, ni ici ni sur les autres transmissions du carnet ; le déclencheur de la table rend l'état définitif. */
    private function ecarter(string $espace, int $id, ?string $carnet): bool
    {
        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->update(['statut' => 'opposee', 'charge' => '{}', 'candidats' => '[]',
            'lot_id' => $carnet === null ? null : ReseauEnrichissementIngest::empreinteCarnet($carnet), 'updated_at' => now()]);
        if ($carnet !== null) {
            $this->reception->ecarterCarnet($espace, $carnet);
        }

        return false;
    }

    // ── Les cibles ──────────────────────────────────────────────────────────

    /**
     * Candidats par entité (id => motif) ; `null` si l'un est mal formé ou d'une entité hors périmètre.
     *
     * @return ?array{entreprise: array<int, string>, personne: array<int, string>}
     */
    private static function candidats(mixed $brut): ?array
    {
        $lus = ['entreprise' => [], 'personne' => []];
        foreach (json_decode((string) $brut, true, 512, JSON_THROW_ON_ERROR) as $c) {
            $entite = is_array($c) ? ($c['entite'] ?? null) : null;
            if (! in_array($entite, ['entreprise', 'personne'], true) || ! is_int($c['id'] ?? null) || ! is_string($c['motif'] ?? null)) {
                return null;
            }
            $lus[$entite][$c['id']] = $c['motif'];
        }

        return $lus;
    }

    /**
     * Fiche visée : choisie, ou l'unique candidate, ou création (`null` ; jamais si un candidat est certain, à la corbeille, ou refuse
     * toute prospection).
     *
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool}  $choix
     * @param  array<int, string>  $candidats
     * @param  array<int, stdClass>  $fiches  les mêmes, verrouillées
     */
    private function entrepriseCible(string $espace, stdClass $ligne, array $choix, array $candidats, array $fiches): ?stdClass
    {
        $id = $choix['entreprise_id'] ?? null;
        if ($id === null) {
            if ($candidats === []) {
                return null;
            }
            if (($choix['creer_nouvelle'] ?? false) === true) {
                if ($ligne->action_proposee !== 'a_arbitrer' || array_intersect($candidats, [RapprochementApporteur::MEME_SIRET, RapprochementApporteur::MEME_SIREN]) !== []
                    || array_filter($fiches, static fn (stdClass $f): bool => $f->deleted_at !== null) !== []
                    || $this->opposee($espace, array_values(array_map(static fn (stdClass $f): ?string => $f->siren, $fiches)), [])) {
                    throw new EnrichissementRefuse(EnrichissementRefuse::CREATION_INTERDITE);
                }

                return null;
            }
            if ($ligne->action_proposee !== 'mettre_a_jour' || count($candidats) !== 1) {
                throw new EnrichissementRefuse(EnrichissementRefuse::ARBITRAGE_REQUIS);
            }
            $id = array_key_first($candidats);
        } elseif (! isset($candidats[$id])) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CIBLE_INCONNUE);
        }

        return self::vivante($fiches[$id] ?? null);
    }

    /**
     * Personne déjà connue : choisie parmi les candidates, ou l'unique candidate ; `null` = à créer.
     *
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool}  $choix
     * @param  list<int>  $ids
     * @param  array<int, stdClass>  $connues
     */
    private function contactCible(array $choix, array $ids, array $connues): ?stdClass
    {
        $id = $choix['contact_id'] ?? null;
        if ($id === null) {
            if ($ids === [] || ($choix['creer_nouvelle'] ?? false) === true) {
                return null;
            }
            if (count($ids) !== 1) {
                throw new EnrichissementRefuse(EnrichissementRefuse::ARBITRAGE_REQUIS);
            }
            $id = $ids[0];
        }

        return self::vivante(in_array($id, $ids, true) ? $connues[$id] ?? null : null);
    }

    private static function vivante(mixed $fiche): stdClass
    {
        if (! $fiche instanceof stdClass) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CIBLE_INCONNUE);
        }
        if ($fiche->deleted_at !== null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::FICHE_A_LA_CORBEILLE);
        }

        return $fiche;
    }

    // ── Les écritures ───────────────────────────────────────────────────────

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string}  $env
     * @param  array<string, mixed>  $e
     */
    private function creerEntreprise(array $env, array $e): int
    {
        $identifiants = ['siren' => ReseauEnrichissementIngest::siren($e), 'siret' => self::texte($e, 'siret')];
        if ($identifiants['siren'] === null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SIREN_REQUIS); // `companies_identity_anchor_check` : jamais d'ancre fabriquée
        }
        foreach ($identifiants as $colonne => $valeur) {
            $this->libre($env['espace'], $colonne, $valeur);
        }
        $site = self::site($e);
        $valeurs = array_filter(self::valeursEntreprise($e) + ['website' => $site], static fn (?string $v): bool => $v !== null);
        $id = (int) DB::table('companies')->insertGetId([
            'workspace_id' => $env['espace'], 'discovery_source' => self::ORIGINE, 'quality_score' => 0, 'relation_type' => 'prospect',
            'lifecycle_stage' => 'nouveau', 'legal_basis' => 'legitimate_interest_b2b', 'website_method' => $site === null ? null : self::METHODE_SITE,
            'created_at' => now(), 'updated_at' => now(),
        ] + $identifiants + $valeurs + OriginesDesChamps::marquer(null, null, array_keys($valeurs), self::ORIGINE, now()->toIso8601String()));
        $this->journaliser($env, Propositions::ENTREPRISE, $id, 'fiche_creee');

        return $id;
    }

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string}  $env
     * @param  array<string, mixed>  $e
     */
    private function completerEntreprise(array $env, stdClass $fiche, array $e): void
    {
        // Une fiche connue par son seul SIRET : son SIREN en est les 9 premiers chiffres, jamais un autre.
        $siren = ReseauEnrichissementIngest::siren($e);
        $siret = trim((string) $fiche->siret);
        if ($siren !== null && $siret !== '' && trim((string) $fiche->siren) === '' && ! str_starts_with($siret, $siren)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
        }
        foreach (['siren' => $siren, 'siret' => self::texte($e, 'siret')] as $colonne => $valeur) {
            $actuelle = trim((string) $fiche->{$colonne});
            if ($valeur === null || $actuelle === $valeur) {
                continue;
            }
            if ($actuelle !== '') {
                throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
            }
            $this->libre($env['espace'], $colonne, $valeur, (int) $fiche->id);
            if (! self::protege($fiche, $colonne, (int) $fiche->id)) {
                $this->remplir($env, Propositions::ENTREPRISE, $fiche, $colonne, $valeur);
            }
        }
        $this->completer($env, Propositions::ENTREPRISE, $fiche, self::valeursEntreprise($e), (int) $fiche->id);
        // Un ancien marqueur « site vérifié » ferait passer ce site pour vérifié : il reste alors dans la file.
        $site = self::site($e);
        if ($site !== null && trim((string) $fiche->website) === '' && ! self::protege($fiche, 'website', (int) $fiche->id) && ! SiteFiable::marqueurVerifie($fiche->metadata)) {
            $this->remplir($env, Propositions::ENTREPRISE, $fiche, 'website', $site, ['website_method' => self::METHODE_SITE]);
        }
    }

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string}  $env
     * @param  array<string, mixed>  $p
     */
    private function creerPersonne(array $env, int $entrepriseId, array $p): int
    {
        $email = self::email($p);
        $this->emailLibre($env['espace'], $email, 0);
        $valeurs = array_filter(['first_name' => self::texte($p, 'prenom'), 'last_name' => self::texte($p, 'nom'), 'email' => $email,
            'phone' => self::texte($p, 'telephone'), 'title' => self::texte($p, 'fonction')], static fn (?string $v): bool => $v !== null);
        $id = (int) DB::table('contacts')->insertGetId([
            'workspace_id' => $env['espace'], 'company_id' => $entrepriseId, 'discovery_source' => self::ORIGINE, 'sources' => '["apporteur"]',
            'legal_basis' => 'legitimate_interest_b2b', 'email_status' => $email === null ? null : 'unknown', 'person_key' => CleDePersonne::pour($email),
            'created_at' => now(), 'updated_at' => now(),
        ] + $valeurs + OriginesDesChamps::marquer(null, null, array_keys($valeurs), self::ORIGINE, now()->toIso8601String()));
        $this->journaliser($env, Propositions::PERSONNE, $id, 'fiche_creee');

        return $id;
    }

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string}  $env
     * @param  array<string, mixed>  $p
     */
    private function completerPersonne(array $env, int $entrepriseId, stdClass $contact, array $p): int
    {
        if ((int) $contact->company_id !== $entrepriseId) {
            throw new EnrichissementRefuse(EnrichissementRefuse::ARBITRAGE_REQUIS);
        }
        $email = self::email($p);
        $actuelle = mb_strtolower(trim((string) $contact->email));
        if ($email !== null && $email !== $actuelle) {
            if ($actuelle !== '') {
                throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT); // un autre e-mail = peut-être une autre personne
            }
            $this->emailLibre($env['espace'], $email, (int) $contact->id);
            if (! self::protege($contact, 'email', $entrepriseId)) {
                // La clé de personne suit l'adresse, comme partout ailleurs.
                $this->remplir($env, Propositions::PERSONNE, $contact, 'email', $email, array_filter(['email_status' => 'unknown', 'person_key' => CleDePersonne::pour($email)]));
            }
        }
        $this->completer($env, Propositions::PERSONNE, $contact, ['title' => self::texte($p, 'fonction'), 'phone' => self::texte($p, 'telephone')], $entrepriseId);

        return (int) $contact->id;
    }

    /**
     * Champ vide et libre : rempli. Sinon `Propositions` décide (identique : rien ; différent ou protégé : proposition).
     *
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string}  $env
     * @param  array<string, ?string>  $valeurs  colonne => valeur de l'apporteur
     */
    private function completer(array $env, string $entite, stdClass $fiche, array $valeurs, int $entrepriseId): void
    {
        foreach ($valeurs as $colonne => $valeur) {
            if ($valeur !== null && trim((string) $fiche->{$colonne}) === '' && ! self::protege($fiche, $colonne, $entrepriseId)) {
                $this->remplir($env, $entite, $fiche, $colonne, $valeur);
            } else {
                $this->propositions->proposer($env['espace'], $entite, (int) $fiche->id, $colonne, $valeur, self::ORIGINE, $env['reference']);
            }
        }
    }

    /**
     * Remplit une colonne ENCORE vide (relue par la requête elle-même), pose son origine, et journalise chaque colonne touchée.
     *
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string}  $env
     * @param  array<string, string>  $avec  colonnes qui suivent la première
     */
    private function remplir(array $env, string $entite, stdClass $fiche, string $colonne, string $valeur, array $avec = []): void
    {
        $origine = OriginesDesChamps::decoder($fiche->field_origins)[$colonne] ?? null;
        $marques = OriginesDesChamps::marquer($fiche->field_origins, $fiche->field_origins_at, [$colonne], self::ORIGINE, now()->toIso8601String());
        $ecrites = DB::table(self::TABLES[$entite])->where('workspace_id', $env['espace'])->where('id', $fiche->id)
            ->whereRaw("COALESCE(btrim({$colonne}::text), '') = ''")->update([$colonne => $valeur, 'updated_at' => now()] + $avec + $marques);
        if ($ecrites !== 1) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        foreach ([$colonne => $valeur] + $avec as $c => $v) {
            $avant = $fiche->{$c} === null ? null : (string) $fiche->{$c};
            $this->journaliser($env, $entite, (int) $fiche->id, trim((string) $avant) === '' ? 'champ_rempli' : 'champ_remplace', $c, $avant, $v, $c === $colonne ? $origine : null);
            $fiche->{$c} = $v;
        }
        // L'écriture suivante repart de l'état déjà marqué, sinon seule la dernière colonne garderait son origine.
        $fiche->field_origins = $marques['field_origins'];
        $fiche->field_origins_at = $marques['field_origins_at'] ?? $fiche->field_origins_at;
    }

    /** @param  array{espace: string, enr: int, lot: string, par: string, reference: string}  $env */
    private function provenance(array $env, int $contactId, ?int $sequence, ?string $version): void
    {
        $nee = DB::table('contacts_provenances_tiers')->insertOrIgnore([
            'workspace_id' => $env['espace'], 'contact_id' => $contactId, 'origine' => self::ORIGINE, 'reference_externe' => $env['reference'],
            'information_tiers_version' => $version, 'derniere_sequence' => $sequence, 'recu_le' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($nee > 0) {
            $this->journaliser($env, Propositions::PERSONNE, $contactId, 'provenance_ajoutee');
        }
    }

    // ── Les règles ──────────────────────────────────────────────────────────

    /** Champ `declared`/`manual`, ou fiche protégée : rien d'office, même vide. */
    private static function protege(stdClass $fiche, string $colonne, int $entrepriseId): bool
    {
        return Propositions::declare($fiche, $colonne) || FichesProtegees::estProtegee($entrepriseId);
    }

    /** SIREN/SIRET déjà porté par une autre fiche de l'espace, corbeille comprise : refus. */
    private function libre(string $espace, string $colonne, ?string $valeur, int $sauf = 0): void
    {
        if ($valeur !== null && DB::table('companies')->where('workspace_id', $espace)->where($colonne, $valeur)->where('id', '!=', $sauf)->first(['id', 'deleted_at']) !== null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
        }
    }

    /** E-mail déjà porté par une autre personne de l'espace, corbeille comprise : refus, jamais de doublon. */
    private function emailLibre(string $espace, ?string $email, int $sauf): void
    {
        if ($email !== null && DB::table('contacts')->where('workspace_id', $espace)->whereRaw('email = ?::citext', [$email])->where('id', '!=', $sauf)->first(['id', 'deleted_at']) !== null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
        }
    }

    /**
     * @param  array<string, mixed>  $e
     * @return array<string, ?string>
     */
    private static function valeursEntreprise(array $e): array
    {
        return ['denomination' => self::texte($e, 'denomination'), 'postcode' => self::texte($e, 'code_postal'), 'city' => self::texte($e, 'ville')];
    }

    /** @param  array<string, mixed>  $e */
    private static function site(array $e): ?string
    {
        $s = self::texte($e, 'site_web');

        return $s !== null && preg_match('#^https?://#i', $s) === 1 ? $s : null;
    }

    /** @param  ?array<string, mixed>  $p */
    private static function email(?array $p): ?string
    {
        $email = self::texte($p, 'email');

        return $email === null ? null : mb_strtolower($email);
    }

    /** @param  ?array<string, mixed>  $source */
    private static function texte(?array $source, string $cle): ?string
    {
        $v = $source[$cle] ?? null;

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    /** @param  array{espace: string, enr: int, lot: string, par: string, reference: string}  $env */
    private function journaliser(array $env, string $entite, int $id, string $geste, ?string $champ = null, ?string $avant = null, ?string $apres = null, ?string $origineAvant = null): void
    {
        DB::table('reseau_enrichissements_journal')->insert([
            'workspace_id' => $env['espace'], 'lot_id' => $env['lot'], 'enrichissement_id' => $env['enr'], 'entite' => $entite, 'entite_id' => $id, 'geste' => $geste,
            'champ' => $champ, 'valeur_avant' => $avant === null ? null : mb_substr($avant, 0, self::LONGUEUR_JOURNAL),
            'valeur_apres' => $apres === null ? null : mb_substr($apres, 0, self::LONGUEUR_JOURNAL), 'origine_avant' => $origineAvant, 'par' => $env['par'], 'le' => now(),
        ]);
    }
}
