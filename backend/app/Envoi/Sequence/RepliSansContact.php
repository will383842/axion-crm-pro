<?php

namespace App\Envoi\Sequence;

use App\Crm\Emails\QualificationEmail;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use Illuminate\Support\Facades\DB;

/**
 * La règle de la préparation, relue au départ d'une inscription SANS contact. Caduque si, depuis : une personne de l'entreprise est
 * devenue joignable ou est à vérifier, a refusé, est en corbeille, cliente ou de la presse ; l'adresse est devenue partagée ; ou
 * l'entreprise (fiches fusionnées comprises) a déjà eu son message unique. Toute erreur de lecture remonte : rien ne part.
 */
final class RepliSansContact
{
    public static function caduc(string $ws, \stdClass $ins): bool
    {
        $entreprise = (int) $ins->entreprise_id;
        $juge = AdresseGeneraleFiche::juger($ws, [$entreprise])[$entreprise] ?? null;
        if ($juge === null || $juge['barree']) {
            return true;
        }
        // Même lecture que la préparation pour les adresses refusées par la vérification de la fiche.
        $vivantes = $juge['vivantes'] === [] ? [] : array_diff($juge['vivantes'], array_keys(array_filter(
            (new LecteurFicheDb)->sansVerification($ws, $juge['vivantes']),
            static fn (string $m): bool => $m === 'invalide',
        )));
        if ($vivantes !== []) {
            return true;
        }
        if ($juge['adresse'] !== null && (AdresseGeneraleFiche::partagees($ws, [$juge['adresse']]) !== []
            || array_diff($juge['refusees'], [QualificationEmail::normaliser($juge['adresse'])]) !== [])) {
            return true;
        }

        return DB::table('envoi_inscriptions as i')
            ->join('envoi_messages as m', fn ($j) => $j->on('m.workspace_id', '=', 'i.workspace_id')->on('m.inscription_id', '=', 'i.id'))
            ->where('i.workspace_id', $ws)->where('i.id', '<>', $ins->id)->where('i.repli_generique', true)
            ->whereIn('i.entreprise_id', MemeEntreprise::de($ws, $entreprise))->whereIn('m.statut', ['envoye', 'reserve'])->exists();
    }
}
