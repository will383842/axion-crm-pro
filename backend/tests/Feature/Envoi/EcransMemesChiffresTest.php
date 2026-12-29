<?php

use App\Envoi\Campagnes\LectureCampagnes;
use App\Envoi\Chauffe\PhrasePauses;
use App\Envoi\Resultats\DepotResultats;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\LienCampagneSequence;

/* Un même fait donne le même chiffre et le même état sur tous les écrans d'envoi. Données fictives. */
uses(BaseRoutesEnvoi::class);

beforeEach(fn () => Carbon::setTestNow('2026-11-11 10:00:00'));
afterEach(fn () => Carbon::setTestNow());

const EMC = '/api/v1/envoi';

function emcBoite(string $ws, string $adresse, string $etat = 'active'): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'adresse' => $adresse, 'hote' => 'smtp.example.test', 'port' => 587,
        'identifiants_chiffres' => 'x', 'etat' => $etat, 'limite_jour' => 30, 'limite_heure' => 5] + ($etat === 'en_pause' ? ['pause_motif' => 'suspension_manuelle'] : []));

    return $id;
}

/** Campagne programmée avec sa séquence et une personne inscrite. @return array{campagne: string, inscription: string} */
function emcCampagne(string $ws, string $boite, string $nom, string $echeance): array
{
    static $n = 0;
    $n++;
    $c = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $c, 'workspace_id' => $ws, 'nom' => $nom, 'cible' => json_encode(['type' => 'liste', 'reference' => 'x', 'libelle' => 'Liste fictive']),
        'boites' => '{' . $boite . '}', 'nb_etapes' => 2, 'cree_par' => 'responsable', 'saisie' => json_encode(['contenu' => ['sequence' => []]])]);
    DB::table('envoi_campagnes')->where('id', $c)->update(['statut' => 'a_valider', 'version' => 2]);
    DB::table('envoi_campagnes')->where('id', $c)->update(['statut' => 'programmee', 'version' => 3]);
    $seq = LienCampagneSequence::poser(DB::connection(), $ws, $c, 3, 2)['sequence'];
    $i = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert(['id' => $i, 'workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => $n, 'entreprise_id' => $n, 'boite_id' => $boite,
        'empreinte_adresse' => str_pad(dechex($n), 64, 'a', STR_PAD_LEFT), 'statut' => 'active', 'prochaine_echeance' => $echeance, 'version_figee' => '{}']);

    return ['campagne' => $c, 'inscription' => $i, 'sequence' => $seq];
}

function emcParti(string $ws, string $inscription, int $etape, string $le): void
{
    $u = (string) Str::uuid();
    DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $inscription, 'etape' => $etape, 'statut' => 'envoye', 'message_id' => "m-{$u}@example.test", 'id_injection' => $u, 'maj_le' => $le]);
}

test('Santé, Boîtes, Adresses et Domaines : même état, même quota, même total possible', function () {
    $ws = $this->espace(true);
    $a = emcBoite($ws->id, 'a@emc.example');
    emcBoite($ws->id, 'b@emc.example', 'en_pause');
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws->id, 'nom' => 'emc.example', 'achete_le' => '2026-01-01']);
    DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws->id, 'domaine' => 'emc.example', 'controle_le' => now(), 'pret' => false]);
    $this->actingAs($this->compte($ws, 'owner'));
    $sante = $this->getJson(EMC . '/sante')->assertOk()->json();
    $boites = $this->getJson(EMC . '/boites')->assertOk()->json();
    $adresses = $this->getJson(EMC . '/boites/adresses')->assertOk()->json('data');
    $domaine = $this->getJson(EMC . '/domaines')->assertOk()->json('data.0');
    $creation = $this->getJson(EMC . '/creation/boites')->assertOk()->json('data');

    $vues = fn (array $l): array => collect($l)->mapWithKeys(fn (array $b): array => [$b['adresse'] => [$b['etat'], $b['statut'], $b['quota_jour']]])->sortKeys()->all();
    expect($vues($boites['data']))->toBe($vues($sante['boites']))
        ->and($vues($boites['data'])['a@emc.example'])->toBe(['rouge', 'ralentie', 10])
        ->and(collect($adresses)->pluck('limite_envoi', 'adresse')->sortKeys()->all())->toBe(['a@emc.example' => 10, 'b@emc.example' => 10])
        ->and(collect($creation)->pluck('quota_jour', 'adresse')->sortKeys()->all())->toBe(['a@emc.example' => 10, 'b@emc.example' => 10])
        ->and($boites['volume_jour']['possibles'])->toBe(10)->and($sante['volume_jour']['possibles'])->toBe(10)
        ->and($domaine['etat'])->toBe('rouge')->and($sante['domaines'][0]['etat'])->toBe('rouge')
        ->and($domaine['listes_noires_controlees'])->toBeFalse()
        ->and(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/boites', 'get', 200, $boites))->toBe([]);
    // Un plafond d'espace plus bas borne les deux écrans, et se nomme.
    DB::table('envoi_reglages')->insert(['workspace_id' => $ws->id, 'cle' => 'regles.plafond_jour', 'valeur' => '7', 'auteur' => 'essai']);
    expect($this->getJson(EMC . '/boites')->json('volume_jour'))->toBe(['possibles' => 7, 'limite' => 'plafond'])
        ->and($this->getJson(EMC . '/sante')->json('volume_jour.possibles'))->toBe(7);
    // Le geste proposé suit le fait en base, pas l'état affiché.
    expect($this->getJson(EMC . "/boites/{$a}")->assertOk()->json('boite.suspendue'))->toBeFalse();
});

test('alertes : le compteur du menu est celui de la page, et une pause levée n’est plus en cours', function () {
    $ws = $this->espace(true);
    $moi = $this->compte($ws, 'owner');
    $autre = $this->compte($ws, 'admin');
    foreach ([$moi, $moi, $autre] as $i => $u) {
        DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws->id, 'user_id' => $u->id, 'produit' => 'envoi', 'type' => 'alerte.essai',
            'gravite' => 'attention', 'title' => "Alerte {$i}", 'created_at' => now()]);
    }
    foreach ([null, now()] as $levee) {
        DB::table('envoi_pauses')->insert(['workspace_id' => $ws->id, 'portee' => 'global', 'motif' => 'plainte_a_relire', 'declenchee_le' => now()] + ($levee === null ? [] : ['levee_le' => $levee, 'levee_par' => 'essai']));
    }
    $this->actingAs($moi);
    $ouvertes = fn (): int => count(array_filter($this->getJson(EMC . '/alertes')->assertOk()->json('data'), fn (array $a): bool => ! $a['close']));
    expect($ouvertes())->toBe(3)->and($this->getJson(EMC . '/compteurs')->json('alertes_ouvertes'))->toBe(3);
    $id = collect($this->getJson(EMC . '/alertes')->json('data'))->first(fn (array $a): bool => ! $a['close'])['id'];
    $this->postJson(EMC . "/alertes/{$id}/regler")->assertOk();
    expect($ouvertes())->toBe(2)->and($this->getJson(EMC . '/compteurs')->json('alertes_ouvertes'))->toBe(2);
});

test('calendrier : messages partis et à partir, jour par jour ; un départ sans personne n’a pas de nombre', function () {
    $ws = $this->espace(true);
    $b = emcBoite($ws->id, 'a@emc.example');
    $c = emcCampagne($ws->id, $b, 'Avec relance', '2026-11-13 09:00:00+00');
    emcParti($ws->id, $c['inscription'], 1, '2026-11-10 09:00:00+00');
    $retard = emcCampagne($ws->id, $b, 'En retard', '2026-11-09 09:00:00+00');
    $sans = (string) Str::uuid();
    DB::table('envoi_campagnes')->insert(['id' => $sans, 'workspace_id' => $ws->id, 'nom' => 'Sans personne', 'cible' => json_encode(['type' => 'liste', 'reference' => 'x', 'libelle' => 'L']),
        'boites' => '{}', 'nb_etapes' => 1, 'cree_par' => 'responsable', 'envoi_prevu_le' => '2026-11-12 09:00:00+00']);
    $j = $this->actingAs($this->compte($ws, 'owner'))->getJson(EMC . '/campagnes/calendrier?du=2026-11-09&au=2026-11-15')->assertOk()->json();

    expect(ContratOpenApiEnvoi::ecartsReponse('campagnes.yaml', '/envoi/campagnes/calendrier', 'get', 200, $j))->toBe([])
        ->and(array_map(fn (array $l): array => [$l['jour'], $l['nom'], $l['prevus'], $l['envoyes']], $j['data']))->toBe([
            ['2026-11-10', 'Avec relance', 1, 1], ['2026-11-11', 'En retard', 1, 0], ['2026-11-12', 'Sans personne', null, 0], ['2026-11-13', 'Avec relance', 1, 0],
        ]);
    $autre = $this->espace(true);
    expect((new LectureCampagnes)->calendrier($autre->id, CarbonImmutable::parse('2026-11-09'), CarbonImmutable::parse('2026-11-15')))->toBe([]);
});

test('résultats : le taux de réponse ne compte que les réponses aux messages de la période', function () {
    $ws = $this->espace(true)->id;
    $b = emcBoite($ws, 'a@emc.example');
    foreach (['2026-10-20 09:00:00+00', '2026-10-21 09:00:00+00', '2026-11-10 09:00:00+00'] as $i => $parti) {
        $c = emcCampagne($ws, $b, "C{$i}", '2026-12-01 09:00:00+00');
        emcParti($ws, $c['inscription'], 1, $parti);
        $l = DB::table('envoi_inscriptions')->where('id', $c['inscription'])->first();
        DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $ws, 'inscription_id' => $l->id, 'entreprise_id' => $l->entreprise_id,
            'empreinte_adresse' => $l->empreinte_adresse, 'evenement' => 'reponse', 'recu_le' => '2026-11-10 12:00:00+00']);
    }
    DB::table('envoi_chauffe_jours')->insert(['workspace_id' => $ws, 'boite' => $b, 'jour' => '2026-11-10', 'fournisseur' => 'gmail', 'envoyes' => 2]);
    $t = (new DepotResultats)->totaux($ws, '2026-11-05', '2026-11-11');

    expect($t['reponses'])->toBe(3)->and($t['envoyes'])->toBe(2)->and($t['taux_reponse'])->toBe(50.0)
        ->and((new DepotResultats)->totaux($ws, '2026-09-01', '2026-09-07')['taux_reponse'])->toBeNull();
});

test('fiche de campagne : les messages à l’adresse générale sont comptés', function () {
    $ws = $this->espace(true);
    $c = emcCampagne($ws->id, emcBoite($ws->id, 'a@emc.example'), 'Repli', '2026-11-12 09:00:00+00');
    $r = $this->actingAs($this->compte($ws, 'owner'))->getJson(EMC . "/campagnes/{$c['campagne']}")->assertOk()->json('compteurs.repli');
    expect($r)->toMatchArray(['actif' => false, 'inscrits' => 0, 'envoyes' => 0, 'reponses' => 0, 'ecartes_plafond' => 0]);
});

test('recherche de campagnes : `q`, le nom du contrat, filtre la liste', function () {
    $ws = $this->espace(true);
    $b = emcBoite($ws->id, 'a@emc.example');
    emcCampagne($ws->id, $b, 'Alpha', '2026-11-12 09:00:00+00');
    emcCampagne($ws->id, $b, 'Beta', '2026-11-12 09:00:00+00');
    $this->actingAs($this->compte($ws, 'owner'));
    expect(array_column($this->getJson(EMC . '/campagnes?q=alph')->assertOk()->json('data'), 'nom'))->toBe(['Alpha']);
});

test('séquence d’une campagne : la fiche dit laquelle, et son statut', function () {
    $ws = $this->espace(true);
    $c = emcCampagne($ws->id, emcBoite($ws->id, 'a@emc.example'), 'Alpha', '2026-11-12 09:00:00+00');
    $j = $this->actingAs($this->compte($ws, 'owner'))->getJson(EMC . "/sequences/{$c['sequence']}")->assertOk()->json();
    expect($j['campagne'])->toBe(['id' => $c['campagne'], 'nom' => 'Alpha', 'statut' => 'programmee'])
        ->and(ContratOpenApiEnvoi::ecartsReponse('sequences.yaml', '/envoi/sequences/{id}', 'get', 200, $j))->toBe([]);
});

test('messages types : au-delà de 200, tous se lisent par pages, les validés d’abord', function () {
    $ws = $this->espace(true);
    $vieux = (string) Str::uuid();
    foreach (range(0, 201) as $i) {
        $id = $i === 0 ? $vieux : (string) Str::uuid();
        DB::table('envoi_modeles')->insert(['id' => $id, 'workspace_id' => $ws->id, 'nom' => "Message {$i}", 'cree_par' => 'essai']);
        DB::table('envoi_modele_versions')->insert(['workspace_id' => $ws->id, 'modele_id' => $id, 'numero' => 1, 'objet' => 'Objet', 'corps' => 'Bonjour', 'auteur' => 'essai']);
    }
    DB::table('envoi_modeles')->where('id', $vieux)->update(['statut' => 'a_relire']);
    DB::table('envoi_modeles')->where('id', $vieux)->update(['statut' => 'valide', 'version_validee' => 1]);
    $this->actingAs($this->compte($ws, 'owner'));
    $un = $this->getJson(EMC . '/messages')->assertOk()->json();
    $deux = $this->getJson(EMC . '/messages?page=2')->assertOk()->json();
    expect($un['meta'])->toBe(['page' => 1, 'par_page' => 200, 'total' => 202, 'pages' => 2])->and($un['data'][0]['id'])->toBe($vieux)
        ->and($un['data'])->toHaveCount(200)->and($deux['data'])->toHaveCount(2);
});

test('DMARC : la prochaine étape vient de la politique lue, avec le rappel noté', function () {
    $ws = $this->espace(true);
    foreach (['un.example' => 'v=DMARC1; p=none', 'deux.example' => 'v=DMARC1; p=reject', 'trois.example' => null] as $nom => $lue) {
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws->id, 'nom' => $nom, 'achete_le' => '2026-01-01']);
        if ($lue !== null) {
            DB::table('envoi_domaines_parametres_dns')->insert(['workspace_id' => $ws->id, 'domaine' => $nom, 'role' => 'dmarc', 'valeur_lue' => $lue, 'points' => '{}', 'controle_le' => now()]);
        }
    }
    $this->actingAs($this->compte($ws, 'owner'));
    $j = $this->getJson(EMC . '/domaines')->assertOk()->json();
    $par = array_column($j['data'], null, 'nom');
    expect($j['dmarc'])->toBe(['a_durcir' => 1, 'inconnus' => 1])->and($par['un.example']['dmarc_prochaine_etape'])->toBe(['politique' => 'quarantine', 'le' => null])
        ->and($par['deux.example']['dmarc_prochaine_etape'])->toBeNull()
        ->and(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/domaines', 'get', 200, $j))->toBe([]);
    $r = $this->postJson(EMC . "/domaines/{$par['un.example']['id']}/dmarc", ['politique' => 'quarantine', 'rappel_le' => '2026-11-18T10:00:00Z'])->assertOk()->json();
    expect($r['domaine']['dmarc_prochaine_etape']['le'])->toStartWith('2026-11-18')->and($r['applique'])->toBeFalse();
});

test('chauffe : reculer et mettre en pause ne sont proposés qu’au propriétaire', function () {
    $ws = $this->espace(true);
    $b = emcBoite($ws->id, 'a@emc.example');
    DB::table('envoi_chauffe_jours')->insert(['workspace_id' => $ws->id, 'boite' => $b, 'jour' => '2026-11-10', 'fournisseur' => 'gmail', 'envoyes' => 2]);
    $lire = fn (string $role): array => $this->actingAs($this->compte($ws, $role))->getJson(EMC . '/chauffe')->assertOk()->json('ressources.0');
    expect($lire('owner')['peut_pauser'])->toBeTrue()->and($lire('admin')['peut_pauser'])->toBeFalse();
    // La même chauffe se lit dans la fiche du domaine.
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws->id, 'nom' => 'emc.example', 'achete_le' => '2026-01-01']);
    expect($this->getJson(EMC . '/domaines')->json('data.0.chauffe.palier'))->toBe($lire('owner')['palier']);
});

test('pause d’une seule messagerie : la phrase la nomme et dit qui peut la lever', function () {
    $p = fn (string $portee, ?string $f, string $motif): object => (object) ['portee' => $portee, 'fournisseur' => $f, 'motif' => $motif, 'expire_le' => null];
    expect(PhrasePauses::decrire([$p('fournisseur', 'microsoft', 'reputation_mauvaise')]))->toBe(' En pause : Microsoft (mauvaise réputation). Seul le responsable technique peut lever une pause, sur le serveur.')
        ->and(PhrasePauses::decrire([$p('global', null, 'absence')]))->toContain('réglages d’envoi')->and(PhrasePauses::decrire([]))->toBe('');
});

test('arrêt général : Santé et Boîtes disent tous deux zéro possible, et les boîtes suspendues', function () {
    $ws = $this->espace(true);
    emcBoite($ws->id, 'a@emc.example');
    DB::table('envoi_drapeaux')->updateOrInsert(['workspace_id' => $ws->id], ['tout_arreter' => true]);
    $this->actingAs($this->compte($ws, 'owner'));
    $sante = $this->getJson(EMC . '/sante')->assertOk()->json();
    $boites = $this->getJson(EMC . '/boites')->assertOk()->json();

    expect($sante['volume_jour']['possibles'])->toBe(0)
        ->and($boites['volume_jour'])->toBe(['possibles' => 0, 'limite' => 'arret'])
        ->and($boites['data'][0]['statut'])->toBe('suspendue')->and($sante['boites'][0]['statut'])->toBe('suspendue')
        ->and(ContratOpenApiEnvoi::ecartsReponse('infrastructure.yaml', '/envoi/boites', 'get', 200, $boites))->toBe([]);
});
