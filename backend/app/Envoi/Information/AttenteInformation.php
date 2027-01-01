<?php

namespace App\Envoi\Information;

use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Sequence\FenetreHoraire;
use DateTimeImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Une personne inscrite à une campagne et qui doit d'abord être informée. Une adresse n'a qu'UNE inscription active : le temps du message
 * d'information, celle de la campagne est mise de côté (`arretee`, motif `attente_information`), puis elle revient d'elle-même à son étape.
 * Rien n'est ouvert : la porte rejuge tout au départ (oppositions, 15 jours, plafonds). Rien n'est effacé.
 */
final class AttenteInformation
{
    public const MOTIF = 'attente_information';

    private const LIMITE = 500;

    /** Campagnes où l'inscription peut encore partir. */
    private const VIVANTES = "('programmee', 'en_cours', 'en_pause')";

    /**
     * À appeler DANS la transaction qui inscrit le message d'information. Seulement un premier message de campagne jamais parti ni réservé, vers
     * ce contact à cette adresse.
     */
    public static function mettreDeCote(string $ws, int $contact, string $empreinte, DateTimeImmutable $maintenant): bool
    {
        $id = DB::selectOne(
            'SELECT i.id FROM envoi_inscriptions i JOIN envoi_sequences s ON s.workspace_id = i.workspace_id AND s.id = i.sequence_id
               JOIN envoi_campagnes c ON c.workspace_id = s.workspace_id AND c.id = s.campagne_id AND c.statut IN ' . self::VIVANTES . "
              WHERE i.workspace_id = ? AND i.contact_id = ? AND i.empreinte_adresse = ? AND i.statut = 'active' AND i.etape_courante = 1 AND i.population = 'entreprises' FOR UPDATE OF i",
            [$ws, $contact, $empreinte],
        )?->id;
        // Relu une fois la ligne tenue : le séquenceur a pu réserver le message pendant l'attente du verrou.
        if ($id === null || DB::table('envoi_messages')->where('workspace_id', $ws)->where('inscription_id', $id)->where('statut', '<>', 'reporte')->exists()) {
            return false;
        }

        return DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $id)->where('statut', 'active')
            ->update(['statut' => 'arretee', 'motif_arret' => self::MOTIF, 'arretee_le' => $maintenant->format('c')]) === 1;
    }

    /**
     * Les inscriptions mises de côté reviennent dès que l'adresse est libre, quelle que soit l'issue du message d'information. Message parti :
     * elles se représentent après les 15 jours. Campagne arrêtée ou terminée : elles restent fermées.
     */
    public static function reprendre(string $ws, DateTimeImmutable $maintenant): int
    {
        $lignes = DB::select(
            "SELECT i.id, i.version_figee->'fenetre' AS fenetre,
                    EXISTS (SELECT 1 FROM envoi_inscriptions f JOIN envoi_messages m ON m.workspace_id = f.workspace_id AND m.inscription_id = f.id AND m.statut = 'envoye'
                             WHERE f.workspace_id = i.workspace_id AND f.sequence_id = ?::uuid AND f.empreinte_adresse = i.empreinte_adresse) AS informee
               FROM envoi_inscriptions i JOIN envoi_sequences s ON s.workspace_id = i.workspace_id AND s.id = i.sequence_id
               JOIN envoi_campagnes c ON c.workspace_id = s.workspace_id AND c.id = s.campagne_id AND c.statut IN " . self::VIVANTES . "
              WHERE i.workspace_id = ? AND i.statut = 'arretee' AND i.motif_arret = ?
                AND NOT EXISTS (SELECT 1 FROM envoi_inscriptions a WHERE a.workspace_id = i.workspace_id AND a.empreinte_adresse = i.empreinte_adresse AND a.statut = 'active')
              ORDER BY i.arretee_le, i.id LIMIT " . self::LIMITE,
            [MessageInformation::sequence($ws), $ws, self::MOTIF],
        );
        $n = 0;
        foreach ($lignes as $l) {
            $f = json_decode((string) $l->fenetre, true);
            $fenetre = new FenetreHoraire((int) ($f['debut'] ?? 9), (int) ($f['fin'] ?? 17));
            $quand = $l->informee ? $fenetre->prochain($maintenant->modify('+' . (EnvoiAutorise::ART14_DELAI_JOURS + 1) . ' days')) : $fenetre->echeance($maintenant, 1);
            try {
                $n += DB::transaction(static fn (): int => DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $l->id)->where('statut', 'arretee')->where('motif_arret', self::MOTIF)
                    ->update(['statut' => 'active', 'motif_arret' => null, 'arretee_le' => null, 'prochaine_echeance' => $quand->format('c')]));
            } catch (UniqueConstraintViolationException) {
                continue; // l'adresse vient d'être inscrite ailleurs : au prochain passage
            }
        }

        return $n;
    }
}
