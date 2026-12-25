<?php

namespace App\Envoi\Restauration;

use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Témoin HORS BASE (fichier du volume `storage`, commun à l'API, aux files et au planificateur) : l'identité de la dernière base constatée
 * saine. Une restauration recrée les tables, donc change leur identifiant interne (OID) : la base ne correspond plus au témoin et la porte
 * d'envoi se ferme toute seule, sans que personne n'ait à y penser. Témoin absent, illisible ou base muette : fermé.
 * Limite : un retour arrière de TOUTE la machine (instantané du disque) ramène aussi ce fichier ; il faut alors le déclarer à la main.
 */
final class TemoinBase
{
    public const FICHIER = 'temoin-base.json';

    private const SAIN = 'sain';

    private const RESTAURATION = 'restauration';

    /** @param  (Closure(): string)|null  $identite  tests seulement */
    public function __construct(private readonly string $dossier, private readonly ?Closure $identite = null) {}

    /** Raison de la fermeture, ou null si la base est bien celle constatée saine. */
    public function ferme(): ?string
    {
        try {
            $t = $this->lire();
            if ($t === null) {
                return 'temoin_absent';
            }
            if (($t['etat'] ?? null) !== self::SAIN || ! is_string($t['identite'] ?? null)) {
                return 'rattrapage_a_faire';
            }

            return hash_equals($t['identite'], $this->identite()) ? null : 'base_changee';
        } catch (Throwable) {
            return 'temoin_illisible';
        }
    }

    public function existe(): bool
    {
        return is_file($this->chemin());
    }

    /** Date de la sauvegarde d'une restauration déclarée et pas encore rattrapée. */
    public function sauvegardeDeclaree(): ?DateTimeImmutable
    {
        try {
            $t = $this->lire();

            return ($t['etat'] ?? null) === self::RESTAURATION ? new DateTimeImmutable((string) $t['sauvegarde_le']) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Ferme l'envoi, même si la base est injoignable. Déclarée deux fois : la sauvegarde la plus ancienne l'emporte. */
    public function declarer(DateTimeImmutable $sauvegardeLe, string $auteur): void
    {
        $deja = $this->sauvegardeDeclaree();
        $this->ecrire(['etat' => self::RESTAURATION, 'sauvegarde_le' => ($deja === null ? $sauvegardeLe : min($deja, $sauvegardeLe))->format('c'), 'auteur' => $auteur, 'le' => now()->format('c')]);
    }

    public function constater(string $auteur): void
    {
        $this->ecrire(['etat' => self::SAIN, 'identite' => $this->identite(), 'auteur' => $auteur, 'le' => now()->format('c')]);
    }

    private function identite(): string
    {
        return $this->identite !== null ? ($this->identite)() : (string) DB::selectOne(
            "SELECT s.system_identifier::text || ':' || d.oid || ':' || 'public.envoi_journal_commandes'::regclass::oid AS i FROM pg_control_system() s, pg_database d WHERE d.datname = current_database()",
        )->i;
    }

    private function chemin(): string
    {
        return $this->dossier . '/' . self::FICHIER;
    }

    /** @return array<mixed>|null */
    private function lire(): ?array
    {
        if (! $this->existe()) {
            return null;
        }
        $t = json_decode((string) file_get_contents($this->chemin()), true, 8, JSON_THROW_ON_ERROR);

        return is_array($t) ? $t : throw new RuntimeException('Témoin illisible.');
    }

    /** @param  array<string, string>  $t */
    private function ecrire(array $t): void
    {
        is_dir($this->dossier) || @mkdir($this->dossier, 0700, true);
        // Remplacement atomique : un lecteur voit l'ancien ou le nouveau, jamais un fichier à moitié écrit.
        $provisoire = $this->chemin() . '.' . getmypid();
        if (@file_put_contents($provisoire, json_encode($t, JSON_THROW_ON_ERROR)) === false || ! @chmod($provisoire, 0600) || ! @rename($provisoire, $this->chemin())) {
            throw new RuntimeException('Témoin de restauration impossible à écrire (dossier hors base).');
        }
    }
}
