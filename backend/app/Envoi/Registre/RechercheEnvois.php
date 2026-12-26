<?php

namespace App\Envoi\Registre;

use App\Envoi\EmpreinteTemoin;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * « Chercher un envoi » (recette U3) : les DÉPARTS (registre, départs sans issue connue, essais aux témoins) ET les RETOURS d'une adresse exacte.
 * Lecture seule, par empreintes ; aucun texte n'est déchiffré. Une lecture en échec est NOMMÉE dans `echecs`, jamais rendue comme « rien ».
 */
final class RechercheEnvois
{
    private const LIMITE = 50;

    /** Profondeur de recherche des essais aux témoins : leur clé porte le jour (voir `EssaiTemoins`), aucune table n'a d'index par destinataire. */
    private const JOURS_ESSAIS = 730;

    /** @return array{data: list<array<string, mixed>>, echecs?: list<string>} `echecs` absent : toutes les lectures ont réussi */
    public function chercher(string $ws, string $adresse): array
    {
        $lignes = [];
        $echecs = [];
        // Chaque lecture est à part : une clé absente pour les essais ne cache pas les vrais départs.
        foreach ([
            ['departs', fn (): array => $this->departs($ws, $adresse)], ['departs', fn (): array => $this->essais($ws, $adresse)],
            ['retours', fn (): array => $this->retours($ws, $adresse)], ['retours', fn (): array => $this->rebondsDuServeur($ws, $adresse)],
        ] as [$nom, $lire]) {
            try {
                array_push($lignes, ...$this->proteger($ws, $lire));
            } catch (Throwable $e) { // classe seulement : une erreur de la base cite ses valeurs liées
                Log::error('envoi.recherche_lecture_impossible', ['workspace_id' => $ws, 'lecture' => $nom, 'erreur' => $e::class]);
                $echecs[] = $nom;
            }
        }
        usort($lignes, static fn (array $a, array $b): int => $b['recu_le'] <=> $a['recu_le']);

        return ['data' => $lignes] + ($echecs === [] ? [] : ['echecs' => array_values(array_unique($echecs))]);
    }

    /**
     * Point de sauvegarde : l'échec d'une lecture n'empêche pas l'autre.
     *
     * @param  Closure(): list<array<string, mixed>>  $lire
     * @return list<array<string, mixed>>
     */
    private function proteger(string $ws, Closure $lire): array
    {
        return WorkspaceContext::run($ws, static fn (): array => DB::transaction($lire));
    }

    /** @return list<array<string, mixed>> */
    private function departs(string $ws, string $adresse): array
    {
        return array_values(array_map(static fn (\stdClass $l): array => array_filter([
            'recu_le' => self::iso((string) $l->le), 'classe' => $l->issue === 'parti' ? 'depart' : 'depart_incertain', 'boite' => (string) $l->boite,
            'campagne' => $l->campagne, 'etape' => $l->etape === null ? null : (int) $l->etape,
        ], static fn ($v): bool => $v !== null), DB::select(
            "SELECT COALESCE(r.parti_le, d.cree_le) AS le, d.issue, COALESCE(r.etape, d.etape) AS etape, b.adresse AS boite, c.nom AS campagne
             FROM envoi_departs d
                LEFT JOIN envoi_registre_envois r ON r.workspace_id = d.workspace_id AND r.depart_id = d.id
                LEFT JOIN envoi_inscriptions i ON i.workspace_id = d.workspace_id AND i.id = r.inscription_id
                LEFT JOIN envoi_boites b ON b.workspace_id = d.workspace_id AND b.id = i.boite_id
                LEFT JOIN envoi_campagnes c ON c.workspace_id = d.workspace_id AND c.id = r.campagne_id
             WHERE d.workspace_id = ? AND d.empreinte_destinataire = ? AND d.issue <> 'abandonne'
             ORDER BY 1 DESC LIMIT " . self::LIMITE,
            [$ws, EmpreinteRegistre::calculer($ws, $adresse)],
        )));
    }

    /**
     * Essais aux témoins : ils ne passent pas par le registre. Leur trace est l'injection `temoin-<jour>-<empreinte>` ET le message noté parti.
     *
     * @return list<array<string, mixed>>
     */
    private function essais(string $ws, string $adresse): array
    {
        $temoin = EmpreinteTemoin::pourDecision($adresse);
        if ($temoin === null) {
            return [];
        }

        return array_values(array_map(static fn (\stdClass $l): array => ['recu_le' => self::iso((string) $l->le), 'classe' => 'essai_temoin', 'boite' => ''], DB::select(
            "SELECT m.cree_le AS le FROM envoi_injections_locales l JOIN envoi_messages_envoyes m ON m.workspace_id = l.workspace_id AND m.id_injection = l.id_injection
             WHERE l.workspace_id = ? AND l.cle_idempotence IN (SELECT 'temoin-' || to_char(?::date - j, 'YYYY-MM-DD') || '-' || ? FROM generate_series(0, ?::int) j)
             ORDER BY 1 DESC LIMIT " . self::LIMITE,
            [$ws, now('Europe/Paris')->format('Y-m-d'), substr($temoin, 0, 32), self::JOURS_ESSAIS],
        )));
    }

    /** @return list<array<string, mixed>> */
    private function retours(string $ws, string $adresse): array
    {
        return array_values(array_map(static fn (\stdClass $l): array => ['recu_le' => self::iso((string) $l->recu_le), 'classe' => (string) $l->classe, 'boite' => (string) $l->boite], DB::select(
            'SELECT e.recu_le, e.classe, COALESCE(b.adresse, e.boite) AS boite FROM envoi_evenements e
                LEFT JOIN envoi_boites b ON b.workspace_id = e.workspace_id AND b.id::text = e.boite
             WHERE e.workspace_id = ? AND e.empreinte_destinataire = ? ORDER BY e.recu_le DESC LIMIT ' . self::LIMITE,
            [$ws, ListeSuppression::empreinte($adresse)],
        )));
    }

    /**
     * Refus rendus par la passerelle (`TirageEvenements`), sauf ceux que la relève a déjà rangés pour le même message.
     *
     * @return list<array<string, mixed>>
     */
    private function rebondsDuServeur(string $ws, string $adresse): array
    {
        return array_values(array_map(static fn (\stdClass $l): array => ['recu_le' => self::iso((string) $l->recu_le), 'classe' => (string) $l->type, 'boite' => (string) $l->boite], DB::select(
            "SELECT v.recu_le, v.type, (SELECT b.adresse FROM envoi_messages m JOIN envoi_inscriptions i ON i.workspace_id = m.workspace_id AND i.id = m.inscription_id
                    JOIN envoi_boites b ON b.workspace_id = i.workspace_id AND b.id = i.boite_id WHERE m.workspace_id = v.workspace_id AND m.id_injection = v.id_injection LIMIT 1) AS boite
             FROM envoi_evenements_serveur v
             WHERE v.workspace_id = ? AND v.type IN ('rebond_dur', 'rebond_mou') AND v.empreinte_destinataire = ?
                AND NOT EXISTS (SELECT 1 FROM envoi_evenements e WHERE e.workspace_id = v.workspace_id AND e.statut = 'rattache' AND e.classe = v.type AND e.id_injection::text = v.id_injection)
             ORDER BY v.recu_le DESC LIMIT " . self::LIMITE,
            [$ws, EmpreinteRegistre::calculer($ws, $adresse)],
        )));
    }

    private static function iso(string $t): string
    {
        return (new DateTimeImmutable($t))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
