<?php

declare(strict_types=1);

// Pour coherence_test.lua : étiquettes composées par le vrai code de la passerelle. Arguments : sources.json, IP demandée.
foreach (['Sources', 'Kumo', 'KumoHttp'] as $c) {
    require __DIR__.'/../passerelle/src/'.$c.'.php';
}
[$source, $ip, $nom] = (new Passerelle\Sources($argv[1]))->choisir($argv[2]) ?? exit(1);
echo Passerelle\KumoHttp::etiquettes('11111111-1111-4111-8111-111111111111', $source, $ip, $nom, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
