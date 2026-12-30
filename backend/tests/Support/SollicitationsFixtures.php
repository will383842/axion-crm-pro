<?php

namespace Tests\Support;

use App\Envoi\Campagnes\DepotCampagnes;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\DoublonsFixtures as F;

/** Envois FICTIFS déjà faits, pour les écrans « déjà contactée ». Aucun envoi réel. */
final class SollicitationsFixtures
{
    /** @return array{ws: string, auteur: string} espace neuf, droits semés */
    public static function monde(): array
    {
        (new PermissionsAndRolesSeeder)->run();
        $ws = F::espace();
        DB::table('workspaces')->where('id', $ws)->update(['settings' => json_encode(['produits' => ['envoi' => 'actif']])]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($ws);

        return ['ws' => $ws, 'auteur' => AuteurRegistre::pour($ws)];
    }

    /** @param  array{ws: string}  $m */
    public static function utilisateur(array $m, string $role): User
    {
        $u = accorderLectureEspace(User::create([
            'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.com', 'name' => 'U',
            'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $m['ws'], 'first_login_completed_at' => now(),
        ]));
        $u->assignRole($role);

        return $u;
    }

    /** @return array{0: int, 1: int} [entreprise, contact] */
    public static function fiche(array $m, ?int $entreprise = null, string $prenom = 'Alex', string $nom = 'ZZDurand'): array
    {
        $entreprise ??= F::sansSiren($m['ws'], 'ZZ ' . Str::random(8));

        return [$entreprise, F::contact($m['ws'], $entreprise, $prenom, $nom)];
    }

    /** @return array{sequence: string, campagne: ?string} */
    public static function sequence(array $m, ?string $campagne = null, ?string $id = null): array
    {
        $reference = $campagne === null ? null : (string) app(DepotCampagnes::class)->creer($m['ws'], $campagne, ['type' => 'liste', 'reference' => '1', 'libelle' => 'Cible ZZ'], [], 1, [], 'le fondateur');
        foreach ($reference === null ? [] : [2 => 'a_valider', 3 => 'programmee'] as $version => $statut) {
            DB::table('envoi_campagnes')->where('id', $reference)->update(['statut' => $statut, 'version' => $version]);
        }
        $id ??= (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $id, 'workspace_id' => $m['ws'], 'nom' => 'Sequence ZZ', 'campagne_id' => $reference]);

        return ['sequence' => $id, 'campagne' => $reference];
    }

    /** @param  array{0: int, 1: int}  $fiche */
    public static function inscription(array $m, array $seq, array $fiche, ?string $motif = null, ?string $arreteeLe = null): string
    {
        $id = (string) Str::uuid();
        DB::table('envoi_inscriptions')->insert([
            'id' => $id, 'workspace_id' => $m['ws'], 'sequence_id' => $seq['sequence'], 'entreprise_id' => $fiche[0], 'contact_id' => $fiche[1],
            'empreinte_adresse' => hash('sha256', $id), 'statut' => $motif === null ? 'terminee' : 'arretee', 'motif_arret' => $motif,
            'arretee_le' => $arreteeLe, 'prochaine_echeance' => now(), 'version_figee' => '{}',
        ]);

        return $id;
    }

    /** @param  array{0: int, 1: int}  $fiche */
    public static function parti(array $m, array $seq, array $fiche, string $inscription, string $le, int $etape = 1, ?string $origine = null): void
    {
        $depart = (string) Str::uuid();
        DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $m['ws'], 'user_id' => $m['auteur'], 'cle_depart' => 'zz-' . $depart,
            'empreinte_destinataire' => hash('sha256', 'd' . $depart), 'empreinte_message' => hash('sha256', 'm' . $depart), 'issue' => 'parti']);
        DB::table('envoi_registre_envois')->insert(['workspace_id' => $m['ws'], 'depart_id' => $depart, 'empreinte_destinataire' => hash('sha256', 'd' . $depart),
            'parti_le' => $le, 'origine' => $origine ?? ($seq['campagne'] === null ? 'sequence' : 'campagne'), 'entreprise_id' => $fiche[0], 'contact_id' => $fiche[1],
            'campagne_id' => $seq['campagne'], 'sequence_id' => $seq['sequence'], 'inscription_id' => $inscription, 'etape' => $etape]);
    }

    /** Une inscription servie : le cas ordinaire. */
    public static function servie(array $m, array $seq, array $fiche, string $le, ?string $motif = null): string
    {
        $inscription = self::inscription($m, $seq, $fiche, $motif);
        self::parti($m, $seq, $fiche, $inscription, $le);

        return $inscription;
    }
}
