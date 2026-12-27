<?php

namespace App\Crm\NePasDemarcher;

use App\Crm\Joignabilite\RecalculCible;
use App\Envoi\Desinscription\VerrouDuRefus;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * V2-38 / V2-39 — LES ENTREPRISES À NE PAS DÉMARCHER.
 *
 * Liste reçue par le canal signé `/internal/ne-pas-demarcher` : SIREN ou SIRET, date de fin facultative, JAMAIS de motif.
 * S'y ajoute le STOP d'une réponse « étendu à toute l'organisation » (`exclureSansFin`).
 * Ajout seul : une levée ou une prolongation est une nouvelle ligne, la plus récente d'un même (SIREN, SIRET) fait foi PAR ORIGINE
 * (`stop` ou `site`) ; l'entreprise est exclue si l'une des deux l'exclut. Une levée du site ne lève donc jamais un STOP.
 *
 * HYPOTHÈSE (à confirmer) : une fiche du CRM est une entreprise (un SIREN) ; une entrée avec SIRET exclut donc toute la fiche de
 * ce SIREN, par prudence (on ne sait pas de quel établissement vient l'adresse). La date de fin est INCLUSE.
 */
final class NePasDemarcher
{
    private const STOP = 'stop';

    private const SITE = 'site';

    /**
     * Écrit les déclarations reçues, DANS l'espace donné. Une ligne n'est ignorée que si la DERNIÈRE connue pour le même
     * (SIREN, SIRET), venue du site, porte déjà la même `fin_le` (rejeu). Sinon elle s'ajoute, même si une ancienne ligne identique existe :
     * exclure, lever, ré-exclure doit redonner « exclue ». Un verrou par (SIREN, SIRET, origine) évite deux écritures concurrentes.
     *
     * @param  list<array{siren: string, siret: ?string, fin_le: ?string}>  $lignes  déjà validées
     * @return array{recues: int, ajoutees: int}
     */
    public static function recevoir(string $workspaceId, array $lignes): array
    {
        return WorkspaceContext::run($workspaceId, static function () use ($workspaceId, $lignes): array {
            $ajoutees = 0;
            foreach ($lignes as $l) {
                $ajoutees += DB::transaction(static fn (): int => self::ajouterSiChangee($workspaceId, self::SITE, $l));
            }

            // Posée, prolongée ou levée : la liste vaut pour tous les espaces.
            $ajoutees === 0 || RecalculCible::sirens(array_column($lignes, 'siren'));

            return ['recues' => count($lignes), 'ajoutees' => $ajoutees];
        });
    }

    /**
     * STOP étendu à l'organisation : ce SIREN n'est plus à démarcher, sans date de fin. À appeler DANS la transaction du STOP et sous
     * le contexte de l'espace. Rejouable. Chaque espace écrit sa ligne, même si le site exclut déjà l'entreprise. La sélection lit TOUS les
     * espaces : si une levée d'un autre espace (ligne d'avant la colonne `origine`) est plus récente que notre ligne, on en ajoute une.
     */
    public static function exclureSansFin(string $workspaceId, string $siren): void
    {
        $l = ['siren' => $siren, 'siret' => null, 'fin_le' => null];
        if (self::ajouterSiChangee($workspaceId, self::STOP, $l) === 0 && ! self::stopEnVigueur($siren)) {
            DB::insert('INSERT INTO entreprises_ne_pas_demarcher (workspace_id, siren, empreinte, origine) VALUES (?, ?, ?, ?)', [$workspaceId, $siren, self::empreinte($siren, null, null), self::STOP]);
        }
        RecalculCible::sirens([$siren]);
    }

    /** Un STOP sans date de fin vaut-il pour ce SIREN, tous espaces confondus ? Une levée du site ne l'annule pas. */
    public static function stopEnVigueur(string $siren): bool
    {
        return (bool) DB::selectOne('SELECT ne_pas_demarcher_stop_en_vigueur(?) AS oui', [$siren])->oui;
    }

    /**
     * `stopEnVigueur` pour plusieurs SIREN (neuf chiffres) en une requête.
     *
     * @param  list<string>  $sirens
     * @return array<string, true> siren => true
     */
    public static function stopsEnVigueur(array $sirens): array
    {
        $stops = DB::select('SELECT s.siren FROM unnest(?::text[]) AS s(siren) WHERE ne_pas_demarcher_stop_en_vigueur(s.siren)', ['{' . implode(',', $sirens) . '}']);

        return array_fill_keys(array_column($stops, 'siren'), true);
    }

    /** @param  array{siren: string, siret: ?string, fin_le: ?string}  $l */
    private static function ajouterSiChangee(string $workspaceId, string $origine, array $l): int
    {
        VerrouDuRefus::prendre(VerrouDuRefus::siren($l['siren']));
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['ne-pas-demarcher|' . $l['siren'] . '|' . ($l['siret'] ?? '') . '|' . $origine]);

        return DB::affectingStatement(
            "INSERT INTO entreprises_ne_pas_demarcher (workspace_id, siren, siret, fin_le, empreinte, origine)
             SELECT ?, ?, ?, ?::date, ?, ?
              WHERE NOT EXISTS (
                SELECT 1 FROM (
                    SELECT fin_le FROM entreprises_ne_pas_demarcher
                     WHERE workspace_id = ? AND origine = ? AND siren = ? AND COALESCE(siret, '') = COALESCE(?::text, '')
                     ORDER BY recu_le DESC, id DESC LIMIT 1
                ) derniere WHERE derniere.fin_le IS NOT DISTINCT FROM ?::date
              )",
            [$workspaceId, $l['siren'], $l['siret'], $l['fin_le'], self::empreinte($l['siren'], $l['siret'], $l['fin_le']), $origine,
                $workspaceId, $origine, $l['siren'], $l['siret'], $l['fin_le']],
        );
    }

    public static function empreinte(string $siren, ?string $siret, ?string $finLe): string
    {
        return hash('sha256', $siren . '|' . ($siret ?? '') . '|' . ($finLe ?? ''));
    }

    /**
     * Parmi ces SIREN, ceux à ne pas démarcher AUJOURD'HUI, TOUS espaces confondus : la liste vaut pour chaque espace
     * (par la fonction SECURITY DEFINER `ne_pas_demarcher_exclues`, qui ne rend que des SIREN ; la table reste cloisonnée). `$workspaceId` est le contexte de l'appelant,
     * conservé pour la signature : la lecture ne filtre plus dessus. La garde doit fermer, pas ouvrir : l'appelant laisse
     * remonter l'exception.
     *
     * @param  list<string>  $sirens
     * @return array<string, true> siren => true
     */
    public static function exclues(string $workspaceId, array $sirens, ?string $aujourdhui = null): array
    {
        $sirens = array_values(array_unique(array_filter($sirens, static fn (string $s): bool => preg_match('/^[0-9]{9}$/', trim($s)) === 1)));
        if ($sirens === []) {
            return [];
        }
        $jour = $aujourdhui ?? gmdate('Y-m-d');
        $liste = '{' . implode(',', array_map('trim', $sirens)) . '}';
        $sortie = [];
        foreach (DB::select('SELECT ne_pas_demarcher_exclues(?::text[], ?::date) AS siren', [$liste, $jour]) as $r) {
            $sortie[trim((string) $r->siren)] = true;
        }

        return $sortie;
    }
}
