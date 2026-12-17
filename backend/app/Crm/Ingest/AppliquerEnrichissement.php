<?php

namespace App\Crm\Ingest;

use App\Crm\FichesProtegees;
use App\Crm\Propositions\Propositions;
use App\Crm\Sites\SiteFiable;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * MC-04 — application d'un contact transmis par un apporteur, APRÈS la décision d'un humain (plan 14 §5.1-5.3).
 * Aucune route ici (MC-06) ; l'appelant a déjà vérifié le rôle owner. v1 prudente :
 *  - une transaction ; ligne de file et fiches verrouillées ; OPPOSITION relue dans la transaction (sinon
 *    statut `opposee` définitif, charge vidée, rien d'écrit, `EnrichissementRefuse::OPPOSEE`) ;
 *  - une valeur déjà présente n'est JAMAIS remplacée sans case cochée ; `declared`/`manual` ne sont jamais remplacés ;
 *    fiche protégée : aucun remplissage d'office (tout est « en conflit ») ; un conflit non coché est abandonné ;
 *  - SIREN/SIRET, e-mail : remplis si vides, sinon refus `conflit_identifiant` ; prénom/nom jamais modifiés ;
 *  - site web : écrit seulement si vide, avec une méthode `guess…` = non vérifié = en quarantaine (`QuarantaineSite`) ;
 *  - e-mail de personne : `email_status = unknown` (exclu des envois tant qu'il n'est pas vérifié) ;
 *  - fiche à la corbeille : jamais restaurée ; média / journaliste / apporteur : refus (hors périmètre) ;
 *  - rien n'est supprimé ; une ligne de journal par geste (avant, après, origine avant) ; aucun envoi.
 * `Propositions::CHAMPS` (chemin des tiers sans validation) n'est pas touché.
 */
final class AppliquerEnrichissement
{
    public const ORIGINE = 'apporteur';

    /** Champs vérifiés de l'entreprise : clé de la charge => colonne (site web, SIREN/SIRET traités à part). */
    public const CHAMPS_APPORTEUR_VERIFIES = [
        'entreprise' => ['denomination' => 'denomination', 'code_postal' => 'postcode', 'ville' => 'city'],
        'personne' => ['fonction' => 'title', 'telephone' => 'phone'],
    ];

    private const LONGUEUR_JOURNAL = 2000;

    public function __construct(private readonly ReseauEnrichissementIngest $reception) {}

    /**
     * @param  array{entreprise_id?: int, contact_id?: int, creer_nouvelle?: bool, conflits?: list<string>}  $choix
     *                                                                                                               `conflits` : colonnes cochées (`denomination`, `title`…) dont la valeur de l'apporteur remplace celle de la fiche
     * @return string identifiant du lot (une décision = un lot)
     *
     * @throws EnrichissementRefuse
     */
    public function appliquer(string $espace, int $enrichissementId, string $par, array $choix = []): string
    {
        $lot = (string) Str::uuid();
        $resultat = WorkspaceContext::run($espace, fn (): string => DB::transaction(
            fn (): string => $this->dansTransaction($espace, $enrichissementId, $par, $choix, $lot),
        ));
        if ($resultat === EnrichissementRefuse::OPPOSEE) {
            throw new EnrichissementRefuse(EnrichissementRefuse::OPPOSEE);
        }

        return $lot;
    }

    /** @param array<string, mixed> $choix */
    private function dansTransaction(string $espace, int $id, string $par, array $choix, string $lot): string
    {
        $ligne = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->lockForUpdate()->first();
        if (! $ligne instanceof stdClass) {
            throw new EnrichissementRefuse(EnrichissementRefuse::INTROUVABLE);
        }
        if (! in_array($ligne->statut, ['a_valider', 'a_arbitrer'], true)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::DEJA_DECIDEE);
        }
        $charge = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
        $candidats = json_decode((string) $ligne->candidats, true, 512, JSON_THROW_ON_ERROR);
        $e = is_array($charge['entreprise'] ?? null) ? $charge['entreprise'] : [];
        $p = is_array($charge['personne'] ?? null) ? $charge['personne'] : null;
        if ($ligne->type === 'media' || ! empty($e['est_media']) || $e === []
            || array_filter($candidats, static fn (array $c): bool => ! in_array($c['entite'] ?? '', ['entreprise', 'personne'], true)) !== []) {
            throw new EnrichissementRefuse(EnrichissementRefuse::HORS_PERIMETRE);
        }

        $env = ['espace' => $espace, 'enr' => $id, 'lot' => $lot, 'par' => $par, 'conflits' => array_values($choix['conflits'] ?? [])];

        // Opposition relue DANS la transaction, avant toute écriture : transmission puis fiche retrouvée.
        $contact = $p === null ? null : $this->contactCible($espace, $choix, $candidats);
        if ($this->reception->estOppose($p['email'] ?? null, $p['telephone'] ?? null)
            || ($contact instanceof stdClass && $this->reception->estOppose($contact->email, $contact->phone))) {
            // `update` seul : le déclencheur MC-01m rend l'état définitif ; plus rien de nominatif n'est gardé.
            DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)
                ->update(['statut' => 'opposee', 'charge' => '{}', 'candidats' => '[]', 'updated_at' => now()]);

            return EnrichissementRefuse::OPPOSEE;
        }

        $entreprise = $this->entrepriseCible($espace, $ligne, $choix, $candidats);
        if ($entreprise === null) {
            $entrepriseId = $this->creerEntreprise($env, $e, $charge);
        } else {
            $entrepriseId = (int) $entreprise->id;
            $this->mettreAJour($env, 'entreprise', 'companies', $entreprise, $this->valeursEntreprise($e), $entreprise);
            $this->identifiantEtSite($env, $entreprise, $e);
        }
        $contactId = null;
        if ($p !== null) {
            $contactId = $this->appliquerPersonne($env, $entrepriseId, $contact, $p, $charge, (string) $ligne->subject_ref, (string) ($ligne->information_tiers_version ?? ''));
        }

        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->update([
            'statut' => 'validee', 'cible_entreprise_id' => $entrepriseId, 'cible_contact_id' => $contactId, 'lot_id' => $lot,
            'decidee_par' => $par, 'decidee_le' => now(), 'updated_at' => now(),
        ]);

        return 'ok';
    }

    /** Fiche entreprise visée : choisie, ou l'unique candidat certain, ou création (jamais si un candidat certain existe). */
    private function entrepriseCible(string $espace, stdClass $ligne, array $choix, array $candidats): ?stdClass
    {
        $ids = array_map(static fn (array $c): int => (int) $c['id'], array_values(array_filter($candidats, static fn (array $c): bool => $c['entite'] === 'entreprise')));
        $certain = array_filter($candidats, static fn (array $c): bool => $c['entite'] === 'entreprise' && in_array($c['motif'], [RapprochementApporteur::MEME_SIRET, RapprochementApporteur::MEME_SIREN], true));
        $cibleId = isset($choix['entreprise_id']) ? (int) $choix['entreprise_id'] : null;

        $creer = ($choix['creer_nouvelle'] ?? false) === true;
        if ($cibleId === null) {
            if ($ids === []) {
                return null;
            }
            if ($creer) {
                if ($ligne->action_proposee !== 'a_arbitrer' || $certain !== []) {
                    throw new EnrichissementRefuse(EnrichissementRefuse::CREATION_INTERDITE);
                }

                return null;
            }
            if ($ligne->action_proposee !== 'mettre_a_jour' || count($ids) !== 1) {
                throw new EnrichissementRefuse(EnrichissementRefuse::ARBITRAGE_REQUIS);
            }
            $cibleId = $ids[0];
        } elseif (! in_array($cibleId, $ids, true)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CIBLE_INCONNUE);
        }
        $fiche = DB::table('companies')->where('workspace_id', $espace)->where('id', $cibleId)->lockForUpdate()->first();
        if (! $fiche instanceof stdClass) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CIBLE_INCONNUE);
        }
        if ($fiche->deleted_at !== null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::FICHE_A_LA_CORBEILLE);
        }

        return $fiche;
    }

    /** Personne déjà connue : choisie (parmi les candidats) ou l'unique candidat ; `null` = à créer. */
    private function contactCible(string $espace, array $choix, array $candidats): ?stdClass
    {
        $ids = array_map(static fn (array $c): int => (int) $c['id'], array_values(array_filter($candidats, static fn (array $c): bool => $c['entite'] === 'personne')));
        $id = isset($choix['contact_id']) ? (int) $choix['contact_id'] : (count($ids) === 1 && ($choix['creer_nouvelle'] ?? false) !== true ? $ids[0] : null);
        if ($id === null) {
            if ($ids !== [] && ($choix['creer_nouvelle'] ?? false) !== true) {
                throw new EnrichissementRefuse(EnrichissementRefuse::ARBITRAGE_REQUIS);
            }

            return null;
        }
        if (! in_array($id, $ids, true)) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CIBLE_INCONNUE);
        }
        $contact = DB::table('contacts')->where('workspace_id', $espace)->where('id', $id)->lockForUpdate()->first();
        if (! $contact instanceof stdClass) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CIBLE_INCONNUE);
        }
        if ($contact->deleted_at !== null) {
            throw new EnrichissementRefuse(EnrichissementRefuse::FICHE_A_LA_CORBEILLE);
        }

        return $contact;
    }

    /** @param array<string, mixed> $e @return array<string, ?string> */
    private function valeursEntreprise(array $e): array
    {
        $v = [];
        foreach (self::CHAMPS_APPORTEUR_VERIFIES['entreprise'] as $cle => $colonne) {
            $v[$colonne] = isset($e[$cle]) && trim((string) $e[$cle]) !== '' ? trim((string) $e[$cle]) : null;
        }

        return $v;
    }

    /** @param array<string, mixed> $env @param array<string, mixed> $e @param array<string, mixed> $charge */
    private function creerEntreprise(array $env, array $e, array $charge): int
    {
        $siret = ! empty($e['siret']) ? (string) $e['siret'] : null;
        $siren = ! empty($e['siren']) ? (string) $e['siren'] : ($siret !== null ? substr($siret, 0, 9) : null);
        $this->identifiantLibre($env['espace'], 'siren', $siren);
        $this->identifiantLibre($env['espace'], 'siret', $siret);
        $valeurs = array_filter($this->valeursEntreprise($e), static fn (?string $v): bool => $v !== null);
        $site = $this->site($e);
        $id = (int) DB::table('companies')->insertGetId(array_merge(
            [
                'workspace_id' => $env['espace'], 'siren' => $siren, 'siret' => $siret, 'discovery_source' => self::ORIGINE, 'quality_score' => 0,
                'signals' => '{}', 'metadata' => '{}', 'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau',
                'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now(),
            ],
            OriginesDesChamps::marquer(null, null, [...array_keys($valeurs), ...($site === null ? [] : ['website'])], self::ORIGINE, now()->toIso8601String()),
            $valeurs,
            $site === null ? [] : ['website' => $site, 'website_method' => SiteFiable::PREFIXE_DEVINE . '_apporteur'],
        ));
        $this->journaliser($env, 'entreprise', $id, 'fiche_creee', null, null, null, null);

        return $id;
    }

    /** @param array<string, mixed> $e */
    private function site(array $e): ?string
    {
        $s = isset($e['site_web']) ? trim((string) $e['site_web']) : '';

        return $s !== '' && preg_match('#^https?://#i', $s) === 1 ? mb_substr($s, 0, 255) : null;
    }

    /** SIREN/SIRET : remplis si vides ; différents ou déjà portés par une autre fiche : refus. Site : seulement si vide, en quarantaine. */
    private function identifiantEtSite(array $env, stdClass $fiche, array $e): void
    {
        $siret = ! empty($e['siret']) ? (string) $e['siret'] : null;
        $siren = ! empty($e['siren']) ? (string) $e['siren'] : ($siret !== null ? substr($siret, 0, 9) : null);
        foreach (['siren' => $siren, 'siret' => $siret] as $colonne => $valeur) {
            if ($valeur === null || (string) ($fiche->{$colonne} ?? '') === $valeur) {
                continue;
            }
            if (! empty($fiche->{$colonne})) {
                throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
            }
            $this->identifiantLibre($env['espace'], $colonne, $valeur, (int) $fiche->id);
            $this->ecrire($env, 'entreprise', 'companies', $fiche, $colonne, $valeur, 'champ_rempli');
        }
        $site = $this->site($e);
        if ($site !== null && empty($fiche->website) && ! $this->protege($fiche, 'website', $fiche)) {
            $this->ecrire($env, 'entreprise', 'companies', $fiche, 'website', $site, 'champ_rempli', ['website_method' => SiteFiable::PREFIXE_DEVINE . '_apporteur']);
        }
    }

    private function identifiantLibre(string $espace, string $colonne, ?string $valeur, ?int $sauf = null): void
    {
        if ($valeur === null) {
            return;
        }
        $q = DB::table('companies')->where('workspace_id', $espace)->where($colonne, $valeur);
        if ($sauf !== null) {
            $q->where('id', '!=', $sauf);
        }
        if ($q->exists()) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
        }
    }

    /** E-mail déjà porté par un autre contact de l'espace (hors fiche visée) : refus, jamais de doublon. */
    private function emailLibre(string $espace, ?string $email, ?int $sauf): void
    {
        if ($email === null || $email === '') {
            return;
        }
        $q = DB::table('contacts')->where('workspace_id', $espace)->whereRaw('lower(email) = ?', [mb_strtolower($email)]);
        if ($sauf !== null) {
            $q->where('id', '!=', $sauf);
        }
        if ($q->exists()) {
            throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT);
        }
    }

    /**
     * Personne : créée, ou rapprochée (fonction, téléphone ; e-mail rempli si vide, sinon refus ; prénom/nom jamais touchés).
     *
     * @param  array<string, mixed>  $env
     * @param  array<string, mixed>  $p
     * @param  array<string, mixed>  $charge
     */
    private function appliquerPersonne(array $env, int $entrepriseId, ?stdClass $contact, array $p, array $charge, string $subjectRef, string $version): int
    {
        $entreprise = DB::table('companies')->where('workspace_id', $env['espace'])->where('id', $entrepriseId)->first();
        if ($contact === null) {
            $v = array_filter(['first_name' => $p['prenom'] ?? null, 'last_name' => $p['nom'] ?? null, 'email' => ! empty($p['email']) ? mb_strtolower(trim((string) $p['email'])) : null,
                'phone' => $p['telephone'] ?? null, 'title' => $p['fonction'] ?? null], static fn (mixed $x): bool => $x !== null && $x !== '');
            if (empty($v['last_name'])) {
                throw new EnrichissementRefuse(EnrichissementRefuse::HORS_PERIMETRE); // `last_name` NOT NULL : jamais fabriqué
            }
            $this->emailLibre($env['espace'], $v['email'] ?? null, null);
            $contactId = (int) DB::table('contacts')->insertGetId(array_merge(
                [
                    'workspace_id' => $env['espace'], 'company_id' => $entrepriseId, 'discovery_source' => self::ORIGINE, 'sources' => '["apporteur"]',
                    'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now(),
                ],
                isset($v['email']) ? ['email_status' => 'unknown'] : [],
                OriginesDesChamps::marquer(null, null, array_keys($v), self::ORIGINE, now()->toIso8601String()),
                $v,
            ));
            $this->journaliser($env, 'personne', $contactId, 'fiche_creee', null, null, null, null);
        } else {
            $contactId = (int) $contact->id;
            if ((int) $contact->company_id !== $entrepriseId) {
                throw new EnrichissementRefuse(EnrichissementRefuse::ARBITRAGE_REQUIS);
            }
            $email = ! empty($p['email']) ? mb_strtolower(trim((string) $p['email'])) : null;
            if ($email !== null && mb_strtolower((string) $contact->email) !== $email) {
                if (! empty($contact->email)) {
                    throw new EnrichissementRefuse(EnrichissementRefuse::CONFLIT_IDENTIFIANT); // un autre e-mail = peut-être une autre personne
                }
                $this->emailLibre($env['espace'], $email, (int) $contact->id);
                $this->ecrire($env, 'personne', 'contacts', $contact, 'email', $email, 'champ_rempli', ['email_status' => 'unknown'], $entreprise);
            }
            $this->mettreAJour($env, 'personne', 'contacts', $contact, ['title' => $p['fonction'] ?? null, 'phone' => $p['telephone'] ?? null], $entreprise);
        }
        $deja = DB::table('contacts_provenances_tiers')->where('workspace_id', $env['espace'])->where('origine', self::ORIGINE)->where('reference_externe', $subjectRef)->exists();
        if (! $deja) {
            DB::table('contacts_provenances_tiers')->insert(['workspace_id' => $env['espace'], 'contact_id' => $contactId, 'origine' => self::ORIGINE, 'reference_externe' => $subjectRef,
                'information_tiers_version' => $version !== '' ? $version : null, 'derniere_sequence' => isset($charge['sequence']) ? (int) $charge['sequence'] : null,
                'recu_le' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $this->journaliser($env, 'personne', $contactId, 'provenance_ajoutee', null, null, null, null);
        }

        return $contactId;
    }

    /**
     * Règle par champ : égal ou vide côté apporteur → rien ; champ vide et libre → rempli ; valeur différente → remplacée
     * SEULEMENT si la colonne est cochée ET libre ; `declared`/`manual` jamais ; sinon abandon silencieux (la file garde la trace).
     *
     * @param  array<string, mixed>  $env
     * @param  array<string, ?string>  $valeurs  colonne => valeur de l'apporteur
     */
    private function mettreAJour(array $env, string $entite, string $table, stdClass $fiche, array $valeurs, ?stdClass $entreprise): void
    {
        foreach ($valeurs as $colonne => $nouvelle) {
            $nouvelle = $nouvelle === null ? null : trim((string) $nouvelle);
            $actuelle = trim((string) ($fiche->{$colonne} ?? ''));
            if ($nouvelle === null || $nouvelle === '' || $nouvelle === $actuelle) {
                continue;
            }
            if ($actuelle === '') {
                if (! $this->protege($fiche, $colonne, $entreprise)) {
                    $this->ecrire($env, $entite, $table, $fiche, $colonne, $nouvelle, 'champ_rempli', [], $entreprise);
                    $fiche->{$colonne} = $nouvelle;
                }
            } elseif (in_array($colonne, $env['conflits'], true) && ! Propositions::declare($fiche, $colonne)) {
                $this->ecrire($env, $entite, $table, $fiche, $colonne, $nouvelle, 'champ_remplace', [], $entreprise);
                $fiche->{$colonne} = $nouvelle;
            }
        }
    }

    /** Champ `declared`/`manual` (jamais écrasé), ou fiche protégée (rien d'office). */
    private function protege(stdClass $fiche, string $colonne, ?stdClass $entreprise): bool
    {
        return Propositions::declare($fiche, $colonne) || ($entreprise !== null && FichesProtegees::estProtegee((int) $entreprise->id));
    }

    /**
     * Écrit une colonne, pose son origine `apporteur` et journalise (avant, après, origine avant).
     *
     * @param  array<string, mixed>  $env
     * @param  array<string, mixed>  $en_plus
     */
    private function ecrire(array $env, string $entite, string $table, stdClass $fiche, string $colonne, string $valeur, string $geste, array $en_plus = [], ?stdClass $entreprise = null): void
    {
        $origines = OriginesDesChamps::decoder($fiche->field_origins ?? null);
        $marques = OriginesDesChamps::marquer($fiche->field_origins ?? null, $fiche->field_origins_at ?? null, [$colonne], self::ORIGINE, now()->toIso8601String());
        DB::table($table)->where('workspace_id', $env['espace'])->where('id', $fiche->id)->update(array_merge(
            [$colonne => $valeur, 'updated_at' => now()],
            $marques,
            $en_plus,
        ));
        // Les écritures suivantes sur la même fiche repartent de l'état déjà marqué (sinon seule la dernière colonne garde son origine).
        $fiche->field_origins = $marques['field_origins'];
        $fiche->field_origins_at = $marques['field_origins_at'];
        $this->journaliser($env, $entite, (int) $fiche->id, $geste, $colonne, $fiche->{$colonne} ?? null, $valeur, $origines[$colonne] ?? null);
    }

    /** @param array<string, mixed> $env */
    private function journaliser(array $env, string $entite, int $id, string $geste, ?string $champ, mixed $avant, ?string $apres, ?string $origineAvant): void
    {
        DB::table('reseau_enrichissements_journal')->insert([
            'workspace_id' => $env['espace'], 'lot_id' => $env['lot'], 'enrichissement_id' => $env['enr'], 'entite' => $entite, 'entite_id' => $id, 'geste' => $geste,
            'champ' => $champ, 'valeur_avant' => $avant === null ? null : mb_substr((string) $avant, 0, self::LONGUEUR_JOURNAL),
            'valeur_apres' => $apres === null ? null : mb_substr($apres, 0, self::LONGUEUR_JOURNAL), 'origine_avant' => $origineAvant, 'par' => $env['par'], 'le' => now(),
        ]);
    }
}
