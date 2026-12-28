<?php

/** `crm:secours-double-auth` : refus sans rien changer, sortie publiable, accès fermés à l'envoi. Données fictives. */

use App\Crm\Journal\JournalActions;
use App\Services\Auth\CodeCourriel\AppareilsConfiance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

require_once __DIR__ . '/../../Support/SecoursFictif.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->espace = secoursDecor();
});

/** @return array{int, string} */
function csdaLancer(string $action): array
{
    return [Artisan::call('crm:secours-double-auth', ['action' => $action]), trim(Artisan::output())];
}

function csdaRienChange(string $userId): void
{
    expect(DB::table('users')->where('id', $userId)->value('sessions_valides_depuis'))->toBeNull()
        ->and(DB::table('business_events')->where('action', 'compte.double_auth.secours.emis')->count())->toBe(0)
        ->and(Cache::get('secours-double-auth|' . $userId))->toBeNull();
}

it('etat : prêt avant même l\'activation, et n\'écrit rien', function () {
    $moi = secoursProprietaire($this->espace, inscrit: false);

    expect(csdaLancer('etat'))->toBe([0, 'secours : prêt']);
    csdaRienChange($moi->id);
    Mail::assertNothingSent();
});

it('envoyer exige la double authentification inscrite', function () {
    $moi = secoursProprietaire($this->espace, inscrit: false);

    expect(csdaLancer('envoyer'))->toBe([1, 'secours : refusé']);
    csdaRienChange($moi->id);
});

it('aucun compte, ou deux : refus', function () {
    expect(csdaLancer('etat'))->toBe([1, 'secours : indisponible'])
        ->and(csdaLancer('envoyer'))->toBe([1, 'secours : refusé']);

    $a = secoursProprietaire($this->espace);
    secoursProprietaire($this->espace);

    expect(csdaLancer('etat'))->toBe([1, 'secours : indisponible'])
        ->and(csdaLancer('envoyer'))->toBe([1, 'secours : refusé']);
    csdaRienChange($a->id);
});

it('courrier simulé ou écrit au journal : refus, rien de changé', function (array $reglages) {
    $moi = secoursProprietaire($this->espace);
    config($reglages);

    expect(csdaLancer('envoyer'))->toBe([1, 'secours : refusé']);
    csdaRienChange($moi->id);
})->with([
    'simulé' => [['crm.mock_mail' => true]],
    'transport log' => [['mail.auth_mailer' => 'log']],
]);

it('une action inconnue est refusée', function () {
    secoursProprietaire($this->espace);

    expect(csdaLancer('retirer'))->toBe([1, 'secours : refusé']);
});

it('journal en panne : rien n\'est fermé, aucun code ne part', function () {
    $moi = secoursProprietaire($this->espace);
    $this->app->bind(JournalActions::class, fn () => new class extends JournalActions
    {
        public function ecrire(string $action, string $typeRessource, string $idRessource, array $contexte = []): void
        {
            throw new RuntimeException('panne');
        }
    });

    expect(csdaLancer('envoyer'))->toBe([1, 'secours : refusé']);
    csdaRienChange($moi->id);
    Mail::assertNothingSent();
});

it('envoi : sessions, jetons et appareils fermés ; sortie sans adresse, identifiant ni code', function () {
    $moi = secoursProprietaire($this->espace);
    $moi->createToken('autre');
    app(AppareilsConfiance::class)->ajouter($moi, '192.0.2.1', 'navigateur');

    [$code, $sortie] = csdaLancer('envoyer');

    expect([$code, $sortie])->toBe([0, 'secours : envoyé'])
        ->and(DB::table('users')->where('id', $moi->id)->value('sessions_valides_depuis'))->not->toBeNull()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $moi->id)->count())->toBe(0)
        ->and(DB::table('appareils_confiance')->where('user_id', $moi->id)->whereNull('retire_le')->count())->toBe(0)
        ->and($sortie)->not->toContain(secoursCodeRecu())
        ->and($moi->fresh()->totp_secret)->toBe($moi->totp_secret);
});

it('panne d\'envoi : aucun code ne reste en mémoire', function () {
    $moi = secoursProprietaire($this->espace);
    // Vrai envoi vers un port local fermé : le transport échoue.
    Mail::swap(new MailManager(app()));
    config(['mail.mailers.panne' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 2], 'mail.auth_mailer' => 'panne']);

    expect(csdaLancer('envoyer'))->toBe([1, 'secours : refusé'])
        ->and(Cache::get('secours-double-auth|' . $moi->id))->toBeNull();
});
