<?php

namespace App\Console\Commands;

use App\Crm\Joignabilite\RecalculCible;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Imap\AdresseParEmpreinteCrm;
use App\Envoi\Imap\RegistreMessagesEnvoyesDb;
use App\Envoi\Temoins\EssaiTemoins;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Validation HUMAINE des rebonds durs restés sans mise à l'écart : ceux en observation (50 premiers par espace) et ceux « à
 * rattacher » (destinataire introuvable à la réception, peut-être retrouvé depuis). Sans `--appliquer` : compte seulement.
 * Les freins les ont déjà comptés. N'efface rien ; une adresse déjà à l'écart n'est pas recomptée. Aucune adresse affichée.
 */
class EnvoiRebondsObserves extends Command
{
    protected $signature = 'envoi:rebonds-observes
        {workspace : identifiant du workspace}
        {--appliquer : met à l’écart les adresses comptées}
        {--auteur= : qui valide (obligatoire avec --appliquer)}';

    protected $description = 'Compte, puis met à l’écart après validation, les rebonds durs en observation ou à rattacher';

    public function handle(DepotSocle $depot): int
    {
        $ws = (string) $this->argument('workspace');
        $auteur = trim((string) $this->option('auteur'));
        $appliquer = (bool) $this->option('appliquer');
        if ($appliquer && $auteur === '') {
            $this->error('--appliquer exige --auteur : la validation est nominative et journalisée.');

            return self::FAILURE;
        }
        // Mises à l'écart et journal dans UNE transaction : jamais l'un sans l'autre.
        [$adresses, $aRattacher] = WorkspaceContext::run($ws, fn (): array => DB::transaction(function () use ($ws, $depot, $appliquer, $auteur): array {
            [$adresses, $aRattacher] = $this->recenser($ws);
            if ($appliquer && $adresses !== []) {
                $depot->journaliser($ws, 'rebonds_observes_appliques', $auteur, ['adresses' => count($adresses), 'a_rattacher' => $aRattacher]);
                foreach ($adresses as $empreinte => $source) {
                    ListeSuppression::inscrireEmpreinte((string) $empreinte, ListeSuppression::REBOND_DUR, 'serveur-envoi:' . $source);
                }
                RecalculCible::empreintes(array_map(strval(...), array_keys($adresses)));
            }

            return [$adresses, $aRattacher];
        }));
        $this->info(count($adresses) . ' adresse(s) ' . ($appliquer ? 'mise(s) à l’écart' : 'à mettre à l’écart') . " ; {$aRattacher} à rattacher (destinataire introuvable).");

        return self::SUCCESS;
    }

    /** @return array{array<string, string>, int} empreinte => source (pas encore à l'écart), nombre de rebonds à rattacher */
    private function recenser(string $ws): array
    {
        $registre = new RegistreMessagesEnvoyesDb(AdresseParEmpreinteCrm::trouver(...));
        $adresses = [];
        $aRattacher = 0;
        $rebonds = DB::table('envoi_evenements_serveur')->where('workspace_id', $ws)->where('type', 'rebond_dur')
            ->where(fn ($q) => $q->where('observation', true)->orWhereNull('empreinte_destinataire'));
        foreach ($rebonds->lazyById(500) as $r) {
            if (EssaiTemoins::cleDeLInjection($ws, (string) $r->id_injection) !== null) {
                continue; // un essai rejeté ne met jamais un témoin à l'écart
            }
            $empreinte = $r->id_injection === '' ? null : $registre->empreinteParInjection($ws, (string) $r->id_injection);
            if ($empreinte === null) {
                $aRattacher++;
            } elseif (! isset($adresses[$empreinte]) && ! $this->dejaALEcart($empreinte)) {
                $adresses[$empreinte] = (string) $r->source;
            }
        }

        return [$adresses, $aRattacher];
    }

    private function dejaALEcart(string $empreinte): bool
    {
        return DB::table('email_suppressions')->where('scope', 'business')->where('email_hash', $empreinte)
            ->whereIn('reason', [ListeSuppression::REBOND_DUR, ListeSuppression::PLAINTE])->exists();
    }
}
