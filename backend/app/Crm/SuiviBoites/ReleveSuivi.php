<?php

namespace App\Crm\SuiviBoites;

use App\Events\NotificationCreated;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lit la suite du dossier « Envoyés » d'UNE boîte reliée. Une boîte n'est lue que par un ouvrier à la fois ; à défaut, la clé externe du registre
 * empêche tout doublon. Le curseur n'avance qu'une fois la page écrite : après une coupure, la page est relue sans rien doubler.
 * Un seul essai par appel. Aucun journal ne porte d'adresse, d'objet ni de message d'erreur d'origine.
 */
final class ReleveSuivi
{
    public const PAGE = 50;

    /** Au plus 1 000 messages par passage ; le curseur garde la suite pour le suivant. */
    public const PAGES_MAX = 20;

    public const TYPE_AVIS = 'crm.boite_reliee';

    /** @param  ?Closure  $protocole  faux protocole IMAP (tests) */
    public function __construct(private readonly DepotSuiviBoites $depot, private readonly ConsignerEnvoiExterne $consigner, private readonly ?Closure $protocole = null) {}

    /** @return 'fermee'|'occupee'|'lue'|'debranchee'|'en_panne'|'mot_de_passe_refuse' */
    public function relever(string $ws, string $userId, string $boiteId): string
    {
        if (! SuiviBoites::ouvert()) {
            return 'fermee';
        }

        return WorkspaceContext::run($ws, function () use ($ws, $userId, $boiteId): string {
            $verrou = 'suivi_boites:releve:' . $ws . ':' . $boiteId;
            if (! (bool) DB::scalar('SELECT pg_try_advisory_lock(hashtextextended(?, 0))', [$verrou])) {
                return 'occupee';
            }
            try {
                $acces = $this->depot->ouvrir($ws, $userId, $boiteId);

                return $acces === null ? 'fermee' : $this->lire($acces);
            } finally {
                DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$verrou]);
            }
        });
    }

    /** @return 'lue'|'debranchee'|'en_panne'|'mot_de_passe_refuse' */
    private function lire(AccesSuivi $a): string
    {
        $lecteur = new LecteurEnvoyes($a, $this->protocole);
        try {
            ['dossier' => $dossier, 'uid_validity' => $validite] = $lecteur->ouvrir();
            $uid = $this->depot->curseur($a, $dossier, $validite);
            for ($page = 1; $page <= self::PAGES_MAX; $page++) {
                $lot = $lecteur->lire($uid, $a->lireDepuis, self::PAGE);
                foreach ($lot['messages'] as $m) {
                    if (! $this->consigner->concerne($a->ws, $m->destinataires)) {
                        continue; // aucun contact du CRM : le texte n'est même pas demandé
                    }
                    if (! $this->consigner->consigner($a, $m, $a->avecTexte ? $lecteur->texte($m) : '')) {
                        return 'debranchee';
                    }
                }
                $this->depot->avancer($a, $dossier, $validite, $uid = $lot['dernier_uid']);
                if (! $lot['suite']) {
                    break;
                }
            }
            $this->depot->noter($a, 'branchee');

            return 'lue';
        } catch (MotDePasseRefuse) {
            return $this->arreter($a, 'mot_de_passe_refuse');
        } catch (PanneBoite) {
            return $this->arreter($a, 'en_panne');
        } finally {
            $lecteur->fermer();
        }
    }

    /**
     * @param  'en_panne'|'mot_de_passe_refuse'  $etat
     * @return 'en_panne'|'mot_de_passe_refuse'
     */
    private function arreter(AccesSuivi $a, string $etat): string
    {
        if ($this->depot->noter($a, $etat)) {
            $this->prevenir($a, $etat);
        }

        return $etat;
    }

    /** La cloche du SEUL propriétaire de la boîte ; une panne d'écriture ne change pas l'état noté. */
    private function prevenir(AccesSuivi $a, string $etat): void
    {
        $titre = 'Votre boîte e-mail reliée ne répond plus';
        $corps = $etat === 'mot_de_passe_refuse'
            ? 'Le mot de passe de votre boîte a été refusé. Nous n’essaierons plus tant que vous ne l’aurez pas saisi de nouveau.'
            : 'Nous n’arrivons pas à lire votre boîte. Ouvrez « Mon compte et sécurité » pour réessayer.';
        try {
            $id = DB::transaction(fn (): string => (string) DB::table('notifications')->insertGetId(['workspace_id' => $a->ws, 'user_id' => $a->userId, 'type' => self::TYPE_AVIS, 'title' => $titre,
                'body' => $corps, 'action_url' => '/compte', 'produit' => 'crm', 'gravite' => 'attention', 'created_at' => now()]));
            event(new NotificationCreated($a->ws, $id, self::TYPE_AVIS, $titre, $corps, 'warning', '/compte', $a->userId));
        } catch (\Throwable $e) {
            Log::error('suivi_boites : avis au propriétaire en échec.', ['boite_id' => $a->boiteId, 'exception' => $e::class]);
        }
    }
}
