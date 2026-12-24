<?php

namespace App\Crm\Opposition;

use App\Crm\Telephone\NumerosDuChamp;
use Illuminate\Support\Facades\DB;

/**
 * Qui refuse par son profil LinkedIn refuse partout : ni son adresse ni son numéro ne ressortent par SA fiche (adresse générale, standard,
 * média lié) ou sous le nom d'un collègue. LA lecture « adresses et numéros des personnes opposées de cette fiche », pour toutes les sorties.
 *
 * Une fiche = l'entreprise, ses contacts (corbeille comprise), ses médias et leurs journalistes ; un média sans entreprise = ses journalistes.
 */
final class RefusDesFiches
{
    /** @var array<string, array{adresses: array<string, true>, numeros: array<string, true>}> clé `f<entreprise>` ou `m<média>` */
    private array $refus = [];

    /**
     * Une requête pour tout le lot. À appeler sous le contexte de l'espace ; une erreur de lecture remonte.
     *
     * @param  array<int|null>  $fiches
     * @param  array<int|null>  $medias
     */
    public static function lire(string $workspaceId, array $fiches, array $medias = []): self
    {
        $lus = new self;
        $liste = static fn (array $ids): string => '{' . implode(',', array_unique(array_filter($ids))) . '}';
        [$f, $m] = [$liste($fiches), $liste($medias)];
        if ($f === '{}' && $m === '{}') {
            return $lus;
        }
        // Corbeille comprise (`deleted_at` non filtré) : retirer une fiche ne retire pas le refus.
        $lignes = DB::select(
            "SELECT company_id AS fiche, NULL::bigint AS fiche_liee, NULL::bigint AS media, email::text AS email, phone::text AS phone, linkedin_url AS lien
                FROM contacts WHERE workspace_id = ? AND company_id = ANY(?::bigint[]) AND linkedin_url IS NOT NULL
            UNION ALL SELECT j.company_id, m.company_id, j.media_id, j.email::text, j.phone::text, 'https://www.linkedin.com/in/' || j.linkedin_slug
                FROM journalists j LEFT JOIN media m ON m.id = j.media_id
                WHERE j.workspace_id = ? AND j.linkedin_slug IS NOT NULL AND (j.media_id = ANY(?::bigint[]) OR j.company_id = ANY(?::bigint[]) OR m.company_id = ANY(?::bigint[]))",
            [$workspaceId, $f, $workspaceId, $m, $f, $f],
        );
        foreach (array_intersect_key($lignes, (new StatutOpposition)->liensRefuses($workspaceId, array_column($lignes, 'lien'))) as $l) {
            // Un journaliste peut être rattaché à une entreprise, et son média à une autre : les deux.
            foreach (['f' => [$l->fiche, $l->fiche_liee], 'm' => [$l->media]] as $sorte => $ids) {
                foreach (array_unique(array_filter($ids)) as $id) {
                    $refus = $lus->refus[$sorte . $id] ?? ['adresses' => [], 'numeros' => []];
                    $lus->refus[$sorte . $id] = [
                        'adresses' => $refus['adresses'] + array_fill_keys(FormesAdresse::variantes((string) $l->email), true),
                        'numeros' => $refus['numeros'] + array_fill_keys(array_filter(NumerosDuChamp::lire((string) $l->phone)), true),
                    ];
                }
            }
        }

        return $lus;
    }

    /** @param  list<int|null>  $fiches */
    public function adresse(mixed $email, array $fiches, ?int $media = null): bool
    {
        return $this->porte('adresses', $email, $fiches, $media);
    }

    /** @param  list<int|null>  $fiches */
    public function numero(mixed $telephone, array $fiches, ?int $media = null): bool
    {
        return $this->porte('numeros', $telephone, $fiches, $media);
    }

    /**
     * @param  'adresses'|'numeros'  $sorte
     * @param  list<int|null>  $fiches
     */
    private function porte(string $sorte, mixed $valeur, array $fiches, ?int $media): bool
    {
        if ($this->refus === [] || ! is_string($valeur) || trim($valeur) === '') {
            return false;
        }
        $refuses = $this->refus["m{$media}"][$sorte] ?? [];
        foreach ($fiches as $fiche) {
            $refuses += $this->refus["f{$fiche}"][$sorte] ?? [];
        }

        return $refuses !== [] && array_intersect_key(array_flip(array_filter($sorte === 'adresses' ? FormesAdresse::variantes($valeur) : NumerosDuChamp::lire($valeur))), $refuses) !== [];
    }
}
