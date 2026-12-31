<?php

namespace App\Console\Commands;

use App\Envoi\Campagnes\MesureAdressesGenerales;
use App\Envoi\Campagnes\SelectionRefusee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Combien d'entreprises recevraient le message unique à l'adresse générale si l'interrupteur était allumé. LECTURE SEULE : n'allume
 * rien, n'écrit rien, n'envoie rien. La sortie ne contient que des libellés fixes et des nombres. Type « entreprises » fermé : elle dit que
 * rien ne partirait, et chaque nombre supposé porte « si le type était ouvert ».
 */
class CrmMesureAdressesGenerales extends Command
{
    protected $signature = 'crm:mesure:adresses-generales {--segment= : Numéro de segment (vide = toutes les fiches)}
        {--tranche= : « 2/6 » = la 2e des 6 tranches de toutes les fiches (vide = la mesure entière)}';

    private const TRANCHES_MAX = 50;

    protected $description = 'Mesure qui recevrait le message unique à l’adresse générale. Lecture seule, des nombres seulement.';

    private const ORIGINES = ['site' => 'site de l’entreprise', 'annuaire' => 'annuaire public', 'contact' => 'adresse générale rangée en contact'];

    private const RAISONS = [
        'opposition' => 'opposition, refus ou personne retirée',
        'deja_servie' => 'déjà servie ou sollicitée',
        'information_en_cours' => 'information en cours',
        'entrepreneur_individuel' => 'entrepreneur individuel',
        'sante' => 'santé',
        'fiche_etiquetee' => 'fiche étiquetée',
        'forme_non_admise' => 'forme non admise ou fiche hors champ',
        'personne_joignable' => 'personne joignable',
        'personne_a_verifier' => 'personne à vérifier',
        'reglage_segment' => 'contact à adresse générale, réglage du segment',
        'origine_inconnue' => 'origine inconnue',
        'adresse_non_utilisable' => 'adresse non vérifiée ou non admise',
        'adresse_partagee' => 'adresse partagée',
        'autre' => 'autre raison',
    ];

    private const REGLAGES = [
        'personne_sinon_generique' => 'personne nommée, sinon adresse générale',
        'generique' => 'adresse générale seulement',
        'nominatives' => 'personnes nommées seulement',
        'les_deux' => 'personnes nommées et adresse générale',
    ];

    private const FILTRES = ['fonctions' => 'fonctions choisies seulement', 'personnes_cochees' => 'personnes cochées seulement'];

    private const DETAIL_FORMES = [
        'hors_champ' => 'fiche hors champ (non prospect, protégée ou cliente)',
        'nature_vide' => 'nature de la fiche vide',
        'siren' => 'SIREN absent ou invalide',
        'forme_vide' => 'forme juridique absente',
        'forme_refusee' => 'forme juridique non admise',
    ];

    private const DETAIL_ADRESSES = [
        'mot' => 'mot non admis ou adresse seulement en contact',
        'grand_public' => 'messagerie grand public',
        'openstreetmap' => 'issue d’OpenStreetMap',
        'site_non_prouve' => 'site non prouvé',
        'invalide' => 'invalide',
        'jamais_verifiee' => 'jamais vérifiée',
        'autre' => 'autre',
    ];

    /** Ajouté à chaque libellé d'une tranche : aucun de ses nombres ne peut se lire comme un total. */
    private string $portee = '';

    public function handle(MesureAdressesGenerales $mesure): int
    {
        $segment = (string) ($this->option('segment') ?? '');
        if (preg_match('/^([1-9][0-9]{0,9})?$/D', $segment) !== 1) {
            $this->error('Segment : un numéro, ou rien.');

            return self::FAILURE;
        }
        $tranche = $this->tranche();
        if ($tranche === false || ($tranche !== null && $segment !== '')) {
            $this->error('Tranche : « 2/6 », de 2 à ' . self::TRANCHES_MAX . ' tranches, sans segment.');

            return self::FAILURE;
        }
        $espace = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace', 'axion-ia'))->whereNull('deleted_at')->value('id');
        if ($espace === null) {
            $this->error('Espace business introuvable.');

            return self::FAILURE;
        }
        try {
            $m = $mesure->mesurer((string) $espace, $segment === '' ? null : (int) $segment, $tranche);
        } catch (SelectionRefusee $e) {
            $this->error(match ($e->motif) {
                'cible_introuvable' => 'Segment introuvable.',
                'segment_incomplet' => 'Segment en cours de calcul : réessayez plus tard.',
                'lecture_trop_longue' => 'Mesure trop longue : réessayez sur un segment, ou par tranches.',
                default => 'Mesure impossible.',
            });

            return self::FAILURE;
        } catch (Throwable $e) {
            report($e);
            $this->error('Mesure impossible.');

            return self::FAILURE;
        }

        $this->portee = '';
        if ($tranche !== null) {
            $this->ligne("résultat partiel, tranche {$tranche[0]} sur {$tranche[1]} : additionner les {$tranche[1]} tranches", 1);
            $this->portee = " (tranche {$tranche[0]} sur {$tranche[1]})";
        }
        foreach (array_merge($m['reglage'] === null ? [] : [self::REGLAGES[$m['reglage']] ?? 'illisible'], array_map(static fn (string $f): string => self::FILTRES[$f], $m['filtres'])) as $libelle) {
            $this->ligne('réglage du segment : ' . $libelle, 1);
        }
        $this->ligne('entreprises avec une adresse générale', $m['examinees']);
        $this->ligne('entreprises sans adresse générale', $m['sans_adresse_generale']);
        $si = '';
        $s = $m['si_type_ouvert'];
        if (! $m['type_ouvert']) {
            $this->ligne('type fermé : 0 partirait', 0);
            $this->ligne('recevraient le message unique', $m['recevraient']);
            $si = 'si le type était ouvert, ';
        }
        $this->ligne($si . 'recevraient le message unique', $s['recevraient']);
        $this->ligne($si . 'recevraient si la preuve gardée est admise', $s['recevraient_si_preuve']);
        $this->ligne('dont le seul contact est l’adresse générale', $m['seul_contact']['examinees']);
        $this->ligne($si . 'dont le seul contact est l’adresse générale, recevraient', $s['seul_contact']);
        $this->ligne($si . 'dont le seul contact est l’adresse générale, recevraient si la preuve est admise', $s['seul_contact_si_preuve']);
        $this->line("| plafond par jour | {$m['plafond_jour']} |"); // le même dans chaque tranche : il ne s'additionne pas
        if ($m['plafond_jour'] > 0 && $tranche === null) { // plafond nul, ou tranche : aucun nombre de jours à dire
            $this->ligne($si . 'jours d’envoi au plafond actuel', (int) ceil($s['recevraient'] / $m['plafond_jour']));
            $this->ligne($si . 'jours d’envoi au plafond actuel, si la preuve est admise', (int) ceil($s['recevraient_si_preuve'] / $m['plafond_jour']));
        }
        foreach ($m['formes'] as $code => $n) {
            $this->ligne($si . 'forme juridique ' . (preg_match('/^[0-9]{4}$/D', (string) $code) === 1 ? $code : 'illisible'), $n);
        }
        foreach (self::ORIGINES as $cle => $libelle) {
            $this->ligne($si . 'origine : ' . $libelle, $m['origines'][$cle]);
        }
        foreach (self::RAISONS as $cle => $libelle) {
            $this->ligne('écartée : ' . $libelle, $m['ecartees'][$cle]);
        }
        foreach (self::DETAIL_FORMES as $cle => $libelle) {
            $this->ligne('détail forme : ' . $libelle, $m['formes_detail'][$cle]);
        }
        foreach (self::DETAIL_ADRESSES as $cle => $libelle) {
            $this->ligne('détail adresse : ' . $libelle, $m['adresses_detail'][$cle]);
        }
        foreach (MesureAdressesGenerales::INCONNUES as $cle) {
            $this->ligne('origine inconnue : ' . (str_starts_with($cle, 'preuve') ? 'preuve gardée' : 'sans preuve')
                . (str_contains($cle, 'hors_site') ? ', site non prouvé' : ', site prouvé')
                . (str_ends_with($cle, '_jamais') ? ', adresse jamais vérifiée' : (str_ends_with($cle, '_invalide') ? ', adresse invalide' : ', adresse vérifiée')), $m['inconnues'][$cle]);
        }

        return self::SUCCESS;
    }

    private function ligne(string $libelle, int $nombre): void
    {
        $this->line("| {$libelle}{$this->portee} | {$nombre} |");
    }

    /** @return array{int, int}|false|null [rang, nombre], false si mal écrite, null si absente */
    private function tranche(): array|false|null
    {
        $brut = (string) ($this->option('tranche') ?? '');
        if ($brut === '') {
            return null;
        }
        if (preg_match('/^([1-9][0-9]?)\/([1-9][0-9]?)$/D', $brut, $m) !== 1) {
            return false;
        }
        [$rang, $nombre] = [(int) $m[1], (int) $m[2]];

        return $nombre >= 2 && $nombre <= self::TRANCHES_MAX && $rang <= $nombre ? [$rang, $nombre] : false;
    }
}
