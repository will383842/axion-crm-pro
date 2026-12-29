<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Middleware\AuditHashChainLogger;
use App\Services\Audit\AuditHashChain;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Throwable;

/**
 * Ce qu'ont en commun les lignes qu'on arrête et remet en service (relais, rotations) : la version d'une ligne ne porte que ses
 * réglages (un usage ou un contrôle de santé ne la périme pas), et le journal dit « arrêtée » ou « activée ».
 */
trait InterrupteurDeLigne
{
    use VerrouOptimiste;

    protected function jetonDeVersion(Model $modele): string
    {
        return $this->versionDeLigne($modele->getAttributes());
    }

    /** @param  array<string, mixed>  $ligne  les valeurs brutes de la base */
    private function versionDeLigne(array $ligne): string
    {
        // Le tirage pondéré compte ses usages dans `metadata.count` : ce compteur n'est pas un réglage.
        $metadata = (array) json_decode((string) ($ligne['metadata'] ?? ''), true);
        unset($metadata['count']);
        $ligne['metadata'] = $metadata;
        $reglages = array_map(static fn (string $c): mixed => $ligne[$c] ?? null, ['id', 'enabled', 'weight', 'type', 'zone', 'cooldown_seconds', 'metadata']);

        return '"' . substr(hash_hmac('sha256', (string) json_encode($reglages), (string) config('app.key')), 0, 32) . '"';
    }

    /** La ligne d'audit de ce geste remplace la ligne générique « modification ». Jamais bloquante : le changement est déjà écrit. */
    private function journaliserInterrupteur(Request $r, string $code, string $espace): void
    {
        $r->attributes->set(AuditHashChainLogger::ATTRIBUT_JOURNAL_PROPRE, true);
        try {
            app(AuditHashChain::class)->record([
                'workspace_id' => $espace,
                'user_id' => (string) $r->user()?->id,
                'method' => $code,
                'path' => $r->path(),
                'status' => 200,
                'ip' => $r->ip(),
                'user_agent' => substr((string) $r->userAgent(), 0, 255),
                'payload_hash' => hash('sha256', (string) json_encode($r->all())),
            ]);
        } catch (Throwable) {
            // Déjà compté et signalé par `AuditHashChain::record()`.
        }
    }
}
