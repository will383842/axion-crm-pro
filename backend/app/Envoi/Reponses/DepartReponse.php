<?php

namespace App\Envoi\Reponses;

use App\Envoi\Imap\InscriptionsDuRetour;
use App\Envoi\Sequence\Sequenceur;
use App\Support\ListeSuppression;
use Illuminate\Support\Facades\DB;

/**
 * Ce qu'une réponse envoyée depuis l'outil lit et écrit aux registres : son fil, son identifiant, son départ. Aucun envoi ici.
 * L'identifiant du message découle de l'injection : une réponse à NOTRE réponse retrouve donc tout le fil, sans rien garder de plus.
 * À appeler sous le contexte d'espace.
 */
final class DepartReponse
{
    /** Messages cités au plus dans « References », et réponses remontées au plus. */
    private const FIL_MAX = 20;

    public static function messageId(string $injection, string $domaine): string
    {
        return '<' . substr(hash('sha256', 'reponse:' . strtolower($injection)), 0, 32) . '@' . strtolower($domaine) . '>';
    }

    /**
     * Nos messages de cette conversation, du premier à celui auquel la personne répond (le dernier). Vide : fil introuvable.
     *
     * @return list<string>
     */
    public static function fil(string $ws, ?string $injection): array
    {
        $fil = [];
        for ($n = 0; $injection !== null && $n < self::FIL_MAX; $n++) {
            $cle = (string) DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('id_injection', $injection)->value('cle_idempotence');
            if (preg_match('/^reponse-(\d+)-/', $cle, $m) !== 1) {
                return array_slice([...self::filDeSequence($ws, $injection, $cle), ...$fil], -self::FIL_MAX);
            }
            $avant = DB::selectOne('SELECT COALESCE(e.id_injection, t.id_injection) AS injection, b.adresse FROM envoi_reponses r JOIN envoi_evenements e ON e.id = r.evenement_id AND e.workspace_id = r.workspace_id
                LEFT JOIN LATERAL (SELECT id_injection FROM envoi_rattachements WHERE workspace_id = r.workspace_id AND evenement_id = e.id ORDER BY id DESC LIMIT 1) t ON true
                JOIN envoi_boites b ON b.workspace_id = r.workspace_id AND (b.adresse = e.boite OR b.id::text = e.boite) WHERE r.workspace_id = ? AND r.id = ? ORDER BY b.cree_le LIMIT 1', [$ws, (int) $m[1]]);
            if ($avant === null) {
                return array_slice($fil, -self::FIL_MAX);
            }
            $fil = [self::messageId($injection, substr((string) strrchr((string) $avant->adresse, '@'), 1)), ...$fil];
            $injection = $avant->injection === null ? null : (string) $avant->injection;
        }

        return array_slice($fil, -self::FIL_MAX);
    }

    /** @return list<string> messages PARTIS de l'inscription, jusqu'à celui de cette injection */
    private static function filDeSequence(string $ws, string $injection, string $cle): array
    {
        $inscription = (new InscriptionsDuRetour)->pour($ws, $injection)[0] ?? null;
        $partis = DB::table('envoi_messages')->where('workspace_id', $ws)->where('inscription_id', $inscription)->where('statut', 'envoye')->orderBy('etape')->get(['etape', 'message_id', 'id_injection', 'id_injection_serveur']);
        $ici = $partis->first(static fn (object $m): bool => in_array($injection, [$m->id_injection, $m->id_injection_serveur], true) || $cle === "seq-{$inscription}-{$m->etape}");

        return $ici === null ? [] : array_values($partis->where('etape', '<=', $ici->etape)->map(static fn (object $m): string => (string) $m->message_id)->all());
    }

    /** Le message, retrouvé par la relève si la personne y répond ou s'il revient en rebond. */
    public static function noterMessage(string $ws, string $messageId, string $injection, string $empreinteAdresse): void
    {
        DB::table('envoi_messages_envoyes')->insertOrIgnore(['workspace_id' => $ws, 'message_id_empreinte' => hash('sha256', 'mid:' . trim($messageId, '<>')),
            'id_injection' => $injection, 'empreinte_destinataire' => $empreinteAdresse]);
    }

    /**
     * Départ `parti`, texte chiffré, ligne du registre : tout ou rien, une seule fois.
     *
     * @param  array{contact_id: ?int, entreprise_id: ?int}  $qui
     * @param  array{0: string, 1: string, 2: string}|null  $contenu  [personne, objet, texte] en clair, chiffrés ici ; null : registre sans texte
     */
    public static function inscrire(string $ws, string $cle, string $partiLe, array $qui, ?array $contenu): void
    {
        DB::transaction(function () use ($ws, $cle, $partiLe, $qui, $contenu): void {
            // Seule la bascule écrit la suite : deux conclusions du même départ n'inscrivent qu'une ligne.
            if (DB::table('envoi_departs')->where('workspace_id', $ws)->where('cle_depart', $cle)->where('issue', 'en_cours')->update(['issue' => 'parti']) === 1) {
                Sequenceur::inscrireDepart($ws, $cle, $partiLe, ['origine' => 'individuel'] + $qui, $contenu);
            }
        });
    }

    /**
     * Après une restauration : rend au registre une réponse partie, pour que sa clé ne reparte jamais.
     *
     * @param  array<string, mixed>  $d  ligne « depart » du journal hors base, écrite par {@see EnvoiReponse}
     * @return string identifiant d'injection du message parti
     */
    public static function rejouer(array $d, string $partiLe): string
    {
        [$ws, $cle, $injection] = [(string) $d['ws'], (string) $d['cle'], (array) $d['injection']];
        DB::table('envoi_injections_locales')->insertOrIgnore($injection);
        self::noterMessage($ws, (string) $d['message_id'], (string) $injection['id_injection'], (string) $d['empreinte']);
        DB::table('envoi_departs')->insertOrIgnore(['issue' => 'en_cours', 'motif_abandon' => null] + (array) $d['depart']);
        self::inscrire($ws, $cle, $partiLe, ['contact_id' => $d['contact_id'], 'entreprise_id' => $d['entreprise_id']], null);

        return (string) $injection['id_injection'];
    }

    /** L'adresse enregistrée est-elle bien celle de qui a écrit (l'événement de la relève) ? */
    public static function memeAdresse(string $adresse, string $empreinteEvenement): bool
    {
        return hash_equals(trim($empreinteEvenement), ListeSuppression::empreinte($adresse));
    }
}
