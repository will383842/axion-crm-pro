<?php

namespace App\Console\Commands;

use App\Crm\Medias\MediasOpposes;
use App\Crm\Medias\OppositionsMedia;
use App\Crm\Opposition\StatutOpposition;
use App\Models\Journalist;
use App\Models\Media;
use App\Models\Workspace;
use App\Services\Email\MxEmailValidator;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Import des KITS PRESSE constitués par Will (chantier « Base MÉDIAS +
 * journalistes », 2026-07). La source de vérité est du JSON versionné
 * (backend/database/data/press-kit/*.json), produit hors-ligne à partir des
 * 3 fichiers HTML — le runtime ne dépend PAS des HTML (absents du serveur).
 *
 *   - emissions.json → chaînes TV (media_type='tv') + émissions
 *     (media_type='tv_emission', parent_media_id → chaîne) + présentateurs
 *     (journalists, role='présentateur').
 *   - medias.json    → contacts presse national + départementaux + Grenoble/38.
 *
 * Doctrine « 0 email douteux » : chaque email passe par {@see MxEmailValidator}.
 * On REJETTE `invalid` / `disposable` ; on garde `verified` / `risky` / `role`
 * (les emails rédaction génériques — redaction@, contact@, press@ — sont
 * légitimes et attendus en relations presse).
 *
 * Idempotent : ré-exécutable sans doublon.
 *   - médias de diffusion : dédup par (nom normalisé, department_code) ;
 *   - chaînes TV/radio    : dédup par (nom normalisé, type tv|radio) ;
 *   - émissions           : dédup par (parent_media_id, nom normalisé) ;
 *   - présentateurs       : unique (workspace_id, media_id, last_name, first_name).
 * Un média existant sans email est backfillé (source inchangée, marque
 * socials.press_kit=true pour la traçabilité).
 *
 * Oppositions ({@see OppositionsMedia}), lues par lot (une chaîne et ses émissions, ou 100 médias) et relues avant de le
 * valider : ni adresse opposée, ni adresse sur un média opposé. Une émission n'en reçoit pas non plus si sa chaîne est opposée (même règle que `media:sync-emissions-from-parent`).
 */
class ImportMediaPressKit extends Command
{
    protected $signature = 'media:import-press-kit {--dry-run} {--workspace=}';

    protected $description = 'Importe les kits presse de Will (émissions TV + présentateurs + emails presse), MX-validés.';

    private const SOURCE = 'press-kit';

    private const DATA_DIR = 'data/press-kit';

    private const LOT = 100;

    private MxEmailValidator $validator;

    /** @var array<string,string> cache email → statut MX (évite les lookups répétés) */
    private array $mxCache = [];

    private int $emailsRejected = 0;

    private int $emailsKept = 0;

    private int $emailsEcartes = 0;

    public function handle(MxEmailValidator $validator): int
    {
        $this->validator = $validator;

        $workspaceId = $this->option('workspace') ?: Workspace::query()->orderBy('created_at')->value('id');
        if (! $workspaceId) {
            $this->error('Aucun workspace cible (base vide ?). Passez --workspace=UUID.');

            return self::FAILURE;
        }

        // Sous le rôle applicatif, la RLS refuse toute écriture hors espace courant (42501).
        return WorkspaceContext::run((string) $workspaceId, fn (): int => $this->importer((string) $workspaceId));
    }

    private function importer(string $workspaceId): int
    {
        $dry = (bool) $this->option('dry-run');
        $emissionsPath = database_path(self::DATA_DIR . '/emissions.json');
        $mediasPath = database_path(self::DATA_DIR . '/medias.json');
        if (! is_file($emissionsPath) || ! is_file($mediasPath)) {
            $this->error('JSON du kit presse introuvable dans ' . self::DATA_DIR . '/.');

            return self::FAILURE;
        }

        /** @var array<int,array<string,mixed>> $emissions */
        $emissions = json_decode((string) file_get_contents($emissionsPath), true) ?: [];
        /** @var array<int,array<string,mixed>> $medias */
        $medias = json_decode((string) file_get_contents($mediasPath), true) ?: [];

        $this->info(sprintf(
            '%s workspace=%s · %d émissions · %d médias de diffusion',
            $dry ? '[DRY-RUN]' : '[IMPORT]',
            $workspaceId,
            count($emissions),
            count($medias),
        ));

        $stats = [
            'channels' => 0,
            'emissions' => 0,
            'presenters' => 0,
            'medias_new' => 0,
            'medias_backfill' => 0,
            'medias_skipped' => 0,
            'no_email' => 0,
        ];

        $this->importEmissions($workspaceId, $emissions, $dry, $stats);
        $this->importMedias($workspaceId, $medias, $dry, $stats);

        $this->newLine();
        $this->info('— Résultat —');
        $this->line("  Chaînes TV/radio créées/réutilisées : {$stats['channels']}");
        $this->line("  Émissions insérées                  : {$stats['emissions']}");
        $this->line("  Présentateurs (journalists)         : {$stats['presenters']}");
        $this->line("  Médias diffusion créés              : {$stats['medias_new']}");
        $this->line("  Médias diffusion email backfillé    : {$stats['medias_backfill']}");
        $this->line("  Médias diffusion déjà à jour        : {$stats['medias_skipped']}");
        $this->line("  Entrées sans email exploitable      : {$stats['no_email']}");
        $this->line("  Emails validés MX (gardés)          : {$this->emailsKept}");
        $this->line("  Emails REJETÉS MX (invalid/dispos.) : {$this->emailsRejected}");
        $this->line("  Adresses écartées (opposition)      : {$this->emailsEcartes}");

        if ($dry) {
            $this->warn('DRY-RUN : aucune écriture effectuée.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int,array<string,mixed>>  $emissions
     * @param  array<string,int>  $stats
     */
    private function importEmissions(string $workspaceId, array $emissions, bool $dry, array &$stats): void
    {
        // Regroupe par chaîne (nom de base déjà normalisé côté parser).
        $byChannel = [];
        foreach ($emissions as $em) {
            $byChannel[(string) $em['chaine']][] = $em;
        }

        foreach ($byChannel as $channelName => $rows) {
            // Email de chaîne = 1er chaine_email validé rencontré.
            $channelEmail = null;
            foreach ($rows as $r) {
                $candidate = $this->keepEmail($r['chaine_email'] ?? null);
                if ($candidate !== null) {
                    $channelEmail = $candidate;
                    break;
                }
            }

            $chaine = Media::query()->where('workspace_id', $workspaceId)->whereIn('media_type', ['tv', 'radio'])->orderBy('id')
                ->get(['id', 'name', 'email', 'department_code', 'diffusion_zone'])
                ->first(fn (Media $m) => $this->normalize((string) $m->name) === $this->normalize($channelName));
            $emissions = $chaine === null ? [] : $this->connus(Media::query()->where('workspace_id', $workspaceId)
                ->where('parent_media_id', $chaine->id)->where('media_type', 'tv_emission'), false);

            $demandes = [];
            if ($channelEmail !== null && empty($chaine->email)) {
                $demandes['chaine'] = ['adresse' => $channelEmail, 'media' => $chaine?->id, 'chaine' => null];
            }
            foreach ($rows as $n => $r) {
                $connue = $emissions['|' . $this->normalize((string) $r['emission'])] ?? null;
                $email = trim((string) $r['emission']) === '' ? null : $this->keepEmail($r['email'] ?? null);
                if ($email !== null && empty($connue['email'])) {
                    $demandes[$n] = ['adresse' => $email, 'media' => $connue['id'] ?? null, 'chaine' => $chaine?->id];
                }
            }

            $stats = $this->ecrireLot($workspaceId, $demandes, function (array $adresses) use ($workspaceId, $channelName, $chaine, $emissions, $rows, $dry, $stats): array {
                $stats['channels']++;
                $channel = $this->completeOrMakeChannel($workspaceId, $channelName, $adresses['chaine'] ?? null, $chaine, $dry);
                foreach ($rows as $n => $r) {
                    $emissionName = trim((string) $r['emission']);
                    if ($emissionName !== '') {
                        $emission = $this->findOrMakeEmission($workspaceId, $channel, $emissionName, $adresses[$n] ?? null, (string) ($r['angle'] ?? ''), $dry, $stats, $emissions);
                        $this->importPresenters($workspaceId, $emission, (string) ($r['presentateur'] ?? ''), $dry, $stats);
                    }
                }

                return $stats;
            });
        }
    }

    /** @return array{id:?int,department_code:?string,diffusion_zone:?string} */
    private function completeOrMakeChannel(string $workspaceId, string $name, ?string $email, ?Media $existing, bool $dry): array
    {
        if ($existing) {
            if ($email !== null && ! $dry) {
                $this->completer($existing->id, $email, true);
            }

            return ['id' => $existing->id, 'department_code' => $existing->department_code, 'diffusion_zone' => $existing->diffusion_zone];
        }
        if ($dry) {
            return ['id' => null, 'department_code' => null, 'diffusion_zone' => 'national'];
        }

        $channel = Media::create([
            'workspace_id' => $workspaceId,
            'name' => mb_substr($name, 0, 240),
            'media_type' => 'tv',
            'diffusion_zone' => 'national',
            'email' => $email,
            'enrich_status' => 'pending',
            'source' => self::SOURCE,
            'socials' => ['press_kit' => true],
        ]);

        return ['id' => $channel->id, 'department_code' => null, 'diffusion_zone' => 'national'];
    }

    /**
     * @param  array{id:?int,department_code:?string,diffusion_zone:?string}  $channel
     * @param  array<string,int>  $stats
     * @param  array<string, array{id:int,email:?string}>  $connues  émissions de la chaîne, complétées ici
     * @return array{id:?int}
     */
    private function findOrMakeEmission(string $workspaceId, array $channel, string $name, ?string $email, string $angle, bool $dry, array &$stats, array &$connues): array
    {
        $cle = '|' . $this->normalize($name);
        if (isset($connues[$cle])) {
            if ($email !== null && ! $dry) {
                $this->completer($connues[$cle]['id'], $email, false);
            }

            return ['id' => $connues[$cle]['id']];
        }

        $stats['emissions']++;
        if ($dry || $channel['id'] === null) {
            return ['id' => null];
        }

        $emission = Media::create([
            'workspace_id' => $workspaceId,
            'parent_media_id' => $channel['id'],
            'name' => mb_substr($name, 0, 240),
            'media_type' => 'tv_emission',
            'editorial_theme' => $angle !== '' ? mb_substr($angle, 0, 120) : null,
            'diffusion_zone' => $channel['diffusion_zone'] ?? 'national',
            'department_code' => $channel['department_code'],
            'email' => $email,
            'enrich_status' => 'pending',
            'source' => self::SOURCE,
        ]);
        $connues[$cle] = ['id' => $emission->id, 'email' => $email];

        return ['id' => $emission->id];
    }

    /**
     * @param  array{id:?int}  $emission
     * @param  array<string,int>  $stats
     */
    private function importPresenters(string $workspaceId, array $emission, string $raw, bool $dry, array &$stats): void
    {
        foreach ($this->splitPresenters($raw) as $person) {
            [$first, $last] = $person;
            if ($last === null || $last === '') {
                continue;
            }
            $stats['presenters']++;
            if ($dry || $emission['id'] === null) {
                continue;
            }
            Journalist::firstOrCreate(
                [
                    'workspace_id' => $workspaceId,
                    'media_id' => $emission['id'],
                    'last_name' => $last,
                    'first_name' => $first,
                ],
                [
                    'role' => 'présentateur',
                    'source' => self::SOURCE,
                    'source_url' => 'Emissions_TV_Completes_Axion-IA.html',
                ],
            );
        }
    }

    /**
     * @param  array<int,array<string,mixed>>  $medias
     * @param  array<string,int>  $stats
     */
    private function importMedias(string $workspaceId, array $medias, bool $dry, array &$stats): void
    {
        $lignes = [];
        foreach ($medias as $row) {
            $email = $this->keepEmail($row['email'] ?? null);
            $name = trim((string) $row['name']);
            if ($email === null || $name === '') {
                // Kit presse = base d'emails ; une entrée sans email exploitable
                // (ligne récapitulative, contact manquant) n'a pas d'intérêt.
                $stats['no_email']++;

                continue;
            }
            $dept = $row['department_code'] !== null ? (string) $row['department_code'] : null;
            $lignes[] = ['email' => $email, 'name' => $name, 'dept' => $dept, 'hint' => (string) $row['media_type_hint'], 'cle' => $dept . '|' . $this->normalize($name)];
        }

        // Une transaction par lot, jamais une pour l'ensemble. L'import est rejouable.
        foreach (array_chunk($lignes, self::LOT) as $lot) {
            $connus = $this->connus(Media::query()->where('workspace_id', $workspaceId)->where(
                static fn (Builder $q) => $q->whereIn('department_code', array_filter(array_column($lot, 'dept'), is_string(...)))
                    ->when(in_array(null, array_column($lot, 'dept'), true), static fn (Builder $o) => $o->orWhereNull('department_code')),
            ), true);
            $demandes = [];
            foreach ($lot as $n => $l) {
                if (empty($connus[$l['cle']]['email'])) {
                    $demandes[$n] = ['adresse' => $l['email'], 'media' => $connus[$l['cle']]['id'] ?? null, 'chaine' => null];
                }
            }

            $stats = $this->ecrireLot($workspaceId, $demandes, function (array $adresses) use ($workspaceId, $lot, $connus, $dry, $stats): array {
                foreach ($lot as $n => $l) {
                    $connu = $connus[$l['cle']] ?? null;
                    if (! empty($connu['email'])) {
                        $stats['medias_skipped']++;
                    } elseif (isset($adresses[$n])) { // sinon opposée : comme une entrée sans email exploitable
                        $stats[$connu === null ? 'medias_new' : 'medias_backfill']++;
                        if (! $dry) {
                            $connus[$l['cle']] = ['id' => $this->poserMedia($workspaceId, $l, $connu['id'] ?? null), 'email' => $l['email']];
                        }
                    }
                }

                return $stats;
            });
        }
    }

    /** @param  array{email:string,name:string,dept:?string,hint:string,cle:string}  $l */
    private function poserMedia(string $workspaceId, array $l, ?int $id): int
    {
        if ($id !== null) {
            $this->completer($id, $l['email'], true);

            return $id;
        }

        return Media::create([
            'workspace_id' => $workspaceId,
            'name' => mb_substr($l['name'], 0, 240),
            'media_type' => $this->mediaTypeFromHint($l['hint']),
            'diffusion_zone' => $l['dept'] !== null ? 'départemental' : 'national',
            'department_code' => $l['dept'],
            'email' => $l['email'],
            'enrich_status' => 'pending',
            'source' => self::SOURCE,
            'socials' => ['press_kit' => true],
        ])->id;
    }

    /**
     * Les médias déjà en base, par « département|nom normalisé » (ou « |nom » : sans département, ou non demandé). Le plus ancien l'emporte.
     *
     * @param  Builder<Media>  $medias
     * @return array<string, array{id:int,email:?string}>
     */
    private function connus(Builder $medias, bool $parDepartement): array
    {
        $connus = [];
        foreach ($medias->orderBy('id')->get(['id', 'name', 'email', 'department_code']) as $m) {
            $connus[($parDepartement ? $m->department_code : '') . '|' . $this->normalize((string) $m->name)] ??= ['id' => $m->id, 'email' => $m->email];
        }

        return $connus;
    }

    /**
     * Écrit un lot, les oppositions lues avant et relues avant de valider ({@see MediasOpposes::sousControle}). Compte les refus.
     *
     * @param  array<array-key, array{adresse: string, media: ?int, chaine: ?int}>  $demandes
     * @param  Closure(array<array-key, string>): array<string, int>  $ecrire  reçoit les adresses permises, rend les compteurs
     * @return array<string, int>
     */
    private function ecrireLot(string $workspaceId, array $demandes, Closure $ecrire): array
    {
        $oppositions = new OppositionsMedia(new StatutOpposition, $workspaceId);
        [$refus, $stats] = MediasOpposes::sousControle(
            static fn (): array => $oppositions->refusees($demandes),
            static fn (array $refus): array => $ecrire(array_map(static fn (array $d): string => $d['adresse'], array_diff_key($demandes, array_flip($refus)))),
        );
        $this->emailsEcartes += count($refus);

        return $stats;
    }

    /** Pose l'adresse d'un média qui n'en a toujours pas, et marque son passage au kit (source inchangée). */
    private function completer(int $id, string $email, bool $marquer): void
    {
        $marque = $marquer ? ", socials = (CASE WHEN jsonb_typeof(socials) = 'object' THEN socials ELSE '{}'::jsonb END) || '{\"press_kit\": true}'::jsonb" : '';
        DB::update("UPDATE media SET email = ?, updated_at = now(){$marque} WHERE id = ? AND COALESCE(email, '') = ''", [$email, $id]);
    }

    /**
     * Valide un email via MX. Retourne l'email (minuscule) s'il est gardé
     * (verified/risky/role), null s'il est rejeté (invalid/disposable) ou vide.
     */
    private function keepEmail(?string $email): ?string
    {
        $email = trim((string) $email);
        if ($email === '') {
            return null;
        }
        $email = strtolower($email);

        $status = $this->mxCache[$email] ??= $this->validator->quickStatus($email);

        if ($status === 'invalid' || $status === 'disposable') {
            $this->emailsRejected++;

            return null;
        }
        $this->emailsKept++;

        return $email;
    }

    private function mediaTypeFromHint(string $hint): string
    {
        $h = mb_strtolower($hint);

        return match (true) {
            str_contains($h, 'agence') => 'agence_presse',
            str_contains($h, 'télévision') || str_contains($h, 'tv') => 'tv',
            str_contains($h, 'radio') => 'radio',
            str_contains($h, 'blog') => 'blog',
            str_contains($h, 'podcast') => 'podcast',
            str_contains($h, 'youtube')
                || str_contains($h, 'newsletter') || str_contains($h, 'pure player')
                || str_contains($h, 'web') => 'portail_web',
            str_contains($h, 'magazine') => 'presse_revue',
            str_contains($h, 'quotidien') => 'presse_journal',
            default => 'presse_autre',
        };
    }

    /**
     * Découpe "A / B et C, D" en couples [prénom, nom]. Ignore les valeurs non
     * nominatives (Divers, —, vide).
     *
     * @return array<int,array{0:?string,1:?string}>
     */
    private function splitPresenters(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $parts = preg_split('/\s*[\/,]\s*|\s+et\s+/u', $raw) ?: [];
        $people = [];
        foreach ($parts as $part) {
            $part = trim($part);
            $low = mb_strtolower($part);
            if ($part === '' || $part === '—' || $low === 'divers' || $low === 'à confirmer') {
                continue;
            }
            $tokens = preg_split('/\s+/u', $part) ?: [];
            if (count($tokens) === 1) {
                $people[] = [null, mb_substr($tokens[0], 0, 120)];
            } else {
                $first = array_shift($tokens);
                $people[] = [mb_substr($first, 0, 120), mb_substr(implode(' ', $tokens), 0, 120)];
            }
        }

        return $people;
    }

    /** Normalise un nom pour le matching (minuscule, sans accents ni ponctuation). */
    private function normalize(string $name): string
    {
        $s = mb_strtolower(trim($name));
        $s = strtr($s, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i',
            'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'õ' => 'o',
            'û' => 'u', 'ü' => 'u', 'ù' => 'u', 'ú' => 'u',
            'ç' => 'c', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae',
        ]);
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s) ?? '';

        return trim(preg_replace('/\s+/', ' ', $s) ?? '');
    }
}
