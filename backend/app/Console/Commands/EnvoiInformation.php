<?php

namespace App\Console\Commands;

use App\Envoi\Information\FileInformation;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Message d'information seul (art. 14 du RGPD). À BLANC par défaut : compte qui serait informé, qui reste fermé et pourquoi, sans rien écrire.
 * `--appliquer` met en file (ENVOI_INFORMATION_ACTIVE et notice validée exigés) ; l'envoi reste au séquenceur et à toutes ses gardes.
 * Que des nombres : ni nom, ni adresse. Lancée à la main seulement, jamais planifiée.
 */
class EnvoiInformation extends Command
{
    protected $signature = 'envoi:information {workspace? : identifiant de l\'espace (défaut : tous)} {--appliquer : mettre réellement en file}';

    protected $description = 'Compte (ou met en file avec --appliquer) les personnes à informer de la garde de leurs données ; aucun envoi, aucun nom affiché';

    public function handle(FileInformation $file): int
    {
        $ws = $this->argument('workspace');
        if ($ws !== null && ! Str::isUuid((string) $ws)) {
            $this->error('Espace refusé : identifiant invalide.');

            return self::FAILURE;
        }
        $appliquer = (bool) $this->option('appliquer');
        $espaces = DB::table('workspaces')->whereNull('deleted_at')->when($ws !== null, fn ($q) => $q->where('id', $ws))->orderBy('id')->pluck('id');
        $lignes = [];
        $echecs = 0;
        foreach ($espaces as $espace) {
            try {
                $bilan = WorkspaceContext::run((string) $espace, fn (): array => $file->passer((string) $espace, new DateTimeImmutable(now()->toIso8601String()), $appliquer));
            } catch (RuntimeException $e) {
                // Classe seulement pour une erreur de la base : son message peut contenir une adresse.
                $this->error($espace . ' : ' . ($e::class === RuntimeException::class ? $e->getMessage() : $e::class));
                $echecs++;

                continue;
            }
            foreach ($bilan as $issue => $nombre) {
                $lignes[] = [$espace, $issue, $nombre];
            }
        }
        $this->table(['espace', 'issue', 'nombre'], $lignes);
        $this->line($appliquer ? 'Mis en file seulement : le séquenceur enverra sous toutes ses gardes.' : 'À BLANC : rien n\'a été écrit ni envoyé. Relancer avec --appliquer pour mettre en file.');

        return $echecs === 0 && $espaces->isNotEmpty() ? self::SUCCESS : self::FAILURE;
    }
}
