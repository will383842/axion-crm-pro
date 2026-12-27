<?php

namespace App\Envoi\Temoins;

use App\Envoi\EmpreinteTemoin;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Accès IMAP des témoins (`envoi_temoins_acces`, ajout seul). L'identifiant (adresse + mot de passe) est CHIFFRÉ
 * avec la clé de l'application ; l'hôte vient de la liste fermée {@see HotesTemoins}. Écrit seulement par la commande
 * locale `envoi:temoins-acces`. La dernière ligne d'un témoin fait foi.
 *
 * Lecture humaine ({@see HotesTemoins::lectureHumaine}) : seule l'adresse est chiffrée. Un mot de passe déposé auparavant
 * reste en base (ajout seul) mais n'est jamais repris.
 */
final class DepotAccesTemoins
{
    public function poser(string $ws, string $fournisseur, string $adresse, #[SensitiveParameter] string $motDePasse = ''): void
    {
        $fiche = HotesTemoins::pour($fournisseur);
        $empreinte = EmpreinteTemoin::pourDecision($adresse);
        $humaine = HotesTemoins::lectureHumaine($fournisseur);
        if ($empreinte === null || filter_var($adresse, FILTER_VALIDATE_EMAIL) === false || (! $humaine && $motDePasse === '')) {
            throw new InvalidArgumentException('Accès refusé : adresse ou mot de passe invalide.');
        }
        $contenu = ['adresse' => EmpreinteTemoin::normaliser($adresse)];
        if (! $humaine) {
            $contenu['mot_de_passe'] = $motDePasse;
        }
        $identifiant = Crypt::encryptString(json_encode($contenu, JSON_THROW_ON_ERROR));
        WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins_acces')->insert([
            'workspace_id' => $ws,
            'empreinte_temoin' => $empreinte,
            'fournisseur' => $fournisseur,
            'hote' => $fiche['hote'],
            'identifiant_chiffre' => $identifiant,
        ]));
    }

    /** @return list<AccesTemoin> un par témoin (dernière ligne) ; une ligne illisible fait échouer toute la liste */
    public function lister(string $ws): array
    {
        $r = $this->listerAvecPannes($ws);
        if ($r['illisibles'] > 0) {
            throw new RuntimeException('Accès de témoin illisible.');
        }

        return $r['acces'];
    }

    /**
     * Comme {@see lister}, mais UN essai par ligne : une ligne qu'on ne peut pas déchiffrer (clé changée, base altérée) est
     * comptée, journalisée sans aucun secret (classe d'exception et fournisseur seulement) et n'arrête pas les autres.
     *
     * `$inscritsSeulement` : ne garde, DANS LA REQUÊTE (donc avant tout déchiffrement et toute connexion), que les accès d'un
     * témoin inscrit (même espace, même fournisseur, même empreinte) : l'accès d'une boîte remplacée n'est plus ouvert ni compté.
     *
     * @return array{acces: list<AccesTemoin>, illisibles: int}
     */
    public function listerAvecPannes(string $ws, bool $inscritsSeulement = false): array
    {
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins_acces as a')
            ->where('a.workspace_id', $ws)
            ->when($inscritsSeulement, fn ($q) => $q->whereExists(fn ($t) => $t->selectRaw('1')->from('envoi_temoins as t')
                ->whereColumn('t.workspace_id', 'a.workspace_id')->whereColumn('t.fournisseur', 'a.fournisseur')
                ->whereColumn('t.empreinte', 'a.empreinte_temoin')))
            ->orderByDesc('a.id')->get(['a.*']));
        $vus = [];
        $sortie = [];
        $illisibles = 0;
        foreach ($lignes as $l) {
            if (isset($vus[$l->empreinte_temoin]) || ! HotesTemoins::hoteAutorise((string) $l->hote)) {
                continue; // plus récent déjà pris ; hôte hors liste (base altérée) : ignoré, jamais joint
            }
            $vus[$l->empreinte_temoin] = true;
            try {
                $d = json_decode(Crypt::decryptString((string) $l->identifiant_chiffre), true, 4, JSON_THROW_ON_ERROR);
                $humaine = HotesTemoins::lectureHumaine((string) $l->fournisseur);
                $motDePasse = $humaine ? '' : (string) $d['mot_de_passe']; // un ancien mot de passe Microsoft n'est pas repris
                if (! $humaine && $motDePasse === '') {
                    throw new RuntimeException('Mot de passe absent.');
                }
                $sortie[] = new AccesTemoin($ws, (string) $l->fournisseur, (string) $l->hote, (string) $d['adresse'], $motDePasse, (string) $l->empreinte_temoin, (int) $l->id);
            } catch (Throwable $e) {
                $illisibles++;
                Log::error('[ENVOI] accès de témoin illisible.', ['exception' => $e::class, 'fournisseur' => (string) $l->fournisseur]);
            }
        }

        return ['acces' => array_reverse($sortie), 'illisibles' => $illisibles];
    }
}
