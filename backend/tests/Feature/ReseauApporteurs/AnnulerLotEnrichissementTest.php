<?php

/**
 * MC-05 — « Annuler ce lot » pendant 90 jours. Données fictives.
 * Valeur ET origine remises · modifiée depuis = laissée et listée · créée par le lot = corbeille, sauf si quelque chose s'y est rattaché ·
 * opposition jamais annulée, valeur opposée jamais remise · journal en ajout seul · aperçu sans écriture · 409, 410 · ordre des verrous · RLS.
 */

use App\Crm\Contacts\GestesContact;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\RattachementsDepuis;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Ingest\SituationEnrichissement;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Propositions\Propositions;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    B::ouvrir();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = B::espace();
    $this->owner = B::compte($this->ws);
});

afterEach(fn () => Carbon::setTestNow());

/** @param array<string, mixed> $choix */
function mc05Appliquer(string $ws, int $enr, User $par, array $choix = []): string
{
    return app(AppliquerEnrichissement::class)->appliquer($ws, $enr, (string) $par->id, $choix);
}

/** @return array<string, mixed> */
function mc05Annuler(string $ws, string $lot, User $par, bool $apercu = false): array
{
    return app(AnnulerLotEnrichissement::class)->annuler($ws, $lot, $par, $apercu);
}

function mc05Motif(string $ws, string $lot, User $par, bool $apercu = false): string
{
    try {
        mc05Annuler($ws, $lot, $par, $apercu);
    } catch (EnrichissementRefuse $e) {
        return $e->motif;
    }

    return 'aucun';
}

/** @param list<array<string, mixed>> $lignes */
function mc05Raisons(array $lignes): array
{
    return array_column(array_map(static fn (array $l): array => ['cle' => $l['entite'] . '.' . ($l['champ'] ?? 'fiche'), 'raison' => $l['raison']], $lignes), 'raison', 'cle');
}

it('remet chaque valeur ET son origine d\'avant, avec sa date, et l\'écrit au journal en ajout seul', function (): void {
    $ws = $this->ws;
    // État déjà calculé : le lot le change (site, adresse), l'annulation le recalcule et le rend.
    $id = B::fiche($ws, ['joignabilite' => Joignabilite::SANS_CONTACT, 'denomination' => 'Ancien Nom', 'city' => null, 'postcode' => '', 'field_origins' => '{"denomination":"collected"}', 'field_origins_at' => '{"denomination":"2026-01-02T03:04:05+00:00"}']);
    $contact = B::contact($ws, $id, ['person_key' => 'ancienne-cle', 'joignabilite' => Joignabilite::SANS_CONTACT]);
    $sans = array_flip(['updated_at', 'quality_score']);
    $photo = fn (): array => [array_diff_key((array) B::lire($ws, 'companies', ['id' => $id]), $sans), array_diff_key((array) B::lire($ws, 'contacts', ['id' => $contact]), $sans)];
    $avant = $photo();
    $enr = B::file($ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']);
    $lot = mc05Appliquer($ws, $enr, $this->owner, ['conflits_acceptes' => ['entreprise' => ['denomination']]]);
    expect(B::lire($ws, 'companies', ['id' => $id])->denomination)->toBe('Exemple SAS')->and($photo())->not->toBe($avant)
        ->and(B::lire($ws, 'companies', ['id' => $id])->joignabilite)->toBe(Joignabilite::EMAIL_NON_VERIFIE);
    $lignesAvant = B::journal($ws, $lot);

    $r = mc05Annuler($ws, $lot, $this->owner);

    expect($photo())->toBe($avant)->and($r['laissees'])->toBe([])->and(B::lire($ws, 'reseau_enrichissements', ['id' => $enr])->statut)->toBe('annulee');
    $apres = B::journal($ws, $lot);
    $nouvelles = array_slice($apres, count($lignesAvant));
    expect(array_slice($apres, 0, count($lignesAvant)))->toEqual($lignesAvant)
        ->and(array_unique(array_column($nouvelles, 'geste')))->toBe(['annulation'])
        ->and(array_column($nouvelles, 'par'))->each->toBe((string) $this->owner->id)
        ->and(array_column($nouvelles, 'champ'))->toContain('denomination')->toContain('city')->toContain('email')->toContain('person_key');
    // La provenance reste : elle dit d'où vient ce qui a été vu, et rien ne la supprime jamais.
    expect(B::lire($ws, 'contacts_provenances_tiers', ['contact_id' => $contact]))->not->toBeNull();
});

it('valeur modifiée depuis : laissée telle quelle et listée, le reste du lot est remis', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['city' => null, 'postcode' => null]);
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null), $this->owner);
    B::dans($ws, fn () => DB::table('companies')->where('id', $id)->update(['city' => 'Lyon']));

    $r = mc05Annuler($ws, $lot, $this->owner);

    $f = B::lire($ws, 'companies', ['id' => $id]);
    expect($f->city)->toBe('Lyon')->and($f->postcode)->toBeNull()->and($f->website)->toBeNull()->and($f->website_method)->toBeNull()
        ->and(mc05Raisons($r['laissees']))->toBe(['entreprise.city' => 'modifiee_depuis'])
        ->and($r['laissees'][0]['message'])->toBe('modifiée depuis, laissée telle quelle');
});

it('même valeur mais confirmée depuis par un humain : son origine a changé, elle est laissée', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws);
    $contact = B::contact($ws, $id);
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']), $this->owner);
    B::dans($ws, fn () => app(GestesContact::class)->modifier($ws, $contact, ['phone' => '0600000000']));

    $r = mc05Annuler($ws, $lot, $this->owner);

    $c = B::lire($ws, 'contacts', ['id' => $contact]);
    expect($c->phone)->toBe('0600000000')->and($c->email)->toBeNull()->and($c->email_status)->toBeNull()->and($c->person_key)->toBeNull()
        ->and(mc05Raisons($r['laissees']))->toBe(['personne.phone' => 'modifiee_depuis']);
});

it('l\'état de vérification suit son adresse : adresse retirée, statut remis ; adresse gardée, statut gardé', function (string $nouvelle, ?string $email, ?string $statut): void {
    $ws = $this->ws;
    $id = B::fiche($ws);
    $contact = B::contact($ws, $id);
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']), $this->owner);
    B::dans($ws, fn () => DB::table('contacts')->where('id', $contact)->update(['email' => $nouvelle, 'email_status' => 'valid']));
    mc05Annuler($ws, $lot, $this->owner);
    $c = B::lire($ws, 'contacts', ['id' => $contact]);
    expect($c->email)->toBe($email)->and($c->email_status)->toBe($statut)->and($c->person_key === null)->toBe($email === null);
})->with(['vérifiée depuis' => ['jeanne@exemple.test', null, null], 'changée depuis' => ['autre@exemple.test', 'autre@exemple.test', 'valid']]);

it('fiche et personne créées par le lot : corbeille, jamais supprimées', function (): void {
    $ws = $this->ws;
    $lot = mc05Appliquer($ws, B::file($ws), $this->owner);
    $r = mc05Annuler($ws, $lot, $this->owner);
    $f = B::lire($ws, 'companies', ['siren' => B::SIREN]);
    $c = B::lire($ws, 'contacts', ['company_id' => $f->id]);
    expect($f->deleted_at)->not->toBeNull()->and($c->deleted_at)->not->toBeNull()->and($f->denomination)->toBe('Exemple SAS')->and($c->email)->toBe('jeanne@exemple.test')
        ->and(array_column($r['corbeille'], 'entite'))->toBe(['personne', 'entreprise'])
        // Restaurable par la corbeille de la console, comme tout contact retiré par un humain (l'entreprise d'abord).
        ->and(json_decode($c->metadata, true))->toHaveKey('retire_console_le');
});

it('quelque chose s\'est rattaché depuis : la fiche reste, et l\'entreprise reste avec sa personne', function (Closure $rattacher, bool $personneReste): void {
    $ws = $this->ws;
    $lot = mc05Appliquer($ws, B::file($ws), $this->owner);
    $f = (int) B::lire($ws, 'companies', ['siren' => B::SIREN])->id;
    $c = (int) B::lire($ws, 'contacts', ['company_id' => $f])->id;
    B::dans($ws, fn () => $rattacher($ws, $f, $c, $this->owner));

    $r = mc05Annuler($ws, $lot, $this->owner);

    expect(B::lire($ws, 'companies', ['id' => $f])->deleted_at)->toBeNull()
        ->and(B::lire($ws, 'contacts', ['id' => $c])->deleted_at === null)->toBe($personneReste)
        ->and(mc05Raisons($r['laissees'])['entreprise.fiche'])->toBe('rattachee_depuis');
})->with([
    'une note sur la personne' => [fn (string $ws, int $f, int $c, User $u) => DB::table('activities')->insert(['workspace_id' => $ws, 'contact_id' => $c, 'user_id' => $u->id, 'type' => 'note', 'created_at' => now()]), true],
    'une autre personne' => [fn (string $ws, int $f) => B::contact($ws, $f, ['last_name' => 'Autre']), false],
    'une étiquette' => [function (string $ws, int $f): void {
        $tag = DB::table('tags')->insertGetId(['workspace_id' => $ws, 'slug' => 'test-mc05', 'name' => 'Test', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('company_tag')->insert(['company_id' => $f, 'tag_id' => $tag, 'workspace_id' => $ws]);
    }, false],
    'une autre transmission' => [fn (string $ws, int $f, int $c) => DB::table('contacts_provenances_tiers')->insert(['workspace_id' => $ws, 'contact_id' => $c, 'origine' => 'apporteur', 'reference_externe' => 'site:transmission:autre', 'recu_le' => now()]), true],
]);

it('personne créée par le lot puis corrigée à la main : laissée, son entreprise aussi', function (): void {
    $ws = $this->ws;
    $lot = mc05Appliquer($ws, B::file($ws), $this->owner);
    $c = (int) B::lire($ws, 'contacts', ['last_name' => 'Exemple'])->id;
    B::dans($ws, fn () => DB::table('contacts')->where('id', $c)->update(['phone' => '0600000001', 'field_origins' => '{"phone":"declared"}']));
    $r = mc05Annuler($ws, $lot, $this->owner);
    expect(B::lire($ws, 'contacts', ['id' => $c])->deleted_at)->toBeNull()
        ->and(mc05Raisons($r['laissees']))->toBe(['personne.fiche' => 'modifiee_depuis', 'entreprise.fiche' => 'rattachee_depuis']);
});

it('opposition arrivée depuis : rien n\'est remis sur la personne, l\'opposition reste, la file est vidée', function (Closure $opposer): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['city' => null]);
    $contact = B::contact($ws, $id);
    $enr = B::file($ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']);
    $lot = mc05Appliquer($ws, $enr, $this->owner);
    B::dans($ws, fn () => $opposer($ws, $contact));
    RecalculCible::fiches([$id], $ws); // comme après toute opposition réelle : l'état d'avant est déjà le bon
    $avant = (array) B::lire($ws, 'contacts', ['id' => $contact]);

    $r = mc05Annuler($ws, $lot, $this->owner);

    $ligne = B::lire($ws, 'reseau_enrichissements', ['id' => $enr]);
    expect((array) B::lire($ws, 'contacts', ['id' => $contact]))->toBe($avant)
        ->and(array_unique(array_values(mc05Raisons($r['laissees']))))->toBe(['opposee_depuis'])
        ->and(B::lire($ws, 'companies', ['id' => $id])->city)->toBeNull()
        ->and($ligne->statut)->toBe('opposee')->and($ligne->charge)->toBe('{}')->and($ligne->candidats)->toBe('[]')
        ->and(mc05Motif($ws, $lot, $this->owner))->toBe(EnrichissementRefuse::LOT_DEJA_ANNULE);
})->with([
    'adresse' => [fn () => DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test'])],
    'ne pas appeler' => [fn (string $ws, int $c) => EcartTelephone::marquerFiche($ws, $c)],
]);

it('l\'ancienne valeur a été opposée depuis : jamais remise', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws);
    $contact = B::contact($ws, $id, ['phone' => '0600000009']);
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']), $this->owner, ['conflits_acceptes' => ['personne' => ['phone']]]);
    expect(B::lire($ws, 'contacts', ['id' => $contact])->phone)->toBe('0600000000');
    DB::table('opt_out')->insert(['phone' => '+33 6 00 00 00 09', 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    $r = mc05Annuler($ws, $lot, $this->owner);
    expect(B::lire($ws, 'contacts', ['id' => $contact])->phone)->toBe('0600000000')->and(mc05Raisons($r['laissees'])['personne.phone'])->toBe('opposee_depuis');
});

it('entreprise opposée par le SIREN que le lot avait posé : le SIREN reste, sinon l\'opposition ne la verrait plus', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['siren' => null, 'foreign_id' => 'ancrage-test-5', 'city' => null]);
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null), $this->owner);
    B::dans($ws, fn () => app(RegistreOppositionManuel::class)->inscrire($ws, 'organisation', B::SIREN, 'test', 'test'));
    mc05Annuler($ws, $lot, $this->owner);
    expect(B::lire($ws, 'companies', ['id' => $id])->siren)->toBe(B::SIREN);
});

it('personne créée par le lot puis opposée : à la corbeille, son opposition reste entière', function (): void {
    $ws = $this->ws;
    $lot = mc05Appliquer($ws, B::file($ws), $this->owner);
    $c = (int) B::lire($ws, 'contacts', ['last_name' => 'Exemple'])->id;
    B::dans($ws, fn () => EcartTelephone::marquerFiche($ws, $c));
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    mc05Annuler($ws, $lot, $this->owner);
    expect(B::lire($ws, 'contacts', ['id' => $c])->deleted_at)->not->toBeNull()
        ->and(B::dans($ws, fn () => EcartTelephone::marquee($ws, $c)))->toBeTrue()
        ->and(B::dans($ws, fn () => (new StatutOpposition)->pourLignes($ws, [['email' => 'jeanne@exemple.test', 'siren' => null]]))[0]['opposee'])->toBeTrue()
        ->and(DB::table('opt_out')->count())->toBe(1);
});

it('les propositions encore ouvertes du lot sont refermées ; celles des autres ne bougent pas', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom']);
    $file = fn (string $ville): int => B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null, ['denomination' => 'Nom ' . $ville]);
    $lot = mc05Appliquer($ws, $file('Un'), $this->owner);
    mc05Appliquer($ws, $file('Deux'), $this->owner);
    mc05Annuler($ws, $lot, $this->owner);
    expect(B::dans($ws, fn () => DB::table('propositions_champs')->where('champ', 'denomination')->orderBy('id')->pluck('statut')->all()))->toBe(['refusee', 'en_attente']);
});

it('plusieurs transmissions sous un même lot : remontées dans l\'ordre inverse', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom', 'city' => null]);
    $file = fn (string $nom): int => B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null, ['denomination' => $nom]);
    $accepter = ['conflits_acceptes' => ['entreprise' => ['denomination']]];
    $lot = mc05Appliquer($ws, $file('Nom B'), $this->owner, $accepter);
    expect(mc05Appliquer($ws, $file('Nom C'), $this->owner, $accepter + ['lot' => $lot]))->toBe($lot)
        ->and(B::lire($ws, 'companies', ['id' => $id])->denomination)->toBe('Nom C');
    $r = mc05Annuler($ws, $lot, $this->owner);
    $f = B::lire($ws, 'companies', ['id' => $id]);
    expect($f->denomination)->toBe('Ancien Nom')->and($f->city)->toBeNull()->and(json_decode($f->field_origins, true))->toBe([])->and($r['laissees'])->toBe([]);
});

it('transmissions validées dans l\'ordre inverse de leurs numéros : c\'est l\'ordre des validations qui compte', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom', 'city' => null]);
    $file = fn (string $nom): int => B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null, ['denomination' => $nom]);
    $accepter = ['conflits_acceptes' => ['entreprise' => ['denomination']]];
    [$dix, $vingt] = [$file('Nom A'), $file('Nom B')];
    $lot = mc05Appliquer($ws, $vingt, $this->owner, $accepter);
    mc05Appliquer($ws, $dix, $this->owner, $accepter + ['lot' => $lot]);
    $r = mc05Annuler($ws, $lot, $this->owner);
    $f = B::lire($ws, 'companies', ['id' => $id]);
    expect($f->denomination)->toBe('Ancien Nom')->and($f->city)->toBeNull()->and($r['laissees'])->toBe([])->and(json_decode($f->field_origins, true))->toBe([]);
});

it('deux lots sur un même champ : annuler le premier puis le second ne remet pas la valeur du premier', function (array $ordre): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom', 'field_origins' => '{"denomination":"declared"}', 'field_origins_at' => '{"denomination":"2026-01-02T03:04:05+00:00"}']);
    $accepter = ['conflits_acceptes' => ['entreprise' => ['denomination']]];
    $lots = array_map(fn (string $nom): string => mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null, ['denomination' => $nom]), $this->owner, $accepter), ['Nom A', 'Nom B']);
    foreach ($ordre as $i) {
        $r = mc05Annuler($ws, $lots[$i], $this->owner);
    }
    $f = B::lire($ws, 'companies', ['id' => $id]);
    expect($f->denomination)->toBe('Ancien Nom')->and(json_decode($f->field_origins, true))->toBe(['denomination' => 'declared'])
        ->and(json_decode($f->field_origins_at, true))->toBe(['denomination' => '2026-01-02T03:04:05+00:00'])->and($r['laissees'])->toBe([]);
})->with(['premier puis second' => [[0, 1]], 'second puis premier' => [[1, 0]]]);

it('fiche créée par un lot, retenue par un second : elle part à la corbeille quand les deux sont annulés', function (array $ordre): void {
    $ws = $this->ws;
    $lots = [mc05Appliquer($ws, B::file($ws, [], ['email' => null]), $this->owner)];
    $c = B::lire($ws, 'contacts', ['last_name' => 'Exemple']);
    $lots[] = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats((int) $c->company_id, (int) $c->id), 'action_proposee' => 'mettre_a_jour']), $this->owner);
    expect(B::lire($ws, 'contacts', ['id' => $c->id])->email)->toBe('jeanne@exemple.test');
    mc05Annuler($ws, $lots[$ordre[0]], $this->owner);
    expect(B::lire($ws, 'contacts', ['id' => $c->id])->deleted_at)->toBeNull();
    $r = mc05Annuler($ws, $lots[$ordre[1]], $this->owner);
    expect(B::lire($ws, 'contacts', ['id' => $c->id])->deleted_at)->not->toBeNull()->and(B::lire($ws, 'companies', ['id' => $c->company_id])->deleted_at)->not->toBeNull()
        ->and($r['laissees'])->toBe([]);
})->with(['premier puis second' => [[0, 1]], 'second puis premier' => [[1, 0]]]);

it('fiche créée par le lot puis changée sans que son origine le dise : l\'empreinte de création le voit, elle reste', function (): void {
    $ws = $this->ws;
    $lot = mc05Appliquer($ws, B::file($ws), $this->owner);
    $c = (int) B::lire($ws, 'contacts', ['last_name' => 'Exemple'])->id;
    B::dans($ws, fn () => DB::table('contacts')->where('id', $c)->update(['phone' => '0600000001']));
    $creation = array_values(array_filter(B::journal($ws, $lot), fn (stdClass $j): bool => $j->geste === 'fiche_creee' && $j->entite === 'personne'))[0];
    expect($creation->valeur_apres)->toContain('"phone"')->not->toContain('0600000000')->not->toContain('Exemple')->not->toContain('jeanne'); // jamais une valeur en clair
    $r = mc05Annuler($ws, $lot, $this->owner);
    expect(B::lire($ws, 'contacts', ['id' => $c])->deleted_at)->toBeNull()->and(mc05Raisons($r['laissees'])['personne.fiche'])->toBe('modifiee_depuis');
});

it('une ligne du lot est opposée ou effacée entre-temps : son état reste, le reste du lot s\'annule', function (string $statut): void {
    $ws = $this->ws;
    $a = B::fiche($ws, ['city' => null]);
    $b = B::fiche($ws, ['city' => null, 'siren' => '987654324']);
    $file = fn (int $id, string $siren): int => B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null, ['siren' => $siren]);
    [$un, $deux] = [$file($a, B::SIREN), $file($b, '987654324')];
    $lot = mc05Appliquer($ws, $un, $this->owner);
    mc05Appliquer($ws, $deux, $this->owner, ['lot' => $lot]);
    B::dans($ws, fn () => DB::table('reseau_enrichissements')->where('id', $un)->update(['statut' => $statut, 'charge' => '{}', 'candidats' => '[]']));
    $avant = (array) B::lire($ws, 'reseau_enrichissements', ['id' => $un]);
    mc05Annuler($ws, $lot, $this->owner);
    expect((array) B::lire($ws, 'reseau_enrichissements', ['id' => $un]))->toBe($avant)->and(B::lire($ws, 'reseau_enrichissements', ['id' => $deux])->statut)->toBe('annulee')
        ->and(B::lire($ws, 'companies', ['id' => $a])->city)->toBeNull()->and(B::lire($ws, 'companies', ['id' => $b])->city)->toBeNull();
})->with(['opposee', 'effacee']);

it('opposition arrivée depuis : annuler ferme tout le carnet de la personne, et le lot reste lisible au journal', function (): void {
    $ws = $this->ws;
    $carnet = 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000c9';
    [$un, $deux] = [B::file($ws), B::file($ws, [], ['email' => 'autre@exemple.test', 'telephone' => null])];
    B::dans($ws, fn () => DB::update("UPDATE reseau_enrichissements SET charge = jsonb_set(charge, '{carnet_ref}', to_jsonb(?::text))", [$carnet]));
    $lot = mc05Appliquer($ws, $un, $this->owner);
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    mc05Annuler($ws, $lot, $this->owner);
    foreach ([$un, $deux] as $enr) {
        $l = B::lire($ws, 'reseau_enrichissements', ['id' => $enr]);
        expect($l->statut)->toBe('opposee')->and($l->charge)->toBe('{}')->and($l->lot_id)->toBe(ReseauEnrichissementIngest::empreinteCarnet($carnet));
    }
    $vu = B::dans($ws, fn (): array => app(SituationEnrichissement::class)->journal($ws, 1, 50))['data'];
    expect(array_column($vu, 'lot_id'))->toBe([$lot])
        // La marque du carnet n'est pas un lot : on ne peut pas l'annuler.
        ->and(mc05Motif($ws, ReseauEnrichissementIngest::empreinteCarnet($carnet), $this->owner))->toBe(EnrichissementRefuse::INTROUVABLE);
});

it('une ligne du lot a perdu son numéro de lot en devenant opposée : ce qu\'elle avait écrit est remonté quand même', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['city' => null]);
    $enr = B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null);
    $lot = mc05Appliquer($ws, $enr, $this->owner);
    B::dans($ws, fn () => app(AppliquerEnrichissement::class)->ecarter($ws, $enr, 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000ca'));
    mc05Annuler($ws, $lot, $this->owner);
    expect(B::lire($ws, 'companies', ['id' => $id])->city)->toBeNull()->and(mc05Motif($ws, $lot, $this->owner))->toBe(EnrichissementRefuse::LOT_DEJA_ANNULE);
});

it('une même transmission validée dans deux lots : seules les propositions ouvertes par CE lot sont refermées', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom']);
    $sujet = 'site:transmission:00000000-0000-4000-8000-0000000000b1';
    $lots = array_map(fn (string $nom): string => mc05Appliquer($ws, B::file($ws, ['subject_ref' => $sujet, 'candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null, ['denomination' => $nom]), $this->owner), ['Nom Un', 'Nom Deux']);
    expect(mc05Annuler($ws, $lots[0], $this->owner)['propositions_refermees'])->toBe(1)
        ->and(B::dans($ws, fn () => DB::table('propositions_champs')->orderBy('id')->pluck('statut', 'valeur_proposee')->all()))->toBe(['Nom Un' => 'refusee', 'Nom Deux' => 'en_attente']);
});

it('même valeur proposée par deux lots : la proposition reste tant qu\'un des deux est valide', function (array $ordre): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom']);
    $lots = array_map(fn (): string => mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null), $this->owner), [0, 1]);
    $statut = fn (): array => B::dans($ws, fn () => DB::table('propositions_champs')->pluck('statut')->all());
    mc05Annuler($ws, $lots[$ordre[0]], $this->owner);
    expect($statut())->toBe(['en_attente']);
    mc05Annuler($ws, $lots[$ordre[1]], $this->owner);
    expect($statut())->toBe(['refusee']);
})->with(['premier puis second' => [[0, 1]], 'second puis premier' => [[1, 0]]]);

it('proposition ouverte par un autre canal, seulement retrouvée par le lot : jamais refermée', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom']);
    B::dans($ws, fn () => app(Propositions::class)->proposer($ws, 'entreprise', $id, 'denomination', 'Exemple SAS', 'societe', 'autre-canal'));
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null), $this->owner);
    expect(mc05Annuler($ws, $lot, $this->owner)['propositions_refermees'])->toBe(0)->and(B::lire($ws, 'propositions_champs', ['champ' => 'denomination'])->statut)->toBe('en_attente');
});

it('proposition du lot acceptée ensuite par un humain : sa décision reste, et l\'annulation le dit', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom']);
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null), $this->owner);
    B::dans($ws, function () use ($ws, $id): void {
        $p = (int) DB::table('propositions_champs')->where('champ', 'denomination')->value('id');
        app(Propositions::class)->accepter($ws, $p, $this->owner, Propositions::empreinte('entreprise', DB::table('companies')->where('id', $id)->first(), 'denomination'));
    });
    $r = mc05Annuler($ws, $lot, $this->owner);
    expect(B::lire($ws, 'companies', ['id' => $id])->denomination)->toBe('Exemple SAS')->and(mc05Raisons($r['laissees'])['entreprise.denomination'])->toBe('acceptee_depuis');
});

it('aperçu : dit exactement ce que ferait l\'annulation, sans rien écrire', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['city' => null, 'denomination' => 'Ancien Nom']);
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour']), $this->owner);
    B::dans($ws, fn () => DB::table('companies')->where('id', $id)->update(['city' => 'Lyon']));
    $avant = B::photo($ws);
    $ecritures = [];
    DB::listen(function ($q) use (&$ecritures): void {
        if (preg_match('/^\s*(insert|update|delete)\b|for update|advisory/i', $q->sql) === 1) {
            $ecritures[] = $q->sql;
        }
    });
    $apercu = mc05Annuler($ws, $lot, $this->owner, true);
    expect($ecritures)->toBe([])->and(B::photo($ws))->toBe($avant);
    $fait = mc05Annuler($ws, $lot, $this->owner);
    expect(array_diff_key($apercu, ['apercu' => 1]))->toBe(array_diff_key($fait, ['apercu' => 1]))->and($apercu['apercu'])->toBeTrue()->and($fait['apercu'])->toBeFalse();
});

it('déjà annulé, plus de 90 jours, inconnu, canal fermé : refus sans rien écrire, aperçu compris', function (): void {
    $ws = $this->ws;
    Carbon::setTestNow('2026-06-01 10:00:00');
    $lot = mc05Appliquer($ws, B::file($ws), $this->owner);
    $deux = mc05Appliquer($ws, B::file($ws, [], null, ['siren' => '987654321', 'denomination' => 'Autre SAS']), $this->owner);
    Carbon::setTestNow('2026-08-30 10:00:00'); // 90 jours pile : encore permis
    mc05Annuler($ws, $lot, $this->owner);
    foreach ([true, false] as $apercu) {
        expect(mc05Motif($ws, $lot, $this->owner, $apercu))->toBe(EnrichissementRefuse::LOT_DEJA_ANNULE)
            ->and(mc05Motif($ws, (string) Str::uuid(), $this->owner, $apercu))->toBe(EnrichissementRefuse::INTROUVABLE)
            ->and(mc05Motif(B::espace(), $deux, $this->owner, $apercu))->toBe(EnrichissementRefuse::INTROUVABLE);
    }
    Carbon::setTestNow('2026-08-30 10:00:01');
    $avant = B::photo($ws);
    expect(mc05Motif($ws, $deux, $this->owner))->toBe(EnrichissementRefuse::LOT_TROP_ANCIEN)->and(mc05Motif($ws, $deux, $this->owner, true))->toBe(EnrichissementRefuse::LOT_TROP_ANCIEN);
    config(['crm.ingest.reseau_enrichissements_enabled' => false]);
    expect(mc05Motif($ws, $deux, $this->owner))->toBe(EnrichissementRefuse::FERME)->and(B::photo($ws))->toBe($avant);
});

it('valeurs du journal effacées (RGPD) : la fiche est laissée, jamais remplie par « [effacé] »', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['city' => null]);
    $enr = B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null);
    $lot = mc05Appliquer($ws, $enr, $this->owner);
    B::dans($ws, fn () => DB::select("SELECT reseau_enrichissements_journal_effacer(now() + interval '1 day', ?)", [$enr]));
    $r = mc05Annuler($ws, $lot, $this->owner);
    expect(B::lire($ws, 'companies', ['id' => $id])->city)->toBe('Paris')->and(mc05Raisons($r['laissees'])['entreprise.city'])->toBe('journal_efface');
});

it('verrous dans le même ordre que MC-04 : espace, file, entreprise, personnes', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['city' => null]);
    $contact = B::contact($ws, $id);
    $ordre = [];
    DB::listen(function ($q) use (&$ordre): void {
        if (str_contains($q->sql, 'pg_advisory_xact_lock(hashtextextended')) {
            $ordre[] = 'espace';
        } elseif (preg_match('/from "(\w+)".*for update/', $q->sql, $m) === 1) {
            $ordre[] = $m[1];
        }
    });
    $verrous = ['espace', 'reseau_enrichissements', 'companies', 'contacts'];
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']), $this->owner);
    expect(array_values(array_unique(array_intersect($ordre, $verrous))))->toBe($verrous);
    $ordre = [];
    mc05Annuler($ws, $lot, $this->owner);
    expect(array_values(array_unique(array_intersect($ordre, $verrous))))->toBe($verrous);
});

it('propositions puis fiches, à la validation comme à l\'annulation : le même ordre que l\'écran des propositions', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['denomination' => 'Ancien Nom']);
    $contact = B::contact($ws, $id, ['phone' => '0600000009']);
    $file = fn (): int => B::file($ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']);
    $ordre = [];
    DB::listen(function ($q) use (&$ordre): void {
        if (preg_match('/from "(propositions_champs|companies|contacts)".*for update/', $q->sql, $m) === 1) {
            $ordre[] = $m[1];
        }
    });
    mc05Appliquer($ws, $file(), $this->owner); // ouvre les propositions
    $ordre = [];
    $lot = mc05Appliquer($ws, $file(), $this->owner, ['conflits_acceptes' => ['personne' => ['phone']]]);
    expect($ordre[0])->toBe('propositions_champs')->and(array_values(array_unique($ordre)))->toBe(['propositions_champs', 'companies', 'contacts']);
    $ordre = [];
    mc05Annuler($ws, $lot, $this->owner);
    expect(array_values(array_unique($ordre)))->toBe(['propositions_champs', 'companies', 'contacts']);
});

it('sous le rôle applicatif (RLS) : annule dans son espace, lit chaque table de rattachement, ne voit pas le lot d\'un autre', function (): void {
    $ws = $this->ws;
    $lot = mc05Appliquer($ws, B::file($ws), $this->owner);
    $autre = B::espace();
    B::sousRls(function () use ($ws, $lot, $autre): void {
        expect(mc05Motif($autre, $lot, $this->owner))->toBe(EnrichissementRefuse::INTROUVABLE);
        mc05Annuler($ws, $lot, $this->owner);
    });
    expect(B::lire($ws, 'companies', ['siren' => B::SIREN])->deleted_at)->not->toBeNull();
});

it('GARDE : toute table qui désigne une entreprise ou une personne est connue des rattachements', function (): void {
    $cles = fn (string $table): array => array_values(array_unique(array_column(DB::select(
        "SELECT t.relname || '.' || a.attname AS ref FROM pg_constraint k JOIN pg_class t ON t.oid = k.conrelid JOIN pg_class r ON r.oid = k.confrelid
         JOIN pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = ANY(k.conkey) WHERE k.contype = 'f' AND r.relname = ? AND a.attname <> 'workspace_id' ORDER BY 1",
        [$table],
    ), 'ref')));
    $colonnes = fn (array $noms): array => array_column(DB::select(
        "SELECT c.table_name || '.' || c.column_name AS ref FROM information_schema.columns c JOIN information_schema.tables t USING (table_schema, table_name)
         WHERE c.table_schema = 'public' AND t.table_type = 'BASE TABLE' AND c.column_name = ANY(?::text[]) ORDER BY 1",
        ['{' . implode(',', $noms) . '}'],
    ), 'ref');
    expect($cles('contacts'))->toContain('deals.primary_contact_id')->and($colonnes(['contact_id']))->toContain('pl_prospects.contact_id'); // témoins
    expect(array_diff([...$cles('contacts'), ...$colonnes(['contact_id'])], RattachementsDepuis::colonnes('personne'), array_keys(RattachementsDepuis::HORS_CONTROLE)))->toBe([])
        ->and(array_diff([...$cles('companies'), ...$colonnes(['company_id', 'entreprise_id'])], RattachementsDepuis::colonnes('entreprise'), array_keys(RattachementsDepuis::HORS_CONTROLE)))->toBe([])
        ->and(array_diff(FusionFiches::REFERENCES, RattachementsDepuis::colonnes('entreprise')))->toBe([]);
});

it('la commune affichée suit la ville acceptée, puis revient avec elle à l\'annulation', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['city' => 'Ancienne Ville', 'city_name' => 'Ancienne Ville']);
    $contact = B::contact($ws, $id);
    $enr = B::file($ws, ['candidats' => B::candidats($id, $contact), 'action_proposee' => 'mettre_a_jour']);
    $lot = mc05Appliquer($ws, $enr, $this->owner, ['conflits_acceptes' => ['entreprise' => ['city']]]);
    $apres = B::lire($ws, 'companies', ['id' => $id]);
    expect($apres->city)->not->toBe('Ancienne Ville')->and($apres->city_name)->toBe($apres->city);

    mc05Annuler($ws, $lot, $this->owner);

    $remise = B::lire($ws, 'companies', ['id' => $id]);
    expect([$remise->city, $remise->city_name])->toBe(['Ancienne Ville', 'Ancienne Ville']);
});

it('ville vide et commune déjà affichée avant le lot : l\'annulation garde la commune', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['city' => null, 'city_name' => 'Paris']);
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null), $this->owner);
    expect(B::lire($ws, 'companies', ['id' => $id])->city)->toBe('Paris');

    mc05Annuler($ws, $lot, $this->owner);

    $remise = B::lire($ws, 'companies', ['id' => $id]);
    expect([$remise->city, $remise->city_name])->toBe([null, 'Paris']);
});

it('ville vide remplie : la commune affichée suit, puis revient à l\'annulation', function (): void {
    $ws = $this->ws;
    $id = B::fiche($ws, ['city' => null, 'city_name' => 'Ancienne Commune']);
    $lot = mc05Appliquer($ws, B::file($ws, ['candidats' => B::candidats($id), 'action_proposee' => 'mettre_a_jour'], null), $this->owner);
    $apres = B::lire($ws, 'companies', ['id' => $id]);
    expect([$apres->city, $apres->city_name])->toBe(['Paris', 'Paris']);

    $r = mc05Annuler($ws, $lot, $this->owner);

    $remise = B::lire($ws, 'companies', ['id' => $id]);
    expect([$remise->city, $remise->city_name])->toBe([null, 'Ancienne Commune'])->and($r['laissees'])->toBe([]);
});
