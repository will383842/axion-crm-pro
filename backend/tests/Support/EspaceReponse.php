<?php

namespace Tests\Support;

use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RegistreMessagesEnvoyes;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Reponses\DepartReponse;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Espace où TOUTES les portes d'envoi sont ouvertes (base d'essai, passerelle distante simulée), avec une personne à qui une séquence a écrit
 * et qui répond : la réponse entre par la VRAIE relève. Données fictives.
 */
final class EspaceReponse
{
    public const PERSONNE = 'alex.repond@personne.example.test';

    public const SIREN = '949999916';

    public static function creer(): string
    {
        $ws = EspaceTemoins::creer();
        foreach (EspaceTemoins::NON_PROUVES as $code) {
            EspaceTemoins::prouver($ws, $code);
        }
        // `EspaceTemoins::routine` date les contrôles de l'heure RÉELLE ; ici tout est lu à l'heure figée du test (tables en ajout seul).
        DB::unprepared('SET session_replication_role = replica');
        foreach (['envoi_controles_dns', 'envoi_controles_listes'] as $table) {
            DB::table($table)->where('workspace_id', $ws)->update(['controle_le' => now()->subMinutes(2)]);
        }
        DB::unprepared('SET session_replication_role = DEFAULT');
        AccordFeuVert::sortirDesTemoins($ws);
        WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->update(['dmarc_verifie_le' => now(), 'spf_verifie_le' => now(), 'dkim_verifie_le' => now()]));

        return $ws;
    }

    public static function boite(string $ws): string
    {
        return 'contact@' . EspaceTemoins::domaine($ws);
    }

    public static function compte(string $ws, string $role): User
    {
        $u = User::create(['id' => (string) Str::uuid(), 'email' => $role . '-' . Str::random(6) . '@exemple.test', 'name' => 'Compte Test', 'password_hash' => 'x', 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
        setPermissionsTeamId($ws);
        $u->assignRole($role);

        return $u;
    }

    /** Une séquence de deux étapes, la première partie ; la relance attend. @return array{inscription: string, message_id: string, contact: int, entreprise: int} */
    public static function ecrite(string $ws, string $adresse = self::PERSONNE): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $adresse): array {
            $entreprise = DoublonsFixtures::fiche($ws, 'ZZ Repond', ['siren' => self::SIREN]);
            $contact = DoublonsFixtures::contact($ws, $entreprise, 'Alex', 'ZZREPOND', ['email' => $adresse]);
            DB::table('envoi_sequences')->insert(['id' => $s = (string) Str::uuid(), 'workspace_id' => $ws, 'nom' => 'Sequence ZZ']);
            DB::table('envoi_inscriptions')->insert(['id' => $i = (string) Str::uuid(), 'workspace_id' => $ws, 'sequence_id' => $s, 'contact_id' => $contact, 'entreprise_id' => $entreprise, 'empreinte_adresse' => ListeSuppression::empreinte($adresse),
                'repli_generique' => false, 'etape_courante' => 2, 'prochaine_echeance' => now()->addDays(3), 'version_figee' => '{"etapes":[{"sujet":"Objet ZZ"},{"sujet":"Objet ZZ"}]}', 'statut' => 'active', 'fil_message_id' => $mid = "<{$i}@" . EspaceTemoins::domaine($ws) . '>', 'fil_references' => $mid]);
            $inj = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $ws, 'cle_idempotence' => "seq-{$i}-1", 'adaptateur' => 'kumo'], 'id_injection');
            DB::table('envoi_messages')->insert(['workspace_id' => $ws, 'inscription_id' => $i, 'etape' => 1, 'statut' => 'envoye', 'message_id' => $mid, 'id_injection' => $inj, 'maj_le' => now()->subDay(), 'cree_le' => now()->subDay()]);
            DB::table('envoi_messages_envoyes')->insert(['workspace_id' => $ws, 'message_id_empreinte' => hash('sha256', 'mid:' . trim($mid, '<>')), 'id_injection' => $inj, 'empreinte_destinataire' => ListeSuppression::empreinte($adresse)]);

            return ['inscription' => $i, 'message_id' => $mid, 'contact' => $contact, 'entreprise' => $entreprise];
        });
    }

    /** La personne répond : son message est relevé par la vraie chaîne. @return int la réponse */
    public static function repond(string $ws, string $aCeMessage, string $texte = 'Bonjour, pouvez-vous m’en dire plus ?', string $de = self::PERSONNE, string $objet = 'Re: Objet ZZ', ?string $boite = null): int
    {
        $boite ??= self::boite($ws);
        static $uid = 0;
        $id = trim($aCeMessage, '<>');
        ($lecteur = new LecteurBoiteMemoire)->deposer($boite, new MessageBrut(++$uid, 'recu-' . Str::random(12) . '@personne.example.test', $id, [$id], "Alex ZZ <{$de}>", now()->subMinutes(5)->toDateTimeImmutable(), $objet, $texte));
        WorkspaceContext::run($ws, fn () => (new ReleveImap($lecteur, app(RegistreMessagesEnvoyes::class), app(RecepteurRetours::class)))->relever($ws, $boite));

        return (int) WorkspaceContext::run($ws, fn () => DB::table('envoi_reponses')->where('workspace_id', $ws)->max('id'));
    }

    /**
     * Allonge la conversation sans passer par l'envoi : `$n` fois, nous répondons et la personne répond. Mêmes lignes que la vraie chaîne.
     *
     * @param  int  $reponse  la dernière réponse reçue
     * @param  list<string>  $adresses  qui répond, tour à tour
     * @return array{reponse: int, message_id: string} la dernière réponse reçue, et notre dernier message (auquel elle répond)
     */
    public static function allonger(string $ws, string $user, int $reponse, int $n, array $adresses = [self::PERSONNE]): array
    {
        return WorkspaceContext::run($ws, fn (): array => DB::transaction(function () use ($ws, $user, $reponse, $n, $adresses): array {
            $a = Crypt::decryptString((string) DB::table('envoi_reponses')->where('id', $reponse)->value('expediteur_chiffre'));
            [$objet, $extrait, $mid] = [Crypt::encryptString('Re: Objet ZZ'), Crypt::encryptString('Encore.'), ''];
            for ($i = 0; $i < $n; $i++) {
                $vers = $a;
                $a = $adresses[$i % count($adresses)];
                $le = now()->subDays(2)->addSeconds($i);
                DB::table('envoi_departs')->insert(['workspace_id' => $ws, 'user_id' => $user, 'cle_depart' => $cle = "reponse-{$reponse}-" . Str::uuid(), 'empreinte_message' => hash('sha256', $cle),
                    'empreinte_destinataire' => EmpreinteRegistre::calculer($ws, $vers), 'issue' => 'parti', 'maj_le' => $le]);
                $injection = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $ws, 'cle_idempotence' => $cle, 'adaptateur' => 'kumo'], 'id_injection');
                DepartReponse::noterMessage($ws, $mid = DepartReponse::messageId($injection, EspaceTemoins::domaine($ws)), $injection, ListeSuppression::empreinte($vers));
                $evenement = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $ws, 'boite' => self::boite($ws), 'uid_validity' => 9, 'uid' => random_int(1, 2_000_000_000), 'empreinte_message' => hash('sha256', $injection), 'classe' => 'reponse_humaine',
                    'statut' => 'rattache', 'id_injection' => $injection, 'empreinte_expediteur' => ListeSuppression::empreinte($a), 'empreinte_destinataire' => ListeSuppression::empreinte($vers), 'recu_le' => $le]);
                $reponse = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $ws, 'evenement_id' => $evenement, 'objet_chiffre' => $objet, 'extrait_chiffre' => $extrait, 'expediteur_chiffre' => Crypt::encryptString($a),
                    'empreinte_expediteur' => ListeSuppression::empreinte($a), 'recue_le' => $le, 'conserver_jusqu_au' => now()->addYears(5)->toDateString()]);
                DB::table('envoi_reponses_classements')->insert(['workspace_id' => $ws, 'reponse_id' => $reponse, 'geste' => 'classement', 'classement' => 'question', 'confiance' => 100, 'auteur' => 'humain', 'auteur_id' => $user]);
            }

            return ['reponse' => $reponse, 'message_id' => $mid];
        }));
    }

    /** @return array<string, string> en-têtes dépliés d'un message brut, noms en minuscules ; `corps` et `html` : les deux versions décodées */
    public static function lire(string $brut): array
    {
        [$tete, $corps] = explode("\r\n\r\n", $brut, 2);
        preg_match('/boundary="([^"]+)"/', $tete, $b);
        $parties = array_map(static fn (string $p): string => quoted_printable_decode(explode("\r\n\r\n", $p, 2)[1] ?? ''), array_slice(explode('--' . $b[1], $corps), 1, 2));
        $lus = ['corps' => $parties[0], 'html' => $parties[1]];
        foreach (explode("\r\n", (string) preg_replace('/\r\n[ \t]+/', ' ', $tete)) as $l) {
            [$nom, $valeur] = explode(': ', $l, 2);
            $lus[strtolower($nom)] = $valeur;
        }

        return $lus;
    }
}
