<?php

namespace App\Envoi\Information;

use App\Envoi\Message\ComposeurMessage;
use App\Envoi\Message\ControleurContenu;
use App\Envoi\Message\SignatureDkim;
use App\Envoi\Sequence\ComposeurSequenceMessage;
use Ramsey\Uuid\Uuid;

/**
 * Le message d'information seul (art. 14 du RGPD) envoyé à une personne gardée depuis 30 jours ou plus sans avoir été informée.
 *
 * Il part par une séquence PROPRE À L'ESPACE, dont l'identifiant se déduit de l'espace : c'est elle, et elle seule, qui fait d'une inscription un
 * message d'information. Son texte est TOUJOURS celui écrit ici : ni l'étape en base, ni la version figée, ni l'identité de l'espace n'y entrent.
 * Ce chemin ne peut donc porter aucune offre. Identité, adresse, contact et durée viennent de `config/notice.php`.
 */
final class MessageInformation
{
    public const VERSION = 'information-article-14/v5';

    public const NOM_SEQUENCE = 'Information des personnes (article 14)';

    public const OBJET = 'Information sur vos données professionnelles';

    public const GABARIT = <<<'TXT'
        Bonjour,

        Nous vous écrivons une seule fois, pour vous informer que nous gardons des données professionnelles à votre sujet. Ce message n'attend aucune réponse.

        Qui nous sommes : [responsable], [adresse].

        Quelles données : votre nom, votre fonction, votre adresse e-mail et votre téléphone professionnels, le nom et les coordonnées de votre entreprise.

        D'où elles viennent : [source].

        Pourquoi : pour pouvoir contacter votre entreprise, entre professionnels, au sujet de nos activités (prospection). La loi le permet au titre de notre intérêt légitime (article 6.1.f du RGPD).

        Qui y a accès : notre équipe et nos prestataires techniques d'hébergement et d'envoi. Nous ne vendons pas ces données.

        Combien de temps : [duree].

        Vos droits : accès, rectification, effacement, limitation et opposition, à tout moment et sans donner de raison. Pour vous opposer, un seul clic suffit : le lien « Se désinscrire » au bas de ce message. Pour toute autre demande, écrivez à [contact].

        Vous pouvez aussi adresser une réclamation à la CNIL (Commission nationale de l'informatique et des libertés).

        Version du texte : information-article-14/v5
        TXT;

    /** Origine enregistrée sur la fiche (`contacts.sources`, `contacts.discovery_source`) => ce que la personne lit. Une origine absente d'ici est INCONNUE : aucun message. (« console » n'y est pas : ces fiches sont exclues de tout envoi par `GardeConsoleClient`.) */
    public const SOURCES = [
        'annuaire-entreprises' => 'l\'Annuaire des Entreprises, service public qui publie les dirigeants des entreprises',
        'infogreffe' => 'le registre du commerce et des sociétés',
        'bodacc' => 'le Bulletin officiel des annonces civiles et commerciales',
        'mentions-legales' => 'les mentions légales publiées sur le site Internet de votre entreprise',
        'website' => 'le site Internet de votre entreprise',
        'federations-2026' => 'les sites et annuaires publics des fédérations et organisations professionnelles',
        'evenements-pro' => 'la page publique d\'un événement professionnel de votre organisation',
        'gofab-2026' => 'l\'annuaire des participants du salon GOFAB 2026',
        self::TIERS => 'une personne qui nous a communiqué votre contact professionnel',
    ];

    /** Contact transmis par un tiers (`ProvenanceTiers`). */
    public const TIERS = 'apporteur';

    /** Espace de noms figé (recopié dans la fonction SQL `envoi_information_ferme`) : le changer donnerait d'autres séquences, donc un second message aux mêmes personnes. */
    private const ESPACE_DE_NOMS = '6f0d1c52-3a0e-5b8b-9b0a-1e4c14a50005';

    /** Identifiant de LA séquence d'information de cet espace. */
    public static function sequence(string $ws): string
    {
        return Uuid::uuid5(self::ESPACE_DE_NOMS, strtolower($ws))->toString();
    }

    public static function estSequence(string $ws, string $sequenceId): bool
    {
        return strtolower($sequenceId) === self::sequence($ws);
    }

    /** Interrupteur allumé ET notice prête : sinon le message attend, sans compteur. */
    public static function ouvert(): bool
    {
        return config('envoi.information_active') === true && self::pret();
    }

    /** La notice est validée, complète, et son texte passe le contrôle du contenu (un contact au nom du site principal y serait refusé). */
    public static function pret(): bool
    {
        if (config('notice.valide') !== true) {
            return false;
        }
        foreach (self::valeurs() as $valeur) {
            if ($valeur === '' || str_contains($valeur, '[')) { // « [… à renseigner] »
                return false;
            }
        }

        return (new ControleurContenu)->analyser([self::texte(self::SOURCES[self::TIERS])]) === [];
    }

    /**
     * Ce que la personne lira de l'origine de ses données ; null si une seule des origines est inconnue, ou s'il n'y en a aucune.
     *
     * @param  list<string>  $origines
     */
    public static function source(array $origines): ?string
    {
        $dites = [];
        foreach ($origines as $origine) {
            if (! isset(self::SOURCES[$origine])) {
                return null;
            }
            $dites[] = self::SOURCES[$origine];
        }

        return $dites === [] ? null : implode(' ; ', array_values(array_unique($dites)));
    }

    public static function texte(string $source): string
    {
        $valeurs = ['[source]' => $source];
        foreach (self::valeurs() as $cle => $valeur) {
            $valeurs["[{$cle}]"] = $valeur;
        }

        return strtr(self::GABARIT, $valeurs);
    }

    /** Le composeur des séquences (lien d'opposition, en-têtes « un clic »), avec l'identité de la notice et non celle de l'espace. */
    public static function composeur(string $domaine): ComposeurSequenceMessage
    {
        return new ComposeurSequenceMessage(new ComposeurMessage($domaine, null, SignatureDkim::Serveur), [
            'raison_sociale' => self::valeurs()['responsable'], 'forme' => '', 'adresse_postale' => self::valeurs()['adresse'],
            'bloc_information' => 'Message d\'information unique (article 14 du RGPD).',
        ]);
    }

    /** @return array{responsable: string, adresse: string, contact: string, duree: string} */
    private static function valeurs(): array
    {
        $lire = static fn (string $cle): string => trim((string) config('notice.' . $cle));

        return ['responsable' => $lire('responsable'), 'adresse' => $lire('adresse'), 'contact' => $lire('contact'), 'duree' => $lire('duree')];
    }
}
