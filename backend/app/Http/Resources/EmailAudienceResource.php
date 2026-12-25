<?php

namespace App\Http\Resources;

use App\Crm\Campagnes\ReglageDestinataires;
use App\Models\EmailAudience;
use App\Services\Audiences\SuiviCalcul;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EmailAudience
 */
class EmailAudienceResource extends JsonResource
{
    /** @var array{calcul_en_cours_depuis: ?string, derniere_mise_a_jour_connue: ?string}|null */
    private ?array $suivi = null;

    /**
     * La liste, avec le suivi lu une seule fois pour tous les segments.
     *
     * @param  Collection<int, EmailAudience>  $segments
     * @return list<self>
     */
    public static function liste(Collection $segments): array
    {
        $suivis = SuiviCalcul::pour($segments);

        return array_values($segments->map(static function (EmailAudience $s) use ($suivis): self {
            $ligne = new self($s);
            $ligne->suivi = $suivis[$s->id];

            return $ligne;
        })->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'workspace_id' => $this->workspace_id,
            'name' => $this->name,
            'description' => $this->description,
            'criteria' => $this->criteria ?? [],
            'is_active' => (bool) $this->is_active,
            'auto_refresh' => (bool) $this->auto_refresh,
            'member_count' => (int) $this->member_count,
            'refreshed_at' => optional($this->refreshed_at)?->toIso8601String(),
            ...($this->suivi ?? ($this->resource instanceof EmailAudience ? SuiviCalcul::pour([$this->resource])[$this->resource->id] : [])),
            // À qui écrire dans chaque organisation (2026-09-30).
            'destinataires' => $this->resource instanceof EmailAudience
                ? ReglageDestinataires::deLAudience($this->resource)->enTableau()
                : (new ReglageDestinataires)->enTableau(),
            'created_by' => $this->created_by,
            'created_at' => optional($this->created_at)?->toIso8601String(),
            'updated_at' => optional($this->updated_at)?->toIso8601String(),
        ];
    }
}
