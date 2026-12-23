<?php

namespace App\Envoi\Liens;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ENV-L5B — porte des liens, à CHAQUE message, sur le message final. Interrupteur `envoi.liens.mode` : « avertir » journalise
 * seulement ; toute autre valeur bloque, et l'envoi réel actif bloque TOUJOURS. Un hôte suspendu (liste noire) retient le message quel
 * que soit le mode. Un refus n'écarte jamais le destinataire : l'inscription reste active et sera reprise.
 * Toutes les lectures filtrent l'espace (la RLS est contournée sous le propriétaire).
 */
final class GardeLiens
{
    /**
     * @param  array<string, string>  $variables
     *
     * @throws RefusContenu
     */
    public function exiger(string $ws, \stdClass $ins, int $rang, string $brut, string $domaineEnvoi, array $variables): void
    {
        $presents = ControleurLiens::hotesDuMessage($brut);
        $depot = new DepotHotesLiens;
        $etat = $depot->etat($ws, $presents['liens'], $presents['nus']);
        if ($etat['suspendus'] !== []) {
            $motifs = array_map(fn (string $h) => "Hôte suspendu (liste noire) : « {$h} ».", $etat['suspendus']);
            Log::warning('envoi.liens_suspendus', ['workspace_id' => $ws, 'inscription_id' => $ins->id, 'motifs' => $motifs]);
            throw new RefusContenu($motifs, true, $etat['a_verifier']);
        }
        $motifs = $this->motifs($ws, $ins, $rang, $brut, $domaineEnvoi, $variables, $etat['injoignables']);
        if ($motifs === [] && $etat['a_verifier'] === []) {
            return;
        }
        if (! self::bloque()) {
            $depot->enregistrer($ws, $etat['a_verifier']);
            if ($etat['a_verifier'] !== []) {
                Log::warning('envoi.liens_a_verifier', ['workspace_id' => $ws, 'inscription_id' => $ins->id, 'hotes' => $etat['a_verifier']]);
            }

            return;
        }
        if ($motifs !== []) {
            throw new RefusContenu($motifs, false, $etat['a_verifier']);
        }
        Log::warning('envoi.liens_en_attente', ['workspace_id' => $ws, 'inscription_id' => $ins->id, 'hotes' => $etat['a_verifier']]);
        throw new RefusContenu(array_map(fn (string $h) => "Hôte sans contrôle favorable récent : « {$h} ».", $etat['a_verifier']), true, $etat['a_verifier']);
    }

    /** L'envoi réel est seulement LU ici : quand il est actif, « avertir » ne vaut plus. */
    public static function bloque(): bool
    {
        return config('envoi.reel_actif') === true || config('envoi.liens.mode') !== 'avertir';
    }

    /**
     * Motifs de niveaux 1 et 2 (forçages déduits), journalisés avec les avertissements.
     *
     * @param  array<string, string>  $variables
     * @param  list<string>  $injoignables
     * @return list<string>
     */
    private function motifs(string $ws, \stdClass $ins, int $rang, string $brut, string $domaineEnvoi, array $variables, array $injoignables): array
    {
        $controle = new ControleurLiens(self::liste('envoi.liens.hotes_listes'), (string) config('envoi.liens.site_principal'), $injoignables);
        // Premier passage au plus strict : un message sans rien à signaler ne coûte aucune autre lecture.
        $r = $controle->analyser($brut, $domaineEnvoi, TypeCampagne::ProspectionFroid, $rang, $variables);
        if ($r['bloquants'] === [] && $r['forcables'] === [] && $r['avertissements'] === []) {
            return [];
        }
        $type = $this->type($ws, $ins, $domaineEnvoi);
        $r = $controle->analyser($brut, $domaineEnvoi, $type, $rang, $variables);
        $forcables = $r['forcables'];
        if ($forcables !== [] && $this->force($ws, (string) $ins->sequence_id, ControleurLiens::empreinteHotes($r['hotes']))) {
            $forcables = [];
        }
        $motifs = [...$r['bloquants'], ...$forcables];
        if ($motifs !== [] || $r['avertissements'] !== []) {
            Log::warning($motifs !== [] && self::bloque() ? 'envoi.liens_refuses' : 'envoi.liens_signales', [
                'workspace_id' => $ws, 'inscription_id' => $ins->id, 'type' => $type->value, 'motifs' => [...$motifs, ...$r['avertissements']],
            ]);
        }

        return $motifs;
    }

    private function type(string $ws, \stdClass $ins, string $domaineEnvoi): TypeCampagne
    {
        $aRepondu = DB::table('envoi_inscriptions_evenements')->where('workspace_id', $ws)
            ->where('empreinte_adresse', (string) $ins->empreinte_adresse)->where('evenement', 'reponse')->exists();
        // Hors domaine réservé aux clients, la fiche n'est pas lue : le type ne peut pas être « clients ».
        $reserve = in_array($domaineEnvoi, self::liste('envoi.liens.domaines_clients'), true);
        $cycle = $reserve ? DB::table('companies')->where('workspace_id', $ws)->where('id', (int) $ins->entreprise_id)->value('lifecycle_stage') : null;

        // Aucune source de « preuve datée » d'un contenu demandé aujourd'hui : null (donc jamais plus permissif).
        return TypeCampagne::deduire($aRepondu, is_string($cycle) ? $cycle : null, $reserve, null);
    }

    /** @return list<string> */
    private static function liste(string $cle): array
    {
        return array_values(array_map('strval', array_filter((array) config($cle))));
    }

    /** Empreinte du contenu d'une campagne (sa « version » : les gestes de statut ne la changent pas, une réécriture si). */
    public static function empreinteContenu(string $ws, string $campagne): ?string
    {
        $saisie = DB::table('envoi_campagnes')->where('workspace_id', $ws)->where('id', $campagne)->selectRaw('saisie::text AS s')->value('s');

        return is_string($saisie) ? hash('sha256', $saisie) : null;
    }

    /** @return list<string> identifiants immuables des opérateurs plateforme ; vide = personne. */
    public static function operateurs(): array
    {
        return self::liste('envoi.operateurs_plateforme');
    }

    private function force(string $ws, string $sequence, string $empreinteHotes): bool
    {
        $campagne = DB::table('envoi_sequences')->where('workspace_id', $ws)->where('id', $sequence)->value('campagne_id');
        if (! is_string($campagne) || self::operateurs() === []) {
            return false;
        }

        return DB::table('envoi_liens_forcages')->where('workspace_id', $ws)->where('campagne_id', $campagne)
            ->where('empreinte_hotes', $empreinteHotes)->where('empreinte_contenu', self::empreinteContenu($ws, $campagne))
            ->whereIn('force_par', self::operateurs())->exists();
    }
}
