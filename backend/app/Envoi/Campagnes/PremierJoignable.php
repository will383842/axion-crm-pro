<?php

namespace App\Envoi\Campagnes;

/**
 * Une seule personne par entreprise, mais la première RÉELLEMENT joignable : quand l'adresse retenue ne peut pas servir (non vérifiée, invalide,
 * à risque), on passe à la collègue suivante. Les motifs qui valent pour l'entreprise sont jugés avant, par la sélection : ils n'offrent aucun
 * remplaçant. L'adresse générale est le dernier remplaçant, et jamais tant qu'une personne reste à vérifier : son message unique attend.
 * Partagé par la préparation et par l'estimation de l'assistant : même ordre, mêmes comptes.
 */
final class PremierJoignable
{
    public const INVALIDE = 'adresse_invalide';

    public const RISQUEE = 'adresse_risquee';

    public const A_VERIFIER = 'adresse_a_verifier';

    /**
     * @param  list<Destinataire>  $destinataires
     * @param  \Closure(list<Destinataire>): array<int|string, string>  $refus  `Destinataire::cle()` => motif de cette classe ; absent = joignable
     * @return array{list<Destinataire>, array<string, int>, array<int, string>} destinataires joignables (ordre gardé), entreprises écartées par motif,
     *                                                                           et motif de chacune (rang dans `$destinataires` => motif)
     */
    public static function parmi(array $destinataires, \Closure $refus): array
    {
        $retenus = [];
        $motifs = [];
        $comptes = [];
        $ecartees = [];
        $servies = []; // empreintes retenues : une collègue dont l'adresse sert déjà une autre fiche est un doublon
        $courants = $destinataires;
        for ($rang = 0; $courants !== []; $rang++) {
            $ecartes = $refus(array_values($courants));
            $suivants = [];
            foreach ($courants as $i => $d) {
                $motif = $ecartes[$d->cle()] ?? null;
                if ($motif === null && ! isset($servies[$d->empreinte])) {
                    $servies[$d->empreinte] = true;
                    $retenus[$i] = $d;
                } elseif ($motif === null) {
                    $comptes['doublon'] = ($comptes['doublon'] ?? 0) + 1;
                    $ecartees[$i] = 'doublon';
                } else {
                    $motifs[$i][$motif] = true;
                    $suivant = $destinataires[$i]->remplacants[$rang] ?? null;
                    if ($suivant !== null && ! ($suivant->repliGenerique && isset($motifs[$i][self::A_VERIFIER]))) {
                        $suivants[$i] = $suivant;
                    } else { // compté une fois, d'abord sous le motif que le pilote peut lever
                        $motif = isset($motifs[$i][self::A_VERIFIER]) ? self::A_VERIFIER : (isset($motifs[$i][self::RISQUEE]) ? self::RISQUEE : self::INVALIDE);
                        $comptes[$motif] = ($comptes[$motif] ?? 0) + 1;
                        $ecartees[$i] = $motif;
                    }
                }
            }
            $courants = $suivants;
        }
        ksort($retenus);

        return [array_values($retenus), $comptes, $ecartees];
    }

    /**
     * @param  list<Destinataire>  $destinataires
     * @return list<Destinataire> eux et leurs remplaçants
     */
    public static function tous(array $destinataires): array
    {
        return array_merge([], ...array_map(static fn (Destinataire $d): array => [$d, ...$d->remplacants], $destinataires));
    }

    /**
     * @param  list<Destinataire>  $destinataires
     * @return list<int> leurs contacts et ceux de leurs remplaçants
     */
    public static function contacts(array $destinataires): array
    {
        return array_values(array_filter(array_column(self::tous($destinataires), 'contactId')));
    }
}
