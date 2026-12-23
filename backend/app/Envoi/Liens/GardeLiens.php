<?php

namespace App\Envoi\Liens;

use App\Envoi\Message\MessageRefuse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ENV-L5B — porte des liens, à CHAQUE message, sur le message final. Interrupteur `envoi.liens.mode` : « avertir » journalise
 * seulement ; toute autre valeur bloque. Un refus n'écarte jamais le destinataire : l'inscription reste active et sera reprise.
 * Toutes les lectures filtrent l'espace (la RLS est contournée sous le propriétaire).
 */
final class GardeLiens
{
    /**
     * @param  array<string, string>  $variables
     *
     * @throws MessageRefuse
     */
    public function exiger(string $ws, \stdClass $ins, int $rang, string $brut, string $domaineEnvoi, array $variables): void
    {
        $controle = new ControleurLiens(self::liste('envoi.liens.hotes_listes'), (string) config('envoi.liens.site_principal'));
        // Premier passage au plus strict : un message sans rien à signaler ne coûte aucune lecture.
        $r = $controle->analyser($brut, $domaineEnvoi, TypeCampagne::ProspectionFroid, $rang, $variables);
        if ($r['bloquants'] === [] && $r['forcables'] === [] && $r['avertissements'] === []) {
            return;
        }
        $type = $this->type($ws, $ins, $domaineEnvoi);
        $r = $controle->analyser($brut, $domaineEnvoi, $type, $rang, $variables);
        $forcables = $r['forcables'];
        if ($forcables !== [] && $this->force($ws, (string) $ins->sequence_id, ControleurLiens::empreinteHotes($r['hotes']))) {
            $forcables = [];
        }
        $motifs = [...$r['bloquants'], ...$forcables];
        if ($motifs === [] && $r['avertissements'] === []) {
            return;
        }
        $bloque = $motifs !== [] && config('envoi.liens.mode') !== 'avertir';
        Log::warning($bloque ? 'envoi.liens_refuses' : 'envoi.liens_signales', [
            'workspace_id' => $ws, 'inscription_id' => $ins->id, 'type' => $type->value, 'motifs' => [...$motifs, ...$r['avertissements']],
        ]);
        if ($bloque) {
            throw new MessageRefuse($motifs);
        }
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
