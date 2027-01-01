<?php

namespace App\Models;

use App\Crm\Presse\ContactsPodcast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Le relevé d'un podcast : dates, nombre d'épisodes, note et leur provenance.
 * Écrit par `crm:presse:importer` seulement (`PodcastsPresse`).
 *
 * @property int $id
 * @property string $workspace_id
 * @property int $media_id
 * @property ?Carbon $premier_episode
 * @property ?Carbon $dernier_episode
 * @property ?int $nombre_episodes
 * @property ?string $flux_rss
 * @property ?int $note
 * @property ?string $source_url
 * @property Carbon $releve_le
 * @property ?Carbon $contacts_effaces_le
 * @property-read bool $adresse_sur_la_fiche
 */
class MediaPodcast extends Model
{
    protected $table = 'media_podcasts';

    /** Les contacts publiés ne sortent que par la fiche (`ContactsPodcast::pourLaFiche`). */
    protected $hidden = ContactsPodcast::COLONNES;

    /** Dans la liste, on dit seulement qu'une adresse se lit sur la fiche. */
    protected $appends = ['adresse_sur_la_fiche'];

    protected $casts = [
        'premier_episode' => 'date:Y-m-d',
        'dernier_episode' => 'date:Y-m-d',
        'releve_le' => 'date:Y-m-d',
        'note_detail' => 'array',
    ];

    public function getAdresseSurLaFicheAttribute(): bool
    {
        return ($this->attributes['email'] ?? $this->attributes['autres_emails'] ?? null) !== null;
    }
}
