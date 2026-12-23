<?php

namespace App\Crm\Outbound;

use App\Crm\Ingest\EcartsReseauApporteur;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * V2-26 — de l'empreinte d'une adresse à la référence de l'apporteur (`site:apporteur:<uuid>`). LECTURE SEULE.
 *
 * Le CRM ne détient pas l'adresse d'un apporteur : seule une inscription à une campagne du réseau relie son empreinte à sa fiche.
 * Une adresse jamais inscrite, ou une référence d'une autre forme, reste donc inconnue ici.
 */
final class ApporteursConnus
{
    /** @return list<string> références de la forme du contrat, triées ; plusieurs apporteurs peuvent partager une adresse */
    public static function references(string $empreinte): array
    {
        $refs = self::lire(static fn (Builder $q): array => $q->where('i.empreinte_adresse', $empreinte)
            ->distinct()->pluck('a.reference_externe')->all());
        $refs = array_filter(array_map(strtolower(...), $refs), static fn (string $r): bool => ReseauApporteurOutbound::uuidDe($r) !== null);
        sort($refs);

        return array_values(array_unique($refs));
    }

    /** @return list<string> empreintes de tous les apporteurs connus (déjà inscrits à une campagne du réseau, référence du contrat) */
    public static function empreintes(): array
    {
        return self::lire(static fn (Builder $q): array => $q->whereRaw('a.reference_externe ~* ?', ['^' . ReseauApporteurOutbound::PREFIXE_REF . '[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'])
            ->distinct()->pluck('i.empreinte_adresse')->all());
    }

    /**
     * @param  \Closure(Builder): array<mixed>  $lecture
     * @return list<string>
     */
    private static function lire(\Closure $lecture): array
    {
        $espace = EcartsReseauApporteur::espace();

        return $espace === null ? [] : WorkspaceContext::run($espace, static fn (): array => array_values(array_map(
            static fn (mixed $v): string => trim((string) $v),
            $lecture(DB::table('envoi_inscriptions as i')
                ->join('reseau_apporteurs as a', static fn ($j) => $j->on('a.id', '=', 'i.reseau_apporteur_id')->on('a.workspace_id', '=', 'i.workspace_id'))
                ->where('i.workspace_id', $espace)->where('i.population', 'reseau')),
        )));
    }
}
