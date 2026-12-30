<?php

namespace App\Envoi\Campagnes;

use App\Envoi\Registre\DejaRecus;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Verdicts\PreparationVerdicts;
use App\Envoi\Verdicts\VerdictAdresse;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Les contrôles que la préparation ajoute à la sélection (`SelectionDestinataires`). Lus par la préparation (`MaterialisationCampagne`), par
 * l'aperçu de l'assistant ET par « nouvelles entreprises » (`SuiviFamille`) : ce que l'aperçu annonce est ce qui part. Lecture seule.
 */
final class FiltresPreparation
{
    /** Option « exclure_deja_recus » : active tant que la saisie de la campagne ne dit pas `false`. */
    public static function exclutDejaRecus(\stdClass $c): bool
    {
        $saisie = json_decode((string) $c->saisie, true);

        return ! is_array($saisie) || ($saisie['exclure_deja_recus'] ?? true) !== false;
    }

    /**
     * Les destinataires qui n'ont pas déjà reçu CE message. « Ce message » = le gabarit de l'étape 1 (`Sequenceur::empreinteMessage`), « ce
     * destinataire » = `EmpreinteRegistre` de l'adresse de la fiche : les MÊMES calculs que l'écriture du registre par le séquenceur. Une
     * collègue possible l'a déjà reçu : l'entreprise l'a reçu, personne n'est pris à sa place. Registre ou clé illisible : la panne remonte.
     *
     * @param  list<Destinataire>  $destinataires
     * @return list<Destinataire>
     */
    public static function sansDejaRecus(string $ws, string $empreinteMessage, array $destinataires): array
    {
        $deja = WorkspaceContext::run($ws, function () use ($ws, $empreinteMessage, $destinataires): array {
            $ids = PremierJoignable::contacts($destinataires);
            $adresses = DB::table('contacts')->where('workspace_id', $ws)->whereNull('deleted_at')->whereIn('id', $ids)->pluck('email', 'id');
            $parContact = [];
            foreach ($adresses as $id => $email) {
                if (is_string($email) && trim($email) !== '') {
                    $parContact[(int) $id] = EmpreinteRegistre::calculer($ws, $email);
                }
            }

            return ['contacts' => $parContact, 'recus' => DejaRecus::parmi($ws, $empreinteMessage, array_values($parContact))];
        });
        $recu = static fn (int $id): bool => isset($deja['recus'][$deja['contacts'][$id] ?? '']);

        return array_values(array_filter($destinataires, static fn (Destinataire $d): bool => array_filter(PremierJoignable::contacts([$d]), $recu) === []));
    }

    /**
     * Motifs déjà connus qui écartent ces personnes ou leurs remplaçantes : les faits que lit la préparation, SANS nouvelle vérification.
     *
     * @param  list<Destinataire>  $destinataires
     * @return array<int, string> contact => motif ; absent = joignable
     */
    public static function motifsConnus(string $ws, array $destinataires): array
    {
        if ($destinataires === []) {
            return [];
        }
        $possibles = array_merge([], ...array_map(static fn (Destinataire $d): array => [$d, ...$d->remplacants], $destinataires));
        [$verdicts, $nonVerifiees] = WorkspaceContext::run($ws, static fn (): array => [
            PreparationVerdicts::derniers($ws, array_values(array_unique(array_column($possibles, 'empreinte')))),
            (new LecteurFicheDb)->sansVerification($ws, array_column($possibles, 'contactId')),
        ]);
        $refus = [];
        foreach ($possibles as $d) {
            $v = $verdicts[$d->empreinte] ?? null;
            $refus[$d->contactId] = self::motifAdresse($v?->verdict, $v?->motif, $nonVerifiees[$d->contactId] ?? null, $d->repliGenerique);
        }

        return array_filter($refus);
    }

    /**
     * Motif qui écarte cette adresse, ou null. `risque` n'est admis que pour le repli sur l'adresse générale, au seul motif `generique`.
     *
     * @param  string|null  $nonVerifiee  `LecteurFicheDb::sansVerification` : `invalide`, un autre état, ou null (vérifiée)
     */
    public static function motifAdresse(?string $verdict, ?string $motifVerdict, ?string $nonVerifiee, bool $repli): ?string
    {
        return match (true) {
            $verdict === VerdictAdresse::INVALIDE, $nonVerifiee === 'invalide' => PremierJoignable::INVALIDE,
            $verdict === VerdictAdresse::RISQUE && ! ($repli && $motifVerdict === 'generique') => PremierJoignable::RISQUEE,
            $nonVerifiee !== null => PremierJoignable::A_VERIFIER, // jamais d'envoi à une adresse non vérifiée : une préparation ultérieure la reprendra
            default => null,
        };
    }
}
