<?php

namespace App\Envoi\Campagnes;

use App\Crm\Emails\AdresseConstruite;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Sites\QuarantaineSite;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Les lignes de l'export des destinataires d'une campagne : la liste du suivi (`DestinatairesCampagne`, personnes effacées jamais rendues),
 * puis le MÊME filtre que les autres exports (`OppositionsExport` : adresse ou organisation opposée = ligne retirée ; adresse d'un site non
 * vérifié ou jamais lue = adresse vide).
 */
final class ExportDestinataires
{
    public const ENTETE = ['Prénom', 'Nom', 'Adresse', 'Organisation', 'Message', 'État', 'Dernier événement', 'Motif'];

    private const ETATS = [
        'a_envoyer' => 'À envoyer', 'envoye' => 'Envoyé', 'remis' => 'Remis', 'rebond_mou' => 'Refus temporaire', 'rebond_dur' => 'Adresse refusée',
        'a_repondu' => 'A répondu', 'desinscrit' => 'Désinscrit', 'plainte' => 'Signalé indésirable', 'exclu' => 'Écarté', 'relances_annulees' => 'Relances annulées',
    ];

    /** @return array{lignes: list<list<mixed>>, exclues: int, retenues: int, tronque: bool} */
    public function lignes(string $ws, string $campagneId, int $plafond, int $taille = 2000): array
    {
        $taille = max(1, min($taille, $plafond));
        $filtre = new OppositionsExport($ws);
        $sortie = [];
        [$lues, $retenues, $page] = [0, 0, 1];
        do {
            $r = (new DestinatairesCampagne)->page($ws, $campagneId, null, null, '', $page, $taille, false);
            $lot = WorkspaceContext::run($ws, fn (): array => $this->fermer($ws, $filtre, array_slice($r['data'], 0, $plafond - $lues)));
            array_push($sortie, ...$lot['lignes']);
            $retenues += $lot['retenues'];
            $lues += min(count($r['data']), $plafond - $lues);
        } while ($page++ < $r['meta']['pages'] && $lues < $plafond);

        return ['lignes' => $sortie, 'exclues' => $filtre->lignesExclues, 'retenues' => $retenues, 'tronque' => $r['meta']['total'] > $plafond];
    }

    /**
     * @param  list<array<string, mixed>>  $data
     * @return array{lignes: list<list<mixed>>, retenues: int}
     */
    private function fermer(string $ws, OppositionsExport $filtre, array $data): array
    {
        $ids = array_values(array_unique(array_filter(array_column($data, 'contact_id'))));
        $fiches = $ids === [] ? collect() : DB::table('contacts as c')
            ->join('companies as e', fn ($j) => $j->on('e.id', '=', 'c.company_id')->on('e.workspace_id', '=', 'c.workspace_id'))
            ->where('c.workspace_id', $ws)->whereIn('c.id', $ids)
            ->select(['c.id', 'c.company_id', 'c.linkedin_url', 'e.siren'])
            ->selectRaw(QuarantaineSite::personneSql('c', 'e') . ' AS site_non_verifie')
            ->selectRaw(AdresseConstruite::jamaisLueSql('c') . ' AS jamais_lue')
            ->get()->keyBy('id');
        // Adresse générale sans personne : l'entreprise de l'inscription porte le SIREN et la quarantaine.
        $sansContact = array_column(array_filter($data, static fn (array $d): bool => $d['contact_id'] === null), 'id');
        $entreprises = $sansContact === [] ? collect() : DB::table('envoi_inscriptions as i')
            ->join('companies as e', fn ($j) => $j->on('e.id', '=', 'i.entreprise_id')->on('e.workspace_id', '=', 'i.workspace_id'))
            ->where('i.workspace_id', $ws)->whereIn('i.id', $sansContact)->where('i.population', 'entreprises')
            ->select(['i.id', 'e.id as company_id', 'e.siren'])
            ->selectRaw(QuarantaineSite::generiqueSql('e') . ' AS site_non_verifie')
            ->get()->keyBy('id');
        $lignes = collect($data)->map(static function (array $d) use ($fiches, $entreprises): object {
            $f = $d['contact_id'] === null ? $entreprises->get($d['id']) : $fiches->get($d['contact_id']);

            return (object) ($d + ['email' => $d['adresse'], 'siren' => $f->siren ?? null, 'fiche_id' => $f->company_id ?? null,
                'linkedin_url' => $f->linkedin_url ?? null, 'fermee' => (bool) ($f->site_non_verifie ?? false) || (bool) ($f->jamais_lue ?? false)]);
        });
        // Elle a refusé : elle ne sort pas, même si sa fiche porte aujourd'hui une autre adresse. On juge donc aussi l'adresse de l'inscription.
        $inscrites = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->whereIn('id', array_column($data, 'id'))->pluck('empreinte_adresse', 'id')
            ->map(static fn (mixed $e): array => ['email' => null, 'siren' => null, 'empreinte' => trim((string) $e)])->all();
        $statuts = $filtre->lire(static fn (): array => (new StatutOpposition)->pourLignes($ws, $inscrites));
        $gardees = $lignes->reject(static fn (object $l): bool => in_array($l->etat, ['desinscrit', 'plainte'], true) || ($statuts[$l->id]['opposee'] ?? true))->values();
        $filtre->lignesExclues += $lignes->count() - $gardees->count();
        $sortie = [];
        $retenues = 0;
        foreach ($filtre->fermerLignes($gardees) as $l) {
            $retenues += $l->fermee && $l->email !== '' ? 1 : 0;
            $sortie[] = [$l->prenom, $l->nom, $l->fermee ? '' : $l->email, $l->organisation, $l->etape === 0 ? '' : $l->etape,
                self::ETATS[$l->etat] ?? '', $l->dernier_evenement_le, $l->motif];
        }

        return ['lignes' => $sortie, 'retenues' => $retenues];
    }
}
