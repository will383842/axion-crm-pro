<?php

namespace App\Envoi\Imap;

use Closure;
use Throwable;

/**
 * ENV-RELEVE-N : relève des boîtes fourre-tout, une par domaine, UNE APRÈS L'AUTRE, chacune isolée des autres.
 *
 * Le travail de lecture est celui de `ReleveImap::relever` (idempotent : curseur + empreinte de Message-ID, lecture seule de la
 * boîte) ; cette classe n'ajoute que l'ordre, la borne de temps et le bilan. Une boîte occupée ou en panne est comptée, jamais
 * fatale pour les autres. Rien n'est effacé, rien n'est envoyé. Le bilan ne porte que des compteurs et des domaines (pas d'accès).
 *
 * La relève est TOURNANTE (voir `tournante`) : un passage commence après la dernière boîte commencée et fait le tour.
 */
final class ReleveFourreTout
{
    /** @param Closure(string, string): BilanReleve $relever (espace, boîte) */
    public function __construct(private readonly Closure $relever) {}

    /**
     * Ordre d'un passage : les clés triées, en commençant APRÈS `$derniere` puis en revenant au début. Une dernière clé sortie
     * de la liste (boîte retirée) ne fait pas repartir du début ; une clé inconnue (cache vidé) si.
     *
     * @template T
     *
     * @param  array<string, T>  $elements
     * @return array<string, T>
     */
    public static function tournante(array $elements, ?string $derniere): array
    {
        ksort($elements, SORT_STRING);
        if ($derniere === null) {
            return $elements;
        }
        $apres = array_filter($elements, fn (string $cle): bool => strcmp($cle, $derniere) > 0, ARRAY_FILTER_USE_KEY);

        return $apres + $elements;
    }

    /**
     * @param  ?Closure(): bool  $horsBorne  vrai quand le temps est écoulé : les boîtes restantes sont reprises au passage suivant
     * @param  ?string  $derniere  dernière boîte commencée au passage précédent
     * @param  ?Closure(string): void  $commencee  appelée AVANT de lire une boîte (une boîte qui tue le passage ne bloque pas les suivantes)
     * @return array{boites:int, ecartees:int, relevees:int, occupees:int, echecs:int, hors_borne:int, lus:int, nouveaux:int, doublons:int, par_domaine:array<string,string>}
     */
    public function relever(string $espace, BoitesFourreTout $boites, ?Closure $horsBorne = null, ?string $derniere = null, ?Closure $commencee = null): array
    {
        $b = ['boites' => count($boites->boites), 'ecartees' => $boites->ecartees, 'relevees' => 0, 'occupees' => 0, 'echecs' => 0,
            'hors_borne' => 0, 'lus' => 0, 'nouveaux' => 0, 'doublons' => 0, 'par_domaine' => []];
        foreach (self::tournante(array_flip($boites->boites), $derniere) as $boite => $domaine) {
            if ($horsBorne !== null && $horsBorne()) {
                $b['hors_borne']++;
                $b['par_domaine'][$domaine] = 'hors_borne';

                continue;
            }
            if ($commencee !== null) {
                $commencee($boite);
            }
            try {
                $bilan = ($this->relever)($espace, $boite);
                $b['relevees']++;
                $b['lus'] += $bilan->lus;
                $b['nouveaux'] += $bilan->nouveaux;
                $b['doublons'] += $bilan->doublons;
                $b['par_domaine'][$domaine] = 'ok';
            } catch (BoiteOccupee) {
                $b['occupees']++;
                $b['par_domaine'][$domaine] = 'occupee';
            } catch (ReleveIncomplete $e) {
                // Certains messages seront relus ; le reste de la boîte a avancé.
                $b['echecs']++;
                $b['lus'] += $e->bilan->lus;
                $b['nouveaux'] += $e->bilan->nouveaux;
                $b['doublons'] += $e->bilan->doublons;
                $b['par_domaine'][$domaine] = 'incomplete';
            } catch (Throwable) {
                $b['echecs']++;
                $b['par_domaine'][$domaine] = 'echec';
            }
        }

        return $b;
    }
}
