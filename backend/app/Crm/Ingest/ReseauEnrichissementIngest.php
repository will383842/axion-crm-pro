<?php

namespace App\Crm\Ingest;

use App\Crm\Doublons\Rapprochement;
use App\Crm\FichesProtegees;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Opposition\PersonneDuRefus;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Outbound\TransmissionsDeLaPersonne;
use App\Crm\Rgpd\CauseEffacement;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Support\ListeSuppression;
use Illuminate\Database\Query\Builder;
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
 * Un carnet = un interlocuteur : son OPPOSITION ferme TOUT le carnet, dans les deux ordres d'arrivée (un effacement n'écarte qu'elle : `effacementDuCarnet()`). Les transmissions encore en
 * file sont écartées avec elle, et toute transmission qui arrive ensuite est opposée, même sous une autre adresse.
 * Le compteur de plafond est un compteur de cache 24 h, clé = empreinte de la référence : aucune trace, aucun journal.
 * Limites assumées du plafond : il est incrémenté DANS la transaction de l'exécuteur d'idempotence (si elle est annulée,
 * l'unité reste consommée) et le test-puis-incrément n'est pas atomique (une rafale peut dépasser un peu le plafond).
 */
final class ReseauEnrichissementIngest
{
    private const FENETRE_PLAFOND = 86400;

    private const LIMITE_CANDIDATS = 30;

    /**
     * La réception est-elle ouverte ? Drapeau ouvert ET colonne `charge` ET journal `reseau_enrichissements_journal` (e-mail et téléphone
     * en texte) classés « couverte » (export et effacement par adresse) : un drapeau posé par erreur ne suffit jamais. Toute autre
     * valeur ferme.
     */
    public static function ouverte(): bool
    {
        return config('crm.ingest.reseau_enrichissements_enabled') === true
            && config('crm.ingest.reseau_enrichissements_charge_classement') === 'couverte'
            && config('crm.ingest.reseau_enrichissements_journal_classement') === 'couverte';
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
     *
     * Un rebond ou une syntaxe invalide ferme l'ADRESSE, pas la personne : ce n'est pas une opposition ici (la transmission n'est ni écartée ni
     * vidée). L'adresse, elle, n'est écrite sur aucune fiche ({@see AppliquerEnrichissement}).
     */
    public function estOppose(string $espace, ?string $email, ?string $telephone, ?string $siren = null): bool
    {
        $email = $email !== null && trim($email) !== '' ? $email : null;
        $siren = $siren !== null && trim($siren) !== '' ? $siren : null;
        if (($email !== null || $siren !== null)
            && (new StatutOpposition)->pourLignes($espace, [0 => ['email' => $email, 'siren' => $siren]], sansRebondsDurs: true)[0]['opposee']) {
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
        return DB::transaction(function () use ($espace, $d): string {
            self::verrouiller($espace);

            return $this->mettreEnFile($espace, $d);
        });
    }

    /**
     * Une réception ou une décision à la fois par espace, jusqu'à la fin de la transaction : sinon une transmission et l'opposition
     * du même carnet, arrivées ensemble, ne se verraient pas l'une l'autre.
     */
    public static function verrouiller(string $espace): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['reseau_enrichissements:' . $espace]);
    }

    /** Ce carnet a-t-il été fermé par une opposition ? */
    public function carnetOppose(string $espace, string $carnetRef): bool
    {
        return DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('statut', 'opposee')->where('lot_id', self::empreinteCarnet($carnetRef))->exists();
    }

    /** Ferme le carnet : ses transmissions encore validables (ou remplacées) sont opposées et vidées. Une transmission décidée ne bouge pas. */
    public function ecarterCarnet(string $espace, string $carnetRef): void
    {
        DB::table('reseau_enrichissements')->where('workspace_id', $espace)->whereIn('statut', ['a_valider', 'a_arbitrer', 'remplacee'])
            ->whereRaw("charge->>'carnet_ref' = ?", [$carnetRef])
            ->update(['statut' => 'opposee', 'charge' => '{}', 'candidats' => '[]', 'lot_id' => self::empreinteCarnet($carnetRef), 'updated_at' => now()]);
    }

    /**
     * Marque d'un carnet fermé, rangée dans `lot_id` (toujours vide sinon sur une ligne opposée) : c'est ce qui reste quand la charge
     * est vidée. Empreinte à sens unique d'une référence opaque, rien de nominatif. UUID version 8 : jamais confondue avec un lot
     * de décision (version 4), et aucun journal ne la porte.
     */
    public static function empreinteCarnet(string $carnetRef): string
    {
        $h = hash('sha256', 'reseau_enrichissements:carnet:' . $carnetRef);

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-8' . substr($h, 12, 3) . '-8' . substr($h, 15, 3) . '-' . substr($h, 18, 12);
    }

    /**
     * Quelqu'un a-t-il demandé son effacement dans ce carnet ? `elle` : c'est cette personne, à son nom. `autre` : un effacement y est connu, sous un nom qui
     * n'est pas le sien, ou qu'on ne sait plus lire. Un effacement n'écarte qu'une personne : l'autre reste à la décision humaine, avec un signalement.
     *
     * Le nom se lit sur une ligne mise à l'écart, qui garde sa charge ; sur une ligne vide, il n'en reste qu'une empreinte à clé
     * ({@see TransmissionsDuDemandeur::traceDuNom()}).
     *
     * @param  list<array<string, mixed>>  $personne  sous ses versions
     * @param  int  $sauf  la ligne qu'on est en train de décider
     * @return 'elle'|'autre'|null
     */
    public function effacementDuCarnet(string $espace, string $carnetRef, array $personne, int $sauf = 0): ?string
    {
        if ($personne === []) {
            return null;
        }
        $charges = self::effacements($espace, [$carnetRef])->where('id', '!=', $sauf)->pluck('charge');
        foreach ($charges as $c) {
            if (TransmissionsDuDemandeur::estLeNomEfface(json_decode((string) $c, true, 512, JSON_THROW_ON_ERROR), $carnetRef, $personne)) {
                return 'elle';
            }
        }

        return $charges->isEmpty() ? null : 'autre';
    }

    /**
     * Parmi ces carnets, ceux où un effacement est connu : ce que l'écran signale. Une seule lecture.
     *
     * @param  list<string>  $carnets
     * @return list<string>
     */
    public static function carnetsAvecEffacement(string $espace, array $carnets): array
    {
        $parEmpreinte = array_combine(array_map(self::empreinteEffacement(...), $carnets), $carnets);

        return $carnets === [] ? [] : array_values(array_unique(self::effacements($espace, $carnets)->selectRaw("charge->>'carnet_ref' AS carnet, lot_id")->get()
            ->map(static fn (stdClass $l): string => $l->carnet ?? $parEmpreinte[(string) $l->lot_id])->all()));
    }

    /** @param  list<string>  $carnets */
    private static function effacements(string $espace, array $carnets): Builder
    {
        return DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where(static fn (Builder $q): Builder => $q->whereIn('lot_id', array_map(self::empreinteEffacement(...), $carnets))
            ->orWhere(static fn (Builder $w): Builder => $w->whereIn(DB::raw("charge->>'carnet_ref'"), $carnets)->whereRaw('jsonb_exists(charge, ?)', [TransmissionsDuDemandeur::MARQUE])));
    }

    /** Ce qui reste d'un carnet sur une ligne écartée par un effacement : elle se relie aux siennes, sans fermer le carnet aux autres. */
    public static function empreinteEffacement(string $carnetRef): string
    {
        return self::empreinteCarnet($carnetRef . '|effacement');
    }

    /** @param  array<string, mixed>  $d */
    private function mettreEnFile(string $espace, array $d): string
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
        // Le carnet aussi : la même personne, transmise sous une autre adresse, reste opposée.
        $carnet = (string) $d['carnet_ref'];
        $effacement = $this->effacementDuCarnet($espace, $carnet, $personne === null ? [] : [$personne]);
        $effacee = $effacement === 'elle';
        $opposee = $effacee || $this->carnetOppose($espace, $carnet)
            || $this->estOppose($espace, $personne['email'] ?? null, $personne['telephone'] ?? null, self::siren($d['entreprise']));
        $connues = $this->contactsDeLaPersonne($trouve['contacts_fiches'], $r['contacts'], $personne);
        foreach ($connues as $c) {
            $opposee = $opposee || $this->estOppose($espace, $c->email, $c->phone);
        }
        $base = ['workspace_id' => $espace, 'event_id' => $d['event_id'], 'subject_ref' => $d['subject_ref'], 'apporteur_ref' => $d['apporteur_ref'],
            'type' => $type, 'information_tiers_version' => $d['information_art14']['version'], 'recu_le' => now(), 'created_at' => now(), 'updated_at' => now()];

        if ($opposee) {
            // Rien de nominatif n'est gardé de ce qui arrive. Une opposition ferme et vide aussi le reste du carnet encore en file ; un effacement, jamais.
            $efface = ! $this->carnetOppose($espace, $carnet) && CauseEffacement::seule($espace, [self::siren($d['entreprise'])], [AppliquerEnrichissement::enPersonne($personne), ...$connues], $effacee);
            // Il en reste alors une empreinte à clé du nom : retransmise dans ce carnet sous une autre adresse, elle est reconnue.
            $trace = $efface && $personne !== null ? TransmissionsDuDemandeur::traceDuNom($carnet, $personne, $effacee || $this->estLaPersonneEffacee($espace, $personne, $connues)) : [];
            $trace = $efface ? $trace : TransmissionsDuDemandeur::avantDeVider($espace, $carnet, null, $connues, $personne);
            $this->inserer($base + ['charge' => json_encode((object) $trace, JSON_THROW_ON_ERROR), 'candidats' => '[]', 'action_proposee' => 'a_arbitrer', 'statut' => 'opposee', 'lot_id' => $efface ? self::empreinteEffacement($carnet) : self::empreinteCarnet($carnet)]);
            $efface || $this->ecarterCarnet($espace, $carnet);

            return 'opposee';
        }

        $charge = array_diff_key($d, array_flip(['event_id', 'event_type', 'schema_version', 'subject_ref', 'apporteur_ref', 'attestation_art13', 'information_art14']));
        $candidats = self::aGarder($r);

        // Ordre : une transmission plus récente du même interlocuteur remplace l'ancienne encore en attente ; arrivée en retard, elle est gardée remplacee.
        // Un effacement est connu dans ce carnet, sous un autre nom : jamais « à valider » sans regard, l'écran le signale.
        $statut = $effacement === 'autre' ? 'a_arbitrer' : $r['statut'];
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
     * La comparaison de la réception, refaite MAINTENANT pour une ligne en attente : une fiche créée depuis (souvent par la validation d'un autre contact de
     * la même entreprise) devient candidate. Lecture seule : l'écran la montre, la validation la refait sous son verrou, et l'empreinte tient les deux.
     *
     * Rien ne se retire : une fiche vue à la réception reste candidate. Rien ne se choisit seul : dès qu'une fiche nouvelle ne tient qu'à une ressemblance
     * (nom, numéro ou adresse partagés), ou s'ajoute à un doute, l'humain arbitre. Sans fiche nouvelle, la ligne est rendue telle quelle.
     *
     * `ressemblances` : parmi les personnes ajoutées, celles d'un AUTRE nom, trouvées par un numéro partagé ou un nom proche. L'écran les montre ; elles ne
     * sont la personne transmise que si l'humain les désigne.
     *
     * @param  stdClass  $ligne  id, type, statut, action_proposee, charge, candidats
     */
    public function recomparer(string $espace, stdClass $ligne): stdClass
    {
        $charge = json_decode((string) $ligne->charge, true, 512, JSON_THROW_ON_ERROR);
        $avant = json_decode((string) $ligne->candidats, true, 512, JSON_THROW_ON_ERROR);
        if (! in_array($ligne->statut, SituationEnrichissement::EN_ATTENTE, true) || $ligne->type === 'media' || ! is_array($charge['entreprise'] ?? null) || TransmissionsDuDemandeur::estEcartee($charge, 0)) {
            return $ligne;
        }
        $d = ['entreprise' => $charge['entreprise'] + ['denomination' => '', 'est_media' => false], 'personne' => is_array($charge['personne'] ?? null) ? $charge['personne'] + ['nom' => ''] : null];
        $trouve = $this->rapprocher($espace, $d['entreprise'], $d['personne']);
        $r = RapprochementApporteur::evaluer($this->entrante($d), $trouve['fiches'], $trouve['contacts'], false, $trouve['partages']);
        $cle = static fn (mixed $c): string => is_array($c) ? ($c['entite'] ?? '') . ':' . ($c['id'] ?? '') : '';
        $actuels = self::aGarder($r);
        $connus = array_map($cle, $avant);
        $nouveaux = array_values(array_filter($actuels, static fn (array $c): bool => ! in_array($cle($c), $connus, true)));
        if ($nouveaux === []) {
            return $ligne;
        }
        $nom = static fn (mixed $prenom, mixed $nom): string => RapprochementApporteur::normaliserNom(trim((string) $prenom . ' ' . (string) $nom));
        $transmise = $nom($d['personne']['prenom'] ?? null, $d['personne']['nom'] ?? null);
        // La même personne, sans doute possible : même adresse ET même nom. Une adresse partagée par deux noms n'en fait pas une seule personne.
        $elle = array_column(array_filter($trouve['contacts'], static fn (array $c): bool => $nom($c['prenom'], $c['nom']) === $transmise), 'id');
        $doute = $ligne->action_proposee === 'a_arbitrer' || array_diff($connus, array_map($cle, $actuels)) !== []
            || array_filter($nouveaux, static fn (array $c): bool => $c['entite'] === 'personne' && ($c['motif'] !== RapprochementApporteur::EMAIL_EXACT || ! in_array($c['id'], $elle, true))) !== [];
        // Effacée à sa demande, une personne au nom proche ne se montre plus : l'humain ne peut pas dire que c'est quelqu'un d'autre. Elle compte donc.
        $effacees = array_column(array_filter($trouve['contacts_fiches'], static fn (stdClass $c): bool => $c->deleted_at !== null && (json_decode((string) $c->metadata, true)['motif'] ?? null) === MiseAEcart::MOTIF_EFFACEMENT
            && RapprochementApporteur::similarite($transmise, $nom($c->first_name, $c->last_name)) >= RapprochementApporteur::SEUIL_PERSONNE), 'id');
        $ressemblances = array_column(array_filter($nouveaux, static fn (array $c): bool => $c['entite'] === 'personne' && ! in_array($c['id'], $elle, true)
            && ! in_array($c['id'], $effacees, true)
            && in_array($c['motif'], [RapprochementApporteur::MEME_TELEPHONE, RapprochementApporteur::NOM_PERSONNE_PROCHE], true)), 'id');
        $action = $doute ? 'a_arbitrer' : (string) $r['action_proposee'];

        return (object) (['candidats' => json_encode([...$avant, ...$nouveaux], JSON_THROW_ON_ERROR), 'ressemblances' => $ressemblances, 'action_proposee' => $action,
            'statut' => $action === 'a_arbitrer' ? 'a_arbitrer' : $ligne->statut] + (array) $ligne);
    }

    /**
     * Pour la LISTE : la comparaison refaite des seules lignes en attente dont l'entreprise (même SIREN) existe désormais sans être parmi leurs candidates.
     * Par l'index du SIREN seulement : une fiche connue par son seul SIRET apparaît à l'ouverture de la ligne.
     * Une lecture pour toute la page, puis une comparaison par ligne concernée. Rien n'est écrit : la ligne d'un autre carnet ne bouge jamais.
     *
     * @param  array<int, stdClass>  $lignes  id, type, statut, action_proposee, charge, candidats
     * @return array<int, stdClass>
     */
    public function recomparerLaPage(string $espace, array $lignes): array
    {
        $sirens = [];
        foreach ($lignes as $i => $l) {
            $e = in_array($l->statut, SituationEnrichissement::EN_ATTENTE, true) ? json_decode((string) $l->charge, true)['entreprise'] ?? null : null;
            $sirens[$i] = is_array($e) ? self::siren($e) : null;
        }
        $cherches = array_values(array_unique(array_filter($sirens)));
        $fiches = $cherches === [] ? [] : DB::table('companies')->where('workspace_id', $espace)->whereIn('siren', $cherches)->get(['id', 'siren', 'deleted_at'])->all();
        foreach ($lignes as $i => $l) {
            $connues = array_keys((AppliquerEnrichissement::candidats($l->candidats) ?? [])['entreprise'] ?? []);
            if ($sirens[$i] !== null && array_filter($fiches, static fn (stdClass $f): bool => $f->siren === $sirens[$i] && ! in_array((int) $f->id, $connues, true)) !== []) {
                $lignes[$i] = $this->recomparer($espace, $l);
            }
        }

        return $lignes;
    }

    /**
     * Ce que la file garde d'un rapprochement : les entreprises, puis les personnes.
     *
     * @param  array{candidats: list<array<string, mixed>>, contacts: list<array<string, mixed>>, ...}  $r
     * @return list<array<string, mixed>>
     */
    private static function aGarder(array $r): array
    {
        return array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['entite', 'id', 'motif', 'score', 'a_la_corbeille'])), [...$r['candidats'], ...$r['contacts']]);
    }

    /**
     * L'effacement qui la fait refuser est-il bien le sien ? Oui si l'une de ses fiches, à son nom, porte la marque ; ou si l'adresse effacée n'est connue
     * qu'à son nom. Un numéro, une adresse partagée, ou une adresse et une fiche sans aucun nom connu ne disent pas qui a demandé : c'est un doute,
     * jamais un refus de plus.
     *
     * @param  array<string, mixed>  $personne
     * @param  list<stdClass>  $connues
     */
    private function estLaPersonneEffacee(string $espace, array $personne, array $connues): bool
    {
        $elle = TransmissionsDuDemandeur::parNom($personne);
        $sienne = static fn (array $noms): bool => $noms !== [] && array_filter($noms, static fn (string $n): bool => $elle->autreNom($n)) === [];
        foreach ($connues as $c) {
            if ((json_decode((string) $c->metadata, true)['motif'] ?? null) === MiseAEcart::MOTIF_EFFACEMENT
                && $sienne(TransmissionsDuDemandeur::parNom(['prenom' => $c->first_name, 'nom' => $c->last_name])->noms())) {
                return true;
            }
        }
        $email = trim((string) ($personne['email'] ?? ''));
        if ($email === '' || ! CauseEffacement::seule($espace, [], [(object) ['id' => 0, 'email' => $email, 'phone' => null]])) {
            return false;
        }
        $qui = (new TransmissionsDeLaPersonne)->entiere(PersonneDuRefus::parAdresse($email, CleDePersonne::pour($email)), []);

        return ! $qui->ambigue() && $sienne($qui->noms());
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
        // Les identifiants exacts d'abord, puis le domaine, puis les noms proches ; la base borne et ordonne (`reseau_rapprocher_entreprises`, qui explique
        // pourquoi une fonction). Corbeille comprise, volontairement : une fiche supprimée est signalée (`a_la_corbeille`), jamais recréée en double.
        $ids = array_map(static fn (stdClass $l): int => (int) $l->id, array_values(DB::select(
            'SELECT t.id FROM public.reseau_rapprocher_entreprises(?::uuid, ?, ?, ?, ?, ?, ?, ?) AS t(id)',
            [$espace, $e['siren'] ?? null, $e['siret'] ?? null, $e['denomination'], (string) ($e['code_postal'] ?? ''), (string) ($e['ville'] ?? ''), (string) $domaine, self::LIMITE_CANDIDATS],
        )));
        $lignes = self::dansLOrdre($ids, DB::table('companies')->select(['*', 'deleted_at'])->selectRaw('(' . FichesProtegees::conditionSql('companies.id') . ') AS libre')->where('workspace_id', $espace)->whereIn('id', $ids)->get());
        $fiches = $lignes->map(static fn (stdClass $c): array => ['entite' => 'entreprise', 'id' => (int) $c->id, 'siren' => $c->siren, 'siret' => $c->siret, 'nom' => $c->denomination,
            'code_postal' => $c->postcode, 'ville' => $c->city, 'site_web' => $c->website, 'telephone' => $c->phone, 'a_la_corbeille' => $c->deleted_at !== null,
            'protegee' => ! $c->libre])->all();

        $contacts = new Collection;
        if ($p !== null) {
            // La même adresse d'abord, jamais coupée par la borne ; puis les contacts des entreprises retrouvées, la mieux placée d'abord.
            $exacts = empty($p['email']) ? [] : array_map(static fn (stdClass $l): int => (int) $l->id, array_values(DB::select('SELECT t.id FROM public.reseau_contacts_a_l_adresse(?::uuid, ?, ?) AS t(id)', [$espace, mb_strtolower(trim($p['email'])), self::LIMITE_CANDIDATS])));
            $contacts = self::dansLOrdre($exacts, DB::table('contacts')->select(['*', 'deleted_at'])->where('workspace_id', $espace)->whereIn('id', $exacts)->get())
                ->concat(DB::table('contacts')->select(['*', 'deleted_at'])->where('workspace_id', $espace)->whereIn('company_id', $ids)->whereNotIn('id', $exacts)
                    ->orderByRaw('array_position(?::bigint[], company_id), id', ['{' . implode(',', $ids) . '}'])->limit(self::LIMITE_CANDIDATS * 3)->get());
        }
        $vus = $contacts->map(static fn (stdClass $c): array => ['id' => (int) $c->id, 'entreprise_id' => $c->company_id === null ? null : (int) $c->company_id, 'prenom' => $c->first_name,
            'nom' => $c->last_name, 'email' => $c->email, 'telephone' => $c->phone, 'a_la_corbeille' => $c->deleted_at !== null])->all();

        return ['fiches' => array_values($fiches), 'contacts' => array_values($vus), 'contacts_fiches' => array_values($contacts->all()), 'partages' => array_values($partages)];
    }

    /**
     * @param  list<int>  $ids
     * @param  Collection<int, stdClass>  $lignes
     * @return Collection<int, stdClass>
     */
    private static function dansLOrdre(array $ids, Collection $lignes): Collection
    {
        $rangs = array_flip($ids);

        return $lignes->sortBy(static fn (stdClass $l): int => $rangs[(int) $l->id])->values();
    }

    private static function cle(string $apporteurRef): string
    {
        return 'reseau_enrichissements:plafond:' . hash('sha256', $apporteurRef);
    }
}
