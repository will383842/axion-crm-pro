<?php

namespace App\Console\Commands;

use App\Crm\Rgpd\DureesTransmissions;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * MC-18 — quels contenus transmis par les apporteurs ont dépassé leur durée ? Lancée À LA MAIN, jamais planifiée.
 *
 * À blanc par défaut : compte par durée et par espace (son identifiant), sans nom, adresse ni numéro. L'écriture exige `--confirmer` ET
 * `CRM_PURGE_ENABLED=true` ; règles et garde-fous : {@see DureesTransmissions}.
 */
class TransmissionsDurees extends Command
{
    protected $signature = 'crm:transmissions:durees {--confirmer : vider le contenu échu (exige aussi CRM_PURGE_ENABLED=true)}';

    protected $description = 'Compte les contenus transmis par les apporteurs qui ont dépassé leur durée (à blanc par défaut)';

    public function handle(DureesTransmissions $durees): int
    {
        $ecrire = $this->option('confirmer') === true;
        if ($ecrire && config('crm.purges_enabled') !== true) {
            $this->error('Refusé : --confirmer ne suffit pas, il faut aussi CRM_PURGE_ENABLED=true. Il est fermé : rien n’a été écrit.');

            return self::FAILURE;
        }
        $demandes = $durees->demandesOuvertes();
        if ($ecrire && $demandes > 0) {
            $this->error("Refusé : {$demandes} demande(s) RGPD à traiter d’abord, ces contenus peuvent y servir : rien n’a été écrit.");

            return self::FAILURE;
        }

        [$lignes, $gardees] = [[], 0];
        try {
            foreach ($durees->espaces() as $espace) {
                $n = $durees->passer($espace, $ecrire);
                $gardees += $n['gardees'];
                foreach (['validees' => 'validées (12 mois)', 'refusees' => 'refusées (3 mois)', 'opposees' => 'opposées (3 mois)', 'journal' => 'journal (90 jours)'] as $cle => $duree) {
                    if ($n[$cle] > 0) {
                        $lignes[] = [$espace, $duree, $n[$cle]];
                    }
                }
                if ($ecrire && array_sum($n) > 0) {
                    Log::info('rgpd.transmissions_durees', ['workspace_id' => $espace] + $n);
                }
            }
        } catch (DomainException $e) {
            $this->error("Arrêté en cours de route : {$e->getMessage()}. Les lots déjà passés le restent ; à relancer ensuite.");

            return self::FAILURE;
        }

        $this->table(['Espace', 'Durée', $ecrire ? 'Vidées' : 'Échues'], $lignes);
        $this->line(array_sum(array_column($lignes, 2)) . ($ecrire ? ' contenu(s) vidé(s) ; les lignes restent.' : ' contenu(s) échu(s). À blanc : rien n’a été écrit.'));
        if ($gardees > 0) {
            $this->warn("{$gardees} ligne(s) gardée(s) entière(s) : les vider pourrait faire perdre un refus ou une demande d’effacement. Un refus arrivé pendant le passage fait aussi garder son lot : relancer une fois, puis regarder à la main.");
        }
        if (! $ecrire && $demandes > 0) {
            $this->warn("{$demandes} demande(s) RGPD à traiter avant toute écriture.");
        }

        return self::SUCCESS;
    }
}
