<?php

namespace Tests\Support;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Un essai SANS `RefreshDatabase` trouve une base migrée, même s'il est le tout premier du processus.
 *
 * Seul `RefreshDatabase` migrait la base : un essai qui s'en passe comptait sur un fichier joué avant lui. Le découpage de la CI suit les
 * durées, donc chaque fichier ajouté peut mettre un tel essai en tête de sa part, sur une base neuve et sans tables.
 */
final class BaseMigree
{
    private static bool $verifiee = false;

    /** Une vérification par processus. `RefreshDatabase` migre lui-même : rien à faire pour lui. */
    public static function assurer(TestCase $essai): void
    {
        if (self::$verifiee || in_array(RefreshDatabase::class, class_uses_recursive($essai), true)) {
            return;
        }
        self::$verifiee = true;
        self::migrerSiVierge();
    }

    /** Vierge = sans registre des migrations. Une base déjà migrée n'est jamais modifiée. @return bool vrai si la base vient d'être migrée */
    public static function migrerSiVierge(): bool
    {
        if (Schema::hasTable('migrations')) {
            return false;
        }
        if (Artisan::call('migrate', ['--force' => true]) !== 0) {
            throw new RuntimeException('La base de test est vierge et sa migration a échoué.');
        }
        app(Kernel::class)->setArtisan(null); // comme RefreshDatabase : l'essai repart d'une console neuve

        return true;
    }
}
