<?php

use App\Envoi\ListesNoires\Alerteur;
use App\Envoi\ListesNoires\DepotControles;
use App\Envoi\ListesNoires\DetecteurResolveurPublic;
use App\Envoi\ListesNoires\ResolveurDedie;
use App\Envoi\ListesNoires\ResolveurDns;
use App\Envoi\ListesNoires\ResolveurSysteme;
use App\Envoi\ListesNoires\Ressource;
use App\Envoi\ListesNoires\SourceRessources;
use App\Envoi\ListesNoires\StatutListe;
use App\Envoi\ListesNoires\SurveillanceListes;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Support\PointsDeTestListes;
use Tests\TestCase;

/** @param  string|list<string>  $adresses  serveurs de noms du système */
function fauxResolveur(string|array $adresses, array $reponses, bool $panne = false, bool $sondeOk = true): ResolveurDns
{
    return new class((array) $adresses, $reponses, $panne, $sondeOk) implements ResolveurDns
    {
        public array $requetes = [];

        public function __construct(private array $a, private array $r, private bool $panne, private bool $sondeOk) {}

        public function adresses(): array
        {
            return $this->a;
        }

        public function interroger(string $nom): array
        {
            if (($point = PointsDeTestListes::reponse($nom, $this->sondeOk)) !== null) {
                return $point;
            }
            $this->requetes[] = $nom;
            if ($this->panne) {
                throw new RuntimeException('timeout');
            }

            return $this->r[$nom] ?? [];
        }
    };
}

function fauxDepot(): DepotControles
{
    return new class implements DepotControles
    {
        public array $lignes = [];

        public ?string $casse = null;

        public function enregistrer(Ressource $r, StatutListe $statut, string $zone, ?string $reponse, bool $pause, DateTimeImmutable $controleLe, ?DateTimeImmutable $pauseLe = null): bool
        {
            if ($r->valeur === $this->casse) {
                throw new RuntimeException('base indisponible');
            }
            $d = end($this->lignes);
            // même dédoublonnage horaire que DepotControlesDb pour un état inchangé non « listé »
            if ($d !== false && ! $pause && $d['statut'] === $statut && $d['zone'] === $zone
                && $controleLe->getTimestamp() - $d['controleLe']->getTimestamp() < 3600) {
                return false;
            }
            $this->lignes[] = compact('statut', 'zone', 'reponse', 'pause', 'controleLe', 'pauseLe');

            return true;
        }

        public function dernierStatut(Ressource $r): ?StatutListe
        {
            $d = end($this->lignes);

            return $d === false ? null : $d['statut'];
        }

        public function enPause(Ressource $r): bool
        {
            return (bool) end($this->lignes)['pause'];
        }
    };
}

function fauxAlerteur(): Alerteur
{
    return new class implements Alerteur
    {
        public array $alertes = [];

        public array $nonFiables = [];

        public function alerter(Ressource $r, string $zone, string $reponse): void
        {
            $this->alertes[] = [$r->valeur, $zone, $reponse];
        }

        public function alerterNonFiable(Ressource $r, string $raison): void
        {
            $this->nonFiables[] = [$r->valeur, $raison];
        }
    };
}

function surveillance(ResolveurDns $res, DepotControles $d, Alerteur $a, string $quand = '2026-11-11 10:00:00'): SurveillanceListes
{
    return new SurveillanceListes($res, $d, $a, ['zen.spamhaus.org'], ['dbl.spamhaus.org'], fn () => new DateTimeImmutable($quand));
}

test('réponse « listé » : pause immédiate (même passage) et alerte', function () {
    $d = fauxDepot();
    $a = fauxAlerteur();
    $res = fauxResolveur('127.0.0.1', ['4.3.2.1.zen.spamhaus.org' => ['127.0.0.2']]);
    $r = new Ressource('ws', Ressource::IP, '1.2.3.4');

    expect(surveillance($res, $d, $a)->controlerUne($r))->toBe(StatutListe::Liste);

    $l = $d->lignes[0];
    expect($l['pause'])->toBeTrue()
        ->and($l['pauseLe'])->toEqual($l['controleLe'])
        ->and($d->enPause($r))->toBeTrue()
        ->and($a->alertes)->toBe([['1.2.3.4', 'zen.spamhaus.org', '127.0.0.2']]);
});

test('domaine listé : pause + alerte', function () {
    $d = fauxDepot();
    $a = fauxAlerteur();
    $res = fauxResolveur('10.0.0.53', ['mauvais.example.dbl.spamhaus.org' => ['127.0.1.2']]);

    expect(surveillance($res, $d, $a)->controlerUne(new Ressource('ws', Ressource::DOMAINE, 'Mauvais.Example')))->toBe(StatutListe::Liste);
    expect($a->alertes)->toHaveCount(1)->and($d->lignes[0]['pause'])->toBeTrue();
});

test('résolveur public détecté : non fiable, jamais vert, aucune requête', function (string $ip) {
    $d = fauxDepot();
    $res = fauxResolveur($ip, []);

    expect(surveillance($res, $d, fauxAlerteur())->controlerUne(new Ressource('ws', Ressource::IP, '1.2.3.4')))->toBe(StatutListe::NonFiable);
    expect($d->lignes[0]['statut'])->toBe(StatutListe::NonFiable)->and($d->lignes[0]['pause'])->toBeFalse()->and($res->requetes)->toBe([]);
})->with(['8.8.8.8', '1.1.1.1', '9.9.9.9', '203.0.113.7', 'pas-une-ip', '']);

test('détecteur : locaux fiables', function (string $ip) {
    expect(DetecteurResolveurPublic::estPublic($ip))->toBeFalse();
})->with(['127.0.0.1', '10.1.2.3', '172.20.0.2', '192.168.1.1', '::1']);

test('172.32.x est public', fn () => expect(DetecteurResolveurPublic::estPublic('172.32.0.1'))->toBeTrue());

test('non listé : vert seulement avec un résolveur local', function () {
    $d = fauxDepot();
    expect(surveillance(fauxResolveur('127.0.0.1', []), $d, fauxAlerteur())->controlerUne(new Ressource('ws', Ressource::IP, '1.2.3.4')))->toBe(StatutListe::NonListe);
});

test('panne DNS ou code 127.255.255.x : non fiable, pas vert, pas de pause', function () {
    $r = new Ressource('ws', Ressource::IP, '1.2.3.4');
    $d = fauxDepot();
    expect(surveillance(fauxResolveur('127.0.0.1', [], true), $d, fauxAlerteur())->controlerUne($r))->toBe(StatutListe::NonFiable);
    $d2 = fauxDepot();
    $res = fauxResolveur('127.0.0.1', ['4.3.2.1.zen.spamhaus.org' => ['127.255.255.254']]);
    expect(surveillance($res, $d2, fauxAlerteur())->controlerUne($r))->toBe(StatutListe::NonFiable);
    expect($d2->lignes[0]['pause'])->toBeFalse();
});

test('planification : toutes les minutes (< 5 min)', function () {
    $e = collect(app(Schedule::class)->events())
        ->first(fn ($ev) => str_contains((string) $ev->command, 'envoi:listes-noires:controler'));
    expect($e)->not->toBeNull()->and($e->expression)->toBe('* * * * *');
})->uses(TestCase::class);

test('M2 : un seul serveur de noms public, relayé (127.0.0.11) ou absent => non fiable, aucune requête', function (array $adresses) {
    $d = fauxDepot();
    $res = fauxResolveur($adresses, ['4.3.2.1.zen.spamhaus.org' => ['127.0.0.2']]);

    expect(surveillance($res, $d, fauxAlerteur())->controlerUne(new Ressource('ws', Ressource::IP, '1.2.3.4')))->toBe(StatutListe::NonFiable);
    expect($res->requetes)->toBe([])->and($d->lignes[0]['pause'])->toBeFalse();
})->with([[['127.0.0.1', '8.8.8.8']], [['127.0.0.11']], [['10.0.0.53', '1.1.1.1']], [[]]]);

test('M2 : sonde de contrôle muette ou refusée => non fiable (même résolveur « local »)', function (bool $ok, array $adresses) {
    $d = fauxDepot();
    $res = fauxResolveur($adresses, [], false, $ok);

    expect(surveillance($res, $d, fauxAlerteur())->controlerUne(new Ressource('ws', Ressource::IP, '1.2.3.4')))->toBe($ok ? StatutListe::NonListe : StatutListe::NonFiable);
    expect($d->lignes[0]['reponse'])->toBe($ok ? null : 'sonde_ko');
})->with([[false, ['127.0.0.1']], [true, ['127.0.0.1']]]);

test('M2 : ResolveurSysteme lit les nameserver de resolv.conf', function () {
    $f = tempnam(sys_get_temp_dir(), 'rc');
    file_put_contents($f, "# test\nsearch example.invalid\nnameserver 10.0.0.53\nnameserver  127.0.0.11 \noptions ndots:0\nnameserver pas-une-ip\n");
    expect((new ResolveurSysteme($f))->adresses())->toBe(['10.0.0.53', '127.0.0.11']);
    expect((new ResolveurSysteme('/inexistant/resolv.conf'))->adresses())->toBe([]);
    unlink($f);
});

test('M2 : détecteur — 127.0.0.11 (relais Docker) et liste vide ne sont pas fiables', function () {
    expect(DetecteurResolveurPublic::estPublic('127.0.0.11'))->toBeTrue()
        ->and(DetecteurResolveurPublic::estFiable([]))->toBeFalse()
        ->and(DetecteurResolveurPublic::estFiable(['127.0.0.1', '10.0.0.2']))->toBeTrue()
        ->and(DetecteurResolveurPublic::estFiable(['127.0.0.1', '127.0.0.11']))->toBeFalse();
});

test('M3 : alerte dès le premier passage non fiable, puis une fois par heure au plus', function () {
    $d = fauxDepot();
    $a = fauxAlerteur();
    $r = new Ressource('ws', Ressource::IP, '1.2.3.4');
    $res = fauxResolveur('127.0.0.1', [], false, false);

    surveillance($res, $d, $a, '2026-11-11 10:00:00')->controlerUne($r);
    surveillance($res, $d, $a, '2026-11-11 10:01:00')->controlerUne($r);
    surveillance($res, $d, $a, '2026-11-11 10:30:00')->controlerUne($r);
    expect($a->nonFiables)->toBe([['1.2.3.4', 'sonde_ko']]);

    surveillance($res, $d, $a, '2026-11-11 11:00:01')->controlerUne($r);
    expect($a->nonFiables)->toHaveCount(2);
});

test('M3 : la commande échoue (FAILURE) s\'il y a au moins un non fiable ou une ressource rejetée', function (array $adresses, array $rejets, int $code) {
    $d = fauxDepot();
    $s = surveillance(fauxResolveur($adresses, []), $d, fauxAlerteur());
    $source = new class($rejets) implements SourceRessources
    {
        public function __construct(private array $rejets) {}

        public function toutes(): array
        {
            return [new Ressource('ws', Ressource::IP, '1.2.3.4')];
        }

        public function rejets(): array
        {
            return $this->rejets;
        }
    };
    $this->app->instance(SurveillanceListes::class, $s);
    $this->app->instance(SourceRessources::class, $source);

    $this->artisan('envoi:listes-noires:controler')->assertExitCode($code);
})->with([
    'tout sain' => [['127.0.0.1'], [], 0],
    'non fiable' => [['8.8.8.8'], [], 1],
    'configuration rejetée' => [['127.0.0.1'], ['ip@pas-un-uuid'], 1],
])->uses(TestCase::class);

test('m1 : alerte seulement à la TRANSITION vers listé (pas à chaque minute)', function () {
    $d = fauxDepot();
    $a = fauxAlerteur();
    $r = new Ressource('ws', Ressource::IP, '1.2.3.4');
    $listé = fauxResolveur('127.0.0.1', ['4.3.2.1.zen.spamhaus.org' => ['127.0.0.2']]);
    $propre = fauxResolveur('127.0.0.1', []);

    surveillance($listé, $d, $a)->controlerUne($r);
    surveillance($listé, $d, $a)->controlerUne($r);
    surveillance($listé, $d, $a)->controlerUne($r);
    expect($a->alertes)->toHaveCount(1);

    surveillance($propre, $d, $a)->controlerUne($r);
    surveillance($listé, $d, $a)->controlerUne($r);
    expect($a->alertes)->toHaveCount(2);
});

test('m3 : IP invalide => non fiable (ressource_invalide), aucune requête DNS', function (string $ip) {
    $d = fauxDepot();
    $res = fauxResolveur('127.0.0.1', []);

    expect(surveillance($res, $d, fauxAlerteur())->controlerUne(new Ressource('ws', Ressource::IP, $ip)))->toBe(StatutListe::NonFiable);
    expect($d->lignes[0]['reponse'])->toBe('ressource_invalide')->and($res->requetes)->toBe([]);
})->with(['999.1.1.1', 'abc', '1.2.3', '1.2.3.4.5', '']);

test('m4 : seules les plages de listage connues comptent « listé », le reste est non fiable', function (string $code, StatutListe $attendu) {
    $d = fauxDepot();
    $a = fauxAlerteur();
    $res = fauxResolveur('127.0.0.1', ['4.3.2.1.zen.spamhaus.org' => [$code]]);

    expect(surveillance($res, $d, $a)->controlerUne(new Ressource('ws', Ressource::IP, '1.2.3.4')))->toBe($attendu);
    expect($d->lignes[0]['pause'])->toBe($attendu === StatutListe::Liste);
})->with([
    ['127.0.0.2', StatutListe::Liste], ['127.0.0.4', StatutListe::Liste], ['127.0.0.11', StatutListe::Liste],
    ['127.0.0.1', StatutListe::NonFiable], ['127.0.0.12', StatutListe::NonFiable], ['203.0.113.9', StatutListe::NonFiable],
    ['127.0.1.255', StatutListe::NonFiable], ['127.255.255.254', StatutListe::NonFiable],
]);

test('m2 : une ressource qui plante est isolée, marquée non fiable ; les suivantes sont contrôlées', function () {
    $d = fauxDepot();
    $d->casse = '1.1.1.9';
    $a = fauxAlerteur();
    $source = new class implements SourceRessources
    {
        public function toutes(): array
        {
            return [new Ressource('ws', Ressource::IP, '1.1.1.9'), new Ressource('ws', Ressource::DOMAINE, 'ok.example')];
        }

        public function rejets(): array
        {
            return [];
        }
    };

    $bilan = surveillance(fauxResolveur('127.0.0.1', []), $d, $a)->controler($source);

    expect($bilan)->toBe(['ip:1.1.1.9' => StatutListe::NonFiable, 'domaine:ok.example' => StatutListe::NonListe])
        ->and($a->nonFiables)->toBe([['1.1.1.9', 'erreur_controle']]);
});

/** Résolveur « local » dont chaque réponse vient de `$f` ; null : réponse normale des points de test, « absent » sinon. */
function resolveurSelon(Closure $f): ResolveurDns
{
    return new class($f) implements ResolveurDns
    {
        public function __construct(private readonly Closure $f) {}

        public function adresses(): array
        {
            return ['127.0.0.1'];
        }

        public function interroger(string $nom): array
        {
            return ($this->f)($nom) ?? PointsDeTestListes::reponse($nom) ?? [];
        }
    };
}

/** @param  list<Ressource>  $ressources */
function sourceDe(array $ressources): SourceRessources
{
    return new class($ressources) implements SourceRessources
    {
        /** @param  list<Ressource>  $r */
        public function __construct(private readonly array $r) {}

        public function toutes(): array
        {
            return $this->r;
        }

        public function rejets(): array
        {
            return [];
        }
    };
}

test('point toujours listé MUET ou en erreur, alors que tout le reste répond « absent » : non fiable, jamais vert', function (string $type, string $valeur, string $positif) {
    $d = fauxDepot();
    $demandes = [];
    $res = resolveurSelon(function (string $nom) use ($positif, &$demandes): ?array {
        $demandes[] = $nom;

        return str_starts_with($nom, $positif) ? throw new RuntimeException('muet, ou SERVFAIL') : null;
    });
    $s = surveillance($res, $d, fauxAlerteur());
    expect($s->controlerUne(new Ressource('ws', $type, $valeur)))->toBe(StatutListe::NonFiable)
        ->and($d->lignes[0]['reponse'])->toBe('sonde_ko')->and($s->raisonsResolveur())->toBe(['sonde_ko'])
        ->and($demandes)->toHaveCount(1); // la ressource n'est pas demandée à un résolveur sans preuve
})->with([[Ressource::IP, '1.2.3.4', '2.0.0.127.'], [Ressource::DOMAINE, 'ok.example', 'dbltest.com.']]);

test('la preuve est refaite à CHAQUE passage : le résolveur devenu infidèle est vu au passage suivant, et son retour aussi', function (bool $parSource) {
    $enPanne = false;
    $res = resolveurSelon(function (string $nom) use (&$enPanne): ?array {
        return $enPanne && str_starts_with($nom, '2.0.0.127.') ? ['127.255.255.254'] : null;
    });
    $s = surveillance($res, fauxDepot(), fauxAlerteur());
    $r = new Ressource('ws', Ressource::IP, '1.2.3.4');
    $passage = fn (): StatutListe => $parSource ? $s->controler(sourceDe([$r]))['ip:1.2.3.4'] : $s->controlerUne($r);
    expect($passage())->toBe(StatutListe::NonListe);
    $enPanne = true;
    expect($passage())->toBe(StatutListe::NonFiable)->and($s->raisonsResolveur())->toBe(['sonde_ko']);
    $enPanne = false;
    expect($passage())->toBe(StatutListe::NonListe)->and($s->raisonsResolveur())->toBe([]);
})->with(['passage complet' => [true], 'une ressource' => [false]]);

test('ENVOI_LISTES_IPS : une IPv4 cachée dans une IPv6 est refusée (non fiable), sans question ; une vraie IPv6 est demandée', function (string $ip, bool $refusee) {
    $d = fauxDepot();
    $res = fauxResolveur('127.0.0.1', []);
    expect(surveillance($res, $d, fauxAlerteur())->controlerUne(new Ressource('ws', Ressource::IP, $ip)))->toBe($refusee ? StatutListe::NonFiable : StatutListe::NonListe)
        ->and($d->lignes[0]['reponse'])->toBe($refusee ? 'ressource_invalide' : null)->and($res->requetes)->toHaveCount($refusee ? 0 : 1);
})->with([
    'projetée' => ['::ffff:192.0.2.1', true], 'projetée, hexadécimale' => ['::FFFF:c000:201', true], 'projetée, écrite en entier' => ['0:0:0:0:0:ffff:c000:0201', true],
    'compatible' => ['::192.0.2.1', true], 'traduite' => ['::ffff:0:192.0.2.1', true], 'NAT64' => ['64:ff9b::192.0.2.1', true], 'NAT64 local' => ['64:ff9b:1::c000:201', true],
    '6to4' => ['2002:c000:201::1', true], 'Teredo' => ['2001:0:c000:201::1', true],
    'IPv6' => ['2001:db8::1', false], 'IPv6 qui finit pareil' => ['2001:db8::ffff:c000:201', false],
]);

test('points de test fidèles mais ressources MUETTES : le passage s\'arrête avant la fin de son verrou, le reste est non fiable', function () {
    $ecoule = 0.0;
    $muet = true;
    $question = ResolveurDedie::DELAI_MS * ResolveurDedie::ESSAIS / 1000;
    $res = resolveurSelon(function (string $nom) use (&$ecoule, &$muet, $question): ?array {
        if ($muet && PointsDeTestListes::reponse($nom) === null) {
            $ecoule += $question;
            throw new RuntimeException('muet');
        }

        return null;
    });
    $d = fauxDepot();
    $s = new SurveillanceListes($res, $d, fauxAlerteur(), ['zen.spamhaus.org'], ['dbl.spamhaus.org'], fn () => new DateTimeImmutable('2026-11-11 10:00:00'), function () use (&$ecoule): float {
        return $ecoule;
    });
    $source = sourceDe(array_map(fn (int $i): Ressource => new Ressource('ws', Ressource::DOMAINE, "d{$i}.example"), range(1, 500)));
    $verrou = 60 * (int) collect(app(Schedule::class)->events())->first(fn ($ev) => str_contains((string) $ev->command, 'envoi:listes-noires:controler'))->expiresAt;

    expect(array_unique(array_values($s->controler($source)), SORT_REGULAR))->toBe([StatutListe::NonFiable])
        ->and($ecoule)->toBeGreaterThanOrEqual(SurveillanceListes::DUREE_MAX_S)->toBeLessThan($verrou - 60)
        // Pire cas : la dernière ressource commencée demande encore ses deux points de test et sa réponse.
        ->and(SurveillanceListes::DUREE_MAX_S + 3 * $question)->toBeLessThan($verrou - 60)
        ->and(end($d->lignes)['reponse'])->toBe('passage_trop_long')->and($s->raisonsResolveur())->toBe(['passage_trop_long']);

    $muet = false; // passage suivant : le temps est recompté
    expect(array_unique(array_values($s->controler($source)), SORT_REGULAR))->toBe([StatutListe::NonListe])->and($s->raisonsResolveur())->toBe([]);
})->uses(TestCase::class);
