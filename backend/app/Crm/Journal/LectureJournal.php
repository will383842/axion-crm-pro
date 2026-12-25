<?php

namespace App\Crm\Journal;

use App\Support\MasquageCoordonnees;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * CRM v2 · L8-04 — lecture du journal (`business_events`) par curseur.
 *
 * Tri `created_at DESC, id DESC` (l'index L8-01). Le curseur est le couple (instant, id) de la dernière ligne :
 * stable même quand plusieurs lignes partagent le même instant. On lit `par_page + 1` lignes pour savoir
 * s'il y a une suite : aucun `count(*)`. L'espace est filtré explicitement EN PLUS de la RLS.
 */
class LectureJournal
{
    public const PAR_PAGE_MAX = 100;

    /**
     * @param  array{acteur?: ?string, action?: ?string, ressource?: ?string, du?: ?string, au?: ?string}  $filtres
     * @return array{data: list<array<string, mixed>>, suivant: ?string}
     */
    public function page(string $espace, array $filtres, ?string $avant, int $parPage, bool $masquer): array
    {
        $parPage = max(1, min($parPage, self::PAR_PAGE_MAX));
        $q = DB::table('business_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.actor_user_id')
            ->where('e.workspace_id', $espace)
            ->orderByDesc('e.created_at')->orderByDesc('e.id')
            ->limit($parPage + 1)
            ->select('e.id', DB::raw("to_char(e.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') as cree"), 'e.actor_user_id', 'u.name as acteur_nom', 'e.action', 'e.resource_type', 'e.resource_id', 'e.context');

        if (! empty($filtres['acteur'])) {
            $q->where('e.actor_user_id', $filtres['acteur']);
        }
        if (! empty($filtres['action'])) {
            $q->where('e.action', $filtres['action']);
        }
        if (! empty($filtres['ressource'])) {
            [$type, $id] = array_pad(explode(':', $filtres['ressource'], 2), 2, null);
            $q->where('e.resource_type', $type);
            if ($id !== null && $id !== '') {
                $q->where('e.resource_id', $id);
            }
        }
        // Période en UTC : « du » inclus à 00:00:00, « au » inclus jusqu'à la fin du jour.
        if (! empty($filtres['du'])) {
            $q->where('e.created_at', '>=', CarbonImmutable::parse($filtres['du'], 'UTC')->startOfDay()->format('Y-m-d H:i:s') . '+00');
        }
        if (! empty($filtres['au'])) {
            $q->where('e.created_at', '<', CarbonImmutable::parse($filtres['au'], 'UTC')->startOfDay()->addDay()->format('Y-m-d H:i:s') . '+00');
        }
        if ($avant !== null) {
            [$instant, $id] = self::decoder($avant);
            $q->where(fn ($w) => $w->where('e.created_at', '<', $instant . '+00')
                ->orWhere(fn ($x) => $x->where('e.created_at', '=', $instant . '+00')->where('e.id', '<', $id)));
        }

        $lignes = $q->get()->all();
        $suite = count($lignes) > $parPage;
        $lignes = array_slice($lignes, 0, $parPage);
        $dernier = $lignes === [] ? null : $lignes[count($lignes) - 1];

        return [
            'data' => array_map(fn ($l) => $this->ligne($l, $masquer), $lignes),
            'suivant' => $suite && $dernier ? self::encoder((string) $dernier->cree, (int) $dernier->id) : null,
        ];
    }

    /** @return array{0: string, 1: int} */
    public static function decoder(string $curseur): array
    {
        $brut = base64_decode(strtr($curseur, '-_', '+/'), true);
        if ($brut === false || preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d+)?)\|(\d+)$/', $brut, $m) !== 1) {
            abort(422, 'Curseur invalide.');
        }

        return [$m[1], (int) $m[2]];
    }

    private static function encoder(string $instant, int $id): string
    {
        return rtrim(strtr(base64_encode($instant . '|' . $id), '+/', '-_'), '=');
    }

    /** @return array<string, mixed> */
    private function ligne(\stdClass $l, bool $masquer): array
    {
        $details = json_decode((string) $l->context, true);
        $details = is_array($details) ? $details : [];

        return [
            'id' => (int) $l->id,
            'le' => CarbonImmutable::parse($l->cree, 'UTC')->format('Y-m-d\TH:i:s\Z'),
            'acteur' => $l->actor_user_id ? ['id' => (string) $l->actor_user_id, 'nom' => $l->acteur_nom] : null,
            'action' => $l->action,
            'ressource' => $l->resource_type ? ['type' => $l->resource_type, 'id' => $l->resource_id] : null,
            'details' => $masquer ? $this->masquer($details) : $details,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $d
     * @return array<array-key, mixed>
     */
    private function masquer(array $d): array
    {
        foreach ($d as $cle => $valeur) {
            if (is_array($valeur)) {
                $d[$cle] = $this->masquer($valeur);
            } elseif (is_string($cle) && preg_match('/^(ip|adresse_ip|adresse|empreinte)/i', $cle) === 1) {
                $d[$cle] = '***';
            } elseif (is_string($valeur)) {
                $texte = MasquageCoordonnees::sansProfil($valeur); // les liens d'abord : l'un d'eux peut contenir une adresse
                $d[$cle] = str_contains($texte, '@') ? MasquageCoordonnees::email($texte) : $texte;
            }
        }

        return $d;
    }
}
