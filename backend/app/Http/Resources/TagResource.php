<?php

namespace App\Http\Resources;

use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tag
 */
class TagResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'color' => $this->color,
            'category' => $this->category ?? 'custom',
            'kind' => $this->kind ?? 'manual',
            'is_locked' => (bool) $this->is_locked,
            'description' => $this->description,
            // Attribut posé par la liste (`null` = pas encore compté) ; absent ailleurs (création, modification) : 0.
            'companies_count' => array_key_exists('companies_count', $this->resource->getAttributes()) ? $this->companies_count : 0,
            'created_at' => optional($this->created_at)?->toIso8601String(),
            'updated_at' => optional($this->updated_at)?->toIso8601String(),
        ];
    }
}
