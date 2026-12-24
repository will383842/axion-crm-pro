<?php

namespace App\Crm\Rgpd;

use App\Crm\Opposition\FormesAdresse;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Support\ListeSuppression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Une transmission est refusée : est-ce SEULEMENT parce que la personne a demandé son effacement ? LECTURE SEULE.
 *
 * Décision du 24/12/2026 : un effacement ne vide JAMAIS une transmission, ni directement ni plus tard ; seule une opposition vide. Or l'effacement
 * inscrit aussi l'adresse et le numéro aux listes d'opposition (rien ne doit revenir) : la liste seule ne dit pas la cause. Il faut donc une trace
 * d'effacement, et aucune trace d'une vraie opposition.
 *
 * La marque « ne pas appeler » d'une fiche ne dit pas qui l'a posée : à côté d'un effacement connu, elle lui est attribuée.
 */
final class CauseEffacement
{
    /** Lignes d'`opt_out` nées d'un effacement. Une opposition venue du site partage une source : son motif la distingue. */
    public const LIGNE = "(source IN ('gdpr_erasure', 'gdpr_erasure_demande_site', 'gdpr_erasure_bisystem') AND reason IS DISTINCT FROM 'gdpr_art21')";

    /**
     * @param  list<?string>  $sirens
     * @param  list<stdClass>  $personnes  id (0 : pas une fiche), email, phone
     * @param  bool  $marquee  la transmission, ou son carnet, porte déjà une marque d'effacement à son nom
     */
    public static function seule(string $espace, array $sirens, array $personnes, bool $marquee = false): bool
    {
        $adresses = array_values(array_unique(array_filter(array_map(static fn (stdClass $p): string => trim((string) $p->email), $personnes))));
        $numeros = array_values(array_unique(array_filter(array_map(static fn (stdClass $p): string => trim((string) $p->phone), $personnes))));
        $ids = array_values(array_filter(array_map(static fn (stdClass $p): int => (int) $p->id, $personnes)));
        $hashes = array_map(ListeSuppression::empreinte(...), array_merge([], ...array_map(FormesAdresse::variantes(...), $adresses)));
        $chiffres = array_merge([], ...array_map(ListeSuppression::variantesTelephone(...), $numeros));
        $listes = static fn (string $cause): bool => DB::table('opt_out')->whereRaw($cause)->where(static fn (Builder $q): Builder => $q->whereIn('email_hash', $hashes)
            ->orWhereRaw("regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[])", ['{' . implode(',', $chiffres) . '}']))->exists();
        $fiches = static fn (string $condition): bool => $ids !== [] && DB::table('contacts')->where('workspace_id', $espace)->whereIn('id', $ids)
            ->whereRaw('(deleted_at IS NULL OR deleted_at IS NOT NULL)')->whereRaw($condition, [MiseAEcart::MOTIF_EFFACEMENT])->exists();
        if (! $marquee && ! $listes(self::LIGNE) && ! $fiches("metadata ->> 'motif' = ?")) {
            return false;
        }

        // Une vraie opposition, à côté : elle vide, comme avant.
        $lignes = [...array_map(static fn (string $a): array => ['email' => $a, 'siren' => null], $adresses), ...array_map(static fn (string $s): array => ['email' => null, 'siren' => $s], array_values(array_filter($sirens)))];
        $statuts = (new StatutOpposition)->pourLignes($espace, $lignes, sansRebondsDurs: true, sansEffacements: true);

        return array_filter($statuts, static fn (array $s): bool => $s['opposee']) === []
            && ($chiffres === [] || ! DB::table('opt_out')->whereRaw('NOT ' . self::LIGNE)->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') = ANY(?::text[])", ['{' . implode(',', $chiffres) . '}'])->exists())
            && ($numeros === [] || ! DB::table('envoi_oppositions_registre')->where('workspace_id', $espace)->where('portee', 'telephone')->where('auteur', '<>', 'refus_personne')
                ->whereIn('empreinte', array_map(EmpreinteTelephone::de(...), $numeros))->exists())
            && ! $fiches("(metadata ->> 'opposition_presse_le' IS NOT NULL OR (metadata ->> 'mis_a_l_ecart_le' IS NOT NULL AND metadata ->> 'motif' IS DISTINCT FROM ?))");
    }
}
