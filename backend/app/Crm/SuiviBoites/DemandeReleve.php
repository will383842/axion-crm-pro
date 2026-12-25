<?php

namespace App\Crm\SuiviBoites;

use App\Jobs\ReleverBoiteSuivieJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Demande la lecture des boîtes reliées, en file. Éteinte, elle ne lit pas même la base. */
final class DemandeReleve
{
    public function __construct(private readonly DepotSuiviBoites $depot) {}

    /** @return int boîtes demandées */
    public function pourEspace(string $ws): int
    {
        if (! SuiviBoites::ouvert()) {
            return 0;
        }
        $boites = $this->depot->aRelever($ws);
        foreach ($boites as $b) {
            self::pour($ws, $b['user_id'], $b['id']);
        }

        return count($boites);
    }

    /** Avant un lancement de campagne : ne rend rien et n'échoue jamais, donc ne bloque ni n'ouvre ce lancement. */
    public function avantCampagne(string $ws): void
    {
        try {
            DB::transaction(fn (): int => $this->pourEspace($ws));
        } catch (\Throwable $e) {
            Log::warning('suivi_boites : lecture avant campagne non demandée.', ['exception' => $e::class]);
        }
    }

    public static function pour(string $ws, string $userId, string $boiteId): void
    {
        dispatch((new ReleverBoiteSuivieJob($userId, $boiteId))->pourEspace($ws));
    }
}
