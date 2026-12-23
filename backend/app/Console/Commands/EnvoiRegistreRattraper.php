<?php

namespace App\Console\Commands;

use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Sequence\Sequenceur;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Inscrit au registre des départs les messages de séquence `envoye` qui n'y sont pas (envoyés avant le registre, ou panne d'écriture
 * au temps C). SANS TEXTE : aucun contenu n'est reconstitué, la ligne du registre a `contenu_id` nul. Idempotente : un message
 * (inscription, étape) déjà au registre est ignoré. Aucun envoi, aucun effacement ; la sortie ne donne que des nombres.
 */
class EnvoiRegistreRattraper extends Command
{
    private const PAQUET = 500;

    protected $signature = 'envoi:registre-rattraper {workspace? : identifiant du workspace (défaut : tous)}';

    protected $description = 'Complète le registre des départs avec les messages déjà envoyés (sans texte, rejouable ; aucun envoi, aucun réseau)';

    public function handle(): int
    {
        $ws = $this->argument('workspace');
        if ($ws !== null && ! Str::isUuid((string) $ws)) {
            $this->error('Workspace refusé : identifiant invalide.');

            return self::FAILURE;
        }
        $espaces = $ws !== null ? [(string) $ws] : DB::table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $ajoutes = 0;
        $restants = 0;
        foreach ($espaces as $espace) {
            [$a, $r] = WorkspaceContext::run($espace, fn (): array => $this->espace($espace));
            $ajoutes += $a;
            $restants += $r;
        }
        $this->info("{$ajoutes} départ(s) ajouté(s) au registre, {$restants} à vérifier à la main.");

        return $restants === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{0: int, 1: int} [ajoutés, à vérifier] */
    private function espace(string $ws): array
    {
        $ajoutes = 0;
        $restants = 0;
        $curseur = '00000000-0000-0000-0000-000000000000';
        do {
            $lignes = DB::table('envoi_messages as m')->where('m.workspace_id', $ws)->where('m.statut', 'envoye')->where('m.id', '>', $curseur)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('envoi_registre_envois as r')->whereColumn('r.workspace_id', 'm.workspace_id')
                    ->whereColumn('r.inscription_id', 'm.inscription_id')->whereColumn('r.etape', 'm.etape'))
                ->orderBy('m.id')->limit(self::PAQUET)->get(['m.id', 'm.inscription_id', 'm.etape', 'm.maj_le']);
            foreach ($lignes as $m) {
                $curseur = (string) $m->id;
                try {
                    $ajoutes += DB::transaction(fn (): int => $this->rattraper($ws, $m));
                } catch (Throwable $e) {
                    $restants++;
                    Log::warning('envoi.registre_rattrapage_impossible', ['workspace_id' => $ws, 'inscription_id' => $m->inscription_id, 'etape' => $m->etape, 'erreur' => $e::class]);
                }
            }
        } while ($lignes->count() === self::PAQUET);

        return [$ajoutes, $restants];
    }

    private function rattraper(string $ws, \stdClass $m): int
    {
        $rang = (int) $m->etape;
        // Même verrou que le séquenceur : ni lui ni un second rattrapage n'écrit la même ligne en même temps.
        $ins = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $m->inscription_id)->lockForUpdate()->firstOrFail();
        if (DB::table('envoi_registre_envois')->where('workspace_id', $ws)->where('inscription_id', $ins->id)->where('etape', $rang)->exists()) {
            return 0;
        }
        $quand = new DateTimeImmutable((string) $m->maj_le);
        if (! DB::table('envoi_departs')->where('workspace_id', $ws)->where('cle_depart', Sequenceur::cleDepart((string) $ins->id, $rang))->exists()) {
            $etape = json_decode((string) $ins->version_figee, true, 512, JSON_THROW_ON_ERROR)['etapes'][$rang - 1];
            // Départ jamais réservé : l'adresse vient de la fiche, seulement si c'est encore celle à qui le message est parti.
            $adresse = (string) DB::table('contacts')->where('workspace_id', $ws)->where('id', $ins->contact_id)->whereNull('deleted_at')->value('email');
            if ($adresse === '' || ListeSuppression::empreinte($adresse) !== trim((string) $ins->empreinte_adresse)) {
                throw new \RuntimeException('Adresse du départ inconnue.');
            }
            Sequenceur::reserverDepart($ins, $rang, EmpreinteRegistre::calculer($ws, $adresse), Sequenceur::empreinteMessage((string) $etape['sujet'], (string) $etape['corps']), $quand);
        }
        Sequenceur::inscrireAuRegistre($ins, $rang, $quand->format('c'));

        return 1;
    }
}
