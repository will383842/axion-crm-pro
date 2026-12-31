<?php

namespace App\Envoi\Sequence;

use App\Crm\Emails\QualificationEmail;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use Illuminate\Support\Facades\DB;

/**
 * La règle de la préparation, relue au départ d'une adresse générale (celle de la fiche, ou celle d'un contact). Caduque si, depuis :
 * une personne de l'entreprise est devenue joignable ou est à vérifier, a refusé, est en corbeille, cliente ou de la presse ; l'adresse est devenue partagée, ou a déjà été écrite (quelle que soit la fiche) ; ou
 * l'entreprise (fiches fusionnées comprises) a déjà eu son message unique. Toute erreur de lecture remonte : rien ne part.
 */
final class RepliCaduc
{
    public static function caduc(string $ws, \stdClass $ins): bool
    {
        $entreprise = (int) $ins->entreprise_id;
        $juge = AdresseGeneraleFiche::juger($ws, [$entreprise])[$entreprise] ?? null;
        if ($juge === null || $juge['barree']) {
            return true;
        }
        if ($juge['vivantes'] !== []) {
            return true;
        }
        $adresse = $ins->contact_id === null ? $juge['adresse']
            : DB::table('contacts')->where('workspace_id', $ws)->where('id', $ins->contact_id)->whereNull('deleted_at')->value('email');
        if ($adresse !== null && (AdresseGeneraleFiche::partagees($ws, [(string) $adresse]) !== []
            || array_diff($juge['refusees'], [QualificationEmail::normaliser((string) $adresse)]) !== []
            || in_array(QualificationEmail::normaliser((string) $adresse), $juge['inenvoyables'], true)
            || AdresseGeneraleFiche::dejaEcrites($ws, [(string) $adresse], (string) $ins->id) !== [])) {
            return true;
        }

        return DB::table('envoi_inscriptions as i')
            ->join('envoi_messages as m', fn ($j) => $j->on('m.workspace_id', '=', 'i.workspace_id')->on('m.inscription_id', '=', 'i.id'))
            ->where('i.workspace_id', $ws)->where('i.id', '<>', $ins->id)->where('i.repli_generique', true)
            ->whereIn('i.entreprise_id', MemeEntreprise::de($ws, $entreprise))->whereIn('m.statut', ['envoye', 'reserve'])->exists();
    }
}
