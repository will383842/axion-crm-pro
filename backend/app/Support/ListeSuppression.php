<?php

namespace App\Support;

use App\Crm\Joignabilite\RecalculCible;
use Illuminate\Support\Facades\DB;

/**
 * La liste de suppression : le seul endroit qui décide qu'une adresse ne doit
 * plus jamais recevoir d'envoi, et pourquoi.
 *
 * Complète `opt_out` sans le remplacer : l'opposition est une VOLONTÉ, un
 * rebond est un FAIT technique. `EligibiliteCampagne` interroge les deux.
 */
final class ListeSuppression
{
    /** Rebond DUR : l'adresse n'existe pas. Suppression immédiate. */
    public const REBOND_DUR = 'hard_bounce';

    /** PLAINTE : le destinataire a signalé l'envoi comme spam. */
    public const PLAINTE = 'complaint';

    /** Rebonds TEMPORAIRES répétés au-delà du seuil. */
    public const REBOND_TEMPORAIRE = 'soft_bounce_threshold';

    /** Décision humaine. */
    public const MANUEL = 'manual';

    /** Adresse syntaxiquement invalide. */
    public const SYNTAXE_INVALIDE = 'invalid_syntax';

    /**
     * Des FAITS techniques, pas des volontés : ils ferment l'ADRESSE (jamais réécrite, jamais destinataire), pas la fiche qui la porte.
     * Plainte et décision humaine n'en sont pas : elles ferment tout.
     */
    public const FERMENT_L_ADRESSE_SEULE = [self::REBOND_DUR, self::REBOND_TEMPORAIRE, self::SYNTAXE_INVALIDE];

    /** Indicatifs d'outre-mer dont le numéro national garde neuf chiffres après le 0. */
    public const INDICATIFS_OUTRE_MER = ['262', '508', '590', '594', '596'];

    /**
     * Nombre de rebonds TEMPORAIRES avant suppression.
     *
     * Trois, pas un : une boîte pleine ou un serveur en maintenance renvoie un
     * rebond mou sans que l'adresse soit morte. Supprimer au premier jetterait
     * des contacts parfaitement valides — et personne ne s'en apercevrait,
     * puisqu'une suppression ne fait aucun bruit.
     */
    public const SEUIL_REBONDS_TEMPORAIRES = 3;

    /**
     * Empreinte de l'adresse — MÊME calcul que l'ingestion
     * (`SiteSyncEvent::emailHash()`) : sha256 de l'adresse normalisée, sans
     * sel. Toute divergence ici rendrait la liste aveugle aux signaux venus
     * du site, en silence.
     */
    public static function empreinte(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }

    /**
     * Les écritures d'un MÊME numéro, réduites à leurs chiffres (2026-09-27).
     *
     * `opt_out.phone` garde le numéro tel qu'il a été saisi (espaces, points
     * et tirets seuls retirés). Une opposition donnée en « 06 12 34 56 78 »
     * ne reconnaissait donc pas « +33 6 12 34 56 78 », « 0033 6… » ni
     * « +33 (0)6… ». On compare les CHIFFRES de la colonne à toutes les formes
     * françaises du numéro ; hors de France, les chiffres seuls (avec et sans « 00 »).
     *
     * Outre-mer (2026-12-23) : « 0692… », « +33 692… » et « +262 692… » sont le
     * MÊME numéro. La forme nationale, quand elle existe, est toujours la première.
     *
     * @return list<string>
     */
    public static function variantesTelephone(string $telephone): array
    {
        $chiffres = (string) preg_replace('/\D/', '', $telephone);
        if ($chiffres === '') {
            return [];
        }

        // Forme nationale à dix chiffres, quelle que soit l'écriture.
        $national = $indicatif = null;
        if (preg_match('/^0[1-9]\d{8}$/', $chiffres) === 1) {
            $national = $chiffres;
        } elseif (preg_match('/^(?:00)?(33|' . implode('|', self::INDICATIFS_OUTRE_MER) . ')0?([1-9]\d{8})$/', $chiffres, $m) === 1) {
            [$indicatif, $national] = [$m[1], '0' . $m[2]];
        }

        if ($national === null) {
            $nu = str_starts_with($chiffres, '00') ? substr($chiffres, 2) : $chiffres;

            return $nu === '' ? [$chiffres] : [$nu, '00' . $nu];
        }

        $outreMer = match (true) {
            preg_match('/^0(26[239]|69[23]|639)/', $national) === 1 => '262',
            preg_match('/^0(590|69[01])/', $national) === 1 => '590',
            preg_match('/^0[56]94/', $national) === 1 => '594',
            preg_match('/^0(596|69[67])/', $national) === 1 => '596',
            str_starts_with($national, '0508') => '508',
            default => null,
        };

        return self::ecritures($national, array_values(array_unique(array_filter(['33', $indicatif, $outreMer]))));
    }

    /**
     * Un numéro national sous ces indicatifs, en chiffres : 0X, puis 33X, 0033X, 330X, 00330X…
     *
     * @param  list<string>  $indicatifs
     * @return list<string>
     */
    public static function ecritures(string $national, array $indicatifs): array
    {
        $formes = [$national];
        foreach ($indicatifs as $i) {
            array_push($formes, $i . substr($national, 1), '00' . $i . substr($national, 1), $i . $national, '00' . $i . $national);
        }

        return $formes;
    }

    /**
     * Inscrit une adresse. Idempotent : un second signal incrémente le
     * compteur au lieu de créer une seconde ligne, et la raison la plus GRAVE
     * l'emporte — un rebond mou ne doit jamais « rétrograder » une plainte.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function inscrire(
        string $email,
        string $raison,
        string $source,
        string $scope = 'business',
        array $metadata = [],
    ): void {
        $normalise = mb_strtolower(trim($email));
        if ($normalise === '') {
            return;
        }

        self::inscrireEmpreinte(self::empreinte($normalise), $raison, $source, $scope, $metadata);
        RecalculCible::adresses([$normalise]);
    }

    /**
     * Variante par EMPREINTE : pour qui ne détient plus l'adresse en clair
     * (ex. l'opposition par lien de désinscription). Même comportement.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function inscrireEmpreinte(
        string $empreinte,
        string $raison,
        string $source,
        string $scope = 'business',
        array $metadata = [],
    ): void {
        if (preg_match('/^[0-9a-f]{64}$/', $empreinte) !== 1) {
            // Une empreinte mal formée ne heurterait JAMAIS personne : l'ignorer en silence
            // laisserait croire qu'une opposition est tenue alors que rien n'est écrit.
            throw new \InvalidArgumentException('Empreinte invalide : 64 caractères hexadécimaux minuscules attendus.');
        }
        $maintenant = now();

        $existante = DB::table('email_suppressions')
            ->where('scope', $scope)
            ->where('email_hash', $empreinte)
            ->first();

        if ($existante === null) {
            // ON CONFLICT DO NOTHING : si un appel simultané a inséré entre la lecture et l'écriture,
            // on retombe sur la mise à jour (incrément) au lieu d'une erreur d'unicité.
            $inseree = DB::table('email_suppressions')->insertOrIgnore([
                'scope' => $scope,
                // 🔴 JAMAIS l'adresse en clair (décision du 2026-08-18, temps 1).
                // Une liste de suppression recense des adresses auxquelles on
                // n'écrit plus ; en garder la forme lisible ne sert AUCUNE
                // lecture — les quatre points de lecture interrogent
                // l'empreinte, et elle seule, depuis cette même décision.
                'email' => null,
                'email_hash' => $empreinte,
                'reason' => $raison,
                'source' => $source,
                'occurrences' => 1,
                'first_seen_at' => $maintenant,
                'last_seen_at' => $maintenant,
                'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
            ]);
            if ($inseree === 1) {
                return;
            }
            $existante = DB::table('email_suppressions')->where('scope', $scope)->where('email_hash', $empreinte)->first();
            if ($existante === null) {
                return; // ligne retirée entre-temps : rien à compléter
            }
        }

        // Incrément ATOMIQUE (pas de « lu + 1 ») : deux appels simultanés comptent deux fois.
        DB::table('email_suppressions')
            ->where('id', $existante->id)
            ->update([
                'occurrences' => DB::raw('occurrences + 1'),
                'last_seen_at' => $maintenant,
                'reason' => self::raisonLaPlusGrave((string) $existante->reason, $raison),
                // ⚠️ L'adresse en clair d'une ligne ANCIENNE n'est ni écrasée
                // ni complétée : elle part au temps 2 (`DROP COLUMN`), et la
                // rétablir ici ferait revenir la donnée qu'on retire.
                'email_hash' => $empreinte,
            ]);
    }

    /**
     * Enregistre un rebond TEMPORAIRE. Ne supprime qu'au-delà du seuil.
     *
     * Le comptage vit dans `metadata` tant que l'adresse n'est pas supprimée :
     * une ligne de suppression qui ne supprime pas serait un piège pour qui
     * lirait la table.
     */
    public static function rebondTemporaire(string $email, string $source, string $scope = 'business'): bool
    {
        $normalise = mb_strtolower(trim($email));
        if ($normalise === '') {
            return false;
        }

        $cle = 'soft_bounce:' . $scope . ':' . self::empreinte($normalise);
        $compte = (int) cache()->increment($cle);
        if ($compte === 1) {
            // Fenêtre glissante : deux rebonds mous à six mois d'intervalle ne
            // décrivent pas la même adresse en péril.
            cache()->put($cle, 1, now()->addDays(30));
        }

        if ($compte < self::SEUIL_REBONDS_TEMPORAIRES) {
            return false;
        }

        self::inscrire($normalise, self::REBOND_TEMPORAIRE, $source, $scope, ['occurrences_molles' => $compte]);

        return true;
    }

    /** Cette adresse est-elle supprimée dans cet univers ? */
    public static function estSupprimee(string $email, string $scope = 'business'): bool
    {
        $normalise = mb_strtolower(trim($email));
        if ($normalise === '') {
            return false;
        }

        // L'EMPREINTE SEULE (décision du 2026-08-18, temps 1). La colonne en
        // clair disparaît au temps 2 ; toute ligne en porte désormais
        // l'empreinte — la migration de remplissage l'a calculée pour les
        // anciennes, et une contrainte de table interdit qu'il en naisse une
        // sans. Interroger encore le clair reviendrait à faire dépendre la
        // garde d'une colonne condamnée.
        return DB::table('email_suppressions')
            ->where('scope', $scope)
            ->where('email_hash', self::empreinte($normalise))
            ->exists();
    }

    /**
     * Ordre de gravité. Une plainte ne se fait jamais rétrograder par un
     * rebond : elle engage la réputation du domaine, pas seulement la
     * délivrabilité d'une adresse.
     */
    public static function raisonLaPlusGrave(string $actuelle, string $nouvelle): string
    {
        $gravite = [
            self::PLAINTE => 5,
            self::REBOND_DUR => 4,
            self::MANUEL => 3,
            self::SYNTAXE_INVALIDE => 2,
            self::REBOND_TEMPORAIRE => 1,
        ];

        return ($gravite[$nouvelle] ?? 0) > ($gravite[$actuelle] ?? 0) ? $nouvelle : $actuelle;
    }
}
