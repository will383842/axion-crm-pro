<?php

namespace App\Envoi\Reponses;

use App\Crm\Opposition\StatutOpposition;
use App\Crm\Personnes\NatureEmail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Envois proposés pour rattacher une réponse venue d'une adresse inconnue : les derniers messages partis, dans cet espace, vers le
 * même domaine d'adresse. LECTURE SEULE. Jamais une personne opposée ; aucune coordonnée dans les libellés (seul le domaine est dit,
 * comme le masquage le laisse voir). Une messagerie grand public ne rapproche personne : rien n'est proposé.
 */
final class SuggestionsRattachement
{
    public const MAXIMUM = 5;

    /** Personnes récentes examinées avant d'écarter les opposées. */
    private const CANDIDATS = 50;

    /** @return list<array{type: string, reference: string, libelle: string, raison: string}> */
    public function pour(string $ws, string $expediteur): array
    {
        $domaine = mb_strtolower(trim((string) mb_strrchr($expediteur, '@'), "@. \t\r\n>"));
        if ($domaine === '' || NatureEmail::estGrandPublic($domaine)) {
            return [];
        }
        try {
            return DB::transaction(fn (): array => $this->lire($ws, $domaine));
        } catch (\Throwable $e) {
            report($e); // opposition illisible : on ne propose personne, et la réponse reste lisible

            return [];
        }
    }

    /** @return list<array{type: string, reference: string, libelle: string, raison: string}> */
    private function lire(string $ws, string $domaine): array
    {
        // Le dernier envoi de chaque fiche. L'identifiant d'injection doit être au registre : c'est ce que le rattachement accepte.
        $lignes = DB::select(
            <<<'SQL'
                SELECT * FROM (
                    SELECT DISTINCT ON (i.contact_id, CASE WHEN i.contact_id IS NULL THEN o.id END) m.id_injection, m.cree_le, trim(i.empreinte_adresse) AS empreinte, i.repli_generique,
                           c.first_name, c.last_name, c.email::text AS email, c.linkedin_url, o.denomination, o.siren, a.siren AS siren_actuel
                    FROM envoi_messages m
                    JOIN envoi_inscriptions i ON i.workspace_id = m.workspace_id AND i.id = m.inscription_id
                    LEFT JOIN contacts c ON c.workspace_id = i.workspace_id AND c.id = i.contact_id AND c.deleted_at IS NULL
                    JOIN companies o ON o.workspace_id = i.workspace_id AND o.id = i.entreprise_id AND o.deleted_at IS NULL
                    LEFT JOIN companies a ON a.workspace_id = c.workspace_id AND a.id = c.company_id
                    WHERE m.workspace_id = ? AND m.statut = 'envoye' AND (c.id IS NOT NULL OR (i.repli_generique AND i.contact_id IS NULL))
                      AND split_part(lower(CASE WHEN i.repli_generique THEN o.email_generic::text ELSE c.email::text END), '@', 2) = ?
                      AND (EXISTS (SELECT 1 FROM envoi_injections_locales l WHERE l.workspace_id = m.workspace_id AND l.id_injection::text = m.id_injection)
                           OR EXISTS (SELECT 1 FROM envoi_injections_smtp s WHERE s.workspace_id = m.workspace_id AND s.id_injection::text = m.id_injection))
                    ORDER BY i.contact_id, CASE WHEN i.contact_id IS NULL THEN o.id END, m.cree_le DESC
                ) d ORDER BY cree_le DESC LIMIT ?
                SQL,
            [$ws, $domaine, self::CANDIDATS],
        );
        if ($lignes === []) {
            return [];
        }

        // La fiche (son adresse, l'organisation écrite et l'actuelle) ET l'adresse réellement servie : une seule opposée écarte la personne.
        $jugees = [];
        foreach ($lignes as $n => $l) {
            $jugees["f{$n}"] = ['email' => $l->email, 'siren' => $l->siren]; // sans personne : l'organisation seule, l'adresse est jugée par son empreinte
            $jugees["a{$n}"] = ['email' => null, 'siren' => $l->siren_actuel];
            $jugees["e{$n}"] = ['email' => null, 'siren' => null, 'empreinte' => (string) $l->empreinte];
        }
        $statut = app(StatutOpposition::class);
        $oppositions = $statut->pourLignes($ws, $jugees, sansRebondsDurs: true);
        $refuses = $statut->liensRefuses($ws, array_column($lignes, 'linkedin_url'));

        $propositions = [];
        foreach ($lignes as $n => $l) {
            if ($oppositions["f{$n}"]['opposee'] || $oppositions["a{$n}"]['opposee'] || $oppositions["e{$n}"]['opposee'] || isset($refuses[$n])) {
                continue;
            }
            $nom = $l->repli_generique ? '' : trim($l->first_name . ' ' . $l->last_name);
            $propositions[] = [
                'type' => 'contact',
                'reference' => (string) $l->id_injection,
                'libelle' => implode(', ', array_filter([$nom === '' ? 'Adresse générale' : $nom, (string) $l->denomination])),
                'raison' => 'Message envoyé le ' . Carbon::parse($l->cree_le)->setTimezone('Europe/Paris')->format('d/m/Y') . " à une adresse en @{$domaine}",
            ];
            if (count($propositions) === self::MAXIMUM) {
                break;
            }
        }

        return $propositions;
    }
}
