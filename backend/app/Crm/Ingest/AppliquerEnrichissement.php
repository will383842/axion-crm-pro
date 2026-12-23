<?php

namespace App\Crm\Ingest;

use App\Crm\Collecte\NumeroOppose;
use App\Crm\FichesProtegees;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Propositions\PropositionImpossible;
use App\Crm\Propositions\Propositions;
use App\Crm\Sites\SiteFiable;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * MC-04 — application d'un contact transmis par un apporteur, APRÈS la décision d'un humain (plan 14 §5.1-5.3).
 * ÉTEINT : il refuse tant que la réception est fermée. Seule la route de MC-06 l'appelle, et elle exige le rôle owner.
 *
 *  - Une transaction : ligne de file, entreprise puis personnes candidates verrouillées, OPPOSITION relue, écritures.
 *  - L'opposition se lit sur la transmission ET sur chaque personne candidate, même non choisie : créer « une autre fiche » ne
 *    contourne pas un refus. Opposée : statut définitif, charge vidée, rien d'écrit. Aucune erreur de lecture n'est attrapée.
 *  - COMPARER PUIS ÉCRIRE : seul un champ vide et libre est rempli. Valeur différente, champ `declared`/`manual` ou fiche
 *    protégée : PROPOSITION (`Propositions`, référence = la transmission), que le propriétaire accepte ou refuse.
 *  - Sans proposition possible (identifiants, e-mail de personne, site) : SIREN/SIRET ou e-mail différents, ou déjà portés
 *    ailleurs = refus ; site différent = laissé dans la file. Prénom et nom jamais modifiés.
 *  - Site : méthode `guess…`, donc non vérifié, en quarantaine (`QuarantaineSite`). E-mail : `email_status = unknown`.
 *  - MC-06 : l'humain peut corriger une valeur transmise (`valeurs`) et accepter tout de suite une proposition (`conflits_acceptes`,
 *    par `Propositions::accepter`, donc tracée). L'opposition se lit alors sur la valeur reçue ET sur la valeur corrigée.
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

    /** Reprises si la base a dû trancher un interblocage (la transaction entière a été annulée). */
    public const ESSAIS = 3;

    /** Une sélection multiple s'enchaîne sous un même lot pendant ce délai. */
    private const LOT_OUVERT_MINUTES = 60;

    public function __construct(private readonly ReseauEnrichissementIngest $reception, private readonly Propositions $propositions) {}

    /**
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool, sans_completer?: bool, mettre_a_jour?: bool, lot?: ?string, empreinte?: string, valeurs?: array<string, array<string, ?string>>, conflits_acceptes?: array<string, list<string>>}  $choix
     * @return string identifiant du lot (une décision = un lot)
     *
     * @throws EnrichissementRefuse
     */
    public function appliquer(string $espace, int $enrichissementId, string $par, array $choix = []): string
    {
        if (! ReseauEnrichissementIngest::ouverte()) {
            throw new EnrichissementRefuse(EnrichissementRefuse::FERME);
        }
        $lot = $choix['lot'] ?? (string) Str::uuid();
        try {
            $applique = WorkspaceContext::run($espace, fn (): bool => DB::transaction(
                fn (): bool => $this->dansTransaction($espace, $enrichissementId, $par, $choix, $lot),
                self::ESSAIS,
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
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool, sans_completer?: bool, mettre_a_jour?: bool, lot?: ?string, empreinte?: string, valeurs?: array<string, array<string, ?string>>, conflits_acceptes?: array<string, list<string>>}  $choix
     * @return bool faux : opposée (l'état de la file est écrit, aucune fiche ne l'est)
     */
    private function dansTransaction(string $espace, int $id, string $par, array $choix, string $lot): bool
    {
        // Une décision à la fois par espace : aucun index n'interdit deux personnes à la même adresse.
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['reseau_enrichissements:' . $espace]);
        $ligne = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->lockForUpdate()->first();
        if (! $ligne instanceof stdClass) {
            throw new EnrichissementRefuse(EnrichissementRefuse::INTROUVABLE);
        }
        if (! in_array($ligne->statut, ['a_valider', 'a_arbitrer'], true)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::DEJA_DECIDEE);
        }
        if (isset($choix['lot'])) {
            $this->verifierLot($espace, $lot, $par);
        }
        $charge = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
        $e = is_array($charge['entreprise'] ?? null) ? $charge['entreprise'] : [];
        $recue = $p = is_array($charge['personne'] ?? null) ? $charge['personne'] : null;
        // Les valeurs corrigées par l'humain remplacent celles reçues, qui restent dans la file.
        $corrigees = $choix['valeurs'] ?? [];
        $e = $e === [] ? [] : array_replace($e, $corrigees['entreprise'] ?? []);
        $p = $p === null ? null : array_replace($p, $corrigees['personne'] ?? []);
        if ($p === null && (($corrigees['personne'] ?? []) !== [] || ($choix['sans_completer'] ?? false))) {
            throw new EnrichissementRefuse(EnrichissementRefuse::PERSONNE_ABSENTE);
        }
        $candidats = self::candidats($ligne->candidats);
        if ($ligne->type === 'media' || ! empty($e['est_media']) || $e === [] || $candidats === null || ($p !== null && self::texte($p, 'nom') === null)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::HORS_PERIMETRE); // `last_name` NOT NULL : un nom n'est jamais fabriqué
        }

        // La transmission seule d'abord : opposée, elle est vidée sans attendre qu'un humain ait arbitré.
        // Corrigée, elle se contrôle sous ses deux écritures : retirer une adresse opposée ne contourne pas le refus.
        $transmises = array_map(self::enPersonne(...), $p === $recue ? [$p] : [$recue, $p]);
        $sirens = [ReseauEnrichissementIngest::siren($e)];
        if ($this->opposee($espace, $sirens, $transmises)) {
            return $this->ecarter($espace, $id);
        }

        // Verrous dans l'ordre du reste du CRM : les propositions en attente (l'écran des propositions verrouille proposition puis fiche),
        // l'entreprise, puis les personnes par numéro.
        $this->verrouillerPropositions($espace, $candidats);
        $entreprise = $this->entrepriseCible($espace, $ligne, $choix, $candidats['entreprise']);
        $connues = $p === null || $candidats['personne'] === [] ? [] : DB::table('contacts')->where('workspace_id', $espace)
            ->whereIn('id', array_keys($candidats['personne']))->orderBy('id')->lockForUpdate()->get(['*', 'deleted_at'])->keyBy('id')->all();
        $sirens[] = $entreprise->siren ?? null;
        if ($this->opposee($espace, $sirens, [...$transmises, ...array_values($connues)]) || $this->retiree($espace, $sirens, $entreprise, $recue) || $this->retiree($espace, $sirens, $entreprise, $p)) {
            return $this->ecarter($espace, $id);
        }
        // Ce que l'écran a montré, relu sous les verrous : si quoi que ce soit a bougé, l'humain revoit avant de décider.
        if (isset($choix['empreinte']) && ! hash_equals(EmpreinteSituation::de($espace, $ligne), $choix['empreinte'])) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        $contact = $this->contactCible($choix, array_keys($candidats['personne']), $connues);
        $acceptes = $choix['conflits_acceptes'] ?? [];
        $sansCompleter = $choix['sans_completer'] ?? false;
        if ((($acceptes['entreprise'] ?? []) !== [] && ($entreprise === null || $sansCompleter)) || (($acceptes['personne'] ?? []) !== [] && $contact === null)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CHAMP_SANS_CONFLIT);
        }

        $env = ['espace' => $espace, 'enr' => $id, 'lot' => $lot, 'par' => $par, 'reference' => (string) $ligne->subject_ref, 'acceptes' => $acceptes];
        if ($entreprise === null) {
            $entrepriseId = $this->creerEntreprise($env, $e);
        } else {
            $entrepriseId = (int) $entreprise->id;
            if (! $sansCompleter) { // « rattacher » : la personne seule, l'entreprise n'est pas touchée
                $this->completerEntreprise($env, $entreprise, $e);
            }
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

    /** Un lot ne se prolonge que par le compte qui l'a commencé, dans l'heure, et jamais une fois annulé. */
    private function verifierLot(string $espace, string $lot, string $par): void
    {
        $lignes = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('lot_id', $lot)->get(['statut', 'decidee_par', 'decidee_le']);
        foreach ($lignes as $l) {
            if ($l->statut !== 'validee' || $l->decidee_par !== $par || now()->subMinutes(self::LOT_OUVERT_MINUTES)->gt((string) $l->decidee_le)) {
                throw new EnrichissementRefuse(EnrichissementRefuse::LOT_INVALIDE);
            }
        }
        if ($lignes->isEmpty()) {
            throw new EnrichissementRefuse(EnrichissementRefuse::LOT_INVALIDE);
        }
    }

    // ── L'opposition ────────────────────────────────────────────────────────

    /**
     * Adresse, SIREN, numéro (toutes écritures, toutes listes) ou marque « ne pas appeler » : un seul refus écarte la transmission.
     *
     * @param  list<?string>  $sirens
     * @param  list<stdClass>  $personnes  id, email, phone, person_key
     */
    public function opposee(string $espace, array $sirens, array $personnes): bool
    {
        foreach (array_unique(array_filter($sirens)) as $siren) {
            if ($this->reception->estOppose($espace, null, null, $siren)) {
                return true;
            }
        }
        foreach ($personnes as $x) {
            if ($this->reception->estOppose($espace, $x->email, $x->phone) || EcartTelephone::marquee($espace, (int) $x->id, $x->person_key)) {
                return true;
            }
        }
        $numeros = array_values(array_filter(array_map(static fn (stdClass $x): string => trim((string) $x->phone), $personnes), static fn (string $n): bool => $n !== ''));

        return $numeros !== [] && NumeroOppose::parmi($espace, $numeros);
    }

    /**
     * La personne transmise, sous la forme que lit `opposee()`.
     *
     * @param  ?array<string, mixed>  $p
     */
    public static function enPersonne(?array $p): stdClass
    {
        return (object) ['id' => 0, 'email' => self::email($p), 'phone' => self::texte($p, 'telephone'), 'person_key' => CleDePersonne::pour(self::email($p))];
    }

    /**
     * Registre des retraits (nom + organisme) : une personne retirée ne revient jamais. Pas de réponse = retirée (échec fermé).
     *
     * @param  list<?string>  $sirens
     * @param  ?array<string, mixed>  $p
     */
    private function retiree(string $espace, array $sirens, ?stdClass $entreprise, ?array $p): bool
    {
        if ($p === null) {
            return false;
        }
        $nom = [self::texte($p, 'prenom') ?? '', self::texte($p, 'nom')];
        $lire = static fn (string $appel, array $avec): bool => (DB::selectOne("SELECT {$appel} AS e", [$espace, ...$avec, ...$nom])->e ?? true) !== false;
        foreach (array_unique(array_filter($sirens)) as $siren) {
            if ($lire('contacts_retires_contient(?::uuid, ?, ?, ?)', [$siren])) {
                return true;
            }
        }

        return ! empty($entreprise->foreign_id) && $lire('contacts_retires_contient_ancre(?::uuid, ?, ?, ?, ?)', [$entreprise->country_code, $entreprise->foreign_id]);
    }

    /** Rien de nominatif n'est gardé ; le déclencheur de la table rend l'état définitif. */
    private function ecarter(string $espace, int $id): bool
    {
        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)
            ->update(['statut' => 'opposee', 'charge' => '{}', 'candidats' => '[]', 'updated_at' => now()]);

        return false;
    }

    // ── Les cibles ──────────────────────────────────────────────────────────

    /**
     * Candidats par entité (id => motif) ; `null` si l'un est mal formé ou d'une entité hors périmètre.
     *
     * @return ?array{entreprise: array<int, string>, personne: array<int, string>}
     */
    public static function candidats(mixed $brut): ?array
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

    /** @param  array{entreprise: array<int, string>, personne: array<int, string>}  $candidats */
    private function verrouillerPropositions(string $espace, array $candidats): void
    {
        if ($candidats['entreprise'] === [] && $candidats['personne'] === []) {
            return;
        }
        DB::table('propositions_champs')->where('workspace_id', $espace)->where('statut', 'en_attente')->where(static function (Builder $q) use ($candidats): void {
            foreach ($candidats as $entite => $ids) {
                $q->orWhere(static fn (Builder $w): Builder => $w->where('entite', $entite)->whereIn('entite_id', array_keys($ids)));
            }
        })->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * Fiche visée : choisie, ou l'unique candidate, ou création (`null` ; jamais si un candidat certain existe).
     *
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool, sans_completer?: bool, mettre_a_jour?: bool, lot?: ?string, empreinte?: string, valeurs?: array<string, array<string, ?string>>, conflits_acceptes?: array<string, list<string>>}  $choix
     * @param  array<int, string>  $candidats
     */
    private function entrepriseCible(string $espace, stdClass $ligne, array $choix, array $candidats): ?stdClass
    {
        $id = $choix['entreprise_id'] ?? null;
        if ($id === null) {
            if ($candidats === []) {
                // « Mettre à jour » ne crée jamais : c'est un autre choix, que l'humain doit faire.
                return ($choix['mettre_a_jour'] ?? false) ? throw new EnrichissementRefuse(EnrichissementRefuse::AUCUNE_CANDIDATE) : null;
            }
            if (($choix['creer_nouvelle'] ?? false) === true) {
                if ($ligne->action_proposee !== 'a_arbitrer' || array_intersect($candidats, [RapprochementApporteur::MEME_SIRET, RapprochementApporteur::MEME_SIREN]) !== []) {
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

        return self::vivante(DB::table('companies')->where('workspace_id', $espace)->where('id', $id)->lockForUpdate()->first(['*', 'deleted_at']));
    }

    /**
     * Personne déjà connue : choisie parmi les candidates, ou l'unique candidate ; `null` = à créer.
     *
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool, sans_completer?: bool, mettre_a_jour?: bool, lot?: ?string, empreinte?: string, valeurs?: array<string, array<string, ?string>>, conflits_acceptes?: array<string, list<string>>}  $choix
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

        return self::vivante($connues[$id] ?? null);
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
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, mixed>  $e
     */
    private function creerEntreprise(array $env, array $e): int
    {
        $identifiants = ['siren' => ReseauEnrichissementIngest::siren($e), 'siret' => self::texte($e, 'siret')];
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
        JournalEnrichissement::ecrire($env, Propositions::ENTREPRISE, $id, 'fiche_creee', null, null, JournalEnrichissement::empreindre($identifiants + $valeurs));

        return $id;
    }

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, mixed>  $e
     */
    private function completerEntreprise(array $env, stdClass $fiche, array $e): void
    {
        foreach (['siren' => ReseauEnrichissementIngest::siren($e), 'siret' => self::texte($e, 'siret')] as $colonne => $valeur) {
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
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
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
        JournalEnrichissement::ecrire($env, Propositions::PERSONNE, $id, 'fiche_creee', null, null, JournalEnrichissement::empreindre($valeurs));

        return $id;
    }

    /**
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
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
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, ?string>  $valeurs  colonne => valeur de l'apporteur
     */
    private function completer(array $env, string $entite, stdClass $fiche, array $valeurs, int $entrepriseId): void
    {
        foreach ($valeurs as $colonne => $valeur) {
            if ($valeur !== null && trim((string) $fiche->{$colonne}) === '' && ! self::protege($fiche, $colonne, $entrepriseId)) {
                $this->remplir($env, $entite, $fiche, $colonne, $valeur);
                $issue = Propositions::REMPLI;
            } else {
                $issue = $this->propositions->proposer($env['espace'], $entite, (int) $fiche->id, $colonne, $valeur, self::ORIGINE, $env['reference']);
            }
            $proposition = in_array($issue, [Propositions::PROPOSEE, Propositions::DEJA_PROPOSEE], true) ? $this->lier($env, $entite, (int) $fiche->id, $colonne, (string) $valeur, $issue === Propositions::PROPOSEE) : null;
            if (in_array($colonne, $env['acceptes'][$entite] ?? [], true)) {
                if ($proposition === null) {
                    throw new EnrichissementRefuse(EnrichissementRefuse::CHAMP_SANS_CONFLIT);
                }
                $this->accepterProposition($env, $entite, $fiche, $colonne, (string) $valeur, $proposition);
            }
        }
    }

    /**
     * Note au journal la proposition que cette validation vient d'ouvrir, ou qu'elle a trouvée déjà ouverte : annuler le lot ne refermera
     * que les siennes.
     *
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     */
    private function lier(array $env, string $entite, int $id, string $colonne, string $valeur, bool $ouverte): int
    {
        $proposition = DB::table('propositions_champs')->where('workspace_id', $env['espace'])->where('entite', $entite)->where('entite_id', $id)
            ->where('champ', $colonne)->where('statut', 'en_attente')->whereRaw('md5(valeur_proposee) = md5(?)', [$valeur])->value('id');
        if ($proposition === null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        JournalEnrichissement::lierProposition($env, $entite, $id, $colonne, (int) $proposition, $ouverte);

        return (int) $proposition;
    }

    /**
     * L'humain accepte tout de suite la proposition qui vient de s'ouvrir : même règle et même trace que l'écran des propositions, et une
     * ligne de journal pour que le lot puisse la remonter. La fiche est verrouillée, et l'empreinte de l'écran vient d'être vérifiée.
     *
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     */
    private function accepterProposition(array $env, string $entite, stdClass $fiche, string $colonne, string $valeur, int $proposition): void
    {
        $lire = static fn (): ?stdClass => DB::table(self::TABLES[$entite])->where('workspace_id', $env['espace'])->where('id', $fiche->id)->first(['*', 'deleted_at']);
        $actuelle = $lire();
        $humain = User::query()->find($env['par']);
        if ($actuelle === null || ! $humain instanceof User) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        $avant = $actuelle->{$colonne} === null ? null : (string) $actuelle->{$colonne};
        $origine = JournalEnrichissement::origine($actuelle, $colonne);
        try {
            $this->propositions->accepter($env['espace'], $proposition, $humain, Propositions::empreinte($entite, $actuelle, $colonne));
        } catch (PropositionImpossible) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        JournalEnrichissement::ecrire($env, $entite, (int) $fiche->id, trim((string) $avant) === '' ? 'champ_rempli' : 'champ_remplace', $colonne, $avant, $valeur, $origine);
        $apres = $lire();
        foreach ([$colonne, 'field_origins', 'field_origins_at'] as $c) {
            $fiche->{$c} = $apres?->{$c};
        }
    }

    /**
     * Remplit une colonne ENCORE vide (relue par la requête elle-même), pose son origine, et journalise chaque colonne touchée.
     *
     * @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env
     * @param  array<string, string>  $avec  colonnes qui suivent la première
     */
    private function remplir(array $env, string $entite, stdClass $fiche, string $colonne, string $valeur, array $avec = []): void
    {
        $origine = JournalEnrichissement::origine($fiche, $colonne);
        $marques = OriginesDesChamps::marquer($fiche->field_origins, $fiche->field_origins_at, [$colonne], self::ORIGINE, now()->toIso8601String());
        $ecrites = DB::table(self::TABLES[$entite])->where('workspace_id', $env['espace'])->where('id', $fiche->id)
            ->whereRaw("COALESCE(btrim({$colonne}::text), '') = ''")->update([$colonne => $valeur, 'updated_at' => now()] + $avec + $marques);
        if ($ecrites !== 1) {
            throw new EnrichissementRefuse(EnrichissementRefuse::SITUATION_CHANGEE);
        }
        foreach ([$colonne => $valeur] + $avec as $c => $v) {
            $avant = $fiche->{$c} === null ? null : (string) $fiche->{$c};
            JournalEnrichissement::ecrire($env, $entite, (int) $fiche->id, trim((string) $avant) === '' ? 'champ_rempli' : 'champ_remplace', $c, $avant, $v, $c === $colonne ? $origine : null);
            $fiche->{$c} = $v;
        }
        // L'écriture suivante repart de l'état déjà marqué, sinon seule la dernière colonne garderait son origine.
        $fiche->field_origins = $marques['field_origins'];
        $fiche->field_origins_at = $marques['field_origins_at'] ?? $fiche->field_origins_at;
    }

    /** @param  array{espace: string, enr: int, lot: string, par: string, reference: string, acceptes: array<string, list<string>>}  $env */
    private function provenance(array $env, int $contactId, ?int $sequence, ?string $version): void
    {
        $nee = DB::table('contacts_provenances_tiers')->insertOrIgnore([
            'workspace_id' => $env['espace'], 'contact_id' => $contactId, 'origine' => self::ORIGINE, 'reference_externe' => $env['reference'],
            'information_tiers_version' => $version, 'derniere_sequence' => $sequence, 'recu_le' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($nee > 0) {
            JournalEnrichissement::ecrire($env, Propositions::PERSONNE, $contactId, 'provenance_ajoutee');
        }
    }

    // ── Les règles ──────────────────────────────────────────────────────────

    /** Champ `declared`/`manual`, ou fiche protégée : rien d'office, même vide. */
    public static function protege(stdClass $fiche, string $colonne, int $entrepriseId): bool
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
}
