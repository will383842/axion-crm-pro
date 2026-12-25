<?php

namespace Tests\Support;

use App\Envoi\Restauration\TemoinBase;
use Illuminate\Contracts\Foundation\Application;

/**
 * La porte d'envoi est fermée tant que la base n'est pas constatée « saine » (hors base, `TemoinBase`). Les tests qui ne portent pas sur la
 * restauration partent d'une base constatée, comme un serveur en marche : dossier jetable propre au processus, identité fixe, sans requête.
 */
final class TemoinDeTest
{
    public static function poser(Application $app): void
    {
        $dossier = sys_get_temp_dir() . '/axion-hors-base-' . getmypid();
        config(['envoi.hors_base_dossier' => $dossier]);
        $temoin = new TemoinBase($dossier, static fn (): string => 'base-de-test');
        if ($temoin->ferme() !== null) {
            $temoin->constater('test');
            register_shutdown_function(static function () use ($dossier): void {
                array_map(unlink(...), glob($dossier . '/*') ?: []);
                @rmdir($dossier);
            });
        }
        $app->instance(TemoinBase::class, $temoin);
    }
}
