<?php

namespace App\Console\Commands;

use App\Crm\Collecte\JournaliseLaCommande;
use App\Crm\EspaceProspection;
use App\Crm\Pharmacies\TelephonesFiness;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * TÉLÉPHONES DES OFFICINES FINESS → companies.phone VIDE (dépôt public : totaux seulement).
 *
 *   php artisan crm:pharmacies:telephones-finess etablissements.csv           # essai à blanc
 *   php artisan crm:pharmacies:telephones-finess etablissements.csv entites-juridiques.csv --apply   # ajoute les numéros manquants
 *
 * Avec le 2e fichier (entites-juridiques.csv) : repli sur le téléphone de la société exploitante.
 * Ajoute aussi, sur champ vide seulement : adresse, GPS, date d'ouverture. Jamais fax ni courriel.
 * Règle complète : `App\Crm\Pharmacies\TelephonesFiness`. Jamais d'écrasement.
 */
class CrmPharmaciesTelephonesFiness extends Command
{
    use JournaliseLaCommande;

    protected $signature = 'crm:pharmacies:telephones-finess
                            {fichier : etablissements.csv FINESS brut (séparateur point-virgule)}
                            {entites? : entites-juridiques.csv FINESS (téléphone de la société exploitante, repli si l officine n en a pas)}
                            {--apply : Ajoute les téléphones (sans cette option : essai à blanc, rien n est écrit)}
                            {--workspace= : Identifiant ou slug de l espace (défaut : l espace de prospection)}
                            {--paquet=500 : Lignes par paquet (1 à 2000)}';

    protected $description = 'Ajoute le téléphone FINESS des officines (620, état A) dans companies.phone UNIQUEMENT s il est vide, hors opposition et numéros invalides.';

    public function handle(): int
    {
        $fichier = (string) $this->argument('fichier');
        if (! is_file($fichier) || ! is_readable($fichier)) {
            $this->error('Fichier illisible.');

            return self::FAILURE;
        }
        $entites = $this->argument('entites');
        if ($entites !== null && (! is_file($entites) || ! is_readable($entites))) {
            $this->error('Fichier des entités juridiques illisible.');

            return self::FAILURE;
        }
        $paquet = (int) $this->option('paquet');
        if ($paquet < 1 || $paquet > 2000) {
            $this->error('--paquet doit être compris entre 1 et 2000.');

            return self::FAILURE;
        }
        $designation = $this->option('workspace');
        $workspaceId = EspaceProspection::resoudre(is_string($designation) ? $designation : null);
        if ($workspaceId === null) {
            $this->error('Aucun espace cible (--workspace=UUID ou slug).');

            return self::FAILURE;
        }

        $appliquer = (bool) $this->option('apply');
        $this->warn($appliquer ? 'APPLICATION — téléphones ajoutés sur champ vide seulement.' : 'ESSAI À BLANC — rien n\'est écrit.');

        try {
            $b = (new TelephonesFiness)->executer($workspaceId, $fichier, $appliquer, $paquet, is_string($entites) ? $entites : null);
        } catch (Throwable $e) {
            if ($e instanceof InvalidArgumentException) {
                $this->error('Échec : ' . $e->getMessage());

                return self::FAILURE;
            }
            $this->error('Échec : ' . $e::class);

            return self::FAILURE;
        }

        $this->info('Bilan' . ($appliquer ? '' : ' (ESSAI À BLANC)'));
        $this->line(sprintf('  lignes lues : %d (officines actives 620 : %d, sans téléphone : %d)', $b['lignes'], $b['officines'], $b['sans_telephone']));
        $this->line(sprintf('  fiches trouvées : %d (introuvables : %d)', $b['trouvees'], $b['introuvables']));
        $this->line(sprintf('  fiches exclues (protégées, fermées, non officine ou écartées) : %d', $b['exclues']));
        $this->line(sprintf('  dont non diffusibles INSEE : %d', $b['exclues_non_diffusibles']));
        $this->line(sprintf('  personnes physiques traitées (comprises dans les fiches trouvées) : %d', $b['personnes_physiques_traitees']));
        $this->line(sprintf('  personnes physiques sans téléphone propre ni repli société exploitante : %d', $b['pp_sans_repli_ej']));
        $this->line(sprintf('  personnes physiques dont lieu-dit ou ligne 4 d\'adresse ignoré (peut porter le nom du titulaire) : %d', $b['pp_adresse_sans_lieu_dit']));
        $this->line(sprintf('  déjà renseignées : %d', $b['deja_renseignees']));
        $this->line(sprintf('  numéros invalides : %d', $b['invalides']));
        $this->line(sprintf('  écartés pour opposition : %d', $b['opposition']));
        $this->line(sprintf('  téléphones %s : %d', $appliquer ? 'ajoutés' : 'à ajouter', $appliquer ? $b['ajoutees'] : $b['a_ajouter']));
        $k = $appliquer ? 'ajoutees' : 'a_ajouter';
        $v = $appliquer ? 'ajoutés' : 'à ajouter';
        $this->line(sprintf('  téléphones société exploitante %s : %d', $v, $b['ej_' . $k]));
        $this->line(sprintf('  adresses complétées %s : %d', $v, $b['adr_' . $k]));
        $this->line(sprintf('  coordonnées GPS %s : %d', $v, $b['gps_' . $k]));
        $this->line(sprintf('  coordonnées GPS hors France écartées : %d', $b['gps_hors_france']));
        $this->line(sprintf('  dates d\'ouverture %s : %d', $v, $b['date_' . $k]));
        $this->line(sprintf('  paquets en échec : %d', $b['lots_en_echec']));

        return $b['lots_en_echec'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
