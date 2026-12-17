<?php

namespace App\Crm\Ingest;

use App\Crm\Propositions\Propositions;
use App\Support\ListeSuppression;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * V3-06 — déclaration d'une entreprise et d'un contact par un apporteur sous contrat (canal Partners signé).
 *
 *  - RAPPROCHEMENT : SIRET d'abord, puis SIREN (patron `DossierClientIngest`). Entreprise absente : créée
 *    (`discovery_source = apporteur`). Fiche à la corbeille : rien n'est créé ni restauré.
 *  - AUCUN ÉCRASEMENT : un champ vide d'une fiche existante est rempli, un champ renseigné et différent devient une
 *    proposition (`Propositions::proposer`, origine `apporteur`), jamais une écriture.
 *  - CONTACT d'origine apporteur : la référence de la déclaration est gardée dans
 *    `contacts_provenances_tiers.reference_externe` (aucune colonne neuve) ; `apporteur:déclaration` (deux apporteurs peuvent réutiliser la même référence) retrouve le même contact.
 *    Une personne opposée (univers business) n'est ni créée ni modifiée.
 *  - V3-06b : SIREN partagé par plusieurs fiches (sans SIRET qui tranche) → ligne dans l'arbitrage, jamais de choix ni de fusion automatique.
 *  - Aucun e-mail envoyé, aucune commission calculée (garde V2-19), rien n'est supprimé.
 */
final class DeclarationApporteurIngest
{
    public const ORIGINE = 'apporteur';

    public const EVENT_TYPE = 'declaration_apporteur';

    private const CHAMPS_ENTREPRISE = ['denomination', 'address', 'postcode', 'city', 'phone'];

    public function __construct(private readonly Propositions $propositions) {}

    /**
     * @param  array<string, mixed>  $d  déclaration validée par le contrôleur
     * @return string résumé court (≤ 64 caractères) : entreprise_creee|entreprise_rapprochee|fiche_a_la_corbeille, + contact
     */
    public function ingerer(string $workspaceId, array $d, DateTimeImmutable $quand): string
    {
        $e = $d['entreprise'];
        $siren = isset($e['siren']) ? (string) $e['siren'] : substr((string) $e['siret'], 0, 9);
        $siret = isset($e['siret']) ? (string) $e['siret'] : null;
        $ref = (string) $d['declaration_ref'];

        $fiches = [];
        if ($siret !== null) {
            $fiches = DB::table('companies')->where('workspace_id', $workspaceId)->where('siret', $siret)->lockForUpdate()->get()->all();
        }
        if ($fiches === []) {
            $fiches = DB::table('companies')->where('workspace_id', $workspaceId)->where('siren', $siren)->orderBy('id')->lockForUpdate()->get()->all();
        }

        // V3-06b : deux fiches possibles (plusieurs établissements d'un même SIREN) → jamais de choix au hasard,
        // jamais de fusion : l'humain tranche dans l'arbitrage (rattacher ou refuser).
        $vivantes = array_values(array_filter($fiches, static fn (stdClass $f): bool => $f->deleted_at === null));
        if (count($vivantes) > 1) {
            return $this->versArbitrage($workspaceId, $d, $siren, $vivantes, $quand);
        }

        // une fiche vivante prime sur une fiche à la corbeille de même SIREN (sinon la déclaration serait perdue)
        return $this->appliquer($workspaceId, $d, $quand, $vivantes[0] ?? $fiches[0] ?? null);
    }

    /**
     * V3-06b : applique la déclaration à la fiche choisie par l'humain (mêmes règles que la réception : aucun écrasement).
     *
     * @param  array<string, mixed>  $d
     */
    public function appliquerApresArbitrage(string $workspaceId, int $companyId, array $d, DateTimeImmutable $quand): string
    {
        $fiche = DB::table('companies')->where('workspace_id', $workspaceId)->where('id', $companyId)->lockForUpdate()->first();

        return $this->appliquer($workspaceId, $d, $quand, $fiche instanceof stdClass ? $fiche : null);
    }

    /** @param array<string, mixed> $d */
    private function appliquer(string $workspaceId, array $d, DateTimeImmutable $quand, ?stdClass $fiche): string
    {
        $e = $d['entreprise'];
        $siren = isset($e['siren']) ? (string) $e['siren'] : substr((string) $e['siret'], 0, 9);
        $siret = isset($e['siret']) ? (string) $e['siret'] : null;
        $ref = (string) $d['declaration_ref'];

        if ($fiche instanceof stdClass && $fiche->deleted_at !== null) {
            return 'fiche_a_la_corbeille';
        }

        if ($fiche === null) {
            $id = $this->creer($workspaceId, $siren, $siret, $e, $quand);
            $statut = 'entreprise_creee';
        } else {
            $id = (int) $fiche->id;
            $statut = 'entreprise_rapprochee';
            foreach (self::CHAMPS_ENTREPRISE as $champ) {
                $this->propositions->proposer($workspaceId, Propositions::ENTREPRISE, $id, $champ, $e[$champ] ?? null, self::ORIGINE, $ref);
            }
            if ($siret !== null && empty($fiche->siret)) {
                DB::table('companies')->where('id', $id)->update(['siret' => $siret, 'updated_at' => now()]);
            }
        }

        return $statut . ':' . $this->contact($workspaceId, $id, $d, $quand);
    }

    /**
     * Dépose la déclaration en attente (activité sans sujet, `pending_match`) : la file « Personnes à rattacher » la montre.
     *
     * @param  array<string, mixed>  $d
     * @param  list<stdClass>  $candidates
     */
    private function versArbitrage(string $workspaceId, array $d, string $siren, array $candidates, DateTimeImmutable $quand): string
    {
        $externalRef = $this->referenceExterne((string) $d['apporteur_ref'], (string) $d['declaration_ref']);
        if (DB::table('activities')->where('workspace_id', $workspaceId)->where('kind', self::EVENT_TYPE)->where('external_ref', $externalRef)->exists()) {
            return 'a_arbitrer'; // même déclaration rejouée : une seule ligne en attente
        }
        // Une personne opposée ne laisse aucune coordonnée dans la file d'arbitrage (comme `contact()`).
        if (is_array($d['contact'] ?? null) && $this->estOppose($d['contact']['email'] ?? null, $d['contact']['telephone'] ?? null)) {
            unset($d['contact']);
        }
        $e = $d['entreprise'];
        $pending = array_filter([
            'denomination' => $e['denomination'] ?? null,
            'postcode' => $e['postcode'] ?? null,
            'city' => $e['city'] ?? null,
            'siren' => $siren,
            'motif' => 'deux_fiches_possibles',
            'origine' => self::ORIGINE,
            'first_name' => $d['contact']['prenom'] ?? null,
            'last_name' => $d['contact']['nom'] ?? null,
            'candidats' => array_map(static fn (stdClass $f): array => [
                'id' => (int) $f->id, 'denomination' => $f->denomination ?? null, 'siret' => $f->siret ?? null,
                'postcode' => $f->postcode ?? null, 'city' => $f->city ?? null,
            ], $candidates),
        ], static fn (mixed $v): bool => $v !== null);

        DB::table('activities')->insert([
            'workspace_id' => $workspaceId,
            'contact_id' => null,
            'type' => self::EVENT_TYPE,
            'kind' => self::EVENT_TYPE,
            'occurred_at' => $quand->format(DATE_ATOM),
            'person_key' => null,
            'external_ref' => $externalRef,
            'subject_type' => null,
            'subject_id' => null,
            'title' => 'Déclaration d’un apporteur — à rattacher (deux fiches possibles)',
            'payload' => json_encode(['source' => self::ORIGINE, 'pending_match' => $pending, 'declaration' => $d], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(),
        ]);

        return 'a_arbitrer';
    }

    /** @param array<string, mixed> $e */
    private function creer(string $workspaceId, string $siren, ?string $siret, array $e, DateTimeImmutable $quand): int
    {
        $valeurs = array_filter(array_intersect_key($e, array_flip(self::CHAMPS_ENTREPRISE)), static fn (mixed $v): bool => $v !== null);
        $origines = OriginesDesChamps::marquer(null, null, array_keys($valeurs), self::ORIGINE, $quand->format(DATE_ATOM));

        return (int) DB::table('companies')->insertGetId(array_merge([
            'workspace_id' => $workspaceId,
            'siren' => $siren,
            'siret' => $siret,
            'discovery_source' => self::ORIGINE,
            'quality_score' => 0,
            'signals' => '{}',
            'metadata' => '{}',
            'relation_type' => 'prospect',
            'lifecycle_stage' => 'nouveau',
            'legal_basis' => 'legitimate_interest_b2b',
            'created_at' => now(),
            'updated_at' => now(),
        ], $origines, $valeurs));
    }

    /** @param array<string, mixed> $d */
    private function contact(string $workspaceId, int $companyId, array $d, DateTimeImmutable $quand): string
    {
        $c = $d['contact'] ?? null;
        if (! is_array($c)) {
            return 'sans_contact';
        }
        $ref = (string) $d['declaration_ref'];
        $refExterne = $this->referenceExterne((string) $d['apporteur_ref'], $ref);
        $version = $d['information_version'] ?? null;

        $deja = DB::table('contacts_provenances_tiers')->where('workspace_id', $workspaceId)->where('origine', self::ORIGINE)
            ->where('reference_externe', $refExterne)->first();
        $contact = $deja === null ? null : DB::table('contacts')->where('workspace_id', $workspaceId)->where('id', $deja->contact_id)->lockForUpdate()->first();

        if ($this->estOppose($c['email'] ?? null, $c['telephone'] ?? null)) {
            return 'contact_oppose'; // l'opposition gagne (contact nouveau OU déjà retrouvé par sa provenance) : aucune proposition
        }
        if ($contact === null && ! empty($c['email'])) {
            $contact = DB::table('contacts')->where('workspace_id', $workspaceId)->whereRaw('email = ?::citext', [trim((string) $c['email'])])->lockForUpdate()->first();
        }
        if ($contact === null && ! empty($c['nom'])) {
            $hash = (string) DB::selectOne(
                "SELECT encode(digest(normalize_name(coalesce(?, '') || '_' || ?) || '_' || ?::TEXT, 'sha256'), 'hex') AS h",
                [$c['prenom'] ?? null, $c['nom'], $companyId],
            )->h;
            $contact = DB::table('contacts')->where('workspace_id', $workspaceId)->where('normalized_hash', $hash)->lockForUpdate()->first();
        }
        if ($contact instanceof stdClass && $this->estOppose($contact->email, $contact->phone)) {
            return 'contact_oppose'; // coordonnées déjà enregistrées de la personne
        }
        if ($contact instanceof stdClass && $contact->deleted_at !== null) {
            return 'contact_a_la_corbeille'; // jamais restauré
        }

        if ($contact === null) {
            if (empty($c['nom'])) {
                return 'contact_sans_nom'; // `last_name` est NOT NULL : on ne fabrique jamais un patronyme
            }
            $valeurs = array_filter([
                'first_name' => $c['prenom'] ?? null, 'last_name' => $c['nom'],
                'email' => $c['email'] ?? null, 'phone' => $c['telephone'] ?? null, 'title' => $c['fonction'] ?? null,
            ], static fn (mixed $v): bool => $v !== null);
            $contactId = (int) DB::table('contacts')->insertGetId(array_merge([
                'workspace_id' => $workspaceId,
                'company_id' => $companyId,
                'discovery_source' => self::ORIGINE,
                'sources' => json_encode([self::ORIGINE], JSON_THROW_ON_ERROR),
                'metadata' => '{}',
                'legal_basis' => 'legitimate_interest_b2b',
                'created_at' => now(),
                'updated_at' => now(),
            ], OriginesDesChamps::marquer(null, null, array_keys($valeurs), self::ORIGINE, $quand->format(DATE_ATOM)), $valeurs));
            $statut = 'contact_cree';
        } else {
            $contactId = (int) $contact->id;
            $statut = 'contact_rapproche';
            foreach (['phone' => 'telephone', 'title' => 'fonction'] as $champ => $cle) {
                $this->propositions->proposer($workspaceId, Propositions::PERSONNE, $contactId, $champ, $c[$cle] ?? null, self::ORIGINE, $ref);
            }
        }

        if ($deja === null) {
            DB::table('contacts_provenances_tiers')->insertOrIgnore([
                'workspace_id' => $workspaceId,
                'contact_id' => $contactId,
                'origine' => self::ORIGINE,
                'reference_externe' => $refExterne,
                'information_tiers_version' => $version,
                'recu_le' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $statut;
    }

    /** Colonne `reference_externe` ≤ 200 : `apporteur:déclaration`, la déclaration étant condensée (SHA-256) si l'ensemble est trop long. */
    private function referenceExterne(string $apporteur, string $declaration): string
    {
        $ref = $apporteur . ':' . $declaration;

        return strlen($ref) <= 200 ? $ref : $apporteur . ':' . hash('sha256', $declaration);
    }

    /** Opposition (univers business) sur l'adresse OU le téléphone — même requête que `DossierClientIngest::estOppose`. */
    private function estOppose(?string $email, ?string $telephone): bool
    {
        $email = $email !== null && trim($email) !== '' ? $email : null;
        $variantes = $telephone !== null ? ListeSuppression::variantesTelephone($telephone) : [];
        if ($email === null && $variantes === []) {
            return false;
        }

        return DB::table('opt_out')->where('scope', 'business')->where(function ($q) use ($email, $variantes): void {
            if ($email !== null) {
                $q->orWhere('email_hash', ListeSuppression::empreinte($email));
            }
            if ($variantes !== []) {
                $q->orWhereRaw("regexp_replace(phone, '[^0-9]', '', 'g') IN (" . implode(', ', array_fill(0, count($variantes), '?')) . ')', $variantes);
            }
        })->exists();
    }
}
