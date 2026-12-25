<?php

namespace Tests\Support;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Test seulement : une décision « accorde » (ou « retire ») consignée, pour les tests qui sortent du mode témoins sans éprouver le feu vert. */
final class AccordFeuVert
{
    public static function poser(string $ws, string $decision = 'accorde'): int
    {
        return (int) WorkspaceContext::run($ws, fn () => DB::table('envoi_feu_vert_decisions')->insertGetId([
            'workspace_id' => $ws, 'decision' => $decision, 'auteur' => 'test', 'motif' => 'Décision fictive de test.', 'empreinte_liste' => 'test',
        ]));
    }
}
