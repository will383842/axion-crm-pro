<?php

use App\Envoi\Dns\PlanDnsPool;
use App\Envoi\Dns\PointControle;
use App\Envoi\Dns\RapportControle;

function lignesPool(): array
{
    return PlanDnsPool::enregistrements(
        ['a.example.test', 'b.example.test'],
        ['i1' => 'mx1.example.test', 'i2' => 'mx2.example.test'],
        [['a.example.test', 'i1'], ['a.example.test', 'i2'], ['b.example.test', 'i2']],
    );
}

it('génère SPF (toutes les IP du domaine), DKIM, DMARC avec rapports et PTR, en modèles', function () {
    $l = lignesPool();
    $spf = array_values(array_filter($l, fn ($e) => $e->role === 'SPF' && $e->nom === 'a.example.test'))[0];
    expect($spf->valeurModele)->toBe('v=spf1 ip4:{IP_i1} ip4:{IP_i2} -all');
    $spfB = array_values(array_filter($l, fn ($e) => $e->role === 'SPF' && $e->nom === 'b.example.test'))[0];
    expect($spfB->valeurModele)->toBe('v=spf1 ip4:{IP_i2} -all');
    expect(count(array_filter($l, fn ($e) => $e->role === 'DKIM')))->toBe(2)
        ->and(count(array_filter($l, fn ($e) => $e->type === 'PTR')))->toBe(2);
    foreach (array_filter($l, fn ($e) => $e->role === 'DMARC') as $e) {
        expect($e->valeurModele)->toContain('rua=mailto:{BOITE_RAPPORTS_DMARC}');
    }
    $ptr = array_values(array_filter($l, fn ($e) => $e->type === 'PTR'))[0];
    expect($ptr->nom)->toBe('{IP_i1}')->and($ptr->valeurModele)->toBe('mx1.example.test.');
    // aucune vraie IP dans le plan
    expect(json_encode($l))->not->toMatch('/\d+\.\d+\.\d+\.\d+/');
});

it('refuse un couple hors déclaration ou un nom invalide', function () {
    expect(fn () => PlanDnsPool::enregistrements(['a.example.test'], ['i1' => 'mx.example.test'], [['z.example.test', 'i1']]))->toThrow(InvalidArgumentException::class);
    expect(fn () => PlanDnsPool::enregistrements(['nom invalide'], ['i1' => 'mx.example.test'], [['nom invalide', 'i1']]))->toThrow(InvalidArgumentException::class);
    expect(fn () => PlanDnsPool::enregistrements([], [], []))->toThrow(InvalidArgumentException::class);
});

it('n\'admet en rotation qu\'un couple dont le SPF est juste', function () {
    $r = fn (string $spfIp) => new RapportControle('a.example.test', [
        new PointControle('spf_present', 'ok'), new PointControle('spf_unique', 'ok'),
        new PointControle('spf_se_termine_par_all', 'ok'), new PointControle('spf_autorise_ip', $spfIp),
    ]);
    expect(PlanDnsPool::admisEnRotation($r('ok')))->toBeTrue()
        ->and(PlanDnsPool::admisEnRotation($r('ko')))->toBeFalse()
        ->and(PlanDnsPool::admisEnRotation($r('avert')))->toBeFalse()
        ->and(PlanDnsPool::admisEnRotation(new RapportControle('a.example.test', [])))->toBeFalse();
});
