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
use App\Crm\Sites\EmailSiteVerifie;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\RefusSequenceur;
use App\Envoi\Verdicts\VerdictAdresse;
use App\Envoi\Verdicts\VerificateurAdresse;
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

test('collecte : un domaine ajouté et son sous-domaine sont des exemples, sauf sur le domaine du site lu', function () {
    foreach (['votreentreprise.com', 'votre-entreprise.com', 'votresociete.com', 'votre-societe.fr', 'monentreprise.fr',
        'votre-site.fr', 'mon-site.fr', 'nomdedomaine.fr', 'domain.com', 'yourdomain.com'] as $d) {
        expect(EmailSiteVerifie::juger('contact@' . $d, 'zz-acme.example'))->toBe([null, EmailSiteVerifie::MOTIF_EXEMPLE], $d)
            ->and(EmailSiteVerifie::juger('contact@mail.' . $d, 'zz-acme.example'))->toBe([null, EmailSiteVerifie::MOTIF_EXEMPLE], $d)
            ->and(EmailSiteVerifie::juger('contact@' . $d, $d))->toBe([EmailSiteVerifie::GENERIQUE, null], $d);
    }
    expect(EmailSiteVerifie::juger('contact@entreprise.fr', 'https://www.entreprise.fr/'))->toBe([EmailSiteVerifie::GENERIQUE, null])
        ->and(EmailSiteVerifie::juger('contact@example.com', 'example.com'))->toBe([null, EmailSiteVerifie::MOTIF_EXEMPLE]);
});

test('départ : sur le site prouvé de sa fiche l adresse part ; un site deviné ne prouve rien ; réservé toujours refusé', function (string $email, string $methode, ?string $statut, ?string $attendu) {
    [$fiche, $contact] = aeFiche($this->ws, $email);
    DB::table('companies')->where('id', $fiche)->update(['website' => substr((string) strstr($email, '@'), 1), 'website_method' => $methode,
        'metadata' => $statut === null ? '{}' : json_encode(['site_entreprise' => ['statut' => $statut]])]);

    expect(aeLecteur($this->ws, $contact))->toBe($attendu);
})->with([
    'site vérifié' => [AE_EXEMPLE, 'guess2', 'verifie', null],
    'site jamais deviné' => [AE_EXEMPLE, 'brave', null, null],
    'site deviné non vérifié' => [AE_EXEMPLE, 'guess', null, EligibiliteAdresse::SITE_NON_VERIFIE],
    'domaine réservé' => ['contact@example.com', 'brave', null, EligibiliteAdresse::INVALIDE],
]);

test('départ : preuve du site non lue → retenue passagère, jamais un refus définitif ; l opposition prime', function () {
    $occurrence = ['verification' => VerificationEmail::VALIDE];
    $demande = fn (string $email, array $o) => new DemandeEnvoi($this->ws, $email, [$o], 'FR', null, 'zz-exp.test', null, null, null);

    expect(EnvoiAutorise::verifier($demande(AE_EXEMPLE, $occurrence))->refus)->toBe(EnvoiAutorise::PREUVE_SITE_ILLISIBLE)
        ->and(RefusSequenceur::SANS_COMPTEUR)->toContain(EnvoiAutorise::PREUVE_SITE_ILLISIBLE)
        ->and(EnvoiAutorise::verifier($demande(AE_EXEMPLE, $occurrence + ['site_prouve' => false]))->refus)->toBe(EligibiliteAdresse::INVALIDE)
        ->and(EnvoiAutorise::verifier($demande('contact@example.com', $occurrence))->refus)->toBe(EligibiliteAdresse::INVALIDE);

    DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws, 'type' => 'opposition', 'subject_email' => AE_EXEMPLE]);
    expect(EnvoiAutorise::verifier($demande(AE_EXEMPLE, $occurrence))->refus)->toBe(EnvoiAutorise::OPPOSITION_ART21);
});

test('préparation : le vérificateur rend « invalide » une adresse d exemple, sauf sur le site prouvé', function () {
    ResolveurDnsSimule::toutVerifier();
    [$fiche] = aeFiche($this->ws, AE_EXEMPLE);
    $verdict = fn (): VerdictAdresse => app(VerificateurAdresse::class)
        ->verifier($this->ws, [AE_EXEMPLE], new DateTimeImmutable)[ListeSuppression::empreinte(AE_EXEMPLE)];

    expect([$verdict()->verdict, $verdict()->motif])->toBe([VerdictAdresse::INVALIDE, 'inexistant']);

    DB::table('companies')->where('id', $fiche)->update(['website' => 'entreprise.fr']);
    expect($verdict()->motif)->not->toBe('inexistant');
});
