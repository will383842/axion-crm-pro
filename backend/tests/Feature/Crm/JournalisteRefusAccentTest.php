<?php

/**
 * Un journaliste a refusé, et son adresse porte une majuscule accentuée : sa fiche est marquée, que le refus arrive avant ou après elle. En base, « É » et
 * « é » sont deux lettres ; la règle SQL est celle de `FormesAdresse`. « ß », « ı » et les ligatures ont une majuscule qui est l'adresse d'une autre personne : elle n'est jamais visée. Le registre garde toujours l'empreinte de la forme minuscule. Données fictives.
 */

use App\Crm\Opposition\FormesAdresse;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;
use Tests\Support\BancMicroCrm as B;
use Tests\Support\CasNombreux;
use Tests\TestCase;

uses(TestCase::class, CasNombreux::class);

const JRA = 'élodie.hélène@example.test';
const JRA_AU_MILIEU = 'élodie.hÉlène@example.test';
const JRA_ECRITURES = [JRA, 'Élodie.hélène@example.test', 'ÉLODIE.HÉLÈNE@EXAMPLE.TEST', ' Élodie.Hélène@Example.test ', JRA_AU_MILIEU];
/** L'adresse, une autre écriture d'elle-même quand il y en a une, et celle d'une autre personne : la majuscule de l'une est celle de l'autre. */
const JRA_VOISINES = ['eszett' => ['strauß@example.test', 'STRAUẞ@example.test', 'strauss@example.test'], 'eszett et accent' => ['éva.strauß@example.test', 'Éva.Strauß@example.test', 'Éva.strauss@example.test'],
    'i sans point' => ['ılgaz@example.test', 'ıLGAZ@example.test', 'ilgaz@example.test'], 'ligature' => ['ﬁona@example.test', 'ﬁONA@example.test', 'fiona@example.test'], 'ligature st' => ['ﬆella@example.test', 'ﬆELLA@example.test', 'stella@example.test']];
const JRA_FONCTIONS = ['opt_out_atteint_journalistes', 'journalists_opposition_existante', 'reseau_contacts_a_l_adresse'];

beforeEach(function (): void {
    B::ouvrir();
    [$this->ws, $this->autre] = [B::espace(), B::espace()];
});

function jraMigration(): object
{
    return require database_path('migrations/2026_12_26_000887_refus_journalistes_accents.php');
}

function jraSous(string $role, Closure $geste): mixed
{
    return $role === 'applicatif' ? B::sousRls($geste) : $geste();
}

function jraEntreprise(string $ws): int
{
    static $n = 900000000;

    return B::fiche($ws, ['siren' => (string) ++$n]);
}

/** Une fiche presse dont l'adresse est la sienne, ou celle du contact relié. */
function jraFiche(string $adresse, string $lieu = 'la sienne', ?string $ws = null, string $nom = 'Exemple'): int
{
    $ws ??= test()->ws;
    $contact = $lieu === 'la sienne' ? null : B::contact($ws, jraEntreprise($ws), ['email' => $adresse, 'last_name' => $nom]);

    return B::dans($ws, fn (): int => (int) DB::table('journalists')->insertGetId(['workspace_id' => $ws, 'first_name' => 'Elodie', 'last_name' => $nom, 'source' => 'test',
        'email' => $contact === null ? $adresse : null, 'contact_id' => $contact, 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']));
}

/** @param  bool  $enClair  le registre garde aussi l'adresse, telle qu'écrite ; sinon sa seule empreinte */
function jraRefus(string $adresse, bool $enClair = false, string $portee = 'business'): void
{
    DB::table('opt_out')->insert(['email' => $enClair ? $adresse : null, 'email_hash' => ListeSuppression::empreinte($adresse), 'scope' => $portee, 'source' => 'test', 'reason' => 'gdpr_art21']);
}

function jraMarquee(int $id): bool
{
    return (bool) DB::table('journalists')->where('id', $id)->value('opt_out');
}

/** @return array<string, string> corps et droits de chaque fonction */
function jraCorps(): array
{
    return array_column(DB::select("SELECT proname, pg_get_functiondef(oid) || '-- ' || COALESCE(proacl::text, '') AS corps FROM pg_proc WHERE proname = ANY(?::text[]) ORDER BY 1", ['{' . implode(',', JRA_FONCTIONS) . '}']), 'corps', 'proname');
}

test('la règle SQL est celle de FormesAdresse, lettre par lettre', function () {
    $adresses = [...JRA_ECRITURES, 'simple@example.test', "\tNom+x@Exemple.test.\n", 'a"b\\c@example.test', 'nom@Écran.example.test', 'ΣΟΦΟΣ@example.test', '', ...array_merge(...array_values(JRA_VOISINES)), 'STRAUSS@example.test', 'nom@strauß.example.test'];
    foreach ([[0x80, 0x58F], [0x1E00, 0x1FFF], [0xFB00, 0xFB17]] as [$de, $a]) { // latin accentué, grec, cyrillique, arménien, ligatures
        for ($c = $de; $c <= $a; $c++) {
            if (IntlChar::isalpha($c)) {
                array_push($adresses, mb_chr($c) . 'a@example.test', 'a' . mb_chr($c) . 'b@example.test');
            }
        }
    }
    $lues = DB::select('SELECT a, to_json(public.adresse_casses(a)) AS casses, to_json(public.adresse_empreintes(a)) AS empreintes FROM jsonb_array_elements_text(?::jsonb) a', [json_encode($adresses)]);
    $ecarts = array_filter($lues, static fn (object $l): bool => json_decode($l->casses) !== FormesAdresse::casses($l->a) || json_decode($l->empreintes) !== FormesAdresse::empreintesEnBase($l->a));
    expect($lues)->toHaveCount(count($adresses))->and(count($adresses))->toBeGreaterThan(2000)->and(array_column($ecarts, 'a'))->toBe([]);
});

test('le refus arrive après la fiche : marquée, quelles que soient les deux écritures ; ni la voisine, ni l’homonyme', function (string $role, string $lieu, bool $enClair, string $enBase) {
    foreach (JRA_ECRITURES as $n => $refusee) {
        $domaine = "cas{$n}.test";
        $ecrire = static fn (string $a): string => str_ireplace('example.test', $domaine, $a);
        $elle = jraFiche($ecrire($enBase), $lieu);
        $ailleurs = jraFiche($ecrire($enBase), $lieu, $this->autre); // le registre vaut pour tous les espaces
        $temoins = [jraFiche($ecrire('Elodie.helene@example.test'), $lieu, nom: 'Voisine'), jraFiche($ecrire('Élodie@example.test'), $lieu, nom: 'Autre'), jraFiche("Élodie.hélène@homonyme{$n}.test", $lieu, $this->autre)];
        jraSous($role, fn () => jraRefus($ecrire($refusee), $enClair, 'vivier'));
        expect(jraMarquee($elle))->toBeFalse(); // une autre portée ne marque pas
        jraSous($role, fn () => jraRefus($ecrire($refusee), $enClair));
        expect([jraMarquee($elle), jraMarquee($ailleurs)])->toBe([true, true], $refusee)->and(array_map(jraMarquee(...), $temoins))->toBe([false, false, false]);
        DB::table('journalists')->delete();
    }
})->with(['applicatif', 'proprietaire'])->with(['la sienne', 'celle du contact'])->with([false, true])->with(JRA_ECRITURES);

test('« ß », « ı », ligature : ni la fiche ni le refus d’une personne ne touchent celle dont l’adresse est leur majuscule', function (string $role, string $lieu, string $lettre) {
    [$elle, $autrement, $voisine] = JRA_VOISINES[$lettre];
    foreach ([[$elle, [$elle, $autrement], [$voisine, strtoupper($voisine)]], [$voisine, [$voisine, strtoupper($voisine)], [$elle, $autrement]]] as $n => [$refusee, $siennes, $autres]) {
        $ecrire = static fn (string $a): string => str_ireplace('example.test', "cas{$n}.test", $a);
        $poser = fn (array $adresses): array => array_merge(...array_map(fn (string $a): array => [jraFiche($ecrire($a), $lieu), jraFiche($ecrire($a), $lieu, $this->autre)], $adresses));
        [$avantElle, $avantAutre] = [$poser($siennes), $poser($autres)];
        jraSous($role, fn () => jraRefus($ecrire($refusee), true)); // le refus arrive après les fiches
        expect(array_map(jraMarquee(...), $avantElle))->toBe([true, true, true, true])->and(array_map(jraMarquee(...), $avantAutre))->toBe([false, false, false, false]);
        DB::table('journalists')->delete();
        [$apresElle, $apresAutre] = jraSous($role, fn (): array => [$poser($siennes), $poser($autres)]); // puis avant elles
        expect(array_map(jraMarquee(...), $apresElle))->toBe([true, true, true, true])->and(array_map(jraMarquee(...), $apresAutre))->toBe([false, false, false, false]);
    }
})->with(['applicatif', 'proprietaire'])->with(['la sienne', 'celle du contact'])->with(array_keys(JRA_VOISINES));

test('la fiche arrive, change d’adresse ou est reliée après le refus : marquée', function (string $role, string $refusee, string $enBase) {
    jraRefus($refusee);
    jraRefus('Élise@example.test', portee: 'vivier');
    $contact = B::contact($this->ws, jraEntreprise($this->ws), ['email' => $enBase]);
    $modifier = fn (int $id, array $champs) => jraSous($role, fn () => B::dans($this->ws, fn () => DB::table('journalists')->where('id', $id)->update($champs)));
    [$elle, $ailleurs, $changee, $reliee, $vivier] = jraSous($role, fn (): array => [jraFiche($enBase), jraFiche($enBase, ws: $this->autre), jraFiche('Elodie.helene@example.test', nom: 'Changee'),
        jraFiche('Élodie@example.test', nom: 'Reliee'), jraFiche('Élise@example.test', nom: 'Vivier')]);
    expect(array_map(jraMarquee(...), [$elle, $ailleurs, $changee, $reliee, $vivier]))->toBe([true, true, false, false, false]);
    $modifier($changee, ['email' => $enBase]);
    $modifier($reliee, ['contact_id' => $contact]);
    expect([jraMarquee($changee), jraMarquee($reliee)])->toBe([true, true]);
})->with(['applicatif', 'proprietaire'])->with([JRA, JRA_ECRITURES[2]])->with(JRA_ECRITURES);

test('base déjà remplie : la migration marque les fiches concernées, et rien d’autre ; son retour repose les fonctions d’avant et garde les marques', function () {
    $m = jraMigration();
    $apres = jraCorps();
    $m->down();
    $avant = jraCorps();
    $photo = static fn (): array => [DB::table('journalists')->orderBy('id')->get(['id', 'workspace_id', 'email', 'contact_id', 'first_name', 'last_name', 'deleted_at', 'created_at'])->all(), DB::table('opt_out')->orderBy('id')->get()->all(), DB::table('contacts')->orderBy('id')->get()->all()];
    $concernees = [jraFiche(JRA_ECRITURES[1]), jraFiche(JRA_ECRITURES[2], 'celle du contact'), jraFiche(JRA_ECRITURES[2], ws: $this->autre), jraFiche('STRAUẞ@example.test', nom: 'Elle')];
    $temoins = [jraFiche('Elodie.helene@example.test', nom: 'Voisine'), jraFiche('Élodie@example.test', nom: 'Autre'), jraFiche('Élise@example.test', nom: 'Vivier'), jraFiche('nom@example.test', nom: 'Simple'),
        jraFiche('strauss@example.test', nom: 'Voisin'), jraFiche('ilgaz@example.test', nom: 'Voisin'), jraFiche('fiona@example.test', nom: 'Voisin'), jraFiche('weiß@example.test', nom: 'Voisin'), jraFiche('weiß@example.test', 'celle du contact', nom: 'Voisin')];
    array_map(jraRefus(...), [JRA, 'strauß@example.test', 'ılgaz@example.test', 'ﬁona@example.test', 'weiss@example.test']);
    jraRefus('Élise@example.test', portee: 'vivier');
    $deja = jraFiche('deja@example.test', nom: 'Deja');
    DB::table('journalists')->where('id', $deja)->update(['opt_out' => true]);
    expect(array_map(jraMarquee(...), $concernees))->toBe([false, false, false, false]); // le défaut, tel qu'il est avant
    $fait = $photo();

    $m->up();
    $marques = static fn (): array => [array_map(jraMarquee(...), $concernees), array_map(jraMarquee(...), [...$temoins, $deja])];
    $attendu = [[true, true, true, true], [...array_fill(0, 9, false), true]];
    expect($marques())->toBe($attendu)->and($photo())->toEqual($fait)->and(jraCorps())->toBe($apres)
        ->and(DB::table('journalists')->where('updated_at', '>', '2026-01-02')->orderBy('id')->pluck('id')->all())->toBe($concernees); // les autres lignes ne sont pas réécrites
    $m->up(); // rejouable
    expect(jraCorps())->toBe($apres);

    $m->down();
    $m->down();
    expect($marques())->toBe($attendu)->and($photo())->toEqual($fait)->and(jraCorps())->toBe($avant)->and(array_diff_assoc($avant, $apres))->toHaveCount(3)
        ->and(DB::table('pg_proc')->whereIn('proname', ['adresse_casses', 'adresse_empreintes'])->count())->toBe(0);
    $m->up();
    expect(jraCorps())->toBe($apres);
});

test('fonction changée depuis par une autre migration : celle-ci s’arrête au lieu de l’écraser', function () {
    jraMigration()->down();
    DB::unprepared((string) preg_replace('/OR j\.email = NEW\.email/', 'OR j.email IS NOT DISTINCT FROM NEW.email', jraCorps()['opt_out_atteint_journalistes']));
    expect(fn () => jraMigration()->up())->toThrow(RuntimeException::class, 'opt_out_atteint_journalistes');
});

test('rapprochement d’une transmission : le contact est retrouvé à la même adresse, dans son espace seulement', function (string $enBase) {
    $elle = B::contact($this->ws, jraEntreprise($this->ws), ['email' => trim($enBase)]);
    B::contact($this->ws, jraEntreprise($this->ws), ['email' => 'Elodie.helene@example.test']);
    B::contact($this->autre, jraEntreprise($this->autre), ['email' => trim($enBase)]);
    $lire = fn (): array => B::sousRls(fn () => B::dans($this->ws, fn () => array_column(DB::select('SELECT t.id FROM reseau_contacts_a_l_adresse(?::uuid, ?, 30) AS t(id)', [$this->ws, JRA]), 'id')));
    expect($lire())->toBe($enBase === JRA_AU_MILIEU ? [] : [$elle]); // seule écriture que la recherche ne connaît pas, comme `FormesAdresse::casses()`
})->with(JRA_ECRITURES);

test('rapprochement d’une transmission : « ß », « ı » et ligature ne rendent jamais le contact de l’autre personne', function (string $lettre) {
    [$elle, $autrement, $voisine] = JRA_VOISINES[$lettre];
    $contact = fn (string $a): int => B::contact($this->ws, jraEntreprise($this->ws), ['email' => $a]);
    [$siens, $autre] = [[$contact($elle), $contact($autrement)], [$contact($voisine), $contact(strtoupper($voisine))]];
    $lire = fn (string $a): array => B::sousRls(fn () => B::dans($this->ws, fn () => array_column(DB::select('SELECT t.id FROM reseau_contacts_a_l_adresse(?::uuid, ?, 30) AS t(id) ORDER BY 1', [$this->ws, $a]), 'id')));
    expect($lire($voisine))->toBe($autre)->and($lire($autrement))->toBe($siens)->and($lire($elle))->not->toContain(...$autre)->toContain($siens[0]);
})->with(array_keys(JRA_VOISINES));

test('le registre est lu par son index quand une fiche arrive', function () {
    DB::insert("INSERT INTO opt_out (email_hash, scope, source) SELECT encode(sha256(g::text::bytea), 'hex'), 'business', 'test' FROM generate_series(1, 5000) g");
    DB::statement('ANALYZE opt_out');
    preg_match('/IF EXISTS \((SELECT 1 FROM public\.opt_out o WHERE [^;]*?ANY\(v_empreintes\))\) THEN/', jraCorps()['journalists_opposition_existante'], $m);
    $plan = implode("\n", array_column(DB::select('EXPLAIN ' . str_replace('v_empreintes', 'public.adresse_empreintes(' . DB::getPdo()->quote(JRA) . ')', $m[1])), 'QUERY PLAN'));
    expect($plan)->toContain('idx_opt_out_scope_email_hash')->not->toContain('Seq Scan');
});
