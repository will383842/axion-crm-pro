<?php

/**
 * MC-05 — LE TABLEAU des annulations. Trois transmissions écrivent les mêmes champs ; on les annule. Données fictives.
 *
 *   ordre de validation (croissant, décroissant, mélangé)
 *     x lots (un ; deux, à la suite ou entrelacés, le second annulé avant ou après le premier)
 *     x fiche de départ (remplie, vide, créée par la première validation)
 *     x événement (aucun, valeur changée à la main, opposition, fiche à la corbeille, ligne effacée)
 *     x moment de l'événement (entre deux validations, avant l'annulation, entre deux annulations)
 *
 * À chaque case, les mêmes règles : une valeur d'un lot annulé ne reste pas ; une valeur opposée ne revient pas ; une saisie humaine n'est pas
 * touchée. Les SEULES exceptions sont écrites dans `mc05tExceptions()` : la valeur est alors laissée, et l'annulation le dit.
 */

use App\Crm\Contacts\GestesContact;
use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\OriginesDesChamps;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Champ suivi => [type de fiche, clé de la transmission, colonne]. */
const MC05T_CHAMPS = ['nom' => ['entreprise', 'denomination', 'denomination'], 'fonction' => ['personne', 'fonction', 'title'], 'telephone' => ['personne', 'telephone', 'phone']];

const MC05T_EVENEMENTS = ['aucun', 'à la main', 'à la main, sans origine', 'opposition sur la valeur portée', 'opposition sur la première valeur', 'opposition sur la valeur d\'origine',
    'corbeille', 'dernière ligne effacée', 'première ligne et journal effacés', 'dernière ligne et journal effacés'];

const MC05T_MOMENTS = ['entre deux validations', 'avant l\'annulation', 'entre deux annulations'];

/** Une case du tableau : ses fiches, ses valeurs, ses gestes. */
final class CaseAnnulation
{
    public int $entreprise = 0;

    public int $personne = 0;

    /** @var array<int, int> rang de validation => transmission */
    public array $transmissions = [];

    /** @var array<int, string> rang de validation => lot */
    public array $lotDe = [];

    public string $siren;

    private static int $numero = 0;

    public function __construct(public readonly string $ws, public readonly User $par, public readonly string $depart)
    {
        self::$numero++;
        $base = str_pad((string) (10000000 + self::$numero), 8, '0', STR_PAD_LEFT);
        $somme = 0;
        foreach (array_reverse(str_split($base)) as $i => $c) {
            $x = (int) $c * ($i % 2 === 0 ? 2 : 1);
            $somme += $x > 9 ? $x - 9 : $x;
        }
        $this->siren = $base . ((10 - $somme % 10) % 10);
    }

    /** La valeur du rang : 1 à 3 transmises, 0 d'origine, 9 tapée à la main. */
    public function valeur(string $champ, int $rang): string
    {
        return $champ === 'telephone' ? '06000' . substr($this->siren, 4, 4) . $rang : "Valeur {$champ} {$rang}";
    }

    /** @return array<string, ?string> */
    public function etat(): array
    {
        return B::dans($this->ws, function (): array {
            $f = ['entreprise' => DB::table('companies')->where('id', $this->entreprise)->first(['*', 'deleted_at']), 'personne' => DB::table('contacts')->where('id', $this->personne)->first(['*', 'deleted_at'])];
            $etat = array_map(fn (array $c): ?string => $f[$c[0]]->{$c[2]}, MC05T_CHAMPS);

            return $etat + ['corbeille entreprise' => $f['entreprise']->deleted_at, 'corbeille personne' => $f['personne']->deleted_at];
        });
    }

    /** @param  array<int, int>  $ordre  rang de validation => rang de réception */
    public function recevoir(array $ordre): void
    {
        $recues = [];
        $rangDe = array_flip($ordre);
        for ($r = 1; $r <= 3; $r++) {
            $v = $rangDe[$r];
            $recues[$r] = B::file(
                $this->ws,
                [],
                ['email' => null, 'fonction' => $this->valeur('fonction', $v), 'telephone' => $this->valeur('telephone', $v)],
                ['siren' => $this->siren, 'site_web' => null, 'denomination' => $this->valeur('nom', $v)],
            );
        }
        foreach ($ordre as $v => $r) {
            $this->transmissions[$v] = $recues[$r];
        }
        if ($this->depart !== 'créée') {
            $o = fn (string $champ): ?string => $this->depart === 'remplie' ? $this->valeur($champ, 0) : null;
            $origines = $this->depart === 'remplie' ? ['field_origins' => '{"denomination":"declared","title":"declared","phone":"declared"}'] : [];
            $this->entreprise = B::fiche($this->ws, ['siren' => $this->siren, 'denomination' => $o('nom'), 'city' => 'Paris', 'postcode' => '75000'] + $origines);
            $this->personne = B::contact($this->ws, $this->entreprise, ['title' => $o('fonction'), 'phone' => $o('telephone')] + $origines);
        }
    }

    public function valider(int $v, ?string $lot): string
    {
        $accepter = [];
        if ($this->entreprise !== 0) {
            B::dans($this->ws, fn () => DB::table('reseau_enrichissements')->where('id', $this->transmissions[$v])->update(['candidats' => B::candidats($this->entreprise, $this->personne), 'action_proposee' => 'mettre_a_jour']));
            $etat = $this->etat();
            foreach (MC05T_CHAMPS as $champ => [$entite, , $colonne]) {
                if ($etat[$champ] !== null) {
                    $accepter[$entite][] = $colonne;
                }
            }
        }
        $this->lotDe[$v] = app(AppliquerEnrichissement::class)->appliquer($this->ws, $this->transmissions[$v], (string) $this->par->id, ['lot' => $lot, 'conflits_acceptes' => $accepter]);
        if ($this->entreprise === 0) {
            $l = B::lire($this->ws, 'reseau_enrichissements', ['id' => $this->transmissions[$v]]);
            [$this->entreprise, $this->personne] = [(int) $l->cible_entreprise_id, (int) $l->cible_contact_id];
        }

        return $this->lotDe[$v];
    }

    /** @return bool faux : l'événement n'a pas de sens ici */
    public function arriver(string $evenement, int $derniere): bool
    {
        $etat = $this->etat();
        $opposer = function (?string $numero): bool {
            return $numero !== null && $numero !== $this->valeur('telephone', 9) && DB::table('opt_out')->insert(['phone' => $numero, 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
        };
        $effacer = fn (int $v, bool $journal): bool => B::dans($this->ws, function () use ($v, $journal): bool {
            DB::table('reseau_enrichissements')->where('id', $this->transmissions[$v])->update(['statut' => 'effacee', 'charge' => '{}', 'candidats' => '[]']);
            if ($journal) {
                DB::select("SELECT reseau_enrichissements_journal_effacer(now() + interval '1 day', ?)", [$this->transmissions[$v]]);
            }

            return true;
        });
        if ($etat['corbeille personne'] !== null) {
            return false; // déjà partie : plus rien ne peut lui arriver par l'écran
        }

        return match ($evenement) {
            'aucun' => true,
            'à la main', 'à la main, sans origine' => B::dans($this->ws, function () use ($evenement): bool {
                $nom = ['denomination' => $this->valeur('nom', 9)];
                $personne = ['title' => $this->valeur('fonction', 9)];
                if ($evenement === 'à la main') {
                    $f = DB::table('companies')->where('id', $this->entreprise)->first();
                    $nom += OriginesDesChamps::marquer($f->field_origins, $f->field_origins_at, ['denomination'], 'manual', now()->toIso8601String());
                    expect(app(GestesContact::class)->modifier($this->ws, $this->personne, ['phone' => $this->valeur('telephone', 9)])['etat'])->toBe('ok');
                    $p = DB::table('contacts')->where('id', $this->personne)->first();
                    $personne += OriginesDesChamps::marquer($p->field_origins, $p->field_origins_at, ['title'], 'manual', now()->toIso8601String());
                } else {
                    $personne['phone'] = $this->valeur('telephone', 9);
                }
                DB::table('contacts')->where('id', $this->personne)->update($personne);

                return DB::table('companies')->where('id', $this->entreprise)->update($nom) === 1;
            }),
            'opposition sur la valeur portée' => $opposer($etat['telephone']),
            'opposition sur la première valeur' => $etat['telephone'] !== $this->valeur('telephone', 1) && $opposer($this->valeur('telephone', 1)),
            'opposition sur la valeur d\'origine' => $this->depart === 'remplie' && $etat['telephone'] !== $this->valeur('telephone', 0) && $opposer($this->valeur('telephone', 0)),
            'corbeille' => B::dans($this->ws, fn (): bool => DB::table('contacts')->where('id', $this->personne)->update(['deleted_at' => now()]) + DB::table('companies')->where('id', $this->entreprise)->update(['deleted_at' => now()]) === 2),
            'dernière ligne effacée' => $effacer($derniere, false),
            'première ligne et journal effacés' => $derniere !== 1 && $effacer(1, true),
            'dernière ligne et journal effacés' => $effacer($derniere, true),
        };
    }
}

/**
 * Les seules raisons pour lesquelles une valeur d'un lot annulé peut rester, par événement.
 *
 * @return list<string>
 */
function mc05tExceptions(string $evenement): array
{
    return match ($evenement) {
        // La fiche d'une personne opposée ne bouge plus : lui retirer son numéro la cacherait à l'opposition.
        'opposition sur la valeur portée', 'opposition sur la valeur d\'origine' => ['opposee_depuis'],
        // Fiche déjà retirée par un humain : elle reste à la corbeille telle quelle.
        'corbeille' => ['a_la_corbeille'],
        // On ne sait plus ce que le lot avait écrit : la fiche n'est pas modifiée à l'aveugle.
        'dernière ligne et journal effacés' => ['journal_efface'],
        default => [],
    };
}

/**
 * Joue une case et rend ses fautes ; `null` : combinaison sans objet (l'événement interdit la suite).
 *
 * @param  array<int, int>  $ordre
 * @param  array{0: list<int>, 1: list<string>}  $lots  lot de chaque validation, puis ordre des annulations
 * @return ?list<string>
 */
function mc05tJouer(CaseAnnulation $c, array $ordre, array $lots, string $evenement, string $moment): ?array
{
    $c->recevoir($ordre);
    $ouverts = [];
    $attendu = array_map(static fn (): ?string => null, MC05T_CHAMPS);
    foreach (array_keys(MC05T_CHAMPS) as $champ) {
        $attendu[$champ] = $c->depart === 'remplie' ? $c->valeur($champ, 0) : null;
    }
    $humain = false;
    for ($v = 1; $v <= 3; $v++) {
        if ($v === 3 && $moment === MC05T_MOMENTS[0]) {
            if (! $c->arriver($evenement, 2)) {
                return null;
            }
            $humain = str_starts_with($evenement, 'à la main');
        }
        try {
            $ouverts[$lots[0][$v - 1]] = $c->valider($v, $ouverts[$lots[0][$v - 1]] ?? null);
        } catch (EnrichissementRefuse $e) {
            // Opposée, à la corbeille, ou lot dont une ligne est effacée : la validation est refusée, il n'y a rien de plus à annuler.
            return $evenement !== 'aucun' && $moment === MC05T_MOMENTS[0] && in_array($e->motif, [EnrichissementRefuse::OPPOSEE, EnrichissementRefuse::FICHE_A_LA_CORBEILLE, EnrichissementRefuse::LOT_INVALIDE], true) ? null : ['validation refusée : ' . $e->motif];
        }
    }
    if ($moment === MC05T_MOMENTS[1] && ! $c->arriver($evenement, 3)) {
        return null;
    }
    $recouverte = $humain; // la saisie humaine est sous la troisième validation
    $humain = $humain || ($moment === MC05T_MOMENTS[1] && str_starts_with($evenement, 'à la main'));

    $fautes = $laissees = $annules = [];
    foreach ($lots[1] as $i => $nom) {
        if ($i === 1 && $moment === MC05T_MOMENTS[2]) {
            if (! $c->arriver($evenement, 3)) {
                return null;
            }
            $humain = str_starts_with($evenement, 'à la main');
        }
        $avant = $c->etat();
        $apercu = $moment === MC05T_MOMENTS[1] ? app(AnnulerLotEnrichissement::class)->annuler($c->ws, $ouverts[$nom], $c->par, true) : null;
        $r = app(AnnulerLotEnrichissement::class)->annuler($c->ws, $ouverts[$nom], $c->par);
        $annules[] = $nom;
        $etat = $c->etat();
        if ($apercu !== null && array_diff_key($apercu, ['apercu' => 1]) !== array_diff_key($r, ['apercu' => 1])) {
            $fautes[] = "l'aperçu du lot {$nom} ne disait pas ce qui a été fait";
        }
        foreach ($r['laissees'] as $l) {
            $laissees[$l['entite'] . '.' . $l['champ']][] = $l['raison'];
        }
        foreach (array_keys(MC05T_CHAMPS) as $champ) {
            // Une saisie humaine portée par la fiche ne bouge jamais, et la fiche ne part pas à la corbeille avec elle.
            if ($avant[$champ] === $c->valeur($champ, 9) && ($etat[$champ] !== $avant[$champ] || $etat['corbeille ' . MC05T_CHAMPS[$champ][0]] !== null)) {
                $fautes[] = "saisie humaine touchée : {$champ}";
            }
            // Un lot encore valide garde sa valeur : la plus récente des validations qui restent.
            if ($evenement === 'aucun' && count($annules) < count(array_unique($lots[0]))) {
                $reste = array_filter([1, 2, 3], static fn (int $v): bool => ! in_array($lots[0][$v - 1], $annules, true));
                if ($etat[$champ] !== $c->valeur($champ, max($reste))) {
                    $fautes[] = "après {$nom} seul, {$champ} = " . json_encode($etat[$champ]);
                }
            }
        }
        // Un numéro opposé ne revient jamais sur une fiche qui ne le portait plus.
        if ($etat['telephone'] !== $avant['telephone'] && $etat['telephone'] !== null && DB::table('opt_out')->where('phone', $etat['telephone'])->exists()) {
            $fautes[] = 'numéro opposé remis';
        }
    }

    $etat = $c->etat();
    foreach (MC05T_CHAMPS as $champ => [$entite, , $colonne]) {
        $partie = $etat['corbeille ' . $entite] !== null;
        if (! $partie && in_array($etat[$champ], [$c->valeur($champ, 1), $c->valeur($champ, 2), $c->valeur($champ, 3)], true)
            && array_intersect($laissees["{$entite}.{$colonne}"] ?? [], mc05tExceptions($evenement)) === []) {
            $fautes[] = "valeur d'un lot annulé restée : {$champ} = {$etat[$champ]}";
        }
        if ($humain && $etat[$champ] !== $c->valeur($champ, 9)) {
            $fautes[] = ($recouverte ? 'saisie humaine non rendue : ' : 'saisie humaine perdue : ') . $champ;
        }
        if ($evenement === 'aucun' && ($c->depart === 'créée' ? ! $partie : ($partie || $etat[$champ] !== $attendu[$champ]))) {
            $fautes[] = "la fiche n'est pas revenue à son départ : {$champ} = " . json_encode($etat[$champ]);
        }
    }

    return $fautes;
}

foreach (['remplie', 'vide', 'créée'] as $depart) {
    it("TABLEAU, fiche {$depart} : aucune valeur d'un lot annulé ne reste, aucune valeur opposée ne revient, aucune saisie humaine n'est touchée", function (array $ordre, array $lots) use ($depart): void {
        B::ouvrir();
        $this->seed(PermissionsAndRolesSeeder::class);
        $ws = B::espace();
        $par = B::compte($ws);
        $fautes = [];
        $jouees = array_fill_keys(MC05T_EVENEMENTS, 0);
        foreach (MC05T_EVENEMENTS as $evenement) {
            foreach (MC05T_MOMENTS as $moment) {
                if (($evenement === 'aucun' && $moment !== MC05T_MOMENTS[1]) || ($moment === MC05T_MOMENTS[2] && count($lots[1]) === 1)) {
                    continue;
                }
                DB::beginTransaction(); // chaque case repart d'une base propre
                try {
                    $trouvees = mc05tJouer(new CaseAnnulation($ws, $par, $depart), array_combine([1, 2, 3], $ordre), $lots, $evenement, $moment);
                } catch (Throwable $e) { // une case qui lève est une faute, et les autres se jouent quand même
                    $trouvees = ['erreur : ' . class_basename($e)];
                }
                DB::rollBack();
                $jouees[$evenement] += $trouvees === null ? 0 : 1;
                foreach ($trouvees ?? [] as $f) {
                    $fautes[] = "{$evenement} | {$moment} | {$f}";
                }
            }
        }
        if (getenv('MC05T_COMPTE') !== false) {
            fwrite(STDERR, json_encode($jouees, JSON_UNESCAPED_UNICODE) . ' = ' . array_sum($jouees) . "\n");
        }
        // Chaque événement a vraiment été joué ; seule une fiche déjà remplie a une valeur d'origine à opposer.
        expect($fautes)->toBe([])->and(array_keys($jouees, 0, true))->toBe($depart === 'remplie' ? [] : ['opposition sur la valeur d\'origine']);
    })->with(['croissant' => [[1, 2, 3]], 'décroissant' => [[3, 2, 1]], 'mélangé' => [[2, 3, 1]]])->with([
        'un lot' => [[['A', 'A', 'A'], ['A']]],
        'deux lots, second annulé avant' => [[['A', 'A', 'B'], ['B', 'A']]],
        'deux lots, second annulé après' => [[['A', 'A', 'B'], ['A', 'B']]],
        'deux lots entrelacés, second annulé avant' => [[['A', 'B', 'A'], ['B', 'A']]],
        'deux lots entrelacés, second annulé après' => [[['A', 'B', 'A'], ['A', 'B']]],
    ]);
}
