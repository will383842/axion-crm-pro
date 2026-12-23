<?php

/**
 * V2-36d — flux « reseau » : domaine et IP propres au réseau d'apporteurs, jamais ceux de la prospection, et règles d'entrée
 * propres (adresse grand public admise, pas d'article 14 : relation contractuelle). Aucun envoi, aucun réseau.
 * Fixtures FICTIVES : domaines réservés, IP de documentation (RFC 5737).
 */

use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise as P;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const FRE_PRO = 'contact@zz-apporteur.example.invalid';
const FRE_WEBMAIL = 'zz.apporteur.fictif@gmail.com';
const FRE_MIGRATION = 'migrations/2026_12_22_000740_envoi_ips_flux_reseau.php';

beforeEach(function () {
    $this->ws = F::espace('zz-flux-reseau');
    $this->now = new DateTimeImmutable('2026-12-01 10:00:00', new DateTimeZone('Europe/Paris'));
    FonctionsEspace::regler($this->ws, 'federations', true);
    foreach ([FRE_PRO, FRE_WEBMAIL] as $email) {
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email),
            'verdict' => 'valide', 'verifie_le' => $this->now->modify('-5 days')->format('c'), 'source' => 'test']);
    }
    foreach (['prospection', 'lettre', 'reseau', null] as $flux) {
        $jour = $this->now->format('c');
        DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => freDomaine($flux), 'achete_le' => '2026-01-01', 'flux' => $flux,
            'dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);
    }
});

function freDomaine(?string $flux): string
{
    return 'zz-' . ($flux ?? 'sans-flux') . '.example.invalid';
}

afterEach(fn () => WorkspaceContext::clear());

/** @param array<string, mixed> $sur */
function freRefus(object $t, array $sur = []): ?string
{
    return P::verifier(new DemandeEnvoi(...array_merge([
        'workspaceId' => $t->ws, 'email' => FRE_PRO, 'occurrences' => [['verification' => 'valide']], 'paysOrganisation' => 'FR', 'siren' => null,
        'domaineExpediteur' => freDomaine('reseau'), 'entiteLegaleExpeditrice' => 'ZZ Expediteur SAS',
        'donneesCollecteesLe' => $t->now->modify('-5 days'), 'premiereInfoLe' => null, 'segment' => 'federations', 'flux' => 'reseau',
    ], $sur)), $t->now)->refus;
}

function freIp(string $ws, string $ref, string $flux): void
{
    DB::table('envoi_ips')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'ref' => $ref, 'flux' => $flux, 'auteur' => 'test']);
}

function freBoite(string $ws, string $adresse): void
{
    DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => $adresse, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
}

function freContrainte(): string
{
    return (string) DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'envoi_ips_flux_check' AND conrelid = 'envoi_ips'::regclass")->def;
}

test('V2-36d campagne réseau : seul un domaine « reseau » est admis', function () {
    expect(freRefus($this))->toBeNull();
    foreach (['prospection', 'lettre', null] as $flux) {
        expect(freRefus($this, ['domaineExpediteur' => freDomaine($flux)]))->toBe(P::DOMAINE_AUTRE_FLUX);
    }
});

test('V2-36d campagne de prospection : le domaine « reseau » est refusé, les autres inchangés (flux par défaut)', function () {
    $prospection = fn (?string $flux): DemandeEnvoi => new DemandeEnvoi(
        $this->ws,
        FRE_PRO,
        [['verification' => 'valide']],
        'FR',
        null,
        freDomaine($flux),
        'ZZ Expediteur SAS',
        $this->now->modify('-5 days'),
        null,
        'federations',
    );
    expect(P::verifier($prospection('reseau'), $this->now)->refus)->toBe(P::DOMAINE_AUTRE_FLUX)
        ->and(P::verifier($prospection('prospection'), $this->now)->refus)->toBeNull()
        ->and(P::verifier($prospection(null), $this->now)->refus)->toBeNull();
});

test('V2-36d un flux inconnu est refusé, jamais traité comme « reseau »', function (string $flux) {
    foreach (['reseau', 'prospection'] as $domaine) {
        expect(freRefus($this, ['flux' => $flux, 'domaineExpediteur' => freDomaine($domaine)]))->toBe(P::FLUX_INCONNU);
    }
})->with(['', 'Reseau', 'lettre']);

test('V2-36d adresse grand public : admise sur le seul flux réseau', function () {
    expect(freRefus($this, ['email' => FRE_WEBMAIL]))->toBeNull()
        ->and(freRefus($this, ['email' => FRE_WEBMAIL, 'domaineExpediteur' => freDomaine('prospection')]))->toBe(P::DOMAINE_AUTRE_FLUX)
        ->and(freRefus($this, ['email' => FRE_WEBMAIL, 'flux' => 'prospection', 'domaineExpediteur' => freDomaine('prospection')]))->toBe(P::WEBMAIL_PREMIER_CONTACT)
        ->and(freRefus($this, ['email' => FRE_WEBMAIL, 'flux' => 'prospection', 'domaineExpediteur' => freDomaine('prospection'), 'premierContact' => false]))->toBe('personnelle');
});

test('V2-36d article 14 : sans objet sur le flux réseau, inchangé en prospection', function () {
    foreach ([null, $this->now->modify('-90 days')] as $collecte) {
        expect(freRefus($this, ['donneesCollecteesLe' => $collecte]))->toBeNull();
    }
    expect(freRefus($this, ['donneesCollecteesLe' => null, 'flux' => 'prospection', 'domaineExpediteur' => freDomaine('prospection')]))->toBe(P::ART14_DATE_INCONNUE)
        ->and(freRefus($this, ['donneesCollecteesLe' => $this->now->modify('-90 days'), 'flux' => 'prospection', 'domaineExpediteur' => freDomaine('prospection')]))->toBe(P::ART14_DEPASSE);
});

test('V2-36d le flux réseau garde toutes les autres gardes, pour une adresse grand public', function () {
    $webmail = ['email' => FRE_WEBMAIL];
    expect(freRefus($this, $webmail + ['occurrences' => [['verification' => 'valide', 'non_diffusible' => true]]]))->toBe('non_diffusible')
        ->and(freRefus($this, $webmail + ['occurrences' => []]))->toBe('non_verifiee')
        ->and(freRefus($this, $webmail + ['paysOrganisation' => 'BE']))->toBe(P::PAYS_HORS_FRANCE)
        ->and(freRefus($this, $webmail + ['entiteLegaleExpeditrice' => null]))->toBe(P::ENTITE_ABSENTE)
        ->and(freRefus($this, $webmail + ['segment' => null]))->toBe(P::SEGMENT_INCONNU);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte(FRE_WEBMAIL),
        'verdict' => 'invalide', 'verifie_le' => $this->now->modify('-1 day')->format('c'), 'source' => 'test']);
    expect(freRefus($this, $webmail))->toBe(P::VERDICT_ABSENT);
});

test('V2-36d le STOP du réseau et l’opposition générale arrêtent aussi une adresse grand public', function (string $portee, string $motif) {
    DB::table('opt_out')->insert(['scope' => $portee, 'email_hash' => ListeSuppression::empreinte(FRE_WEBMAIL), 'source' => 'zz-test', 'created_at' => now()]);
    expect(freRefus($this, ['email' => FRE_WEBMAIL]))->toBe($motif);
})->with([['reseau', P::OPPOSITION_STOP], ['business', 'opposition']]);

test('V2-36d l’expéditeur suit le flux ; sans flux demandé, le domaine du réseau n’est jamais pris', function () {
    WorkspaceContext::set($this->ws);
    app(DepotReglages::class)->enregistrerIdentite($this->ws, [
        'raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
        'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Texte fictif.',
    ], 'test');
    freBoite($this->ws, 'equipe@' . freDomaine('reseau'));
    $source = app(SourceExpeditionDb::class);
    expect($source->parametresPour($this->ws, 'reseau')->domaine)->toBe(freDomaine('reseau'))
        ->and(fn () => $source->parametresPour($this->ws, 'prospection'))->toThrow(RuntimeException::class)
        ->and(fn () => $source->parametresPour($this->ws))->toThrow(RuntimeException::class);

    freBoite($this->ws, 'equipe@' . freDomaine('prospection'));
    expect($source->parametresPour($this->ws, 'prospection')->domaine)->toBe(freDomaine('prospection'))
        ->and($source->parametresPour($this->ws)->domaine)->toBe(freDomaine('prospection'))
        ->and($source->parametresPour($this->ws, 'reseau')->domaine)->toBe(freDomaine('reseau'));
});

test('V2-36d une IP « reseau » s’inscrit et ne se relie qu’à un domaine « reseau »', function () {
    $depot = new DepotIps;
    $depot->ajouter($this->ws, '192.0.2.50', 'reseau', 'test');
    $depot->ajouter($this->ws, '192.0.2.51', 'prospection', 'test');
    expect($depot->lier($this->ws, freDomaine('reseau'), '192.0.2.50', 'test'))->toBeTrue()
        ->and($depot->ipDuDomaine($this->ws, freDomaine('reseau')))->toBe('192.0.2.50')
        ->and($depot->ipsParFlux($this->ws))->toBe(['prospection' => ['192.0.2.51'], 'lettre' => [], 'reseau' => ['192.0.2.50']]);
    expect(fn () => $depot->lier($this->ws, freDomaine('prospection'), '192.0.2.50', 'test'))->toThrow(QueryException::class);
    expect(fn () => $depot->lier($this->ws, freDomaine('reseau'), '192.0.2.51', 'test'))->toThrow(QueryException::class);
});

test('V2-36d migration : aller, retour, aller ; la contrainte est validée et rien n’est réécrit', function () {
    freIp($this->ws, '192.0.2.60', 'prospection');
    $avant = DB::table('envoi_ips')->get()->all();
    $migration = require database_path(FRE_MIGRATION);
    expect(freContrainte())->toContain("'reseau'")->not->toContain('NOT VALID');

    $migration->down();
    expect(freContrainte())->not->toContain("'reseau'")->toContain("'prospection'")->toContain("'lettre'");
    expect(fn () => DB::transaction(fn () => freIp($this->ws, '192.0.2.61', 'reseau')))->toThrow(QueryException::class);

    $migration->up();
    $migration->up(); // rejouable
    expect(freContrainte())->toContain("'reseau'")->not->toContain('NOT VALID')
        ->and(DB::table('envoi_ips')->get()->all())->toEqual($avant);
    expect(fn () => DB::transaction(fn () => freIp($this->ws, '192.0.2.62', 'courrier')))->toThrow(QueryException::class);
});

test('V2-36d migration : le retour refuse dès qu’une IP « reseau » existe, sans rien effacer', function () {
    freIp($this->ws, '192.0.2.70', 'reseau');
    $migration = require database_path(FRE_MIGRATION);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(freContrainte())->toContain("'reseau'")->and(DB::table('envoi_ips')->where('flux', 'reseau')->count())->toBe(1);
});
