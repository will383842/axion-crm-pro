<?php

namespace App\Envoi\Liens;

use App\Envoi\Gardes\DomainesReserves;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ENV-L5B — porte des liens, à CHAQUE message, sur le message final. Interrupteur `envoi.liens.mode` : « avertir » journalise
 * seulement ; toute autre valeur bloque, et l'envoi réel actif bloque TOUJOURS. Un hôte suspendu (liste noire) retient le message quel
 * que soit le mode, et un lien de désinscription mort (sonde) aussi : sans lui, le destinataire ne peut plus dire non.
 * Un refus n'écarte jamais le destinataire : l'inscription reste active et sera reprise.
 * Toutes les lectures filtrent l'espace (la RLS est contournée sous le propriétaire).
 */
final class GardeLiens
{
    /**
     * @param  ?string  $espaceDEssai  espace FICTIF de l'essai à blanc, et lui seul : ses hôtes ne passent jamais par la surveillance ni par la sonde, leur
     *                                 état n'y est donc pas lu. Le contenu des liens, lui, reste contrôlé. Porté par cette instance : aucun réglage du
     *                                 processus ne change, un vrai espace n'est jamais dispensé.
     */
    public function __construct(private readonly ?string $espaceDEssai = null) {}

    /**
     * @param  array<string, string>  $variables
     *
     * @throws RefusContenu
     */
    public function exiger(string $ws, \stdClass $ins, int $rang, string $brut, string $domaineEnvoi, array $variables): void
    {
        $presents = ControleurLiens::hotesDuMessage($brut);
        $depot = new DepotHotesLiens;
        $etat = $this->espaceDEssai === $ws ? DepotHotesLiens::ETAT_VIDE : $depot->etat($ws, $presents['liens'], $presents['nus']);
        // Un hôte injoignable reste « vu » : sinon il sort des contrôles après 90 jours et son retour n'est jamais constaté.
        $aSuivre = array_values(array_unique([...$etat['a_verifier'], ...$etat['injoignables']]));
        // Les hôtes muets qui retiennent ce message : tous en « bloquer », le seul lien de désinscription en « avertir ».
        $muets = self::bloque() ? $etat['injoignables'] : array_values(array_intersect($etat['injoignables'], $presents['desinscription']));
        if ($etat['suspendus'] !== []) {
            $motifs = array_map(MotifLien::HoteSuspendu->texte(...), $etat['suspendus']);
            Log::warning('envoi.liens_suspendus', ['workspace_id' => $ws, 'inscription_id' => $ins->id, 'motifs' => $motifs]);
            throw new RefusContenu($motifs, true, $aSuivre, $etat['en_panne'], $etat['sans_passage'], $muets);
        }
        // Décidé ICI, sur l'état de la sonde : `ControleurLiens` exclut le lien de désinscription, il ne peut pas le retenir.
        $morts = array_map(MotifLien::LienInjoignable->texte(...), $etat['injoignables']);
        $contenu = $this->motifs($ws, $ins, $rang, $brut, $domaineEnvoi, $variables);
        if ($contenu === [] && $morts === [] && $etat['a_verifier'] === []) {
            return;
        }
        if ($morts !== []) {
            Log::warning('envoi.liens_injoignables', ['workspace_id' => $ws, 'inscription_id' => $ins->id, 'motifs' => $morts]);
        }
        if (! self::bloque() && $muets !== []) {
            throw new RefusContenu(array_map(MotifLien::LienInjoignable->texte(...), $muets), true, $aSuivre, $etat['en_panne'], $etat['sans_passage'], $muets);
        }
        if (! self::bloque()) {
            $depot->enregistrer($ws, $aSuivre);
            if ($etat['a_verifier'] !== []) {
                Log::warning('envoi.liens_a_verifier', ['workspace_id' => $ws, 'inscription_id' => $ins->id, 'hotes' => $etat['a_verifier']]);
            }

            return;
        }
        if ($contenu !== [] || $morts !== []) {
            // Rien à corriger quand seul l'hôte est muet : on réessaie bientôt.
            throw new RefusContenu([...$contenu, ...$morts], $contenu === [], $aSuivre, $etat['en_panne'], $etat['sans_passage'], $muets);
        }
        Log::warning('envoi.liens_en_attente', ['workspace_id' => $ws, 'inscription_id' => $ins->id, 'hotes' => $etat['a_verifier']]);
        throw new RefusContenu(array_map(MotifLien::ControleEnAttente->texte(...), $etat['a_verifier']), true, $aSuivre, $etat['en_panne'], $etat['sans_passage'], $muets);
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
     * @return list<string>
     */
    private function motifs(string $ws, \stdClass $ins, int $rang, string $brut, string $domaineEnvoi, array $variables): array
    {
        $controle = new ControleurLiens(self::liste('envoi.liens.hotes_listes'), (string) config('envoi.liens.site_principal'));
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
        $reserve = DomainesReserves::contient($domaineEnvoi);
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
