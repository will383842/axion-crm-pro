<?php

namespace App\Console\Commands;

use App\Envoi\Campagnes\MesureAdressesGenerales;
use App\Envoi\Campagnes\SelectionRefusee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Combien d'entreprises recevraient le message unique à l'adresse générale si l'interrupteur était allumé. LECTURE SEULE : n'allume
 * rien, n'écrit rien, n'envoie rien. La sortie ne contient que des libellés fixes et des nombres.
 */
class CrmMesureAdressesGenerales extends Command
{
    protected $signature = 'crm:mesure:adresses-generales {--segment= : Numéro de segment (vide = toutes les fiches)}';

    protected $description = 'Mesure qui recevrait le message unique à l’adresse générale. Lecture seule, des nombres seulement.';

    private const ORIGINES = ['site' => 'site de l’entreprise', 'annuaire' => 'annuaire public', 'contact' => 'adresse générale rangée en contact'];

    private const RAISONS = [
        'opposition' => 'opposition, refus ou personne retirée',
        'deja_servie' => 'déjà servie ou sollicitée',
        'entrepreneur_individuel' => 'entrepreneur individuel',
        'sante' => 'santé',
        'fiche_etiquetee' => 'fiche étiquetée',
        'forme_non_admise' => 'forme non admise ou fiche hors champ',
        'personne_joignable' => 'personne joignable',
        'personne_a_verifier' => 'personne à vérifier',
        'origine_inconnue' => 'origine inconnue',
        'adresse_non_utilisable' => 'adresse non vérifiée ou non admise',
        'adresse_partagee' => 'adresse partagée',
        'autre' => 'autre raison',
    ];

    public function handle(MesureAdressesGenerales $mesure): int
    {
        $segment = (string) ($this->option('segment') ?? '');
        if (preg_match('/^([1-9][0-9]{0,9})?$/D', $segment) !== 1) {
            $this->error('Segment : un numéro, ou rien.');

            return self::FAILURE;
        }
        $espace = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace', 'axion-ia'))->whereNull('deleted_at')->value('id');
        if ($espace === null) {
            $this->error('Espace business introuvable.');

            return self::FAILURE;
        }
        try {
            $m = $mesure->mesurer((string) $espace, $segment === '' ? null : (int) $segment);
        } catch (SelectionRefusee $e) {
            $this->error(match ($e->motif) {
                'cible_introuvable' => 'Segment introuvable.',
                'segment_incomplet' => 'Segment en cours de calcul : réessayez plus tard.',
                'lecture_trop_longue' => 'Mesure trop longue : réessayez sur un segment.',
                default => 'Mesure impossible.',
            });

            return self::FAILURE;
        } catch (Throwable $e) {
            report($e);
            $this->error('Mesure impossible.');

            return self::FAILURE;
        }

        $this->ligne('entreprises avec une adresse générale', $m['examinees']);
        $this->ligne('entreprises sans adresse générale', $m['sans_adresse_generale']);
        $this->ligne('recevraient le message unique', $m['recevraient']);
        $this->ligne('plafond par jour', $m['plafond_jour']);
        foreach ($m['formes'] as $code => $n) {
            $this->ligne('forme juridique ' . (preg_match('/^[0-9]{4}$/D', (string) $code) === 1 ? $code : 'illisible'), $n);
        }
        foreach (self::ORIGINES as $cle => $libelle) {
            $this->ligne('origine : ' . $libelle, $m['origines'][$cle]);
        }
        foreach (self::RAISONS as $cle => $libelle) {
            $this->ligne('écartée : ' . $libelle, $m['ecartees'][$cle]);
        }

        return self::SUCCESS;
    }

    private function ligne(string $libelle, int $nombre): void
    {
        $this->line("| {$libelle} | {$nombre} |");
    }
}
