<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sprint 19.7 — Campagnes de scraping.
 *
 * Orchestre N scraper_runs avec budgets + planning + auto-pause anti-blacklist.
 *
 * @property int $id
 * @property string $workspace_id UUID
 * @property string $created_by UUID
 * @property string $name
 * @property ?string $description
 * @property string $status draft|scheduled|running|paused|completed|failed|cancelled
 * @property array $sources liste des sources whitelistées
 * @property array $zones [{ type:'department'|'region'|'city', code:'75' }, ...]
 * @property int $max_companies
 * @property int $max_duration_minutes
 * @property int $max_requests_per_minute
 * @property ?array $per_source_limits
 * @property ?Carbon $scheduled_at
 * @property ?Carbon $expires_at
 * @property int $companies_created
 * @property int $requests_made
 * @property int $runs_completed
 * @property int $runs_total
 * @property int $duration_seconds_used
 * @property ?Carbon $started_at
 * @property ?Carbon $paused_at
 * @property ?Carbon $finished_at
 * @property ?Carbon $archived_at collecte masquée de la vue par défaut (lot 3, rien n'est supprimé)
 * @property ?string $paused_reason
 */
class ScrapingCampaign extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'scraping_campaigns';

    protected $fillable = [
        'workspace_id', 'created_by', 'name', 'description', 'status',
        'sources', 'zones',
        'max_companies', 'max_duration_minutes', 'max_requests_per_minute',
        'per_source_limits',
        'scheduled_at', 'expires_at',
        'companies_created', 'requests_made', 'runs_completed', 'runs_total',
        'duration_seconds_used',
        'started_at', 'paused_at', 'finished_at', 'paused_reason',
    ];

    /**
     * L'écran envoie de l'UTC (`…Z`) ; Laravel écrit l'heure sans fuseau, que PostgreSQL relit à l'heure de Paris : une
     * collecte programmée partait 1 h (hiver) ou 2 h (été) trop tôt. On ramène donc au fuseau de l'application avant d'écrire.
     *
     * @param  mixed  $value
     */
    public function fromDateTime($value): ?string
    {
        return empty($value) ? null : parent::fromDateTime($this->asDateTime($value)->setTimezone((string) config('app.timezone')));
    }

    /**
     * Jeton du départ en cours : l'instant `started_at` RELU en base, à la seconde, à l'heure de l'application. Une collecte
     * relancée en change. L'heure est écrite sans fuseau, et PostgreSQL la lit au fuseau de sa session : l'instant relu peut
     * différer de l'instant écrit. Après une écriture, prendre donc `jetonEnBase()`, jamais l'heure qu'on vient d'écrire.
     */
    public function jetonDepart(): ?string
    {
        return $this->fromDateTime($this->started_at);
    }

    public static function jetonEnBase(int $id): ?string
    {
        return self::query()->find($id, ['id', 'started_at'])?->jetonDepart();
    }

    /**
     * Ce jeton désigne-t-il le départ en cours ? Sans jeton (tâche d'avant les jetons) : oui. L'ancien jeton était l'heure ÉCRITE :
     * relue, elle correspond à l'heure au fuseau de la session (celle de la valeur lue) ou, si la session a changé depuis, en UTC.
     */
    public function estDuDepart(?string $jeton): bool
    {
        return $jeton === null || $jeton === $this->jetonDepart() || ($this->started_at !== null
            && in_array($jeton, [$this->started_at->format('Y-m-d H:i:s'), $this->started_at->copy()->utc()->format('Y-m-d H:i:s')], true));
    }

    /**
     * Cette collecte, si elle est toujours en cours sur le départ lu. Instant comparé avec son décalage : le fuseau de la session n'y change rien.
     *
     * @return Builder<self>
     */
    public function departEnCours(): Builder
    {
        return self::query()->whereKey($this->id)->where('status', 'running')
            ->where('started_at', $this->started_at?->format('Y-m-d H:i:s.uP'));
    }

    /**
     * Donnée interne du départ en cours : `pauses_s` (secondes passées en pause), `prochain_depart` (heure Unix de la prochaine place
     * libre pour une zone), `suivi` (jeton du suivi actif). Rangée dans `per_source_limits`, sous une clé que l'API ne montre pas,
     * faute de colonne dédiée. Notée pour un autre départ, elle ne vaut plus rien.
     */
    public function donneeDeSuivi(string $cle): int|string|null
    {
        $suivi = $this->per_source_limits[self::CLE_SUIVI] ?? null;

        return is_array($suivi) && ($suivi['depart'] ?? null) === $this->jetonDepart() ? ($suivi[$cle] ?? null) : null;
    }

    /** @param  array<string, int|string>  $donnees  ajoutées aux données du départ en cours, sous verrou ; les limites par source restent telles quelles */
    public static function noterSuivi(int $id, array $donnees): void
    {
        DB::transaction(static function () use ($id, $donnees): void {
            $campaign = self::query()->lockForUpdate()->findOrFail($id);
            $limites = $campaign->per_source_limits ?? [];
            $depart = $campaign->jetonDepart();
            $deja = is_array($limites[self::CLE_SUIVI] ?? null) && ($limites[self::CLE_SUIVI]['depart'] ?? null) === $depart ? $limites[self::CLE_SUIVI] : [];
            $limites[self::CLE_SUIVI] = $donnees + $deja + ['depart' => $depart];
            self::query()->whereKey($id)->update(['per_source_limits' => json_encode($limites, JSON_THROW_ON_ERROR)]);
        });
    }

    /** @return array<array-key, mixed>|null les limites par source, sans les données de suivi */
    public function limitesParSource(): ?array
    {
        $limites = $this->per_source_limits;
        if ($limites === null || ! array_key_exists(self::CLE_SUIVI, $limites)) {
            return $limites;
        }
        unset($limites[self::CLE_SUIVI]);

        return $limites === [] ? null : $limites;
    }

    protected function casts(): array
    {
        return [
            'sources' => 'array',
            'zones' => 'array',
            'per_source_limits' => 'array',
            'scheduled_at' => 'datetime',
            'expires_at' => 'datetime',
            'started_at' => 'datetime',
            'paused_at' => 'datetime',
            'finished_at' => 'datetime',
            'archived_at' => 'datetime',
            'max_companies' => 'int',
            'max_duration_minutes' => 'int',
            'max_requests_per_minute' => 'int',
            'companies_created' => 'int',
            'requests_made' => 'int',
            'runs_completed' => 'int',
            'runs_total' => 'int',
            'duration_seconds_used' => 'int',
        ];
    }

    // ------------------------------------------------------------------
    // Whitelist sources (cohérent avec ScrapingCampaignRequest)
    // ------------------------------------------------------------------
    public const ALLOWED_SOURCES = [
        'insee', 'google_maps', 'pages_jaunes', 'france_travail',
        'annuaire', 'bodacc', 'ban',
    ];

    public const ALLOWED_ZONE_TYPES = ['department', 'region', 'city'];

    private const CLE_SUIVI = '_suivi';

    /** Date de départ dépassée de plus de 24 h : jamais démarrée d'elle-même, l'opérateur la reprend ou l'annule. */
    public const PAUSE_DEPART_DEPASSE = 'depart_depasse';

    /** La tâche de lancement est morte avant d'avoir fait partir toutes les zones : « Reprendre » fait partir la suite. */
    public const PAUSE_LANCEMENT_INTERROMPU = 'lancement_interrompu';

    public const ALLOWED_PAUSED_REASONS = [
        'quota_companies', 'quota_duration', 'manual', 'rate_limit', self::PAUSE_DEPART_DEPASSE, self::PAUSE_LANCEMENT_INTERROMPU,
    ];

    // ------------------------------------------------------------------
    // Relations
    // ------------------------------------------------------------------
    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function runs()
    {
        return $this->hasMany(ScraperRun::class, 'campaign_id');
    }

    // ------------------------------------------------------------------
    // Accessors / computed metrics
    // ------------------------------------------------------------------

    /**
     * Pourcentage [0,100] basé sur le budget atteint en premier
     * (max(companies_created/max_companies, elapsed/max_duration)).
     */
    public function getProgressPercentAttribute(): int
    {
        $companiesRatio = $this->max_companies > 0
            ? min(1.0, $this->companies_created / $this->max_companies)
            : 0.0;
        $durationRatio = $this->max_duration_minutes > 0
            ? min(1.0, $this->elapsed_minutes / $this->max_duration_minutes)
            : 0.0;

        return (int) round(max($companiesRatio, $durationRatio) * 100);
    }

    /**
     * Minutes écoulées depuis started_at (live si running, figé sinon), sans le temps passé en pause.
     */
    public function getElapsedMinutesAttribute(): int
    {
        if (! $this->started_at) {
            return 0;
        }
        // `paused_at` est vidé à la reprise : présent, la collecte est en pause, ou a été annulée pendant une pause.
        $end = ($this->status === 'running' ? null : $this->paused_at) ?? $this->finished_at ?? now();

        return max(0, intdiv((int) $this->started_at->diffInSeconds($end, false) - (int) $this->donneeDeSuivi('pauses_s'), 60));
    }

    public function getRemainingMinutesAttribute(): int
    {
        return max(0, $this->max_duration_minutes - $this->elapsed_minutes);
    }

    public function getCompaniesRemainingAttribute(): int
    {
        return max(0, $this->max_companies - $this->companies_created);
    }

    // ------------------------------------------------------------------
    // Business rules — transitions de statut
    // ------------------------------------------------------------------

    public function canStart(): bool
    {
        return in_array($this->status, ['draft', 'scheduled'], true);
    }

    public function canPause(): bool
    {
        return $this->status === 'running';
    }

    public function canResume(): bool
    {
        return $this->status === 'paused';
    }

    public function canCancel(): bool
    {
        return in_array($this->status, ['draft', 'scheduled', 'running', 'paused'], true);
    }

    /**
     * Retourne le motif d'auto-pause si un quota est dépassé, sinon null.
     * Utilisé par MonitorCampaignProgressJob et par les workers de scraping.
     */
    public function shouldAutoPause(): ?string
    {
        if ($this->status !== 'running') {
            return null;
        }
        if ($this->companies_created >= $this->max_companies) {
            return 'quota_companies';
        }
        if ($this->elapsed_minutes >= $this->max_duration_minutes) {
            return 'quota_duration';
        }

        return null;
    }
}
