<?php

namespace App\Console\Commands;

use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\Rattrapage;
use App\Envoi\Restauration\TemoinBase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Rattrapage après restauration : LOCAL, journalisé, rejouable. Code 0 seulement s'il ne reste aucun trou (ou trou accepté par --ecarter…). */
class EnvoiRestaurationRattraper extends Command
{
    private const VERROU = 'envoi:restauration-rattraper';

    private const LIBELLES = [
        'temoins_allumes' => 'espace(s) en mode témoins : aucun vrai destinataire. Pour en ressortir, un nouveau feu vert puis envoi:temoins-off',
        'campagnes_en_pause' => 'campagne(s) remise(s) en pause : chacune se relève à la main',
        'sequences_en_pause' => 'séquence(s) sans campagne remise(s) en pause : chacune se relève à la main',
        'lignes_reprises' => 'refus et lien(s) de désinscription repris du journal hors base',
        'departs_retrouves' => 'message(s) déjà parti(s) retrouvé(s) : jamais renvoyé(s)',
        'departs_sans_inscription' => 'dont inscription née après la sauvegarde : campagne à recréer, ce message ne repartira pas vers ces personnes',
        'espaces_disparus' => 'espace(s) né(s) après la sauvegarde, disparu(s) : à recréer',
        'boites_relues' => 'boîte(s) relue(s)',
        'stop_sans_message_opposes' => 'STOP sans message retrouvé, expéditeur opposé',
        'evenements_serveur' => 'événement(s) du serveur d’envoi repris',
        'personnes_ecartees' => 'personne(s) mise(s) à l’écart (--ecarter-personnes-touchees)',
    ];

    protected $signature = 'envoi:restauration-rattraper
        {--sauvegarde-le= : date et heure UTC de la sauvegarde restaurée (inutile si déjà déclarée)}
        {--auteur= : qui lance}
        {--reste-verifie : atteste que ce qui n’est pas suivi (fiches, freins, réglages…) a été revu à la main}
        {--ecarter-personnes-touchees : accepte les trous restants en mettant à l’écart toute personne connue qui a pu recevoir ou refuser}
        {--reprise-le= : avec --ecarter-personnes-touchees, date de reprise confirmée (UTC) ; l’envoi reste fermé jusque-là}
        {--machine-entiere : toute la machine (disque compris) est revenue en arrière, pas seulement la base}
        {--premiere-pose : tout premier démarrage, base jamais restaurée et n’ayant jamais envoyé}';

    protected $description = 'Reprend oppositions, messages partis et rebonds perdus par une restauration, puis rouvre la porte d’envoi';

    public function handle(TemoinBase $temoin, JournalHorsBase $journal, Rattrapage $rattrapage): int
    {
        $auteur = EnvoiRestaurationDeclarer::auteur((string) $this->option('auteur'));
        if ($auteur === null) {
            $this->error('--auteur (sans adresse) est obligatoire.');

            return self::FAILURE;
        }
        if ($this->option('premiere-pose')) {
            return $this->premierePose($temoin, $journal, $auteur);
        }
        $option = (string) $this->option('sauvegarde-le');
        $date = $option === '' ? $temoin->sauvegardeDeclaree() : EnvoiRestaurationDeclarer::date($option);
        if ($date === null) {
            $this->error('Date de la sauvegarde absente ou invalide : --sauvegarde-le (date passée, en UTC).');

            return self::FAILURE;
        }
        $ecarter = (bool) $this->option('ecarter-personnes-touchees');
        $reprise = $ecarter ? EnvoiRestaurationDeclarer::reprise((string) $this->option('reprise-le')) : null;
        if ($ecarter && $reprise === null) {
            $this->error('--ecarter-personnes-touchees exige --reprise-le (aujourd’hui ou plus tard, en UTC). Les personnes nées après la sauvegarde sont inconnues de cette base : elles peuvent avoir refusé, ou déjà reçu ce message. Confirmer cette date, c’est accepter ce risque après avoir relu les boîtes, le site et le serveur d’envoi.');

            return self::FAILURE;
        }
        if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', [self::VERROU])->ok) {
            $this->error('Un rattrapage est déjà en cours : attendre sa fin.');

            return self::FAILURE;
        }
        try {
            $temoin->declarer($date, $auteur); // fermé pendant tout le rattrapage, et après s'il est interrompu
            $bilan = $rattrapage->executer($temoin->sauvegardeDeclaree() ?? $date, $auteur, $reprise, (bool) $this->option('machine-entiere'), (bool) $this->option('reste-verifie'));
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [self::VERROU]);
        }
        foreach ($bilan['compte'] as $cle => $n) {
            $this->line("  {$n} " . self::LIBELLES[$cle]);
        }
        foreach ($bilan['trous'] as $trou) {
            $this->error("TROU : {$trou}");
        }
        $this->line('Jamais retrouvés par cette commande : contacts, campagnes, boîtes et réponses écrites à la main nés après la sauvegarde.');
        $this->line('Avant de relever une campagne : vérifier qu’elle n’avait pas été arrêtée ou mise en pause après la sauvegarde.');
        if (! $bilan['ouvert']) {
            $this->error('L’envoi RESTE FERMÉ. Corriger chaque trou puis relancer la même commande (docs/envoi/runbook-restauration.md).');

            return self::FAILURE;
        }
        $reprise !== null && $this->warn('Trous acceptés : l’envoi reste fermé jusqu’au ' . $reprise->format('d/m/Y H:i') . ' UTC.');
        $this->info('Rattrapage constaté. « Tout arrêter » reste armé : le lever le LENDEMAIN au plus tôt, espace par espace (envoi:reprendre).');

        return self::SUCCESS;
    }

    private function premierePose(TemoinBase $temoin, JournalHorsBase $journal, string $auteur): int
    {
        // Des refus au journal n'empêchent rien (il s'écrit dès le déploiement) ; un départ, si : cette installation a déjà envoyé.
        $parti = false;
        $illisibles = $journal->lire(function (string $type) use (&$parti): void {
            $parti = $parti || $type === 'depart';
        });
        // Le rôle applicatif ne voit pas le journal des espaces sans contexte : le compteur global, lui, n'est pas cloisonné.
        if ($temoin->existe() || $parti || $illisibles > 0 || DB::table('envoi_compteur_global')->where('n', '>', 0)->exists()) {
            $this->error('Première pose refusée : un témoin existe, ou cette installation a déjà envoyé. Lancer le rattrapage (runbook, « L’envoi est fermé alors que rien n’a été restauré »).');

            return self::FAILURE;
        }
        $journal->noter('pose');
        $temoin->constater($auteur);
        $this->info('Témoin posé : l’envoi suivra désormais cette base.');

        return self::SUCCESS;
    }
}
