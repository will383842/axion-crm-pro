<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Campagnes\LectureCampagnes;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\BancMicroCrm as Banc;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\LienCampagneSequence;

/** Recette V3-V4 par l'écran, 26/12/2026 : n4, n5, n7, n8 et n9. Lectures et gestes joués sous `axion_app`. Données fictives, aucun envoi. */
uses(BaseRoutesEnvoi::class)->group('envoi');

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    $this->identiteComplete((string) $this->ws->id); // sinon c'est elle qui retient les campagnes
});

function devAppeler(string $methode, string $chemin, array $corps = [], array $entetes = [])
{
    return Banc::sousRls(fn () => test()->actingAs(test()->owner)->json($methode, "/api/v1/envoi/{$chemin}", $corps, $entetes));
}

/** Un message validé. */
function devMessage(string $corps, string $objet = 'Bonjour'): string
{
    $id = devAppeler('POST', 'messages', ['nom' => 'Message ' . Str::random(4), 'objet' => $objet, 'corps' => $corps, 'bloc_information' => true])->assertCreated()->json('id');
    devAppeler('POST', "messages/{$id}/versions/1/valider")->assertOk();

    return $id;
}

/** @param  list<string>  $messages */
function devSequence(array $messages): array
{
    return ['sequence' => array_map(static fn (string $m, int $i): array => ['etape' => $i + 1, 'message_id' => $m, 'delai_jours' => $i * 4], $messages, array_keys($messages))];
}

/** Une campagne en cours, séquence relancée. */
function devCampagne(string $ws, string $boites = '{}'): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $id, 'workspace_id' => $ws, 'nom' => 'Campagne ZZ', 'cible' => json_encode(['type' => 'liste', 'reference' => 'zz', 'libelle' => 'ZZ']), 'boites' => $boites, 'nb_etapes' => 2, 'saisie' => '{"contenu":[]}', 'cree_par' => 'test']);
    $v = 1;
    foreach (['a_valider', 'programmee'] as $s) {
        DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => $s, 'version' => ++$v]);
    }
    $seq = LienCampagneSequence::poser(DB::connection(), $ws, $id, $v, 2);
    DB::table('envoi_campagnes_materialisations')->insert(['campagne_id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq['sequence']]);
    DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->update(['etat' => 'terminee', 'terminee_le' => now(), 'compteurs' => json_encode(['inscrits' => 1, 'membres' => 1, 'retenus' => 1])]);
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'en_cours', 'version' => $seq['version'] + 1]);
    DB::table('envoi_sequences_gestes')->insert(['workspace_id' => $ws, 'sequence_id' => $seq['sequence'], 'geste' => 'reprise', 'auteur' => 'test']);

    return $id;
}

function devBlocage(string $ws, string $id): ?array
{
    $c = Banc::sousRls(fn () => (new LectureCampagnes)->fiche($ws, $id))['campagne'];
    expect(ContratOpenApiEnvoi::ecarts('campagnes.yaml', 'CampagneSuivi', $c))->toBe([]);

    return $c['blocage'];
}

function devControle(string $ws, string $domaine, bool $pret = true, bool $pause = false, int $heures = 0): void
{
    DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => $domaine, 'pret' => $pret, 'pause' => $pause, 'resultats' => '[]', 'controle_le' => now()->subHours($heures)]);
}

test('n4 : une relance au même texte est refusée à l’enregistrement, avec la raison ; un autre texte passe', function () {
    [$a, $copie, $b] = [devMessage('Texte un'), devMessage('Texte un'), devMessage('Texte deux')];
    $id = devAppeler('POST', 'brouillons', ['nom' => 'ZZ'])->assertCreated()->json('id');
    foreach ([[$a, $a], [$a, strtoupper($a)], [$a, $copie], [$a, $b, $a], [$b, $a, $copie]] as $messages) {
        $r = devAppeler('PUT', "brouillons/{$id}/etapes/2", devSequence($messages), ['If-Match' => '1'])->assertStatus(422);
        expect($r->json('error'))->toBe('relance_identique')->and($r->json('message'))->toContain('ne reçoit jamais deux fois le même message')->toContain('Rien n\'a été enregistré');
    }
    expect(devAppeler('GET', "brouillons/{$id}")->json('version'))->toBe(1);
    devAppeler('PUT', "brouillons/{$id}/etapes/2", devSequence([$a, $b]), ['If-Match' => '1'])->assertOk();
    expect(array_column(devAppeler('GET', "brouillons/{$id}/controles")->json('controles'), 'code'))->not->toContain('relance_identique');

    // La relance devient identique APRÈS : la validation le dit, et bloque.
    devAppeler('PUT', "messages/{$b}", ['nom' => 'ZZ', 'objet' => 'Bonjour', 'corps' => 'Texte un', 'bloc_information' => true])->assertOk();
    devAppeler('POST', "messages/{$b}/versions/2/valider")->assertOk();
    $c = collect(devAppeler('GET', "brouillons/{$id}/controles")->assertOk()->json('controles'))->firstWhere('code', 'relance_identique');
    expect($c['etat'])->toBe('bloquant')->and($c['detail'])->toContain('Les messages 1 et 2');
});

test('un domaine en défaut ne retient que ses campagnes ; les autres ne sont pas dites bloquées', function () {
    config(['envoi.reel_actif' => true]); // dans l'essai seulement : aucun message n'est composé ici
    $ws = $this->ws->id;
    $id = devCampagne($ws);
    foreach (['bon.example.test', 'casse.example.test'] as $n => $nom) {
        $ip = (string) Str::uuid();
        DB::table('envoi_ips')->insert(['id' => $ip, 'workspace_id' => $ws, 'ref' => '192.0.2.' . (20 + $n), 'flux' => 'prospection', 'auteur' => 'test']);
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'flux' => 'prospection', 'ip_id' => $ip]);
        DB::table('envoi_controles_listes')->insert(['workspace_id' => $ws, 'type' => 'domaine', 'ressource' => $nom, 'statut' => 'non_liste', 'zone' => '*', 'pause' => false, 'controle_le' => now()]);
        devControle($ws, $nom, $n === 0);
    }
    expect(devBlocage($ws, $id))->toBeNull(); // sans boîte choisie : elle part du domaine bon

    $boite = (string) DB::table('envoi_boites')->insertGetId(['workspace_id' => $ws, 'adresse' => 'a@casse.example.test', 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
    $b = devBlocage($ws, devCampagne($ws, '{' . $boite . '}'));
    expect($b['code'])->toBe('domaine_non_regle')->and($b['message'])->toContain('casse.example.test', 'pas prêts', 'Les autres domaines continuent')->not->toContain('tout l’espace');
});

test('n5 : la campagne nomme le domaine qui arrête l’envoi de tout l’espace', function () {
    config(['envoi.reel_actif' => true]); // dans l'essai seulement : aucun message n'est composé ici
    $ws = $this->ws->id;
    $id = devCampagne($ws);
    $domaine = fn (string $nom) => DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01']);
    expect(devBlocage($ws, $id))->toBeNull(); // aucun domaine : rien à dire ici, le feu vert le dit

    $domaine('regle.example.test');
    devControle($ws, 'regle.example.test');
    expect(devBlocage($ws, $id))->toBeNull();

    $domaine('nouveau.example.test');
    $b = devBlocage($ws, $id);
    expect($b['code'])->toBe('domaine_non_regle')->and($b['message'])->toContain('nouveau.example.test')->toContain('tout l’espace')->not->toContain('regle.example.test ');
    config(['envoi.reel_actif' => false]);
    expect(devBlocage($ws, $id))->toBeNull(); // envoi réel fermé : ce n'est pas le domaine qui retient
    config(['envoi.reel_actif' => true]);
    devControle($ws, 'nouveau.example.test', false);
    expect(devBlocage($ws, $id)['code'])->toBe('domaine_non_regle');
    devControle($ws, 'nouveau.example.test', true, true);
    expect(devBlocage($ws, $id)['code'])->toBe('domaine_non_regle');
    devControle($ws, 'nouveau.example.test');
    expect(devBlocage($ws, $id))->toBeNull();

    // Contrôlé sans être (ou plus) dans l'espace : son dernier contrôle compte encore, quel que soit son âge.
    devControle($ws, 'sorti.example.test', true, false, 90);
    expect(devBlocage($ws, $id))->toBeNull();
    devControle($ws, 'sorti.example.test', false);
    expect(devBlocage($ws, $id)['message'])->toContain('sorti.example.test');
    devControle($ws, 'sorti.example.test');

    // Un autre espace ne compte pas ; plusieurs domaines, même longs, tiennent dans le contrat.
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->espace(true)->id, 'nom' => 'ailleurs.example.test', 'achete_le' => '2026-01-01']);
    expect(devBlocage($ws, $id))->toBeNull();
    foreach (['a', 'b', 'c'] as $l) {
        $domaine(str_repeat($l, 60) . '.' . str_repeat($l, 60) . '.example.test');
    }
    expect(devBlocage($ws, $id)['message'])->toContain('et 1 autre(s)');
});

test('n5 : un contrôle trop vieux ne vaut plus ; à adaptateur réel, il faut celui du jour', function () {
    config(['envoi.reel_actif' => true]);
    $this->travelTo(now()->setTime(20, 0));
    $ws = $this->ws->id;
    $id = devCampagne($ws);
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'vieux.example.test', 'achete_le' => '2026-01-01']);
    devControle($ws, 'vieux.example.test', true, false, 25);
    expect(devBlocage($ws, $id))->toBeNull();
    $this->travel(2)->hours();
    expect(devBlocage($ws, $id)['code'])->toBe('domaine_non_regle');

    devControle($ws, 'vieux.example.test');
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'reel.example.test', 'achete_le' => '2026-01-01']);
    WorkspaceContext::run($ws, fn () => DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, 'reel.example.test', 'smtp', 'test']));
    devControle($ws, 'reel.example.test', true, false, 23);
    expect(devBlocage($ws, $id)['message'])->toContain('reel.example.test');
    devControle($ws, 'reel.example.test');
    expect(devBlocage($ws, $id))->toBeNull();
});

test('n7 : le mode absence se dit par son nom ; une vraie pause garde sa phrase', function () {
    $ws = $this->ws->id;
    $id = devCampagne($ws);
    app(DepotChauffe::class)->ouvrirPause($ws, 'absence', null, now()->toDateTimeImmutable());
    expect(devBlocage($ws, $id))->toMatchArray(['code' => 'frein_pause_automatique'])->and(devBlocage($ws, $id)['message'])->toContain('mode absence')->not->toContain('réputation');
    app(DepotChauffe::class)->ouvrirPause($ws, 'plaintes', null, now()->toDateTimeImmutable(), 24);
    expect(devBlocage($ws, $id)['message'])->toContain('réputation')->not->toContain('mode absence');
});

test('n8 : le registre et son export disent la vraie origine : lien, réponse « STOP », plainte', function () {
    config(['envoi.cle_desinscription' => 'cle-de-test-seulement-0123456789', 'envoi.desinscription_validite_jours' => 30]);
    foreach (['page' => 'lien', 'one_click' => 'lien', 'reponse' => 'reponse_stop', 'releve' => 'reponse_stop', 'plainte' => 'plainte'] as $canal => $source) {
        $adresse = "{$canal}@zz-origine.example.test";
        app(EnregistrerOpposition::class)->executer($this->ws->id, InscriptionsEnvoi::creer($this->ws->id, $adresse, 'business', null), $canal === 'plainte' ? 'releve' : $canal);
        if ($canal === 'plainte') {
            ListeSuppression::inscrire($adresse, ListeSuppression::PLAINTE, 'test');
        }
        $attendues[] = $source;
    }
    $r = devAppeler('GET', 'opposition')->assertOk()->json();
    expect(array_column($r['data'], 'source'))->toEqualCanonicalizing($attendues)->and($r['resume'])->toMatchArray(['total' => 5, 'ce_mois' => 5, 'ce_mois_par_lien' => 2]);
    $motifs = array_unique(array_column($r['data'], 'motif', 'source'));
    expect($motifs['reponse_stop'])->toContain('réponse')->and($motifs['plainte'])->toContain('indésirable');
    foreach ($r['data'] as $ligne) {
        expect(ContratOpenApiEnvoi::ecarts('commun.yaml', 'Opposition', $ligne))->toBe([])->and($ligne['id'])->not->toStartWith('manuel-');
    }
    expect(array_column(devAppeler('GET', 'desinscriptions')->assertOk()->json('data'), 'source'))->toEqualCanonicalizing($attendues);
    $csv = devAppeler('GET', 'opposition/export')->assertOk()->streamedContent();
    expect($csv)->toContain('reponse_stop')->toContain('plainte')->and(substr_count($csv, ';lien;') + substr_count($csv, ',lien,'))->toBe(2);
});

test('n9 : valider deux fois le même message n’est pas une erreur ; une ancienne version reste refusée', function () {
    $m = devMessage('Texte');
    expect(devAppeler('POST', "messages/{$m}/versions/1/valider")->assertOk()->json('statut'))->toBe('valide');
    devAppeler('PUT', "messages/{$m}", ['nom' => 'ZZ', 'objet' => 'Bonjour', 'corps' => 'Autre', 'bloc_information' => true])->assertOk();
    devAppeler('POST', "messages/{$m}/versions/1/valider")->assertStatus(422);
});

test('n9 : déposer deux fois la même preuve au double clic n’en écrit qu’une ; retirer deux fois non plus', function () {
    $clic = fn (string $texte, bool $fait = true) => devAppeler('POST', 'feu-vert/manuel.port25/fait', ['preuve' => $texte, 'fait' => $fait]);
    $lignes = fn (): array => DB::table('envoi_feu_vert_preuves')->where('code', 'manuel.port25')->orderBy('id')->get()->map(fn ($l): string => ($l->fait ? '+' : '-') . $l->preuve)->all();
    [$a, $b, $motif] = ['Port 25 ouvert, courriel du 10 novembre.', 'Port 25 ouvert, courriel du 12 novembre.', 'Courriel relu : il parlait d’un autre serveur.'];

    expect($clic($a)->assertOk()->json('preuve'))->toEqual($clic($a)->assertOk()->json('preuve'))->and($lignes())->toBe(["+{$a}"]);
    $clic($b)->assertOk();  // un autre texte est une autre preuve
    $clic($motif, false)->assertOk();
    $clic($motif, false)->assertOk();
    $clic($b)->assertOk();  // refaite après un retrait
    $clic($b, false)->assertOk();  // retirée avec les mots de la preuve : un retrait quand même
    expect($lignes())->toBe(["+{$a}", "+{$b}", "-{$motif}", "+{$b}", "-{$b}"]);

    // Le même texte, plus tard ou d'un autre auteur, est une nouvelle preuve ; un autre point aussi.
    foreach ([['auteur' => 'Autre Personne'], ['cree_le' => now()->subMinutes(2)]] as $plus) {
        DB::table('envoi_feu_vert_preuves')->insert($plus + ['workspace_id' => $this->ws->id, 'code' => 'manuel.port25', 'preuve' => $a, 'auteur' => $this->owner->name, 'fait' => true, 'cree_le' => now()]);
        $avant = count($lignes());
        $clic($a)->assertOk();
        expect($lignes())->toHaveCount($avant + 1);
    }
});
