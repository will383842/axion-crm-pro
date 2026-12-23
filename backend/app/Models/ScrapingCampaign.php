<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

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
     * Minutes écoulées depuis started_at (live si running, figé sinon).
     */
    public function getElapsedMinutesAttribute(): int
    {
        if (! $this->started_at) {
            return 0;
        }
        $end = $this->finished_at ?? now();

        return max(0, (int) $this->started_at->diffInMinutes($end, false));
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
