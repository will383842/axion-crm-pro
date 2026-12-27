<?php

/**
 * Adresses d'exemple (« contact@entreprise.fr ») : jamais un destinataire, même relevées sur un site VÉRIFIÉ.
 * Données inventées (`.example.invalid`, noms « ZZ »). Rien ne part, rien n'est effacé.
 */

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\ReglageDestinataires;
use App\Crm\Campagnes\ResolveurDestinataires;
use App\Crm\Emails\QualificationEmail;
use App\Crm\Emails\VerificationEmail;
use App\Crm\FichesProtegees;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Services\Audit\AuditHashChain;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\ResolveurDnsSimule;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const AE_EXEMPLE = 'contact@entreprise.fr';
const AE_VRAIE = 'contact@zz-vraie.example.invalid';

function aeVerif(string $email): array
{
    return ['statut' => VerificationEmail::VALIDE, 'motif' => 'mx', 'verifie_par' => VerificationEmail::SOURCE,
        'empreinte' => VerificationEmail::empreinte($email), 'type' => 'generique'];
}

/** Une fiche au site VÉRIFIÉ avec une personne à cette adresse. */
function aeFiche(string $ws, string $email): array
{
    $fiche = F::fiche($ws, 'ZZ ' . $email, [
        'website' => 'zz-verifie.example.invalid', 'website_method' => 'guess2',
        'metadata' => json_encode(['site_entreprise' => ['statut' => 'verifie']]),
    ]);
    $contact = F::contact($ws, $fiche, 'Zoe', 'ZZ', ['email' => $email, 'discovery_source' => 'site',
        'email_status' => 'valid', 'metadata' => json_encode(['email_verification' => aeVerif($email)])]);
    F::proteger($ws, $fiche, FichesProtegees::TAG_ORGANISATEURS);

    return [$fiche, $contact];
}

/** @return array{sortie: string, fichier: string} */
function aeListe(): array
{
    ResolveurDnsSimule::toutVerifier();
    $fichier = (string) tempnam(sys_get_temp_dir(), 'zz-ae-');
    try {
        Artisan::call('crm:campagne:destinataires', ['segment' => 'organisateurs-evenements', 'sortie' => $fichier]);

        return ['sortie' => Artisan::output(), 'fichier' => (string) file_get_contents($fichier)];
    } finally {
        @unlink($fichier);
    }
}

/** Le verdict du lecteur de fiche de l'envoi (les faits lus en base). */
function aeLecteur(string $ws, int $contact): ?string
{
    $f = (new LecteurFicheDb)->lire($ws, $contact);

    return EligibiliteAdresse::motif(mb_strtolower($f->email), $f->occurrences);
}

beforeEach(function () {
    $this->ws = F::espace('zz-ae');
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
});

test('domaine exact ou sous-domaine, jamais un domaine qui lui ressemble ni une vraie messagerie', function () {
    foreach (['a@example.com', 'a@mail.exemple.fr', 'A@Site.FR', 'a@entreprise.fr.', 'a@votre-entreprise.fr', 'a@companyco.com', 'a@societe.fr'] as $e) {
        expect(QualificationEmail::estDomaineExemple($e))->toBeTrue($e);
    }
    foreach (['a@zz-entreprise.fr', 'a@site.com.zz.test', 'a@societe.com', 'a@email.com', 'a@email.fr', 'a@mail.fr', 'a@mail.com', 'test@zz.test', 'sans-arobase'] as $e) {
        expect(QualificationEmail::estDomaineExemple($e))->toBeFalse($e);
    }
});

test('site vérifié : l adresse d exemple est refusée « invalide », la vraie passe ; liste et lecteur d accord', function () {
    [, $exemple] = aeFiche($this->ws, AE_EXEMPLE);
    [, $vraie] = aeFiche($this->ws, AE_VRAIE);

    $r = aeListe();

    expect($r['fichier'])->toContain(AE_VRAIE)->not->toContain(AE_EXEMPLE)
        ->and(F::compteur($r['sortie'], 'ecartees_invalides'))->toBe(1)
        ->and(aeLecteur($this->ws, $exemple))->toBe(EligibiliteAdresse::INVALIDE)
        ->and(aeLecteur($this->ws, $vraie))->toBeNull()
        ->and(DB::table('contacts')->where('id', $exemple)->value('email'))->toBe(AE_EXEMPLE);
});

test('une opposition garde sa priorité sur l adresse d exemple', function (string $origine) {
    [, $contact] = aeFiche($this->ws, AE_EXEMPLE);
    // La fiche protégée n'entre pas dans une audience : une seconde fiche porte la même boîte pour l'aperçu.
    $fiche = F::fiche($this->ws, 'ZZ Apercu', ['email_generic' => AE_EXEMPLE,
        'signals' => json_encode(['email_generic_verification' => aeVerif(AE_EXEMPLE)])]);
    if ($origine === 'suppression') {
        ListeSuppression::inscrire(AE_EXEMPLE, ListeSuppression::PLAINTE, 'essai');
    } else {
        DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws, 'type' => 'opposition', 'subject_email' => AE_EXEMPLE]);
    }
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    F::lier($this->ws, $fiche, F::tag($this->ws, 'zz-cible-ae'));

    $r = aeListe();
    $apercu = app(ResolveurDestinataires::class)->resoudre(
        $this->ws,
        ['all' => [['field' => 'tags', 'op' => 'contains_any', 'value' => ['zz-cible-ae']]]],
        new ReglageDestinataires(ReglageDestinataires::LES_DEUX),
        null,
    );
    $f = (new LecteurFicheDb)->lire($this->ws, $contact);
    $porte = EnvoiAutorise::verifier(new DemandeEnvoi($this->ws, $f->email, $f->occurrences, 'FR', null, 'zz-exp.test', null, null, null));

    expect(F::compteur($r['sortie'], 'ecartees_opposition'))->toBe(1)
        ->and(F::compteur($r['sortie'], 'ecartees_invalides'))->toBe(0)
        ->and($apercu['exclues'][EligibiliteAdresse::OPPOSITION])->toBe(1)
        ->and($porte->refus)->toBe($origine === 'suppression' ? EligibiliteAdresse::OPPOSITION : EnvoiAutorise::OPPOSITION_ART21);
})->with(['suppression', 'registre']);
