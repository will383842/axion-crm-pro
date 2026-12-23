<?php

namespace App\Crm\Ingest;

use App\Crm\Doublons\Rapprochement;
use App\Crm\FichesProtegees;
use App\Crm\Opposition\StatutOpposition;
use App\Support\ListeSuppression;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * MC-03 — réception d'un contact transmis par un apporteur (`reseau_enrichissement_contact`, plan 14 §3-4).
 * Cette classe MET EN FILE (`reseau_enrichissements`) ; elle ne crée ni ne modifie aucune fiche (décision humaine : MC-04).
 *
 * Ordre : rejeu (`event_id`) → OPPOSITION vérifiée avant toute écriture (statut `opposee`, charge vidée, rien de
 * nominatif gardé ; définitif, déclencheur MC-01m) → plafond par apporteur → rapprochement (`RapprochementApporteur`)
 * → ordre des transmissions d'un même interlocuteur (la plus ancienne devient `remplacee`).
 * Le compteur de plafond est un compteur de cache 24 h, clé = empreinte de la référence : aucune trace, aucun journal.
 * Limites assumées du plafond : il est incrémenté DANS la transaction de l'exécuteur d'idempotence (si elle est annulée,
 * l'unité reste consommée) et le test-puis-incrément n'est pas atomique (une rafale peut dépasser un peu le plafond).
 */
final class ReseauEnrichissementIngest
{
    private const FENETRE_PLAFOND = 86400;

    private const LIMITE_CANDIDATS = 30;

    /**
     * La réception est-elle ouverte ? Drapeau ouvert ET colonne `charge` classée « couverte » (export et effacement par adresse) :
     * un drapeau posé par erreur ne suffit jamais. Toute autre valeur ferme.
     */
    public static function ouverte(): bool
    {
        return config('crm.ingest.reseau_enrichissements_enabled') === true
            && config('crm.ingest.reseau_enrichissements_charge_classement') === 'couverte';
    }

    public function dejaRecu(string $espace, string $eventId): bool
    {
        return DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('event_id', $eventId)->exists();
    }

    public function plafondAtteint(string $apporteurRef): bool
    {
        return (int) Cache::get(self::cle($apporteurRef), 0) >= (int) config('crm.ingest.reseau_enrichissements_plafond', 100);
    }

    /**
     * Opposition sur l'adresse, le SIREN OU le téléphone. Adresse et SIREN : `StatutOpposition::pourLignes` (SEULE source :
     * STOP, `opt_out` business/lettre (et portées ajoutées là), demandes art. 21, `email_suppressions`, registre d'opposition
     * (adresse, domaine, SIREN), `personnes.opposition_at`). Téléphone : `StatutOpposition` ne lit aucun numéro, d'où la
     * seule lecture gardée ici (`opt_out.phone`, portée business, toutes écritures du numéro). À appeler dans le contexte
     * de l'espace (`WorkspaceContext::run`) : le registre et les STOP sont sous RLS.
     */
    public function estOppose(string $espace, ?string $email, ?string $telephone, ?string $siren = null): bool
    {
        $email = $email !== null && trim($email) !== '' ? $email : null;
        $siren = $siren !== null && trim($siren) !== '' ? $siren : null;
        if (($email !== null || $siren !== null)
            && (new StatutOpposition)->pourLignes($espace, [0 => ['email' => $email, 'siren' => $siren]])[0]['opposee']) {
            return true;
        }
        $variantes = $telephone !== null ? ListeSuppression::variantesTelephone($telephone) : [];
        if ($variantes === []) {
            return false;
        }

        return DB::table('opt_out')->where('scope', 'business')
            ->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') IN (" . implode(', ', array_fill(0, count($variantes), '?')) . ')', $variantes)
            ->exists();
    }

    /**
     * SIREN de l'entreprise transmise : le SIREN, sinon les 9 premiers chiffres du SIRET.
     *
     * @param  array<string, mixed>  $entreprise
     */
    public static function siren(array $entreprise): ?string
    {
        $siren = is_string($entreprise['siren'] ?? null) ? $entreprise['siren'] : '';
        if ($siren === '' && is_string($entreprise['siret'] ?? null)) {
            $siren = substr($entreprise['siret'], 0, 9);
        }

        return $siren !== '' ? $siren : null;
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
        $r = RapprochementApporteur::evaluer($this->entrante($d), $trouve['fiches'], $trouve['contacts'], false, $trouve['partages']);
        // Opposition : la transmission, puis SEULEMENT les contacts rapprochés de CETTE personne (candidats contact, même
        // e-mail, même nom). Les autres contacts de l'entreprise (collègues) ne comptent jamais : leur opposition ne vaut que pour eux.
        // Le SIREN transmis compte aussi (registre d'opposition « organisation » : l'entreprise refuse toute prospection).
        $opposee = $this->estOppose($espace, $personne['email'] ?? null, $personne['telephone'] ?? null, self::siren($d['entreprise']));
        foreach ($this->contactsDeLaPersonne($trouve['contacts_fiches'], $r['contacts'], $personne) as $c) {
            $opposee = $opposee || $this->estOppose($espace, $c->email, $c->phone);
        }
        $base = ['workspace_id' => $espace, 'event_id' => $d['event_id'], 'subject_ref' => $d['subject_ref'], 'apporteur_ref' => $d['apporteur_ref'],
            'type' => $type, 'information_tiers_version' => $d['information_art14']['version'], 'recu_le' => now(), 'created_at' => now(), 'updated_at' => now()];

        if ($opposee) {
            // Rien de nominatif n'est gardé : charge et candidats vides.
            $this->inserer($base + ['charge' => '{}', 'candidats' => '[]', 'action_proposee' => 'a_arbitrer', 'statut' => 'opposee']);

            return 'opposee';
        }

        $charge = array_diff_key($d, array_flip(['event_id', 'event_type', 'schema_version', 'subject_ref', 'apporteur_ref', 'attestation_art13', 'information_art14']));
        $candidats = array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['entite', 'id', 'motif', 'score', 'a_la_corbeille'])), $r['candidats']);
        $candidats = array_merge($candidats, array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['entite', 'id', 'motif', 'score', 'a_la_corbeille'])), $r['contacts']));

        // Ordre : une transmission plus récente du même interlocuteur remplace l'ancienne encore en attente ; arrivée en retard, elle est gardée remplacee.
        $statut = $r['statut'];
        $enRetard = $this->existeUnePlusRecente($espace, (string) $d['carnet_ref'], (int) $d['sequence']);
        if ($enRetard) {
            $statut = 'remplacee';
        }
        if (! $this->inserer($base + ['charge' => json_encode($charge, JSON_THROW_ON_ERROR), 'candidats' => json_encode($candidats, JSON_THROW_ON_ERROR),
            'action_proposee' => $r['action_proposee'] ?? 'a_arbitrer', 'statut' => $statut])) {
            return 'noop_idempotent'; // insertion ignorée (rejeu concurrent) : rien n'a été remplacé
        }
        if (! $enRetard) {
            $this->remplacerLesAnciennes($espace, (string) $d['carnet_ref'], (int) $d['sequence']);
        }
        Cache::add(self::cle((string) $d['apporteur_ref']), 0, self::FENETRE_PLAFOND);
        Cache::increment(self::cle((string) $d['apporteur_ref']));

        return 'queued';
    }

    /**
     * Contacts des fiches retrouvées qui sont la personne transmise : candidats contact du rapprochement, même e-mail,
     * ou même nom normalisé. Un collègue (autre nom, autre e-mail) n'en fait jamais partie.
     *
     * @param  list<stdClass>  $contactsFiches
     * @param  list<array<string, mixed>>  $candidatsContact
     * @param  ?array<string, mixed>  $personne
     * @return list<stdClass>
     */
    private function contactsDeLaPersonne(array $contactsFiches, array $candidatsContact, ?array $personne): array
    {
        if ($personne === null) {
            return [];
        }
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $candidatsContact);
        $email = mb_strtolower(trim((string) ($personne['email'] ?? '')));
        $nom = RapprochementApporteur::normaliserNom(trim((string) ($personne['prenom'] ?? '') . ' ' . (string) ($personne['nom'] ?? '')));

        return array_values(array_filter($contactsFiches, static fn (stdClass $c): bool => in_array((int) $c->id, $ids, true)
            || ($email !== '' && mb_strtolower(trim((string) $c->email)) === $email)
            || ($nom !== '' && RapprochementApporteur::normaliserNom(trim((string) $c->first_name . ' ' . (string) $c->last_name)) === $nom)));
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

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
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
     * @return array{fiches: list<array<string, mixed>>, contacts: list<array<string, mixed>>, contacts_fiches: list<stdClass>, partages: list<string>}
     */
    private function rapprocher(string $espace, array $e, ?array $p): array
    {
        $domaine = Rapprochement::domaineSite($e['site_web'] ?? null);
        $partages = $domaine === null ? [] : DB::table('adresses_partagees')->where('workspace_id', $espace)->where('domaine', $domaine)->pluck('domaine')->map(static fn ($x): string => (string) $x)->all();
        // Corbeille comprise, volontairement : une fiche supprimée est signalée (`a_la_corbeille`), jamais recréée en double.
        $lignes = DB::table('companies')->select(['*', 'deleted_at'])->where('workspace_id', $espace)->where(function ($q) use ($e, $domaine): void {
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
        $fiches = $lignes->map(static fn (stdClass $c): array => ['entite' => 'entreprise', 'id' => (int) $c->id, 'siren' => $c->siren, 'siret' => $c->siret, 'nom' => $c->denomination,
            'code_postal' => $c->postcode, 'ville' => $c->city, 'site_web' => $c->website, 'telephone' => $c->phone, 'a_la_corbeille' => $c->deleted_at !== null,
            'protegee' => FichesProtegees::estProtegee((int) $c->id)])->all();

        $contacts = new Collection;
        if ($p !== null) {
            $contacts = DB::table('contacts')->select(['*', 'deleted_at'])->where('workspace_id', $espace)->where(function ($q) use ($p, $lignes): void {
                $q->whereIn('company_id', $lignes->pluck('id')->all());
                if (! empty($p['email'])) {
                    $q->orWhere('email', mb_strtolower(trim($p['email'])));
                }
            })->limit(self::LIMITE_CANDIDATS * 3)->get();
        }
        $vus = $contacts->map(static fn (stdClass $c): array => ['id' => (int) $c->id, 'entreprise_id' => $c->company_id === null ? null : (int) $c->company_id, 'prenom' => $c->first_name,
            'nom' => $c->last_name, 'email' => $c->email, 'telephone' => $c->phone, 'a_la_corbeille' => $c->deleted_at !== null])->all();

        return ['fiches' => array_values($fiches), 'contacts' => array_values($vus), 'contacts_fiches' => array_values($contacts->all()), 'partages' => array_values($partages)];
    }

    private static function cle(string $apporteurRef): string
    {
        return 'reseau_enrichissements:plafond:' . hash('sha256', $apporteurRef);
    }
}
