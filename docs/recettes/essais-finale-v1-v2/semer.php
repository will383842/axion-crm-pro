<?php

/** Données INVENTÉES pour la recette finale V1-V2. Base jetable locale seulement. */
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.connections.pgsql_owner.host') !== '127.0.0.1' || app()->environment('production')) {
    exit("base locale seulement\n");
}
$db = DB::connection('pgsql_owner');
mt_srand(2712);
$ws = $db->table('workspaces')->where('slug', 'axion-ia')->value('id');
$res = $db->table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
$b = $db->table('workspaces')->where('slug', 'espace-b')->value('id') ?? (string) Str::uuid();
$db->table('workspaces')->updateOrInsert(['slug' => 'espace-b'], ['id' => $b, 'name' => 'Espace B fictif', 'settings' => '{}', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
$roles = $db->table('roles')->whereNull('team_id')->pluck('id', 'name');
$mdp = getenv('E2E_PASSWORD') ?: exit("E2E_PASSWORD manquant\n");
foreach ([['proprietaire', 'owner', $ws], ['proprietaire2', 'owner', $ws], ['administrateur', 'admin', $ws], ['operateur', 'operator', $ws], ['operateur2', 'operator', $ws], ['lecteur', 'viewer', $ws], ['proprietaire-b', 'owner', $b]] as [$n,$r,$w]) {
    $e = "$n@exemple.test";
    $id = $db->table('users')->where('email', $e)->value('id') ?? (string) Str::uuid();
    $db->table('users')->updateOrInsert(['email' => $e], ['id' => $id, 'name' => 'Compte ' . ucfirst($n), 'password_hash' => Hash::make($mdp), 'current_workspace_id' => $w, 'email_verified_at' => now(), 'first_login_completed_at' => now(), 'onboarding_tour_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    foreach ($r === 'owner' && $w === $ws ? [$w, $res] : [$w] as $esp) {
        $db->table('user_workspaces')->updateOrInsert(['user_id' => $id, 'workspace_id' => $esp], ['role_slug' => $r, 'joined_at' => now(), 'invited_at' => now()]);
        $db->table('model_has_roles')->updateOrInsert(['role_id' => $roles[$r], 'model_type' => 'App\Models\User', 'model_id' => $id, 'team_id' => $esp], []);
    }
}
if ($db->table('companies')->where('workspace_id', $ws)->exists()) {
    exit("comptes à jour, données déjà semées\n");
}
$db->beginTransaction();
$villes = [['75001', 'Paris', '75', '11'], ['69003', 'Lyon', '69', '84'], ['13001', 'Marseille', '13', '93'], ['31000', 'Toulouse', '31', '76'], ['33000', 'Bordeaux', '33', '75'], ['59000', 'Lille', '59', '32'], ['44000', 'Nantes', '44', '52'], ['67000', 'Strasbourg', '67', '44']];
$nafs = [['4711F', 'commerce_detail'], ['6201Z', 'numerique_telecoms'], ['4120A', 'btp'], ['5610A', 'restauration'], ['6920Z', 'comptabilite_audit'], ['8559A', 'enseignement_formation'], ['1071C', 'agroalimentaire']];
$pren = ['Alba', 'Basile', 'Cléo', 'Denis', 'Elsa', 'Fabio', 'Gaëlle', 'Hugo', 'Inès', 'Jonas', 'Katia', 'Loris', 'Maëlle', 'Nils', 'Océane', 'Pavel'];
$fam = ['Fictif', 'Inventé', 'Modèle', 'Exemple', 'Gabarit', 'Témoin', 'Factice', 'Essai'];
$ent = [];
foreach ([[$ws, 130, 'A'], [$b, 6, 'B']] as [$w,$n,$l]) {
    for ($i = 1; $i <= $n; $i++) {
        $v = $villes[$i % 8];
        $k = $nafs[$i % 7];
        $num = sprintf('%s%02d', $l, $i);
        $id = $db->table('companies')->insertGetId(['workspace_id' => $w, 'siren' => sprintf('%s%08d', $l === 'A' ? '9' : '8', $i * 137), 'denomination' => "Société Fictive $num", 'naf' => $k[0], 'sector_main' => $k[1],
            'size_category' => ['tpe', 'pme', 'eti'][$i % 3], 'effectif_range' => ['01', '11', '21'][$i % 3], 'address' => "$i rue de l’Essai", 'postcode' => $v[0], 'city' => $v[1], 'city_name' => $v[1], 'department_code' => $v[2], 'region_code' => $v[3],
            'prospection_status' => $i % 2 ? 'pending' : 'ready_for_outreach', 'priority' => ['haute', 'moyenne', 'basse'][$i % 3], 'discovery_source' => 'manual', 'email_generic' => $i % 4 === 0 ? null : 'accueil@' . strtolower($num) . '.exemple.test', 'phone' => $i % 5 === 0 ? null : sprintf('+3319900%04d', $i),
            'website' => $i % 3 === 0 ? null : 'https://' . strtolower($num) . '.exemple.test', 'signals' => '{}', 'metadata' => '{}', 'created_at' => now()->subDays($i % 40), 'updated_at' => now()]);
        $ent[$l][$i] = $id;
        if ($i % 10 !== 0) {
            for ($c = 0; $c < ($i % 3) + 1; $c++) {
                $p = $pren[($i * 3 + $c) % 16];
                $f = $fam[($i + $c) % 8] . ' ' . $num . ($c ?: '');
                $db->table('contacts')->insert(['workspace_id' => $w, 'company_id' => $id, 'first_name' => $p, 'last_name' => $f, 'role' => ['Gérance', 'Achats', 'Formation'][$c % 3],
                    'email' => $c === 2 ? null : Str::slug($p) . '.' . strtolower($num) . $c . '@exemple.test', 'email_status' => ['valid', 'unknown', 'valid'][$c], 'email_confidence' => ['A', 'B', null][$c], 'phone' => sprintf('+3319901%03d%d', $i, $c), 'discovery_source' => 'manual', 'created_at' => now()->subDays($i % 30), 'updated_at' => now()]);
            }
        }
    }
}
$types = ['presse_quotidien', 'presse_hebdo', 'radio', 'tv', 'podcast', 'portail_web', 'blog', 'agence_presse'];
for ($i = 1; $i <= 64; $i++) {
    $v = $villes[$i % 8];
    $m = $db->table('media')->insertGetId(['workspace_id' => $ws, 'name' => sprintf('Média Inventé %02d', $i), 'media_type' => $types[$i % 8], 'department_code' => $v[2], 'region_code' => $v[3], 'city' => $v[1], 'email' => $i % 3 ? "redaction$i@media.exemple.test" : null, 'phone' => sprintf('+3319902%04d', $i), 'website' => "https://media$i.exemple.test", 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    if ($i <= 36) {
        $db->table('journalists')->insert(['workspace_id' => $ws, 'media_id' => $i % 6 ? $m : null, 'media_raw' => $i % 6 ? null : "Média Inventé $i", 'first_name' => $pren[$i % 16], 'last_name' => $fam[$i % 6] . '-' . chr(65 + $i % 26) . 'elin', 'role' => 'Journaliste', 'email' => "journaliste$i@media.exemple.test", 'phone' => sprintf('+3319903%04d', $i), 'source' => 'manual', 'acces' => ['email_redaction', 'redaction_prod', 'linkedin_direct', 'a_qualifier'][$i % 4], 'created_at' => now(), 'updated_at' => now()]);
    }
}
$site = (string) Str::uuid();
$db->table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 'annuaire.exemple.test', 'nom' => 'Annuaire inventé', 'statut' => 'brouillon']);
for ($i = 1; $i <= 60; $i++) {
    $v = $villes[$i % 8];
    $pid = (string) Str::uuid();
    $db->table('commerciaux_collectes')->insert(['id' => $pid, 'workspace_id' => $ws, 'site_id' => $site, 'url' => "https://annuaire.exemple.test/fiche/$i", 'nom' => sprintf('Prospecteur Inventé %02d', $i), 'telephone' => sprintf('+3363998%04d', $i), 'code_postal' => $v[0], 'departement' => $v[2], 'moteur' => 'http']);
}
$dep = ['actif', 'actif', 'en_attente', 'suspendu', 'termine'];
for ($i = 1; $i <= 30; $i++) {
    $db->table('reseau_apporteurs')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $res, 'reference_externe' => sprintf('APP-FICTIF-%04d', $i), 'type' => $i % 2 ? 'particulier' : 'societe', 'statut' => $dep[$i % 5], 'contrat_signe_le' => $i % 5 === 2 ? null : now()->subMonths($i)->toDateString(), 'emis_le' => now()]);
}
for ($i = 1; $i <= 8; $i++) {
    $db->table('events')->insert(['workspace_id' => $ws, 'external_ref' => "evt-fictif-$i", 'nom' => "Salon Inventé $i", 'type' => $i % 2 ? 'salon' : 'conference', 'date_debut' => now()->addDays(10 * $i)->toDateString(), 'ville' => $villes[$i % 8][1], 'departement_code' => $villes[$i % 8][2], 'region' => $villes[$i % 8][3], 'created_at' => now(), 'updated_at' => now()]);
}
for ($i = 1; $i <= 5; $i++) {
    $db->table('federations')->insert(['company_id' => $ent['A'][100 + $i], 'workspace_id' => $ws, 'famille' => 'association_metier', 'niveau' => 'national', 'pertinence' => 'haute', 'contactabilite' => 'email_verifie', 'sigle' => "FIC$i"]);
}
for ($i = 1; $i <= 3; $i++) {
    $db->table('duplicate_flags')->insert(['workspace_id' => $ws, 'entity_type' => 'company', 'entity_a_id' => $ent['A'][110 + 2 * $i], 'entity_b_id' => $ent['A'][111 + 2 * $i], 'similarity' => 0.92, 'motif' => 'nom_cp', 'detected_at' => now()]);
}
for ($i = 1; $i <= 30; $i++) {
    $db->table('rgpd_requests')->insert(['workspace_id' => $ws, 'type' => ['access', 'opposition', 'portability'][$i % 3], 'status' => 'pending', 'subject_email' => "demande$i@exemple.test", 'requested_at' => now()->subDays($i), 'created_at' => now(), 'updated_at' => now()]);
}
$db->commit();
echo "semé\n";
