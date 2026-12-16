<?php

namespace App\Crm\Ingest;

use App\Crm\Doublons\Rapprochement;
use App\Crm\FichesProtegees;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * MC-03 — réception d'un contact transmis par un apporteur (`reseau_enrichissement_contact`, plan 14 §3-4).
 * Cette classe MET EN FILE (`reseau_enrichissements`) ; elle ne crée ni ne modifie aucune fiche (décision humaine : MC-04).
 *
 * Ordre : rejeu (`event_id`) → OPPOSITION vérifiée avant toute écriture (statut `opposee`, charge vidée, rien de
 * nominatif gardé ; définitif, déclencheur MC-01m) → plafond par apporteur → rapprochement (`RapprochementApporteur`)
 * → ordre des transmissions d'un même interlocuteur (la plus ancienne devient `remplacee`).
 * Le compteur de plafond est un compteur de cache 24 h, clé = empreinte de la référence : aucune trace, aucun journal.
 */
final class ReseauEnrichissementIngest
{
    private const FENETRE_PLAFOND = 86400;

    private const LIMITE_CANDIDATS = 30;

    public function dejaRecu(string $espace, string $eventId): bool
    {
        return DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('event_id', $eventId)->exists();
    }

    public function plafondAtteint(string $apporteurRef): bool
    {
        return (int) Cache::get(self::cle($apporteurRef), 0) >= (int) config('crm.ingest.reseau_enrichissements_plafond', 100);
    }

    /** Opposition (univers business) sur l'adresse OU le téléphone : celles de la transmission, puis celles des fiches retrouvées. */
    public function estOppose(?string $email, ?string $telephone): bool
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

    /**
     * @param  array<string, mixed>  $d  corps validé par le contrôleur
     * @return string queued|noop_idempotent|opposee
     */
    public function recevoir(string $espace, array $d): string
    {
        if ($this->dejaRecu($espace, (string) $d['event_id'])) {
            return 'noop_idempotent';
        }
        $personne = is_array($d['personne'] ?? null) ? $d['personne'] : null;
        $type = $d['entreprise']['est_media'] ? 'media' : ($personne !== null ? 'entreprise_interlocuteur' : 'entreprise');

        $trouve = $this->rapprocher($espace, $d['entreprise'], $personne);
        $opposee = $this->estOppose($personne['email'] ?? null, $personne['telephone'] ?? null);
        foreach ($trouve['contacts_fiches'] as $c) {
            $opposee = $opposee || $this->estOppose($c->email, $c->phone);
        }
        $base = ['workspace_id' => $espace, 'event_id' => $d['event_id'], 'subject_ref' => $d['subject_ref'], 'apporteur_ref' => $d['apporteur_ref'],
            'type' => $type, 'information_tiers_version' => $d['information_art14']['version'], 'recu_le' => now(), 'created_at' => now(), 'updated_at' => now()];

        if ($opposee) {
            // Rien de nominatif n'est gardé : charge et candidats vides.
            $this->inserer($base + ['charge' => '{}', 'candidats' => '[]', 'action_proposee' => 'a_arbitrer', 'statut' => 'opposee']);

            return 'opposee';
        }

        $r = RapprochementApporteur::evaluer($this->entrante($d), $trouve['fiches'], $trouve['contacts'], false, $trouve['partages']);
        $charge = array_diff_key($d, array_flip(['event_id', 'event_type', 'schema_version', 'subject_ref', 'apporteur_ref', 'attestation_art13', 'information_art14']));
        $candidats = array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['entite', 'id', 'motif', 'score', 'a_la_corbeille'])), $r['candidats']);
        $candidats = array_merge($candidats, array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['entite', 'id', 'motif', 'score', 'a_la_corbeille'])), $r['contacts']));

        // Ordre : une transmission plus récente du même interlocuteur remplace l'ancienne encore en attente ; arrivée en retard, elle est gardée remplacee.
        $statut = $r['statut'];
        if ($this->existeUnePlusRecente($espace, (string) $d['carnet_ref'], (int) $d['sequence'])) {
            $statut = 'remplacee';
        } else {
            $this->remplacerLesAnciennes($espace, (string) $d['carnet_ref'], (int) $d['sequence']);
        }
        if (! $this->inserer($base + ['charge' => json_encode($charge, JSON_THROW_ON_ERROR), 'candidats' => json_encode($candidats, JSON_THROW_ON_ERROR),
            'action_proposee' => $r['action_proposee'] ?? 'a_arbitrer', 'statut' => $statut])) {
            return 'noop_idempotent';
        }
        Cache::add(self::cle((string) $d['apporteur_ref']), 0, self::FENETRE_PLAFOND);
        Cache::increment(self::cle((string) $d['apporteur_ref']));

        return 'queued';
    }

    /** @param array<string, mixed> $ligne */
    private function inserer(array $ligne): bool
    {
        return DB::table('reseau_enrichissements')->insertOrIgnore($ligne) === 1;
    }

    private function existeUnePlusRecente(string $espace, string $carnetRef, int $sequence): bool
    {
        return DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereIn('statut', ['a_valider', 'a_arbitrer', 'validee'])
            ->whereRaw("charge->>'carnet_ref' = ?", [$carnetRef])->whereRaw("(charge->>'sequence')::bigint > ?", [$sequence])->exists();
    }

    private function remplacerLesAnciennes(string $espace, string $carnetRef, int $sequence): void
    {
        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereIn('statut', ['a_valider', 'a_arbitrer'])
            ->whereRaw("charge->>'carnet_ref' = ?", [$carnetRef])->whereRaw("(charge->>'sequence')::bigint < ?", [$sequence])
            ->update(['statut' => 'remplacee', 'updated_at' => now()]);
    }

    /** @param array<string, mixed> $d */
    private function entrante(array $d): array
    {
        $e = $d['entreprise'];
        $p = is_array($d['personne'] ?? null) ? $d['personne'] : null;

        return ['siren' => $e['siren'] ?? null, 'siret' => $e['siret'] ?? null, 'denomination' => $e['denomination'], 'code_postal' => $e['code_postal'] ?? null,
            'ville' => $e['ville'] ?? null, 'site_web' => $e['site_web'] ?? null, 'est_media' => (bool) $e['est_media'],
            'personne' => $p === null ? null : ['prenom' => $p['prenom'] ?? null, 'nom' => $p['nom'], 'email' => $p['email'] ?? null, 'telephone' => $p['telephone'] ?? null]];
    }

    /**
     * Fiches proches, bornées (LIMIT) : SIRET/SIREN, nom proche + même code postal ou ville, domaine du site.
     *
     * @param  array<string, mixed>  $e
     * @param  ?array<string, mixed>  $p
     * @return array{fiches: list<array<string, mixed>>, contacts: list<array<string, mixed>>, contacts_fiches: list<object>, partages: list<string>}
     */
    private function rapprocher(string $espace, array $e, ?array $p): array
    {
        $domaine = Rapprochement::domaineSite($e['site_web'] ?? null);
        $partages = $domaine === null ? [] : DB::table('adresses_partagees')->where('workspace_id', $espace)->where('domaine', $domaine)->pluck('domaine')->all();
        $lignes = DB::table('companies')->where('workspace_id', $espace)->where(function ($q) use ($e, $domaine): void {
            if (! empty($e['siret'])) {
                $q->orWhere('siret', $e['siret']);
            }
            if (! empty($e['siren'])) {
                $q->orWhere('siren', $e['siren'])->orWhere('siret', 'like', $e['siren'] . '%');
            }
            if ($domaine !== null) {
                $q->orWhere('website', 'ilike', '%' . addcslashes($domaine, '%_\\') . '%');
            }
            $q->orWhereRaw('(denomination_normalized % normalize_name(?) AND (postcode = ? OR lower(city) = lower(?)))', [$e['denomination'], (string) ($e['code_postal'] ?? ''), (string) ($e['ville'] ?? '')]);
        })->limit(self::LIMITE_CANDIDATS)->get();
        $fiches = $lignes->map(static fn (object $c): array => ['entite' => 'entreprise', 'id' => (int) $c->id, 'siren' => $c->siren, 'siret' => $c->siret, 'nom' => $c->denomination,
            'code_postal' => $c->postcode, 'ville' => $c->city, 'site_web' => $c->website, 'telephone' => $c->phone, 'a_la_corbeille' => $c->deleted_at !== null,
            'protegee' => FichesProtegees::estProtegee((int) $c->id)])->all();

        $contacts = collect();
        if ($p !== null) {
            $contacts = DB::table('contacts')->where('workspace_id', $espace)->where(function ($q) use ($p, $lignes): void {
                $q->whereIn('company_id', $lignes->pluck('id')->all());
                if (! empty($p['email'])) {
                    $q->orWhere('email', mb_strtolower(trim($p['email'])));
                }
            })->limit(self::LIMITE_CANDIDATS * 3)->get();
        }
        $vus = $contacts->map(static fn (object $c): array => ['id' => (int) $c->id, 'entreprise_id' => $c->company_id === null ? null : (int) $c->company_id, 'prenom' => $c->first_name,
            'nom' => $c->last_name, 'email' => $c->email, 'telephone' => $c->phone, 'a_la_corbeille' => $c->deleted_at !== null])->all();

        return ['fiches' => $fiches, 'contacts' => $vus, 'contacts_fiches' => $contacts->all(), 'partages' => $partages];
    }

    private static function cle(string $apporteurRef): string
    {
        return 'reseau_enrichissements:plafond:' . hash('sha256', $apporteurRef);
    }
}
