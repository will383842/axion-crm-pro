<?php

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Imap\BoitesFourreTout;
use App\Envoi\Imap\FabriqueLecteurFixe;
use App\Envoi\Imap\FabriqueLecteurs;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\ReleveFourreTout;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Sante\Constat;
use App\Envoi\Sante\DepotSanteDb;
use App\Envoi\Sante\EmetteurAlerteSante;
use App\Envoi\Sante\MesuresSante;
use App\Envoi\Sante\SondeSante;
use App\Envoi\Sante\SuperviseurSante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BancCampagne;
use Tests\TestCase;

/**
 * E8-G, essai de REPRODUCTION : une boîte d'envoi sans accès de lecture propre (aucune relève), la boîte fourre-tout du même domaine relevée
 * normalement. La supervision met-elle l'envoi en pause ? L'essai attend « aucune pause » : il est ROUGE tant que le comportement se reproduit.
 *
 * ATTENTION : ne pas le verdir en tenant la seule relève de la fourre-tout pour suffisante. Elle ne prouve pas que le courrier adressé à la
 * boîte d'envoi y arrive. Données fictives, lecteur en mémoire, aucun envoi réel.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

beforeEach(function () {
    config(['envoi.cle_empreinte' => 'cle-de-test-ft', 'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.plafond_jour' => 20]);
    Http::preventStrayRequests();
});

afterEach(fn () => Carbon::setTestNow());

it('ne met pas en pause quand la fourre-tout du domaine est relevée et la boîte d’envoi n’a pas d’accès propre', function () {
    $banc = BancCampagne::espace();
    $banc->campagne(2);
    $maintenant = BancCampagne::jour('15:00');
    DB::table('envoi_serveurs')->insert(['workspace_id' => $banc->ws, 'source' => 'src', 'url_base' => 'https://envoi.example.test']);
    DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->update(['boite_id' => $banc->boite]);

    // Deux messages partis de la boîte d'envoi par le serveur, il y a 3 h et 30 min.
    foreach (DB::table('envoi_inscriptions')->where('workspace_id', $banc->ws)->orderBy('id')->pluck('id') as $n => $inscription) {
        $cle = "seq-{$inscription}-1";
        DB::table('envoi_injections_locales')->insert(['workspace_id' => $banc->ws, 'cle_idempotence' => $cle, 'adaptateur' => 'kumo']);
        DB::table('envoi_messages_envoyes')->insert([
            'workspace_id' => $banc->ws, 'message_id_empreinte' => hash('sha256', $cle),
            'id_injection' => DB::table('envoi_injections_locales')->where('workspace_id', $banc->ws)->where('cle_idempotence', $cle)->value('id_injection'),
            'empreinte_destinataire' => str_repeat('d', 64), 'cree_le' => $maintenant->modify($n === 0 ? '-180 minutes' : '-30 minutes')->format('c'),
        ]);
    }

    // La fourre-tout du MÊME domaine, relevée il y a 5 min par le code réel (boîte en mémoire, vide).
    $fourreTout = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $fourreTout, 'workspace_id' => $banc->ws, 'adresse' => 'fourre-tout@' . BancCampagne::DOMAINE, 'hote' => 'imap.example.test', 'port' => 587, 'chiffrement' => 'starttls', 'identifiants_chiffres' => 'banc']);
    config(['envoi.fourre_tout.espace' => $banc->ws, 'envoi.fourre_tout.boites' => [BancCampagne::DOMAINE => $fourreTout]]);
    $lecteur = new LecteurBoiteMemoire;
    $lecteur->definirUidValidity($fourreTout, 1);
    app()->instance(FabriqueLecteurs::class, new FabriqueLecteurFixe($lecteur));
    Carbon::setTestNow($maintenant->modify('-5 minutes'));
    $bilan = (new ReleveFourreTout(fn (string $ws, string $boite) => app(ReleveImap::class)->relever($ws, $boite)))
        ->relever($banc->ws, BoitesFourreTout::depuisConfig(), fn (): bool => false, null, function (string $boite): void {});
    Carbon::setTestNow($maintenant);

    // La mise en situation est bien celle annoncée.
    $depot = new DepotSanteDb;
    expect($bilan['par_domaine'])->toBe([BancCampagne::DOMAINE => 'ok'])
        ->and($depot->dernierReleveImap($banc->ws, $fourreTout))->not->toBeNull()
        ->and($depot->dernierReleveImap($banc->ws, $banc->boite))->toBeNull()
        ->and($depot->boitesAvecEnvoisDepuis($banc->ws, $maintenant->modify('-2 hours')))->toBe([$banc->boite]);

    $sonde = new class($maintenant) implements SondeSante
    {
        public function __construct(private readonly DateTimeImmutable $quand) {}

        public function mesurer(string $workspaceId, string $source): MesuresSante
        {
            return MesuresSante::depuis(['file_age_s' => 10, 'disque_libre_pct' => 60.0, 'memoire_libre_pct' => 50.0, 'certificat_jours' => 80, 'tunnel_ok' => true, 'ntp_synchro' => true, 'horloge_unix' => $this->quand->getTimestamp()]);
        }
    };
    $emetteur = new class implements EmetteurAlerteSante
    {
        public function alerter(string $workspaceId, string $source, Constat $c): bool
        {
            return true;
        }
    };

    $pauses = BancCampagne::sous('app', function () use ($banc, $maintenant, $sonde, $emetteur): array {
        (new SuperviseurSante($sonde, new DepotSanteDb, $emetteur, new DepotChauffe, null, (array) config('envoi.sante')))->superviser($banc->ws, 'src', $maintenant);

        return array_map(fn ($p) => $p->motif, (new DepotChauffe)->pausesActives($banc->ws, $maintenant));
    });

    expect($pauses)->toBe([]);
});
