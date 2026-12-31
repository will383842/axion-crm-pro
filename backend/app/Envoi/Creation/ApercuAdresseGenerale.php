<?php

namespace App\Envoi\Creation;

use App\Envoi\Campagnes\AdresseGeneraleFiche;
use App\Envoi\Campagnes\Destinataire;
use App\Envoi\Campagnes\RepliGenerique;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Message\MessageAdresseGenerale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\ComposeurSequenceMessage;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Ce que l'aperçu avant envoi dit des messages à l'adresse générale : leur nombre, le plafond par jour, et le pied d'information TEL
 * QU'IL PARTIRA (mêmes fonctions que le départ), un par origine d'adresse. LECTURE SEULE. Un pied qui ne peut pas être composé est dit
 * manquant : au départ, ces messages attendraient.
 */
final class ApercuAdresseGenerale
{
    /**
     * @param  non-empty-list<Destinataire>  $retenus  les destinataires retenus sur une adresse générale
     * @return array{retenues: int, par_jour: int, pieds: list<string>, pied_manquant: bool}
     */
    public static function pour(string $ws, array $retenus): array
    {
        // Un contact à adresse générale reçoit le pied habituel : seul le message sans contact porte le sien.
        $sansContact = array_values(array_filter(array_map(static fn (Destinataire $d): ?int => $d->contactId === null ? $d->entrepriseId : null, $retenus)));
        $origines = $sansContact === [] ? [] : WorkspaceContext::run($ws, static fn (): array => array_column(DB::select(
            "SELECT DISTINCT field_origins ->> 'email_generic' AS origine FROM companies WHERE workspace_id = ? AND id = ANY(?::bigint[]) ORDER BY origine DESC",
            [$ws, '{' . implode(',', $sansContact) . '}'],
        ), 'origine'));

        $identite = app(DepotReglages::class)->identite($ws);
        $entite = trim($identite['raison_sociale'] . ' ' . $identite['forme']);
        $pieds = [];
        $manquant = false;
        foreach ($origines as $origine) {
            $source = AdresseGeneraleFiche::source($origine === null ? null : (string) $origine);
            $texte = $source === null || trim((string) $identite['raison_sociale']) === '' ? null
                : MessageAdresseGenerale::texte($entite, (string) $identite['adresse_postale'], $source);
            if ($texte === null) {
                $manquant = true;

                continue;
            }
            $pieds[] = ComposeurSequenceMessage::pied(['bloc_information' => $texte] + $identite);
        }
        $socle = app(DepotSocle::class);
        $plafond = min((int) config('envoi.plafond_jour'), $socle->plafondEspace($ws), $socle->plafondDur($ws));

        return ['retenues' => count($retenus), 'par_jour' => RepliGenerique::plafondJour($ws, $plafond), 'pieds' => $pieds, 'pied_manquant' => $manquant];
    }
}
