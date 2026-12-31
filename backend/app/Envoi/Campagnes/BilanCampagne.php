<?php

namespace App\Envoi\Campagnes;

/**
 * « Visés, Retenus, Partis, Écartés » d'une campagne, tirés des compteurs de sa préparation. Les écartés sont rangés en six motifs simples.
 * Visés = les fiches de la cible, une par entreprise (les collègues en plus ne sont pas comptés) ; Retenus = les inscrits ;
 * Écartés = Visés moins Retenus. Un compteur que ce classement ne connaît pas reste visible sous « Autre raison ».
 */
final class BilanCampagne
{
    /** clé => [libellé, compteurs de la préparation]. Mêmes six lignes que l'aperçu de l'assistant. */
    public const GROUPES = [
        'opposition' => ['Opposition ou refus', ['opposition', 'ressemble_a_un_refus', 'deja_repondu', 'rgpd_en_cours']],
        'adresse_non_verifiee' => ['Adresse non vérifiée', ['non_verifiee', 'site_non_verifie', PremierJoignable::A_VERIFIER]],
        'deja_contactee' => ['Déjà contactée', ['deja_recu', 'deja_recu_campagne', 'campagne_exclue', 'sollicitee_recemment', 'deja_en_sequence', 'doublon', 'ecartes_insertion']],
        'protegee' => ['Cliente ou protégée (presse comprise)', ['client', 'client_console', 'presse', 'adresse_hors_prospection', 'ne_pas_demarcher', 'presentation_dementie', 'information_a_donner', 'saisies']],
        'sans_adresse' => ['Pas d’adresse utilisable', ['sans_contact', SelectionDestinataires::PERSONNE_JOIGNABLE, 'sans_adresse', 'sans_entreprise', 'fiche_supprimee', 'generique_cible', PremierJoignable::INVALIDE, PremierJoignable::RISQUEE, 'repli_generique_plafond']],
        'type_non_ouvert' => ['Type d’entreprise non ouvert, ou hors de votre choix', ['segment_ferme', 'hors_segment', 'fonction_non_retenue', 'personne_non_cochee', 'hors_reseau']],
    ];

    /** Compteurs qui ne sont pas des motifs d'écart. */
    public const HORS_MOTIFS = ['membres', 'retenus', 'inscrits', 'entreprise_deja_couverte', 'retenus_repli_generique', 'sans_contact_generique_disponible', 'redevient_possible_le', 'passage'];

    /**
     * @param  array<string, mixed>  $compteurs  compteurs de la préparation
     * @return array{vises: int, retenus: int, partis: int, ecartes: int, motifs: list<array{cle: string, libelle: string, nombre: int}>, provisoire: bool}|null nul tant que la préparation n'a rien compté
     */
    public static function depuis(array $compteurs, string $etat, int $partis): ?array
    {
        if (! isset($compteurs['membres'])) {
            return null;
        }
        $vises = max(0, (int) $compteurs['membres'] - (int) ($compteurs['entreprise_deja_couverte'] ?? 0));
        $retenus = (int) ($compteurs['inscrits'] ?? 0);
        $ecartes = max(0, $vises - $retenus);
        $motifs = [];
        $ranges = 0;
        foreach (self::GROUPES as $cle => [$libelle, $compteursDuGroupe]) {
            $n = 0;
            foreach ($compteursDuGroupe as $k) {
                $n += (int) ($compteurs[$k] ?? 0);
            }
            $ranges += $n;
            $motifs[] = ['cle' => $cle, 'libelle' => $libelle, 'nombre' => $n];
        }
        if ($ecartes > $ranges) {
            $motifs[] = ['cle' => 'autre', 'libelle' => 'Autre raison', 'nombre' => $ecartes - $ranges];
        }

        return ['vises' => $vises, 'retenus' => $retenus, 'partis' => $partis, 'ecartes' => $ecartes, 'motifs' => $motifs, 'provisoire' => $etat === 'en_cours'];
    }
}
