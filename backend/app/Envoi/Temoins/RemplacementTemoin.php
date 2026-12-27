<?php

namespace App\Envoi\Temoins;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\JourEnvoi;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Remplace le témoin perdu d'UN fournisseur, en une transaction. Aucune ligne n'est effacée : la ligne du témoin inscrit
 * change d'empreinte, les accès et les constats de l'ancienne boîte restent.
 *
 * Une journée (`envoi_temoins_journees`) n'est rattachée qu'à un jour et un fournisseur, jamais à une boîte. Pour que les
 * constats de l'ancienne ne servent pas à la nouvelle, chaque jour récent dont la dernière ligne, tous auteurs confondus,
 * est « inbox » reçoit une ligne « absent » (la dernière ligne fait foi) ; les autres sont déjà fermés et gardent leur
 * constat. Cela ne fait que fermer : la nouvelle boîte doit gagner ses propres constats.
 */
final class RemplacementTemoin
{
    public const AUTEUR_NEUTRALISATION = 'remplacement_temoin';

    /** Un autre geste tient le verrou (relève en cours) : on renonce vite, rien n'est changé. */
    private const VERROU_MAX_SECONDES = 5;

    /** Aussi loin que le feu vert relit les journées. */
    private const JOURS_RELUS = 4;

    public function __construct(private readonly DepotSocle $depot) {}

    /** @throws InvalidArgumentException refus : rien n'est changé (message sans adresse) */
    public function remplacer(string $ws, string $fournisseur, string $adresse, string $auteur): void
    {
        $nouvelle = EmpreinteTemoin::pourDecision($adresse)
            ?? throw new InvalidArgumentException('Adresse refusée : seules les adresses ASCII sont acceptées.');

        $sansAlias = EmpreinteTemoin::desBoitesSansAlias($adresse);

        DB::transaction(function () use ($ws, $fournisseur, $adresse, $nouvelle, $sansAlias, $auteur): void {
            DB::statement("SET LOCAL lock_timeout = '" . self::VERROU_MAX_SECONDES . "s'");
            // Mêmes verrous, même ordre que la relève : témoins de l'espace, puis décisions (`envoi:temoins-off`, essai en cours).
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['envoi_temoins:' . $ws]);
            DecisionFeuVert::verrouiller($ws);
            $this->exigerAdresseLibre($ws, $adresse);

            WorkspaceContext::run($ws, function () use ($ws, $fournisseur, $nouvelle, $sansAlias, $auteur): void {
                $temoins = DB::table('envoi_temoins')->where('workspace_id', $ws);
                $ancien = (clone $temoins)->where('fournisseur', $fournisseur)->first(['id', 'empreinte'])
                    ?? throw new InvalidArgumentException('Aucun témoin à remplacer chez ce fournisseur : envoi:temoin-ajouter.');
                if ((clone $temoins)->where('empreinte', $nouvelle)->exists()) {
                    throw new InvalidArgumentException('Cette adresse est déjà témoin dans cet espace.');
                }
                if ((clone $temoins)->whereIn('empreinte', $sansAlias)->exists()) {
                    throw new InvalidArgumentException('Adresse refusée : alias d’un témoin déjà inscrit (même boîte).');
                }
                DB::table('envoi_temoins')->where('workspace_id', $ws)->where('id', $ancien->id)
                    ->update(['empreinte' => $nouvelle, 'libelle' => '', 'cree_le' => now()]); // l'ancien libellé décrit l'ancienne boîte
                $jours = $this->neutraliserConstats($ws, $fournisseur);
                $this->depot->journaliser($ws, 'temoin_remplace', $auteur, [
                    'fournisseur' => $fournisseur,
                    'empreinte_avant' => substr((string) $ancien->empreinte, 0, 12),
                    'empreinte_apres' => substr($nouvelle, 0, 12),
                    'jours_neutralises' => $jours,
                ]);
            });
        });
    }

    /** Tous les espaces, corbeille comprise, chacun sous son contexte : les contrôles du dernier contrôle d'un essai. */
    private function exigerAdresseLibre(string $ws, string $adresse): void
    {
        $espaces = WorkspaceContext::runWithoutScope('remplacement d’un témoin : liste des espaces à interroger', fn (): array => DB::table('workspaces')->orderByRaw('deleted_at IS NOT NULL')->orderBy('id')->pluck('id')->map(strval(...))->all());
        foreach (array_unique([$ws, ...$espaces]) as $espace) {
            WorkspaceContext::run($espace, function () use ($espace, $adresse): void {
                if ($this->depot->adresseOpposee($espace, $adresse) || EnvoiAutorise::adresseOpposee($espace, $adresse)) {
                    throw new InvalidArgumentException('Adresse refusée : opposition.');
                }
                if (PorteTemoins::connueDuCrm($espace, $adresse)) {
                    throw new InvalidArgumentException('L’adresse est aussi celle d’une fiche du CRM.');
                }
            });
        }
    }

    /** @return list<string> jours neutralisés */
    private function neutraliserConstats(string $ws, string $fournisseur): array
    {
        $jours = DB::table('envoi_temoins_journees')->where('workspace_id', $ws)->where('fournisseur', $fournisseur)
            ->where('jour', '>=', JourEnvoi::de()->modify('-' . self::JOURS_RELUS . ' days')->format('Y-m-d'))
            ->orderBy('jour')->orderBy('id')->get(['jour', 'reception'])
            ->keyBy('jour')->where('reception', 'inbox')->keys()->map(strval(...))->all(); // ordre croissant d'id : la dernière écrase
        foreach ($jours as $jour) {
            DB::table('envoi_temoins_journees')->insert([
                'workspace_id' => $ws,
                'jour' => $jour,
                'fournisseur' => $fournisseur,
                'reception' => 'absent',
                'auth_alignee' => false,
                'bouton_vu' => false,
                'post_effectif' => false,
                'auteur' => self::AUTEUR_NEUTRALISATION,
            ]);
        }

        return array_values($jours);
    }
}
