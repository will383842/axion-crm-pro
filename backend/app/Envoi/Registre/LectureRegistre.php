<?php

namespace App\Envoi\Registre;

use App\Envoi\Chiffrement\CleDetruite;
use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Models\User;
use App\Support\MasquageCoordonnees;
use App\Support\WorkspaceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * SEULE porte de déchiffrement du registre (un test d'architecture le prouve). Droits :
 *  - campagne, séquence, individuel, presse : `contacts.view_pii` (objet et texte) ;
 *  - boîte externe : son titulaire (l'auteur du départ) voit tout ; le propriétaire de l'espace (`workspaces.manage`) voit la ligne, jamais l'objet
 *    ni le texte, et rien n'est déchiffré pour lui.
 * Chaque déchiffrement écrit une ligne dans `envoi_lectures_contenu` (sans texte). Un contenu masqué n'est jamais déchiffré.
 * La personne est retrouvée par EmpreinteRegistre (HMAC à clé dédiée par espace), jamais par un sha256 nu de son adresse.
 */
final class LectureRegistre
{
    public const MASQUE = 'contenu masqué';

    public const RESERVE = 'objet réservé au titulaire de la boîte';

    private const LIEN = '~(?:<)?(?:https?://|mailto:)[^\s<>"]*(?:d[ée]sinscription|unsubscribe)[^\s<>"]*(?:>)?~iu';

    private const ANCRE = '~<a\b[^>]*href\s*=\s*["\'][^"\']*(?:d[ée]sinscription|unsubscribe)[^"\']*["\'][^>]*>.*?</a>~isu';

    public function __construct(private readonly CoffreClesPersonnes $coffre) {}

    /** @return array{contenu_id: string, statut: string, message: ?string, objet: ?string, texte: ?string} */
    public function lire(User $user, string $ws, string $contenuId, string $personne, string $motif, bool $objetSeul = false): array
    {
        $ligne = WorkspaceContext::run($ws, fn () => $this->requete($ws)->where('c.id', $contenuId)->first());
        if ($ligne === null) {
            throw new NotFoundHttpException;
        }
        // Le droit se juge sur la ligne trouvée par son identifiant SEUL, AVANT de comparer la personne : sans droit, la réponse (403) ne dépend pas
        // de l'adresse proposée, donc personne ne peut tester des adresses (404 = « pas elle », 403 = « c'est elle »).
        $droit = $this->droit($user, $ligne);
        if ($droit === null) {
            throw new AccessDeniedHttpException;
        }
        if (! hash_equals((string) $ligne->empreinte_destinataire, EmpreinteRegistre::calculer($ws, $personne))) {
            throw new NotFoundHttpException;
        }
        if ($objetSeul && $droit === 'texte') {
            $droit = 'objet';   // l'export ne rend que l'objet : on ne déchiffre ni ne journalise le texte
        }
        $sortie = ['contenu_id' => $contenuId, 'statut' => 'masque', 'message' => self::MASQUE, 'objet' => null, 'texte' => null];
        if ($ligne->masque_le !== null) {
            return $sortie;
        }
        if ($droit === 'ligne') {
            return ['message' => self::RESERVE] + $sortie;
        }
        try {
            $sortie['objet'] = $this->coffre->dechiffrer($ws, $personne, (string) $ligne->objet_chiffre);
            $sortie['texte'] = $droit === 'texte' ? self::nettoyer($this->coffre->dechiffrer($ws, $personne, (string) $ligne->texte_chiffre)) : null;
        } catch (CleDetruite) {
            return ['statut' => 'cle_detruite', 'message' => 'clé détruite', 'objet' => null, 'texte' => null] + $sortie;
        } catch (\RuntimeException) {
            // Clé absente, chiffré illisible ou configuration invalide : une ligne en défaut ne fait pas échouer la lecture ni tout l'export ; rien n'est journalisé.
            return ['statut' => 'illisible', 'message' => 'texte illisible', 'objet' => null, 'texte' => null] + $sortie;
        }
        WorkspaceContext::run($ws, fn () => DB::table('envoi_lectures_contenu')->insert([
            'workspace_id' => $ws, 'user_id' => $user->id, 'contenu_id' => $contenuId,
            'portee' => $droit === 'texte' ? 'objet_texte' : 'objet', 'motif' => trim($motif),
        ]));

        return ['statut' => 'ok', 'message' => null] + $sortie;
    }

    /**
     * Export d'accès : tous les envois d'une personne, avec l'objet quand l'appelant y a droit (chaque objet lu est journalisé).
     *
     * @return list<array<string, mixed>>
     */
    public function exporter(User $user, string $ws, string $personne): array
    {
        $lignes = WorkspaceContext::run($ws, fn () => $this->requete($ws)
            ->where('r.empreinte_destinataire', EmpreinteRegistre::calculer($ws, $personne))->orderBy('r.parti_le')->get());
        $sortie = [];
        foreach ($lignes as $l) {
            $lu = $l->contenu_id === null ? null : (in_array($this->droit($user, $l), [null, 'ligne'], true)
                ? ['statut' => 'sans_droit', 'objet' => null]
                : $this->lire($user, $ws, (string) $l->contenu_id, $personne, 'export d\'accès', true));
            $sortie[] = [
                'id' => $l->id, 'parti_le' => $l->parti_le, 'origine' => $l->origine, 'campagne_id' => $l->campagne_id,
                'sequence_id' => $l->sequence_id, 'etape' => $l->etape,
                'statut' => $lu['statut'] ?? 'sans_contenu', 'objet' => $lu['objet'] ?? null,
            ];
        }

        return $sortie;
    }

    /**
     * Anti-doublon : cette personne a-t-elle déjà reçu CE message (`empreinte_message` du départ) ? Lecture du registre seule :
     * rien n'est déchiffré ni journalisé. Un contenu masqué (`masque_le`) ou à clé détruite compte comme reçu : le masquage
     * cache le texte, jamais le fait de l'envoi.
     *
     * @throws EnvoiRefuse si l'empreinte du message n'est pas 64 caractères hexadécimaux
     */
    public function dejaRecu(string $ws, string $personne, string $empreinteMessage): bool
    {
        // Fermé par défaut : une empreinte vide ou mal formée ne correspondrait à rien et laisserait partir un doublon.
        if (preg_match('/\A[0-9a-f]{64}\z/', $empreinteMessage) !== 1) {
            throw EnvoiRefuse::empreinteInvalide();
        }
        $emp = EmpreinteRegistre::calculer($ws, $personne);

        return WorkspaceContext::run($ws, fn (): bool => $this->requete($ws)
            ->where('r.empreinte_destinataire', $emp)
            ->where('d.empreinte_message', $empreinteMessage)
            ->exists());
    }

    /** Retire les liens de désinscription et l'en-tête List-Unsubscribe. */
    public static function nettoyer(string $texte): string
    {
        $texte = (string) preg_replace(self::ANCRE, '', $texte);   // le lien entier, son texte compris, pas seulement l'adresse
        $texte = (string) preg_replace('~^[ \t]*List-Unsubscribe(?:-Post)?:.*(?:\R|$)~mi', '', $texte);

        return (string) preg_replace(self::LIEN, '', $texte);
    }

    private function droit(User $user, \stdClass $ligne): ?string
    {
        if ($ligne->origine === 'boite_externe') {
            return (string) $ligne->user_id === (string) $user->id ? 'texte' : ($user->can('workspaces.manage') ? 'ligne' : null);
        }

        return $user->can(MasquageCoordonnees::PERMISSION) ? 'texte' : null;
    }

    private function requete(string $ws): Builder
    {
        return DB::table('envoi_registre_envois as r')
            ->join('envoi_departs as d', fn ($j) => $j->on('d.workspace_id', 'r.workspace_id')->on('d.id', 'r.depart_id'))
            ->leftJoin('envoi_contenus_envoyes as c', fn ($j) => $j->on('c.workspace_id', 'r.workspace_id')->on('c.id', 'r.contenu_id'))
            ->where('r.workspace_id', $ws)
            ->select(
                'r.id',
                'r.parti_le',
                'r.origine',
                'r.campagne_id',
                'r.sequence_id',
                'r.etape',
                'r.empreinte_destinataire',
                'd.user_id',
                'c.id as contenu_id',
                'c.objet_chiffre',
                'c.texte_chiffre',
                'c.masque_le',
            );
    }
}
