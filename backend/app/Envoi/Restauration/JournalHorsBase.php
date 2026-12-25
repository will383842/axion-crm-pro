<?php

namespace App\Envoi\Restauration;

use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Journal HORS BASE, en ajout seul, de ce qu'une restauration ferait oublier : les départs (notés AVANT le réseau) et les oppositions.
 * Une ligne = un objet JSON chiffré (`APP_KEY`) : aucune empreinte ni aucun numéro lisible dans le fichier.
 *  - Départ non noté = message non envoyé (`noter` lève), verrou du fichier tenu trop longtemps par un processus figé compris.
 *  - Opposition non notée = opposition quand même enregistrée en base, alerte critique : un refus n'est jamais bloqué.
 * Les refus sont captés à la source par `CaptureRefus`.
 */
final class JournalHorsBase
{
    public const FICHIER = 'journal.chiffre';

    public const MARQUE = 'journal-incomplet';

    private const CLE_MARQUE = 'envoi:restauration:journal-incomplet';

    /** Bornes de l'attente du verrou (`envoi.journal_verrou_secondes`) : jamais sans fin, jamais nulle. */
    private const VERROU_MIN_SECONDES = 1;

    private const VERROU_MAX_SECONDES = 30;

    private static int $muet = 0;

    public function __construct(private readonly string $dossier, private readonly int $verrouSecondes = 5) {}

    /**
     * Rien n'est noté pendant $f : rejeu du journal lui-même, essai à blanc.
     *
     * @template T
     *
     * @param  Closure(): T  $f
     * @return T
     */
    public static function sansNoter(Closure $f): mixed
    {
        self::$muet++;
        try {
            return $f();
        } finally {
            self::$muet--;
        }
    }

    public function existe(): bool
    {
        return is_file($this->chemin());
    }

    /**
     * @param  array<string, mixed>  $donnees
     *
     * @throws JournalOccupe verrou non obtenu à temps ; rien n'est écrit
     */
    public function noter(string $type, array $donnees = []): void
    {
        if (self::$muet > 0) {
            return;
        }
        TemoinBase::preparer($this->dossier);
        $f = @fopen($this->chemin(), 'a+b');
        if ($f === false) {
            throw new RuntimeException('Journal hors base impossible à ouvrir.');
        }
        try {
            $this->verrouiller($f);
            $texte = $this->ligne($type, $donnees);
            if ((fstat($f)['size'] ?? 0) === 0) {
                TemoinBase::proteger($this->chemin());
                $texte = $this->ligne('debut', []) . $texte;
            } else {
                fseek($f, -1, SEEK_END);
                $texte = (fgetc($f) === "\n" ? '' : "\n") . $texte; // ligne coupée par une panne : elle seule est perdue
            }
            if (fwrite($f, $texte) !== strlen($texte) || ! fflush($f) || ! fsync($f)) {
                throw new RuntimeException('Journal hors base impossible à écrire.');
            }
        } finally {
            fclose($f);
        }
    }

    /**
     * Attente BORNÉE : un processus figé (ni mort, ni vivant) garde son verrou pour toujours, il bloquerait tous les envois sans rien dire.
     * Horloge monotone : ni l'heure du système ni celle des tests n'allongent l'attente.
     *
     * @param  resource  $f
     */
    private function verrouiller($f): void
    {
        $secondes = max(self::VERROU_MIN_SECONDES, min(self::VERROU_MAX_SECONDES, $this->verrouSecondes));
        $fin = hrtime(true) + $secondes * 1_000_000_000;
        while (! flock($f, LOCK_EX | LOCK_NB, $occupe)) {
            if ($occupe !== 1) {
                throw new RuntimeException('Journal hors base impossible à verrouiller.');
            }
            if (hrtime(true) >= $fin) {
                $this->alerterOccupe();
                throw new JournalOccupe($secondes);
            }
            usleep(10_000);
        }
    }

    /** Une alerte par heure : le blocage dure, et chaque message le rencontre. */
    private function alerterOccupe(): void
    {
        try {
            if (! Cache::add('envoi:restauration:journal-occupe', 1, 3600)) {
                return;
            }
        } catch (Throwable) {
            // cache en panne : prévenir deux fois plutôt que se taire
        }
        self::alerter('envoi.journal hors base : verrou tenu trop longtemps, aucun message ne part. Chercher un processus figé du CRM (runbook-restauration.md, « Dossier hors base »).', []);
    }

    /**
     * Photo de ce que le temps A a validé pour ce départ, prise juste avant l'appel du serveur.
     *
     * @return string numéro de la tentative, à rendre à `noterRefus` si le serveur refuse pour de bon
     */
    public function noterDepart(string $ws, string $cle, \stdClass $ins, int $rang): string
    {
        $tentative = bin2hex(random_bytes(8));
        $ligne = static fn (string $table, string $colonne, string $valeur): ?array => ($l = DB::table($table)->where('workspace_id', $ws)->where($colonne, $valeur)
            ->when($table === 'envoi_messages', fn ($q) => $q->where('etape', $rang))->first()) === null ? null : (array) $l;
        $this->noter('depart', [
            'tentative' => $tentative, 'ws' => $ws, 'cle' => $cle, 'rang' => $rang, 'empreinte' => trim((string) $ins->empreinte_adresse),
            'inscription' => array_intersect_key((array) $ins, array_flip(['id', 'workspace_id', 'sequence_id', 'contact_id', 'entreprise_id'])),
            'injection' => $ligne('envoi_injections_locales', 'cle_idempotence', $cle),
            'message' => $ligne('envoi_messages', 'inscription_id', (string) $ins->id),
            'depart' => $ligne('envoi_departs', 'cle_depart', $cle),
        ]);

        return $tentative;
    }

    /** Refus CERTAIN : cette tentative n'est pas partie. Ne lève jamais : au pire, le message est tenu pour parti après une restauration. */
    public function noterRefus(string $tentative): void
    {
        try {
            $this->noter('refus', ['tentative' => $tentative]);
        } catch (Throwable $e) {
            self::alerter('envoi.journal hors base : refus non noté.', ['erreur' => $e::class]);
        }
    }

    /**
     * Un refus est en base mais pas au journal : une restauration le perdrait. Marque posée HORS du journal (qui ne s'écrit peut-être plus) :
     * au journal si possible, sinon dans le dossier, sinon dans le cache, lui aussi hors de PostgreSQL. Elle devient un trou au rattrapage.
     * NE LÈVE JAMAIS, disque plein et journaux de l'application compris : une exception ici annulerait le refus lui-même.
     */
    public function marquerIncomplet(string $table, Throwable $e): void
    {
        self::alerter('envoi.journal hors base : un refus est en base mais pas dans le journal, une restauration le perdrait.', ['table' => $table, 'erreur' => $e::class]);
        if (! $e instanceof JournalOccupe) { // verrou tenu : inutile d'attendre une seconde fois, la marque suffit
            try {
                $this->noter('inconnue', ['table' => $table]);

                return;
            } catch (Throwable) {
                // le journal lui-même ne s'écrit plus
            }
        }
        @file_put_contents($this->dossier . '/' . self::MARQUE, now()->format('c'));
        try {
            Cache::forever(self::CLE_MARQUE, now()->format('c'));
        } catch (Throwable) {
            // l'alerte critique ci-dessus reste la seule trace
        }
    }

    /** @param  array<string, string>  $contexte */
    private static function alerter(string $message, array $contexte): void
    {
        try {
            Log::critical($message, $contexte);
        } catch (Throwable) {
            @error_log($message); // les journaux partagent le volume du journal hors base : dernier recours, la sortie du processus
        }
    }

    /**
     * Date de la dernière marque « incomplet » posée hors du journal. Fichier vide, coupé ou illisible (disque plein : le nom s'écrit, pas le
     * contenu) : la marque vaut quand même, à la date du fichier.
     */
    public function incompletLe(): ?DateTimeImmutable
    {
        $fichier = $this->dossier . '/' . self::MARQUE;
        $dates = array_filter([is_file($fichier) ? self::date(@file_get_contents($fichier)) ?? new DateTimeImmutable('@' . (int) filemtime($fichier)) : null, self::date(Cache::get(self::CLE_MARQUE))]);

        return $dates === [] ? null : max($dates);
    }

    private static function date(mixed $texte): ?DateTimeImmutable
    {
        $d = is_string($texte) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $texte) : false;

        return $d === false ? null : $d;
    }

    public static function estMuet(): bool
    {
        return self::$muet > 0;
    }

    /**
     * Lit le journal, dans l'ordre. Une ligne illisible suivie d'une ligne d'avant $depuis est forcément plus vieille qu'elle : elle ne compte pas.
     *
     * @param  Closure(string, array<string, mixed>, DateTimeImmutable): void  $f  type, données, date
     * @return int lignes illisibles
     */
    public function lire(Closure $f, ?DateTimeImmutable $depuis = null): int
    {
        $flux = $this->existe() ? fopen($this->chemin(), 'rb') : false;
        if ($flux === false) {
            return 0;
        }
        $illisibles = 0;
        try {
            while (($brut = fgets($flux)) !== false) {
                try {
                    $l = json_decode(Crypt::decryptString(trim($brut)), true, 16, JSON_THROW_ON_ERROR);
                    [$type, $donnees, $le] = [(string) $l['t'], (array) $l['d'], new DateTimeImmutable((string) $l['le'])];
                } catch (Throwable) {
                    $illisibles++;

                    continue;
                }
                if ($depuis !== null && $le < $depuis) {
                    $illisibles = 0;
                }
                $f($type, $donnees, $le);
            }
        } finally {
            fclose($flux);
        }

        return $illisibles;
    }

    /** @param  array<string, mixed>  $donnees */
    private function ligne(string $type, array $donnees): string
    {
        return Crypt::encryptString(json_encode(['t' => $type, 'le' => now()->format('c'), 'd' => $donnees], JSON_THROW_ON_ERROR)) . "\n";
    }

    private function chemin(): string
    {
        return $this->dossier . '/' . self::FICHIER;
    }
}
