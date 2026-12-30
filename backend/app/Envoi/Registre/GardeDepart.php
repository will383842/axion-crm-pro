<?php

namespace App\Envoi\Registre;

use App\Crm\Sollicitations\DerniereSollicitation;
use App\Envoi\Campagnes\ReglesSollicitation;
use App\Envoi\Exceptions\EnvoiRefuse;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Garde de départ : AVANT tout départ d'e-mail, interroge le registre anti-doublon (LectureRegistre, masquage compris)
 * et refuse un message que la personne a déjà reçu. Lecture seule : aucune écriture, aucun envoi, et rien ici ne touche
 * à `ENVOI_REEL_ACTIF`. Le refus est définitif (jamais un report).
 */
final class GardeDepart
{
    /** Un autre premier message vers la même entreprise ou la même personne est en route : ni refus ni départ, on attend son issue. */
    public const EN_ROUTE = 'en_route';

    public function __construct(private readonly LectureRegistre $registre, private readonly ReglesSollicitation $regles, private readonly DerniereSollicitation $lecteur) {}

    /**
     * Premier message d'une CAMPAGNE seulement (jamais une relance) : la famille et le délai sont relus au moment de partir, car une autre campagne a
     * pu écrire depuis la préparation, ou deux fiches de CETTE campagne ont été fusionnées. Rend le motif du refus, `EN_ROUTE`, ou null. Ce n'est
     * jamais une opposition. Une panne de lecture remonte : rien ne part. À appeler dans la transaction qui réserve le message : un premier contact à
     * la fois par espace, le suivant voit donc ce que celui-ci a réservé.
     */
    public function premierContact(string $ws, string $sequenceId, string $inscriptionId, int $entrepriseId, ?int $contactId, DateTimeImmutable $maintenant): ?string
    {
        $campagne = DB::table('envoi_sequences')->where('workspace_id', $ws)->where('id', $sequenceId)->value('campagne_id');
        if ($campagne === null) {
            return null;
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_premier_contact|' . $ws]);
        $refus = $this->regles->refus($ws, (string) $campagne, [$entrepriseId], $contactId === null ? [] : [$contactId], $maintenant);
        $motifs = array_column([...array_values($refus['entreprises']), ...array_values($refus['contacts'])], 'motif');
        foreach ([ReglesSollicitation::DEJA_RECU_CAMPAGNE, ReglesSollicitation::CAMPAGNE_EXCLUE, ReglesSollicitation::SOLLICITEE_RECEMMENT] as $motif) {
            if (in_array($motif, $motifs, true)) {
                return $motif;
            }
        }

        return $this->lecteur->enRoute($ws, $entrepriseId, $contactId, $inscriptionId) ? self::EN_ROUTE : null;
    }

    /** @throws EnvoiRefuse si la personne a déjà reçu ce message (DEJA_RECU) ou si l'empreinte est vide/mal formée (EMPREINTE_INVALIDE) */
    public function verifier(string $ws, string $personne, string $empreinteMessage): void
    {
        if ($this->registre->dejaRecu($ws, $personne, $empreinteMessage)) {
            throw EnvoiRefuse::dejaRecu();
        }
    }
}
