<?php

/** Le code de la base gardé par l'erreur du signalement doit se lire comme celui des autres erreurs qui taisent leur message. */

use App\Exceptions\ErreurDuSignalement;
use App\Support\CodeErreurSql;

test('CodeErreurSql lit le code gardé par ErreurDuSignalement', function () {
    expect(CodeErreurSql::de(new ErreurDuSignalement('40001')))->toBe('40001')
        ->and(CodeErreurSql::de(new RuntimeException('autour', 0, new ErreurDuSignalement('57014'))))->toBe('57014')
        ->and(CodeErreurSql::de(new ErreurDuSignalement))->toBeNull();
});
