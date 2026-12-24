<?php

/**
 * Raccord MC-04 / MC-05 / MC-06 — LE TABLEAU de deux transmissions d'un même carnet (une même personne). Données fictives.
 *
 *   ordre (T1 puis T2, l'inverse) x statut de T1 (à valider, validée, refusée, annulée, opposée, effacée)
 *     x version (reçue, T1 ou T2 corrigée à la main) x fiche de départ (numéro vide, numéro saisi à la main)
 *     x opposition (aucune, sur T1, sur la valeur corrigée, sur la fiche cible ; par l'adresse ou par le numéro)
 *     x geste sur T2 (créer, enrichir, rattacher, annuler le lot puis retransmettre)
 *   puis, T1 validée ou annulée, x ce qui fait DISPARAÎTRE une valeur de T1 : fiche protégée (rien n'est écrit), adresse retouchée à la main
 *     après coup, numéro remplacé par une acceptation ; x opposition sur l'ancien numéro, quand il était saisi à la main
 *
 * À chaque case : une personne opposée n'est ni recréée ni enrichie ; sans opposition, elle n'est jamais écartée, et un refus dit toujours
 * quelle fiche existe déjà ; jamais deux fiches vivantes d'elle dans une entreprise ; aucune saisie humaine perdue ; ni l'autre carnet ni
 * l'autre espace ne bougent. Les SEULES exceptions sont dans `raccordSansLien()`.
 */

use App\Crm\FichesProtegees;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\EcartTelephone;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RACCORD_ORDRES = ['T1 puis T2', 'T2 puis T1'];
const RACCORD_STATUTS = ['a_valider', 'validee', 'refusee', 'annulee', 'opposee', 'effacee'];
const RACCORD_VERSIONS = ['reçue', 'T1 corrigée', 'T2 corrigée'];
const RACCORD_OPPOSITIONS = ['aucune', 'T1, adresse', 'T1, numéro', 'valeur corrigée, adresse', 'valeur corrigée, numéro', 'fiche cible'];
const RACCORD_GESTES = ['créer', 'enrichir', 'rattacher', 'annuler le lot'];
const RACCORD_DISPARITIONS = ['fiche protégée', 'adresse retouchée', 'numéro remplacé'];
const RACCORD_CARNET = 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000d1';

/** Une case : deux transmissions, et ce qui les entoure. */
final class CaseRaccord
{
    public string $ws;

    public ?int $entreprise = null;

    public ?int $fiche = null;

    public ?string $lot = null;

    /** La coordonnée refusée, et la transmission d'où elle vient ; `null` : refus noté sur la fiche, ou aucun. */
    public ?string $refusee = null;

    public int $refuseeDe = 0;

    /** @var array<int, int> */
    public array $transmissions = [];

    public function __construct(public readonly User $par, public readonly string $version, public readonly string $geste, public readonly bool $numeroSaisi, public readonly string $disparition = '')
    {
        $this->ws = B::espace();
        if ($geste !== 'créer') {
            $this->entreprise = B::fiche($this->ws, ['siren' => self::siren(2), 'denomination' => 'Modele Industrie', 'postcode' => '13000', 'city' => 'Marseille']);
        }
        if (in_array($geste, ['enrichir', 'annuler le lot'], true)) {
            $this->fiche = B::contact($this->ws, (int) $this->entreprise, ['title' => 'Saisie à la main', 'phone' => $numeroSaisi ? '0699999999' : null,
                'field_origins' => json_encode(['title' => 'declared'] + ($numeroSaisi ? ['phone' => 'declared'] : []))]);
        }
        if ($disparition === 'fiche protégée' && $this->entreprise !== null) {
            B::dans($this->ws, function (): void {
                $tag = DB::table('tags')->insertGetId(['workspace_id' => $this->ws, 'slug' => FichesProtegees::TAG_FEDERATIONS, 'name' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('company_tag')->insert(['company_id' => $this->entreprise, 'tag_id' => $tag, 'workspace_id' => $this->ws]);
            });
        }
    }

    public static function siren(int $n): string
    {
        return [1 => '123456782', 2 => '732829320', 3 => '552100554'][$n];
    }

    /** @return array{email: string, telephone: string} 1 à 3 : reçues · 11, 12 : corrigées à la main */
    public static function coordonnees(int $n): array
    {
        return ['email' => "raccord{$n}@exemple.test", 'telephone' => '06000000' . str_pad((string) $n, 2, '0', STR_PAD_LEFT)];
    }

    /** Par la vraie réception. Même `sequence` : aucune ne remplace l'autre, l'humain les voit toutes les deux. */
    public function recevoir(int $n, ?string $ws = null, string $carnet = RACCORD_CARNET, ?array $personne = null): int
    {
        $id = (string) Str::uuid();
        $employeur = $n === 3 ? 3 : ($n === 1 && $this->geste === 'créer' ? 1 : 2);
        $personne ??= self::coordonnees($n) + ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => 'Fonction ' . $n];
        if ($n === 2 && $this->fiche !== null) {
            $personne['email'] = null; // sinon l'adresse déjà posée par T1 ferait toujours un conflit
        }
        $ws ??= $this->ws;
        B::dans($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, [
            'event_id' => $id, 'event_type' => 'reseau_enrichissement_contact', 'schema_version' => 1, 'occurred_at' => '2026-12-17T10:00:00Z', 'sequence' => 1768903200000,
            'subject_ref' => 'site:transmission:' . $id, 'carnet_ref' => $carnet, 'apporteur_ref' => B::APPORTEUR,
            'entreprise' => ['siren' => self::siren($employeur), 'siret' => null, 'denomination' => [1 => 'Exemple SAS', 2 => 'Modele Industrie', 3 => 'Fictive Conseil'][$employeur],
                'code_postal' => [1 => '75000', 2 => '13000', 3 => '59000'][$employeur], 'ville' => [1 => 'Paris', 2 => 'Marseille', 3 => 'Lille'][$employeur], 'site_web' => null, 'est_media' => false],
            'personne' => $personne, 'attestation_art13' => true, 'information_art14' => ['version' => 'information-article-14/v5'],
        ]));

        return (int) B::lire($ws, 'reseau_enrichissements', ['event_id' => $id])->id;
    }

    /** L'humain décide `$n` par le geste de la case ; rend le motif du refus, ou « aucun ». */
    public function decider(int $n): string
    {
        $choix = match ($n === 3 ? 'créer' : $this->geste) {
            'créer' => ['creer_nouvelle' => true],
            'rattacher' => ['entreprise_id' => $this->entreprise, 'creer_nouvelle' => true, 'sans_completer' => true],
            default => ['entreprise_id' => $this->entreprise, 'contact_id' => $this->fiche, 'mettre_a_jour' => true],
        };
        if ($this->version === "T{$n} corrigée") {
            $choix['valeurs'] = ['personne' => self::coordonnees(10 + $n) + ['nom' => 'Corrigé' . $n]];
        }
        if ($n === 1 && $this->disparition === 'numéro remplacé' && $this->numeroSaisi) {
            $choix['conflits_acceptes'] = ['personne' => ['phone']];
        }
        try {
            $this->lot = app(AppliquerEnrichissement::class)->appliquer($this->ws, $this->transmissions[$n], (string) $this->par->id, $choix);
        } catch (EnrichissementRefuse $e) {
            return $e->motif;
        }

        return 'aucun';
    }

    /** Mène T1 à son statut, par la vraie décision quand elle existe. Faux : T1 ne peut pas l'atteindre ici. */
    public function mener(string $statut): bool
    {
        $t1 = $this->transmissions[1];
        if (in_array($statut, ['validee', 'annulee', 'effacee'], true)) {
            if ($this->decider(1) !== 'aucun') {
                return false;
            }
            if ($this->disparition !== '' && ! $this->faireDisparaitre()) {
                return false;
            }
            if ($statut === 'annulee') {
                app(AnnulerLotEnrichissement::class)->annuler($this->ws, (string) $this->lot, $this->par);
            } elseif ($statut === 'effacee') {
                B::dans($this->ws, function () use ($t1): void {
                    DB::table('reseau_enrichissements')->where('id', $t1)->update(['statut' => 'effacee', 'charge' => '{}', 'candidats' => '[]']);
                    DB::select('SELECT reseau_enrichissements_journal_effacer(?, ?)', [now()->addHour(), $t1]);
                });
            }
        } elseif ($statut === 'refusee') {
            B::dans($this->ws, fn () => DB::table('reseau_enrichissements')->where('id', $t1)->update(['statut' => 'refusee', 'decidee_par' => $this->par->id, 'decidee_le' => now()]));
        } elseif ($statut === 'opposee') {
            B::dans($this->ws, fn () => app(ReseauEnrichissementIngest::class)->ecarterCarnet($this->ws, RACCORD_CARNET));
        }

        return true;
    }

    /** Une valeur de T1 quitte la fiche, ou n'y est jamais entrée. Faux : cette disparition n'existe pas dans cette case. */
    private function faireDisparaitre(): bool
    {
        $cible = (int) B::lire($this->ws, 'reseau_enrichissements', ['id' => $this->transmissions[1]])->cible_contact_id;
        if ($this->disparition === 'fiche protégée') {
            return $this->entreprise !== null;
        }
        if ($this->disparition === 'adresse retouchée') {
            $retouche = ['email' => 'retouche@exemple.test', 'person_key' => CleDePersonne::pour('retouche@exemple.test'), 'field_origins' => '{"email":"declared","title":"declared"}'];

            return B::dans($this->ws, fn (): int => DB::table('contacts')->where('id', $cible)->update($retouche)) === 1;
        }
        if ($this->numeroSaisi) {
            return true; // T1 vient de remplacer le numéro saisi à la main, que l'humain a accepté de changer
        }
        // Une autre transmission du carnet apporte un autre numéro, et l'humain l'accepte à la place de celui de T1.
        $lot = $this->lot;
        $t4 = $this->recevoir(4, null, RACCORD_CARNET, ['email' => null] + self::coordonnees(4) + ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => null]);
        $entreprise = (int) B::lire($this->ws, 'contacts', ['id' => $cible])->company_id;
        B::dans($this->ws, fn () => DB::table('reseau_enrichissements')->where('id', $t4)->update(['candidats' => B::candidats($entreprise, $cible)]));
        app(AppliquerEnrichissement::class)->appliquer($this->ws, $t4, (string) $this->par->id, ['entreprise_id' => $entreprise, 'contact_id' => $cible, 'sans_completer' => true, 'conflits_acceptes' => ['personne' => ['phone']]]);
        $this->lot = $lot;

        return B::lire($this->ws, 'contacts', ['id' => $cible])->phone === self::coordonnees(4)['telephone'];
    }

    /** La personne refuse, par une seule voie. Faux : cette voie n'existe pas dans cette case. */
    public function opposer(string $opposition): bool
    {
        if ($opposition === 'fiche cible') {
            $cible = $this->fiche ?? B::dans($this->ws, fn () => DB::table('reseau_enrichissements')->where('id', $this->transmissions[1])->value('cible_contact_id'))
                ?? ($this->geste === 'rattacher' ? B::contact($this->ws, (int) $this->entreprise) : null);

            return $cible !== null && B::dans($this->ws, fn (): bool => EcartTelephone::marquerFiche($this->ws, (int) $cible));
        }
        if ($opposition === 'ancien numéro') {
            DB::table('opt_out')->insert(['phone' => '0699999999', 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);

            return $this->disparition === 'numéro remplacé' && $this->numeroSaisi;
        }
        if ($opposition !== 'aucune') {
            $corrigee = str_starts_with($opposition, 'valeur corrigée');
            if ($corrigee && $this->version === 'reçue') {
                return false;
            }
            $c = self::coordonnees($corrigee ? ($this->version === 'T1 corrigée' ? 11 : 12) : 1);
            $this->refusee = str_ends_with($opposition, 'adresse') ? $c['email'] : $c['telephone'];
            $this->refuseeDe = $corrigee && $this->version === 'T2 corrigée' ? 2 : 1;
            DB::table('opt_out')->insert((str_ends_with($opposition, 'adresse') ? ['email_hash' => hash('sha256', $c['email'])] : ['phone' => $c['telephone']]) + ['scope' => 'business', 'source' => 'test', 'reason' => 'test']);
        }

        return true;
    }

    /** @return list<stdClass> */
    public function personnes(): array
    {
        return B::dans($this->ws, fn (): array => array_values(DB::table('contacts')->where('workspace_id', $this->ws)->orderBy('id')->get(['*', 'deleted_at'])->all()));
    }

    /** Tout ce qu'un refus doit laisser intact. */
    public function fiches(): string
    {
        return B::dans($this->ws, fn (): string => (string) json_encode(array_map(
            fn (string $t): array => DB::table($t)->where('workspace_id', $this->ws)->orderBy('id')->get()->all(),
            ['companies', 'contacts', 'contacts_provenances_tiers', 'propositions_champs', 'reseau_enrichissements_journal'],
        )));
    }
}

/**
 * Une ligne EFFACÉE ne garde ni son carnet ni aucune valeur, au journal non plus. T1 ne compte alors que si T2 retrouve seule la fiche (même nom
 * dans l'entreprise, ou fiche candidate) ET si cette fiche porte encore la coordonnée refusée. Sinon, plus rien nulle part ne fait le lien.
 */
function raccordSansLien(CaseRaccord $c, string $statut): bool
{
    if ($statut !== 'effacee' || $c->refuseeDe === 2) {
        return false;
    }
    if ($c->fiche === null) {
        return $c->geste === 'créer' || $c->version === 'T1 corrigée';
    }

    return $c->refusee !== null && array_filter($c->personnes(), static fn (stdClass $p): bool => (int) $p->id === $c->fiche && in_array($c->refusee, [$p->email, $p->phone], true)) === [];
}

/** Deux fiches vivantes portant un nom de la personne, dans une même entreprise ? */
function raccordDoublon(CaseRaccord $c): bool
{
    $vivantes = array_filter($c->personnes(), static fn (stdClass $p): bool => $p->deleted_at === null && in_array($p->last_name, ['Exemple', 'Corrigé1', 'Corrigé2'], true));

    return count(array_unique(array_column($vivantes, 'company_id'))) !== count($vivantes);
}

/**
 * Joue une case ; rend ses fautes, ou `null` si elle n'existe pas.
 *
 * @return ?list<string>
 */
function raccordJouer(CaseRaccord $c, string $ordre, string $statut, string $opposition, bool $opposeeAvant): ?array
{
    $annuler = $c->geste === 'annuler le lot';
    if ($c->version === 'T1 corrigée' && ! in_array($statut, ['validee', 'annulee', 'effacee'], true)) {
        return null; // une correction n'existe qu'une fois validée
    }
    // Ce qui ne doit jamais bouger : un autre carnet du même espace, le même carnet dans un autre espace.
    $ailleurs = B::espace();
    $autre = ['prenom' => 'Paul', 'nom' => 'Tierce', 'fonction' => null, 'email' => 'tierce@exemple.test', 'telephone' => '0611111111'];
    $lignes = [[$c->ws, $c->recevoir(3, null, 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000d2', $autre)], [$ailleurs, $c->recevoir(1, $ailleurs)]];
    $temoins = static fn (): string => (string) json_encode(array_map(static fn (array $l): ?stdClass => B::lire($l[0], 'reseau_enrichissements', ['id' => $l[1]]), $lignes));
    $avantTemoins = $temoins();

    foreach ($ordre === 'T1 puis T2' ? [1, 2] : [2, 1] as $n) {
        $c->transmissions[$n] = $c->recevoir($n);
    }
    $depart = $c->fiche === null ? null : $c->personnes()[0];
    if ($annuler && $ordre === 'T2 puis T1' && $c->decider(2) !== 'aucun') {
        return null;
    }
    [$lot, $avantT1] = [$c->lot, $c->personnes()];
    if (! $c->mener($statut)) {
        return null;
    }
    if ($annuler && $ordre === 'T1 puis T2') {
        if ($c->decider(2) !== 'aucun') {
            return null; // opposée, ou en conflit : aucun lot à annuler
        }
        $lot = $c->lot;
    }
    if ($annuler && ! $opposeeAvant) {
        app(AnnulerLotEnrichissement::class)->annuler($c->ws, (string) $lot, $c->par);
    }
    if (! $c->opposer($opposition)) {
        return null;
    }
    if ($annuler && $opposeeAvant) {
        app(AnnulerLotEnrichissement::class)->annuler($c->ws, (string) $lot, $c->par);
    }
    $n = $annuler ? 3 : 2;
    if ($annuler) {
        $c->transmissions[3] = $c->recevoir(3);
    }

    [$avant, $personnes] = [$c->fiches(), $c->personnes()];
    $motif = $c->decider($n);
    $ligne = B::lire($c->ws, 'reseau_enrichissements', ['id' => $c->transmissions[$n]]);
    $opposee = $opposition !== 'aucune' || $statut === 'opposee';
    $fautes = [];
    $sansLien = raccordSansLien($c, $statut);
    if ($opposee && ! $sansLien) {
        if (! in_array($motif, [EnrichissementRefuse::OPPOSEE, EnrichissementRefuse::DEJA_DECIDEE], true) || [$ligne->statut, $ligne->charge, $ligne->candidats] !== ['opposee', '{}', '[]']) {
            $fautes[] = "opposée mais {$motif}";
        }
        if ($c->fiches() !== $avant) {
            $fautes[] = 'opposée mais écrite';
        }
    }
    if (! $opposee) {
        // Un refus n'est permis que si une fiche d'elle est déjà là où l'on écrirait, ou porte une autre adresse ; la ligne reste à décider.
        $deja = array_filter($personnes, static fn (stdClass $p): bool => (int) $p->company_id === $c->entreprise && ($c->geste !== 'enrichir' || $p->email !== null));
        if ($motif !== 'aucun' && ($motif !== EnrichissementRefuse::CONFLIT_IDENTIFIANT || $annuler || $deja === [] || $ligne->charge === '{}' || ! in_array($ligne->statut, ['a_valider', 'a_arbitrer'], true))) {
            $fautes[] = "sans opposition mais {$motif}";
        }
    }
    if (raccordDoublon($c) && ! $sansLien) {
        $fautes[] = 'deux fiches';
    }
    // Aucune valeur déjà là n'est remplacée, aucune fiche ne disparaît, la saisie humaine reste.
    $apres = array_column($c->personnes(), null, 'id');
    foreach ($personnes as $p) {
        foreach (['first_name', 'last_name', 'title', 'email', 'phone', 'deleted_at'] as $champ) {
            if ($p->{$champ} !== null && $apres[$p->id]->{$champ} !== $p->{$champ}) {
                $fautes[] = "{$champ} remplacé";
            }
        }
    }
    if ($depart !== null) {
        $f = $apres[$depart->id];
        if ($f->title !== $depart->title || ($c->numeroSaisi && $c->disparition !== 'numéro remplacé' && $f->phone !== $depart->phone) || $f->last_name !== $depart->last_name || $f->deleted_at !== null) {
            $fautes[] = 'saisie humaine perdue';
        }
    }
    if ($temoins() !== $avantTemoins) {
        $fautes[] = 'autre carnet ou autre espace touché';
    }

    return $fautes;
}

beforeEach(function (): void {
    B::ouvrir();
    $this->seed(PermissionsAndRolesSeeder::class);
});

foreach (RACCORD_GESTES as $geste) {
    foreach (RACCORD_STATUTS as $statut) {
        it("TABLEAU DU RACCORD, {$geste}, T1 {$statut} : opposée jamais recréée ni enrichie, sans opposition jamais écartée, jamais deux fiches", function (string $ordre) use ($geste, $statut): void {
            $par = B::compte(B::espace());
            $fautes = [];
            $cas = 0;
            foreach (RACCORD_VERSIONS as $version) {
                foreach (RACCORD_OPPOSITIONS as $opposition) {
                    foreach (in_array($geste, ['enrichir', 'annuler le lot'], true) ? [false, true] : [false] as $numeroSaisi) {
                        foreach ($geste === 'annuler le lot' && $opposition !== 'aucune' ? [true, false] : [true] as $avantAnnulation) {
                            $r = raccordJouer(new CaseRaccord($par, $version, $geste, $numeroSaisi), $ordre, $statut, $opposition, $avantAnnulation);
                            $cas += $r === null ? 0 : 1;
                            if (($r ?? []) !== []) {
                                $fautes[] = implode(' > ', [$version, $opposition, $numeroSaisi ? 'numéro saisi' : 'numéro vide', $avantAnnulation ? 'refus avant' : 'refus après', ...$r]);
                            }
                            DB::table('opt_out')->delete(); // liste globale : la case suivante repart de zéro
                        }
                    }
                }
            }
            // Une seule combinaison est impossible : T1 opposée d'abord ferme le carnet, T2 n'a alors aucun lot à annuler.
            expect($fautes)->toBe([])->and($cas > 0)->toBe([$geste, $statut, $ordre] !== ['annuler le lot', 'opposee', 'T1 puis T2']);
        })->with(RACCORD_ORDRES);
    }
}

foreach (RACCORD_GESTES as $geste) {
    foreach (RACCORD_DISPARITIONS as $disparition) {
        it("TABLEAU DU RACCORD, {$geste}, valeur de T1 disparue ({$disparition}) : un refus la retrouve toujours, sans refus rien n'est bloqué", function (string $statut, string $ordre) use ($geste, $disparition): void {
            $par = B::compte(B::espace());
            $fautes = [];
            $cas = ['opposée' => 0, 'aucune' => 0];
            foreach (RACCORD_VERSIONS as $version) {
                foreach ([...RACCORD_OPPOSITIONS, 'ancien numéro'] as $opposition) {
                    foreach (in_array($geste, ['enrichir', 'annuler le lot'], true) && $disparition !== 'fiche protégée' ? [false, true] : [false] as $numeroSaisi) {
                        foreach ($geste === 'annuler le lot' && $opposition !== 'aucune' ? [true, false] : [true] as $avantAnnulation) {
                            $r = raccordJouer(new CaseRaccord($par, $version, $geste, $numeroSaisi, $disparition), $ordre, $statut, $opposition, $avantAnnulation);
                            $cas[$opposition === 'aucune' ? 'aucune' : 'opposée'] += $r === null ? 0 : 1;
                            if (($r ?? []) !== []) {
                                $fautes[] = implode(' > ', [$version, $opposition, $numeroSaisi ? 'numéro saisi' : 'numéro vide', $avantAnnulation ? 'refus avant' : 'refus après', ...$r]);
                            }
                            DB::table('opt_out')->delete(); // liste globale : la case suivante repart de zéro
                        }
                    }
                }
            }
            // « Créer » : l'entreprise n'existe pas encore, elle ne peut pas être protégée.
            $existe = [$geste, $disparition] !== ['créer', 'fiche protégée'];
            expect($fautes)->toBe([])->and($cas['opposée'] > 0)->toBe($existe)->and($cas['aucune'] > 0)->toBe($existe);
        })->with(['validee', 'annulee'])->with(RACCORD_ORDRES);
    }
}

it('un lot annulé ne retient plus la personne : sa fiche à la corbeille, ou choisie par erreur, n\'empêche pas une autre transmission', function (string $cas): void {
    $c = new CaseRaccord(B::compte(B::espace()), 'reçue', 'rattacher', false);
    $erreur = $cas === 'cible choisie par erreur' ? B::contact($c->ws, (int) $c->entreprise, ['last_name' => 'Voisine']) : null;
    $c->transmissions[1] = $c->recevoir(1);
    if ($erreur !== null) {
        $candidats = B::candidats((int) $c->entreprise, $erreur);
        B::dans($c->ws, fn () => DB::table('reseau_enrichissements')->where('id', $c->transmissions[1])->update(['candidats' => $candidats]));
    }
    $lot = app(AppliquerEnrichissement::class)->appliquer($c->ws, $c->transmissions[1], (string) $c->par->id, ['entreprise_id' => $c->entreprise]
        + ($erreur === null ? ['creer_nouvelle' => true, 'valeurs' => ['personne' => ['nom' => 'Corrigé1']]] : ['contact_id' => $erreur]));
    app(AnnulerLotEnrichissement::class)->annuler($c->ws, $lot, $c->par);
    $c->transmissions[2] = $c->recevoir(2);
    expect($c->decider(2))->toBe('aucun')
        ->and(B::lire($c->ws, 'contacts', ['last_name' => 'Exemple', 'workspace_id' => $c->ws])->email)->toBe(CaseRaccord::coordonnees(2)['email']);
})->with(['à la corbeille', 'cible choisie par erreur']);

it('fiche née d\'un lot annulé mais gardée (corrigée à la main depuis) : pas de seconde fiche à côté', function (): void {
    $c = new CaseRaccord(B::compte(B::espace()), 'T1 corrigée', 'rattacher', false);
    $c->transmissions = [1 => $c->recevoir(1), 2 => $c->recevoir(2)];
    expect($c->decider(1))->toBe('aucun');
    B::dans($c->ws, fn () => DB::table('contacts')->where('workspace_id', $c->ws)->update(['title' => 'Saisie à la main', 'field_origins' => '{"title":"declared"}']));
    app(AnnulerLotEnrichissement::class)->annuler($c->ws, (string) $c->lot, $c->par);
    expect($c->personnes()[0]->deleted_at)->toBeNull();
    $avant = $c->fiches();
    expect($c->decider(2))->toBe(EnrichissementRefuse::CONFLIT_IDENTIFIANT)->and($c->fiches())->toBe($avant)
        ->and(B::lire($c->ws, 'reseau_enrichissements', ['id' => $c->transmissions[2]])->statut)->toBeIn(['a_valider', 'a_arbitrer']);
});

it('nom corrigé, fiche au nom REÇU dans l\'entreprise choisie, absente des candidates : refus réversible, pas de seconde fiche', function (bool $corbeille): void {
    $c = new CaseRaccord(B::compte(B::espace()), 'T2 corrigée', 'rattacher', false);
    $c->transmissions[2] = $c->recevoir(2);
    B::contact($c->ws, (int) $c->entreprise, $corbeille ? ['deleted_at' => now()] : []); // arrivée depuis la réception
    $avant = $c->fiches();
    expect($c->decider(2))->toBe(EnrichissementRefuse::CONFLIT_IDENTIFIANT)->and($c->fiches())->toBe($avant)
        ->and(B::lire($c->ws, 'reseau_enrichissements', ['id' => $c->transmissions[2]])->charge)->not->toBe('{}');
})->with(['à la corbeille' => [true], 'vivante' => [false]]);

it('carnet fermé dans un espace : le même carnet reste libre dans un autre', function (): void {
    $c = new CaseRaccord(B::compte(B::espace()), 'T2 corrigée', 'enrichir', false);
    $c->transmissions = [1 => $c->recevoir(1), 2 => $c->recevoir(2)];
    $c->opposer('fiche cible');
    expect($c->decider(2))->toBe(EnrichissementRefuse::OPPOSEE)->and(B::lire($c->ws, 'reseau_enrichissements', ['id' => $c->transmissions[1]])->statut)->toBe('opposee');

    $autre = new CaseRaccord($c->par, 'T2 corrigée', 'enrichir', false);
    $autre->transmissions = [1 => $autre->recevoir(1), 2 => $autre->recevoir(2)];
    expect($autre->decider(2))->toBe('aucun')->and(B::lire($autre->ws, 'contacts', ['id' => $autre->fiche])->email)->toBe(CaseRaccord::coordonnees(12)['email']);
});

/**
 * Les trois chemins par lesquels une coordonnée CORRIGÉE à la main quittait toutes les lectures. Rend la case, prête pour T2.
 *
 * @return array{0: CaseRaccord, 1: string} la case, et la valeur corrigée que la fiche ne porte plus
 */
function raccordScenario(string $scenario): array
{
    [$geste, $disparition, $n] = ['A' => ['enrichir', 'fiche protégée', 'email'], 'B' => ['rattacher', 'adresse retouchée', 'email'], 'C' => ['rattacher', 'numéro remplacé', 'telephone']][$scenario];
    $c = new CaseRaccord(B::compte(B::espace()), 'T1 corrigée', $geste, false, $disparition);
    $c->transmissions[1] = $c->recevoir(1);
    expect($c->mener('validee'))->toBeTrue();
    $valeur = CaseRaccord::coordonnees(11)[$n];
    foreach ($c->personnes() as $p) {
        expect([$p->email, $p->phone])->not->toContain($valeur);
    }

    return [$c, $valeur];
}

function raccordRefuser(string $valeur): void
{
    DB::table('opt_out')->insert((str_contains($valeur, '@') ? ['email_hash' => hash('sha256', $valeur)] : ['phone' => $valeur]) + ['scope' => 'business', 'source' => 'test', 'reason' => 'test']);
}

/** @return array<string, mixed> */
function raccordCharge(CaseRaccord $c, int $n): array
{
    return json_decode((string) B::lire($c->ws, 'reseau_enrichissements', ['id' => $c->transmissions[$n]])->charge, true);
}

it('coordonnée corrigée puis disparue de la fiche, et refusée ensuite : T2 du même carnet est écartée, sans rien écrire', function (string $scenario, bool $annule, bool $refusee): void {
    [$c, $valeur] = raccordScenario($scenario);
    if ($annule) {
        app(AnnulerLotEnrichissement::class)->annuler($c->ws, (string) $c->lot, $c->par);
        expect(raccordCharge($c, 1)['personne_corrigee'])->toContain($valeur); // l'annulation ne l'oublie pas
    }
    if ($refusee) {
        raccordRefuser($valeur);
    }
    $c->transmissions[2] = $c->recevoir(2, null, RACCORD_CARNET, ['email' => null, 'telephone' => '0600000002', 'prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => null]);
    // « Mettre à jour » la fiche déjà là : un témoin sans refus doit toujours aboutir.
    $cible = $c->personnes()[0];
    if ($cible->deleted_at === null) {
        B::dans($c->ws, fn () => DB::table('reseau_enrichissements')->where('id', $c->transmissions[2])->update(['candidats' => B::candidats((int) $c->entreprise, (int) $cible->id)]));
    }
    $avant = $c->fiches();
    try {
        app(AppliquerEnrichissement::class)->appliquer($c->ws, $c->transmissions[2], (string) $c->par->id, ['entreprise_id' => $c->entreprise, 'sans_completer' => true]
            + ($cible->deleted_at === null ? ['contact_id' => (int) $cible->id] : ['creer_nouvelle' => true]));
        $motif = 'aucun';
    } catch (EnrichissementRefuse $e) {
        $motif = $e->motif;
    }
    expect($motif)->toBe($refusee ? EnrichissementRefuse::OPPOSEE : 'aucun');
    if ($refusee) {
        expect($c->fiches())->toBe($avant)->and(raccordCharge($c, 2))->toBe([]);
    }
})->with(['A' => ['A'], 'B' => ['B'], 'C' => ['C']])->with(['lot gardé' => [false], 'lot annulé' => [true]])->with(['refusée' => [true], 'témoin sans refus' => [false]]);

it('annuler le lot APRÈS le refus de la valeur corrigée : la transmission est vidée, valeur corrigée comprise, et son carnet fermé', function (string $scenario, bool $refusee): void {
    [$c, $valeur] = raccordScenario($scenario);
    if ($refusee) {
        raccordRefuser($valeur);
    }
    app(AnnulerLotEnrichissement::class)->annuler($c->ws, (string) $c->lot, $c->par);
    $ligne = B::lire($c->ws, 'reseau_enrichissements', ['id' => $c->transmissions[1]]);
    expect($ligne->statut)->toBe($refusee ? 'opposee' : 'annulee')->and($ligne->charge === '{}')->toBe($refusee)
        ->and(B::dans($c->ws, fn (): bool => app(ReseauEnrichissementIngest::class)->carnetOppose($c->ws, RACCORD_CARNET)))->toBe($refusee);
    $c->transmissions[2] = $c->recevoir(2);
    expect(B::lire($c->ws, 'reseau_enrichissements', ['id' => $c->transmissions[2]])->statut === 'opposee')->toBe($refusee);
})->with(['A' => ['A'], 'B' => ['B'], 'C' => ['C']])->with(['refusée' => [true], 'témoin sans refus' => [false]]);

it('transmission validée AVANT cette clé, ou sans aucune correction : rien n\'est ajouté, et tout se lit comme avant', function (): void {
    $c = new CaseRaccord(B::compte(B::espace()), 'reçue', 'enrichir', false);
    $c->transmissions = [1 => $c->recevoir(1), 2 => $c->recevoir(2)];
    $avant = raccordCharge($c, 1);
    expect($c->decider(1))->toBe('aucun')->and(raccordCharge($c, 1))->toBe($avant)->and($avant)->not->toHaveKey('personne_corrigee');

    // Corrigée, puis privée de la clé comme une ancienne ligne : le journal reste lu, et sans refus rien ne bloque.
    foreach ([true, false] as $refusee) {
        $c = new CaseRaccord($c->par, 'T1 corrigée', 'enrichir', false);
        $c->transmissions = [1 => $c->recevoir(1), 2 => $c->recevoir(2)];
        $recue = raccordCharge($c, 1);
        expect($c->decider(1))->toBe('aucun')->and(raccordCharge($c, 1))->toHaveKey('personne_corrigee')
            ->and(array_diff_key(raccordCharge($c, 1), ['personne_corrigee' => 1]))->toEqual($recue); // ce qui a été transmis reste tel quel
        B::dans($c->ws, fn () => DB::update("UPDATE reseau_enrichissements SET charge = charge - 'personne_corrigee' WHERE id = ?", [$c->transmissions[1]]));
        if ($refusee) {
            raccordRefuser(CaseRaccord::coordonnees(11)['email']);
        }
        expect($c->decider(2))->toBe($refusee ? EnrichissementRefuse::OPPOSEE : 'aucun');
        DB::table('opt_out')->delete();
    }
});
