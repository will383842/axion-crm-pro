<?php

namespace App\Crm\Collecte;

use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * V2-03 / V2-04 — INGESTION des commerciaux collectés (`commerciaux_collectes` et `commerciaux_collectes_sources`).
 *
 * Par ligne reçue : normalisation (URL sans fragment, nom, téléphone en +33…, code postal → département), dédoublonnage
 * (1. même page du site, 2. même numéro dans l'espace), provenance (une source par page vue, liée au passage connu),
 * opposition respectée (un numéro opposé n'est JAMAIS gardé ; la fiche et sa page restent tracées).
 *
 * RIEN N'EST EFFACÉ : une fiche existante est seulement complétée (jamais une valeur remplacée par du vide). Aucune fusion
 * ici (la fusion est un geste à part, gardé en base). Aucun envoi, aucun appel. À appeler dans une transaction de l'appelant
 * ou seul : l'espace est posé par `WorkspaceContext`.
 *
 * Hypothèses : la région n'est pas déduite (pas de référentiel dans le code) ; une opposition est cherchée dans `opt_out`
 * (empreinte HMAC, toutes portées) sous toutes les formes du numéro. Clé d'empreinte absente → exception (on n'ingère pas un
 * numéro que l'on ne sait pas contrôler).
 */
final class IngestionCommerciauxCollectes
{
    /**
     * @param  list<array<string, mixed>>  $lot  url, nom?, telephone?, code_postal?, moteur?, clic_utilise?, empreinte_page?, passage_id?
     * @return array{crees: int, mis_a_jour: int, rattaches: int, rejetes: int, opposes: int}
     */
    public function recevoir(string $workspaceId, string $siteId, array $lot): array
    {
        if (DB::table('collecte_sites')->where('workspace_id', $workspaceId)->where('id', $siteId)->doesntExist()) {
            throw new InvalidArgumentException('Site de collecte inconnu pour cet espace.');
        }
        $bilan = ['crees' => 0, 'mis_a_jour' => 0, 'rattaches' => 0, 'rejetes' => 0, 'opposes' => 0];

        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $siteId, $lot, $bilan) {
            return DB::transaction(function () use ($workspaceId, $siteId, $lot, $bilan) {
                foreach ($lot as $ligne) {
                    $url = self::url($ligne['url'] ?? null);
                    if ($url === null) {
                        $bilan['rejetes']++;

                        continue;
                    }
                    $this->une($workspaceId, $siteId, $url, $ligne, $bilan);
                }

                return $bilan;
            });
        });
    }

    /** @param  array<string, mixed>  $ligne */
    private function une(string $ws, string $site, string $url, array $ligne, array &$bilan): void
    {
        $tel = NormaliseurTelephone::internationale(is_string($ligne['telephone'] ?? null) ? $ligne['telephone'] : null);
        if ($tel !== null && $this->opposee($ligne['telephone'])) {
            $tel = null;
            $bilan['opposes']++;
        }
        $cp = is_string($ligne['code_postal'] ?? null) && preg_match('/^\d{5}$/', trim($ligne['code_postal'])) === 1 ? trim($ligne['code_postal']) : null;
        $champs = [
            'nom' => self::nom($ligne['nom'] ?? null),
            'telephone' => $tel,
            'code_postal' => $cp,
            'departement' => $cp === null ? null : self::departement($cp),
            'empreinte_page' => is_string($ligne['empreinte_page'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $ligne['empreinte_page']) === 1 ? $ligne['empreinte_page'] : null,
        ];
        $moteur = ($ligne['moteur'] ?? 'http') === 'navigateur' ? 'navigateur' : 'http';
        $clic = (bool) ($ligne['clic_utilise'] ?? false);

        $existant = DB::table('commerciaux_collectes')->where('site_id', $site)->where('url', $url)->first();
        $parPage = $existant !== null;
        if ($existant === null && $tel !== null) {
            $existant = DB::table('commerciaux_collectes')->where('telephone', $tel)->first();
        }
        // Fiche fusionnée : on rejoint la survivante.
        while ($existant !== null && $existant->fusionnee_dans !== null) {
            $existant = DB::table('commerciaux_collectes')->where('id', $existant->fusionnee_dans)->first();
        }

        if ($existant === null) {
            $id = (string) Str::uuid();
            DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => $url,
                'moteur' => $moteur, 'clic_utilise' => $clic] + $champs);
            $bilan['crees']++;
        } else {
            $id = $existant->id;
            $maj = ['modifie_le' => now(), 'absente_depuis' => null];
            foreach ($champs as $k => $v) {
                if ($v !== null && $existant->{$k} === null && ! ($k === 'telephone' && DB::table('commerciaux_collectes')->where('telephone', $v)->where('id', '!=', $id)->exists())) {
                    $maj[$k] = $v;
                }
            }
            if ($parPage) {
                $maj += ['moteur' => $moteur, 'clic_utilise' => $clic];
                $bilan['mis_a_jour']++;
            } else {
                $bilan['rattaches']++;
            }
            DB::table('commerciaux_collectes')->where('id', $id)->update($maj);
        }

        $passage = is_string($ligne['passage_id'] ?? null) && Str::isUuid($ligne['passage_id'])
            && DB::table('collecte_passages')->where('workspace_id', $ws)->where('id', $ligne['passage_id'])->exists() ? $ligne['passage_id'] : null;
        DB::statement(
            'INSERT INTO commerciaux_collectes_sources (id, workspace_id, commercial_id, site_id, url, passage_id) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (commercial_id, site_id, url) DO NOTHING',
            [(string) Str::uuid(), $ws, $id, $site, $url, $passage],
        );
    }

    /** Le numéro, sous toutes ses formes, figure-t-il dans le registre d'oppositions ? */
    private function opposee(string $brut): bool
    {
        $cle = config('crm.provenance_tiers.cle_empreinte_telephone');
        if (! is_string($cle) || strlen($cle) < EmpreinteTelephone::LONGUEUR_MINIMALE_CLE) {
            throw new RuntimeException('Clé d\'empreinte des téléphones absente : ingestion refusée.');
        }
        $empreintes = NormaliseurTelephone::empreintesARechercher($brut);

        return $empreintes !== [] && DB::table('opt_out')->whereIn('phone_hash', $empreintes)->exists();
    }

    private static function url(mixed $brut): ?string
    {
        if (! is_string($brut)) {
            return null;
        }
        $p = parse_url(trim($brut));
        if ($p === false || ! in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) {
            return null;
        }
        $url = strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '')
            . ($p['path'] ?? '') . (isset($p['query']) ? '?' . $p['query'] : '');

        return strlen($url) <= 2048 && preg_match('/^https?:\/\/[^\s]+$/', $url) === 1 ? $url : null;
    }

    private static function nom(mixed $brut): ?string
    {
        if (! is_string($brut)) {
            return null;
        }
        $nom = trim((string) preg_replace('/\s+/u', ' ', $brut));

        return $nom === '' ? null : mb_substr($nom, 0, 200);
    }

    private static function departement(string $cp): ?string
    {
        $d = match (true) {
            str_starts_with($cp, '200'), str_starts_with($cp, '201') => '2A',
            str_starts_with($cp, '20') => '2B',
            str_starts_with($cp, '97') => substr($cp, 0, 3),
            default => substr($cp, 0, 2),
        };

        return preg_match('/^(0[1-9]|1[0-9]|2[1-9]|[3-8][0-9]|9[0-5]|2A|2B|97[1-6])$/', $d) === 1 ? $d : null;
    }
}
