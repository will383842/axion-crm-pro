<?php

use App\Envoi\Dns\ConfigurationDomaine;
use App\Envoi\Dns\ControleurDns;
use App\Envoi\Dns\OrigineNom;
use App\Envoi\Dns\PlanDns;
use App\Envoi\Dns\RapportControle;
use App\Envoi\Dns\ResolveurDnsSysteme;
use Tests\Unit\Envoi\Dns\FauxResolveurDns;

require_once __DIR__ . '/FauxResolveurDns.php';

function cfg(): ConfigurationDomaine
{
    return new ConfigurationDomaine('envoi.example.test', 'sel1', 'mx.envoi.example.test', '192.0.2.10', OrigineNom::ANNONCE);
}

function statut(RapportControle $r, string $code): string
{
    foreach ($r->resultats as $p) {
        if ($p->code === $code) {
            return $p->statut;
        }
    }

    return 'absent';
}

test('domaine conforme : 22 points, tous ok, prêt, pas de pause', function () {
    $r = (new ControleurDns(FauxResolveurDns::conforme()))->controler(cfg());
    expect($r->resultats)->toHaveCount(22)
        ->and(array_map(fn ($p) => $p->code, $r->resultats))->toBe(PlanDns::codesPointsDeControle())
        ->and(array_filter($r->resultats, fn ($p) => $p->statut !== 'ok'))->toBe([])
        ->and($r->pret())->toBeTrue()
        ->and($r->pause())->toBeFalse();
});

test('PTR incohérent avec le HELO : domaine pas prêt, sans pause', function () {
    $f = FauxResolveurDns::conforme();
    $f->ptr['192.0.2.10'] = ['autre.envoi.example.test'];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'ptr_egal_helo'))->toBe('ko')
        ->and($r->pret())->toBeFalse()
        ->and($r->pause())->toBeFalse();
});

test('DNS inverse comparé au nom ANNONCÉ par le serveur, pas au réglage', function () {
    $reglage = new ConfigurationDomaine('envoi.example.test', 'sel1', 'mx.envoi.example.test', '192.0.2.10');
    $juger = fn (ConfigurationDomaine $c) => (new ControleurDns(FauxResolveurDns::conforme()))->controler($c);

    // Le réglage est bon, mais le serveur annonce le nom de la machine.
    $r = $juger($reglage->avecNomAnnonce('machine.example.test', true));
    expect(statut($r, 'ptr_egal_helo'))->toBe('ko')->and(statut($r, 'helo_a_vers_ip'))->toBe('ko')->and($r->pret())->toBeFalse();

    // Le réglage est faux, mais le nom annoncé est celui du DNS inverse.
    $faux = new ConfigurationDomaine('envoi.example.test', 'sel1', 'autre.example.test', '192.0.2.10');
    $r = $juger($faux->avecNomAnnonce('mx.envoi.example.test', true));
    expect(statut($r, 'ptr_egal_helo'))->toBe('ok')->and($r->pret())->toBeTrue();
});

test('nom annoncé non lu : jamais « ok » ; bloquant dès que le domaine part par le serveur', function () {
    $reglage = new ConfigurationDomaine('envoi.example.test', 'sel1', 'mx.envoi.example.test', '192.0.2.10');
    $juger = fn (ConfigurationDomaine $c) => (new ControleurDns(FauxResolveurDns::conforme()))->controler($c);

    $r = $juger($reglage->avecNomAnnonce(null, true));
    expect(statut($r, 'ptr_egal_helo'))->toBe('ko')->and($r->pret())->toBeFalse();
    foreach ([$reglage, $reglage->avecNomAnnonce(null, false)] as $c) {
        $r = $juger($c);
        expect(statut($r, 'ptr_egal_helo'))->toBe('avert')->and($r->pret())->toBeTrue();
    }
    $f = FauxResolveurDns::conforme();
    $f->ptr['192.0.2.10'] = ['autre.envoi.example.test'];
    expect(statut((new ControleurDns($f))->controler($reglage), 'ptr_egal_helo'))->toBe('ko');
});

test('PTR absent : pas prêt', function () {
    $f = FauxResolveurDns::conforme();
    $f->ptr = [];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'ptr_existe'))->toBe('ko')->and($r->pret())->toBeFalse();
});

test('HELO qui ne résout pas vers l IP : pas prêt', function () {
    $f = FauxResolveurDns::conforme();
    $f->a = ['mx.envoi.example.test' => ['192.0.2.77']];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'helo_a_vers_ip'))->toBe('ko')->and($r->pret())->toBeFalse();
});

test('DMARC absent : pause du domaine (et pas prêt)', function () {
    $f = FauxResolveurDns::conforme();
    unset($f->txt['_dmarc.envoi.example.test']);
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'dmarc_present'))->toBe('ko')
        ->and($r->pause())->toBeTrue()
        ->and($r->pret())->toBeFalse();
});

test('deux SPF : ko ; SPF sans -all ou ~all : ko ; IP non autorisée : ko', function () {
    $f = FauxResolveurDns::conforme();
    $f->txt['envoi.example.test'] = ['v=spf1 ip4:192.0.2.10 -all', 'v=spf1 -all'];
    expect(statut((new ControleurDns($f))->controler(cfg()), 'spf_unique'))->toBe('ko');

    $f->txt['envoi.example.test'] = ['v=spf1 ip4:192.0.2.10 +all'];
    expect(statut((new ControleurDns($f))->controler(cfg()), 'spf_se_termine_par_all'))->toBe('ko');

    $f->txt['envoi.example.test'] = ['v=spf1 ip4:192.0.2.200 -all'];
    expect(statut((new ControleurDns($f))->controler(cfg()), 'spf_autorise_ip'))->toBe('ko');

    $f->txt['envoi.example.test'] = ['v=spf1 ip4:192.0.2.0/24 ~all'];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'spf_autorise_ip'))->toBe('ok')->and(statut($r, 'spf_se_termine_par_all'))->toBe('ok');
});

test('SPF : plus de 10 résolutions (include suivis) : ko', function () {
    $f = FauxResolveurDns::conforme();
    $inc = [];
    for ($i = 1; $i <= 11; $i++) {
        $inc[] = "include:i$i.example.test";
        $f->txt["i$i.example.test"] = ['v=spf1 -all'];
    }
    $f->txt['envoi.example.test'] = ['v=spf1 ip4:192.0.2.10 ' . implode(' ', $inc) . ' -all'];
    expect(statut((new ControleurDns($f))->controler(cfg()), 'spf_10_resolutions_max'))->toBe('ko');
});

test('boucle d include SPF : pas de boucle infinie', function () {
    $f = FauxResolveurDns::conforme();
    $f->txt['envoi.example.test'] = ['v=spf1 include:envoi.example.test -all'];
    expect(fn () => (new ControleurDns($f))->controler(cfg()))->not->toThrow(Throwable::class);
});

test('DKIM : clé révoquée (p vide) ko ; clé courte : avertissement non bloquant', function () {
    $f = FauxResolveurDns::conforme();
    $f->txt['sel1._domainkey.envoi.example.test'] = ['v=DKIM1; k=rsa; p='];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'dkim_cle_publique'))->toBe('ko')->and($r->pret())->toBeFalse();

    $f->txt['sel1._domainkey.envoi.example.test'] = ['v=DKIM1; k=rsa; p=' . base64_encode(str_repeat('x', 162))];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'dkim_cle_2048'))->toBe('avert')->and($r->pret())->toBeTrue();
});

test('MTA-STS et TLS-RPT absents : avertissements, le domaine reste prêt', function () {
    $f = FauxResolveurDns::conforme();
    unset($f->txt['_mta-sts.envoi.example.test'], $f->txt['_smtp._tls.envoi.example.test']);
    $f->politiques = [];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'mta_sts_enregistrement'))->toBe('avert')
        ->and(statut($r, 'mta_sts_politique'))->toBe('avert')
        ->and(statut($r, 'tls_rpt'))->toBe('avert')
        ->and($r->pret())->toBeTrue();
});

test('MTA-STS en enforce : avertissement (le plan impose testing)', function () {
    $f = FauxResolveurDns::conforme();
    $f->politiques['envoi.example.test'] = "version: STSv1\nmode: enforce\nmx: mx.envoi.example.test\n";
    expect(statut((new ControleurDns($f))->controler(cfg()), 'mta_sts_mode_testing'))->toBe('avert');
});

test('DMARC : politique invalide ou rua absent signalés', function () {
    $f = FauxResolveurDns::conforme();
    $f->txt['_dmarc.envoi.example.test'] = ['v=DMARC1; p=n-importe-quoi'];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'dmarc_politique'))->toBe('ko')->and(statut($r, 'dmarc_rua'))->toBe('avert');
});

test('aucune requête hors DNS/MTA-STS : le contrôle ne fait que lire', function () {
    $f = FauxResolveurDns::conforme();
    (new ControleurDns($f))->controler(cfg());
    expect($f->requetes)->not->toBeEmpty();
    foreach ($f->requetes as $q) {
        expect($q)->toMatch('/^(TXT|A|AAAA|MX|PTR|STS) /');
    }
});

test('DMARC : repli sur le domaine parent quand le sous-domaine n en publie pas', function () {
    $f = FauxResolveurDns::conforme('example.test', 'sel1', 'mx.envoi.example.test');
    $f->txt['_dmarc.example.test'] = ['v=DMARC1; p=reject; rua=mailto:d@example.test'];
    $f->txt['sel1._domainkey.envoi.example.test'] = $f->txt['sel1._domainkey.example.test'];
    $f->txt['envoi.example.test'] = ['v=spf1 ip4:192.0.2.10 -all'];
    $f->txt['_mta-sts.envoi.example.test'] = ['v=STSv1; id=1'];
    $r = (new ControleurDns($f))->controler(new ConfigurationDomaine('envoi.example.test', 'sel1', 'mx.envoi.example.test', '192.0.2.10'));
    expect(statut($r, 'dmarc_present'))->toBe('ok')->and(statut($r, 'dmarc_politique'))->toBe('ok');
});

test('DMARC : p = avec espaces toléré', function () {
    $f = FauxResolveurDns::conforme();
    $f->txt['_dmarc.envoi.example.test'] = ['v=DMARC1 ; p = quarantine ; rua = mailto:d@envoi.example.test'];
    $r = (new ControleurDns($f))->controler(new ConfigurationDomaine('envoi.example.test', 'sel1', 'mx.envoi.example.test', '192.0.2.10'));
    expect(statut($r, 'dmarc_politique'))->toBe('ok')->and(statut($r, 'dmarc_rua'))->toBe('ok');
});

test('DKIM : v=DKIM1 facultatif', function () {
    $f = FauxResolveurDns::conforme();
    $f->txt['sel1._domainkey.envoi.example.test'] = ['k=rsa; p=' . base64_encode(str_repeat('x', 294))];
    $r = (new ControleurDns($f))->controler(new ConfigurationDomaine('envoi.example.test', 'sel1', 'mx.envoi.example.test', '192.0.2.10'));
    expect(statut($r, 'dkim_present'))->toBe('ok')->and(statut($r, 'dkim_cle_2048'))->toBe('ok');
});

test('K12 : domaine IDN accepté et normalisé en punycode ; IPv6 acceptée', function () {
    $c = new ConfigurationDomaine('café.example.test', 'sel1', 'mx.café.example.test', '2001:db8::10');
    expect($c->domaine)->toBe('xn--caf-dma.example.test')->and($c->helo)->toBe('mx.xn--caf-dma.example.test')->and($c->ip)->toBe('2001:db8::10');
});

test('K12 : SPF suit redirect= et autorise une IPv6 (ip6:)', function () {
    $f = FauxResolveurDns::conforme('envoi.example.test', 'sel1', 'mx.envoi.example.test', '192.0.2.10');
    $f->txt['envoi.example.test'] = ['v=spf1 redirect=_spf.example.test'];
    $f->txt['_spf.example.test'] = ['v=spf1 ip4:192.0.2.0/24 -all'];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'spf_autorise_ip'))->toBe('ok')->and(statut($r, 'spf_se_termine_par_all'))->toBe('ok');

    $v6 = new ConfigurationDomaine('envoi.example.test', 'sel1', 'mx.envoi.example.test', '2001:db8::10');
    $f->txt['envoi.example.test'] = ['v=spf1 ip6:2001:db8::/32 -all'];
    expect(statut((new ControleurDns($f))->controler($v6), 'spf_autorise_ip'))->toBe('ok');
});

test('K12 : nom PTR inversé IPv4 et IPv6 (nibbles)', function () {
    expect(ResolveurDnsSysteme::nomInverse('192.0.2.10'))->toBe('10.2.0.192.in-addr.arpa')
        ->and(ResolveurDnsSysteme::nomInverse('2001:db8::1'))->toBe('1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa')
        ->and(ResolveurDnsSysteme::nomInverse('nimporte'))->toBeNull();
});

test('D1b : redirect= est IGNORÉ quand un « all » est déjà présent (RFC 7208 §6.1) : pas de résolution, pas de « +all » importé', function () {
    $f = FauxResolveurDns::conforme();
    $f->txt['envoi.example.test'] = ['v=spf1 ip4:192.0.2.10 redirect=_spf.example.test -all'];
    $f->txt['_spf.example.test'] = ['v=spf1 +all'];   // si le redirect était suivi, le dernier mot deviendrait « +all »
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'spf_se_termine_par_all'))->toBe('ok')
        ->and(statut($r, 'spf_autorise_ip'))->toBe('ok')
        ->and($f->requetes)->not->toContain('TXT _spf.example.test');

    // Le « all » peut aussi venir APRÈS le modificateur, avec n'importe quel qualificatif.
    $f2 = FauxResolveurDns::conforme();
    $f2->txt['envoi.example.test'] = ['v=spf1 redirect=_spf.example.test ip4:192.0.2.10 ~all'];
    $f2->txt['_spf.example.test'] = ['v=spf1 +all'];
    expect(statut((new ControleurDns($f2))->controler(cfg()), 'spf_se_termine_par_all'))->toBe('ok')
        ->and($f2->requetes)->not->toContain('TXT _spf.example.test');
});

test('D1b : redirect= ignoré ne compte pas dans la limite des 10 résolutions', function () {
    $f = FauxResolveurDns::conforme();
    $m = [];
    for ($i = 0; $i < 10; $i++) {
        $m[] = "a:h$i.example.test";   // 10 résolutions exactement
    }
    $f->txt['envoi.example.test'] = ['v=spf1 ip4:192.0.2.10 ' . implode(' ', $m) . ' redirect=_spf.example.test -all'];
    expect(statut((new ControleurDns($f))->controler(cfg()), 'spf_10_resolutions_max'))->toBe('ok');
});

test('D1b : helo_a_vers_ip compare des adresses IPv6 NORMALISÉES (zéros, casse)', function () {
    $c = new ConfigurationDomaine('envoi.example.test', 'sel1', 'mx.envoi.example.test', '2001:0DB8:0000:0000:0000:0000:0000:0010');
    $f = FauxResolveurDns::conforme();
    $f->aaaa['mx.envoi.example.test'] = ['2001:db8::10'];
    expect(statut((new ControleurDns($f))->controler($c), 'helo_a_vers_ip'))->toBe('ok');

    $f->aaaa['mx.envoi.example.test'] = ['2001:db8::11'];
    expect(statut((new ControleurDns($f))->controler($c), 'helo_a_vers_ip'))->toBe('ko');
});

test('C1-3 : MX de rebond absent : ko bloquant, domaine pas prêt', function () {
    $f = FauxResolveurDns::conforme();
    $f->mx = [];
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'bounce_mx_present'))->toBe('ko')
        ->and(statut($r, 'bounce_spf_autorise_ip'))->toBe('ok')
        ->and($r->pret())->toBeFalse();
});

test('C1-3 : SPF de rebond qui n autorise pas l IP, absent ou en double : ko, pas prêt', function (array $txt) {
    $f = FauxResolveurDns::conforme();
    $f->txt['bounce.envoi.example.test'] = $txt;
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'bounce_spf_autorise_ip'))->toBe('ko')
        ->and(statut($r, 'bounce_mx_present'))->toBe('ok')
        ->and($r->pret())->toBeFalse();
})->with([
    'autre IP' => [['v=spf1 ip4:192.0.2.99 -all']],
    'absent' => [[]],
    'deux SPF' => [['v=spf1 ip4:192.0.2.10 -all', 'v=spf1 ip4:192.0.2.10 -all']],
]);

test('C1-3 : le SPF du domaine d envoi ne tient pas lieu de SPF de rebond', function () {
    $f = FauxResolveurDns::conforme();
    unset($f->txt['bounce.envoi.example.test']);
    $r = (new ControleurDns($f))->controler(cfg());
    expect(statut($r, 'spf_autorise_ip'))->toBe('ok')->and(statut($r, 'bounce_spf_autorise_ip'))->toBe('ko');
});

test('C1-3 : SPF de rebond IPv6 et include: suivis', function () {
    $c = new ConfigurationDomaine('envoi.example.test', 'sel1', 'mx.envoi.example.test', '2001:db8::10');
    $f = FauxResolveurDns::conforme(ip: '2001:db8::10');
    $f->aaaa['mx.envoi.example.test'] = ['2001:db8::10'];
    $f->txt['bounce.envoi.example.test'] = ['v=spf1 include:spf.rebonds.example.test -all'];
    $f->txt['spf.rebonds.example.test'] = ['v=spf1 ip6:2001:db8::/64 -all'];
    expect(statut((new ControleurDns($f))->controler($c), 'bounce_spf_autorise_ip'))->toBe('ok');
});
