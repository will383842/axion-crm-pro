<?php

namespace App\Crm\Ingest;

use App\Crm\Opposition\GardeCoordonnees;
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
 *    Une personne opposée (univers business), ou dont l'organisation est opposée par son SIREN, n'est ni créée ni modifiée.
 *  - Aucun e-mail envoyé, aucune commission calculée (garde V2-19), rien n'est supprimé.
 */
final class DeclarationApporteurIngest
{
    public const ORIGINE = 'apporteur';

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

        $fiche = null;
        if ($siret !== null) {
            $fiche = DB::table('companies')->where('workspace_id', $workspaceId)->where('siret', $siret)->lockForUpdate()->first();
        }
        $fiche ??= DB::table('companies')->where('workspace_id', $workspaceId)->where('siren', $siren)->lockForUpdate()->first();

        if ($fiche instanceof stdClass && $fiche->deleted_at !== null) {
            return 'fiche_a_la_corbeille';
        }

        // Organisation opposée par son SIREN : la déclaration est gardée, sans téléphone (fiche créée ou connue) ni personne.
        // Numéro de l'entreprise opposé : lui seul est retiré. Oppositions illisibles : 500 non mémorisé, l'émetteur renverra.
        $permis = GardeCoordonnees::filtrer($workspaceId, [], array_filter([(string) ($e['phone'] ?? '')]), $siren, null, $fiche === null ? null : (int) $fiche->id);
        $opposee = $permis['opposee'];
        if ($permis['numeros'] === []) {
            unset($e['phone']);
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

        return $statut . ':' . $this->contact($workspaceId, $id, $d, $quand, $opposee);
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
    private function contact(string $workspaceId, int $companyId, array $d, DateTimeImmutable $quand, bool $organisationOpposee): string
    {
        $c = $d['contact'] ?? null;
        if (! is_array($c)) {
            return 'sans_contact';
        }
        if ($organisationOpposee) {
            return 'contact_oppose';
        }
        $ref = (string) $d['declaration_ref'];
        $refExterne = self::referenceExterne((string) $d['apporteur_ref'], $ref);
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
    public static function referenceExterne(string $apporteur, string $declaration): string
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
