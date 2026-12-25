<?php

namespace App\Envoi\Reponses;

use App\Envoi\Imap\Classificateur;
use Illuminate\Support\Str;

/**
 * ENV-REPONSES — classement des réponses reçues PAR RÈGLES (aucune IA, aucun appel externe), avant le frein humain.
 *
 *  - Classé et écarté (`auto`) : absence, refus et STOP STRICT, quand le texte est sans équivoque. Confiance
 *    {@see self::CONFIANCE_REGLES}, valeur réservée : seul ce classement quitte le comptage du frein humain.
 *  - Suggestion seulement : intérêt, STOP en phrase libre. Une personne tranche ; la réponse compte dans le frein.
 *  - DOUTE (signaux contradictoires, question, report, texte vide ou inconnu) : `null`, jamais de classement.
 * Les lignes citées (« > … ») et tout ce qui suit un en-tête de citation sont ignorés. Fonction pure.
 */
final class ClasseurReponses
{
    /** Réservée aux décisions des règles appliquées (arrêts, opposition) : le frein humain ne retire que celles-ci. */
    public const CONFIANCE_REGLES = 99;

    public const CONFIANCE_INTERET = 85;

    public const CONFIANCE_STOP_LIBRE = 80;

    /** Au-delà, un « STOP » n'est plus un mot isolé : la personne lit. */
    private const STOP_LONGUEUR_MAX = 60;

    private const STOP = '/^(stop|stop (svp|merci|please)|unsubscribe( me)?|remove( me)?|desabonnement|desabonnez[- ]moi|desinscription|desinscrivez[- ]moi|merci de me (desinscrire|desabonner)|me desinscrire|me desabonner)$/';

    private const STOP_LIBRE = '/\b(stop|ne plus (me )?contacter|ne me contactez plus|desinscri|desabonn|unsubscribe|retirez[- ]moi)/';

    private const ABSENCE = '/(absent(e)? (du bureau|jusqu|actuellement)|je suis absent|je serai absent|absence du bureau|hors du bureau|out of office|auto[- ]?reply|automatic reply|reponse automatique|en conges?\b|en vacances|de retour le|de retour a partir|de retour du|i am away|i will be back)/';

    private const REFUS = '/(pas interesse|plus interesse|aucun interet|sans suite|pas de besoin|aucun besoin|pas concerne|not interested|no thanks?|no thank you|nous declinons|je decline|ne souhaitons pas donner suite)/';

    /** Tout ce qui demande une personne : question, report, demande, intérêt. */
    private const DOUTE = '/(\?|\bmais\b|plus tard|pas maintenant|pour le moment|rappel|appelez|contactez|voyez avec|transmis a|transmise a|rendez-?vous|devis|tarif|plus d.info|documentation|peut[- ]etre|dans (\d+|quelques|deux|trois) (mois|semaines)|interess(e|es|ant)|interested|call me|\bwhy\b|pourquoi|qui etes)/';

    /** Même classe de signaux, mais l'intérêt NÉGATIF (« pas intéressé ») est déjà une règle de refus : on le retire avant. */
    private const NEGATION_INTERET = '/(pas|plus|not|aucun) (d.)?(interess\w*|interet|interested)/';

    public static function classer(string $objet, string $corps, string $classe): ?ResultatClassement
    {
        $texte = self::nettoyer($corps);
        $objetN = self::normaliser($objet);
        $stop = $texte !== '' && mb_strlen($texte) <= self::STOP_LONGUEUR_MAX && preg_match(self::STOP, trim($texte, " .!\n")) === 1;
        if ($stop) {
            return new ResultatClassement('stop', self::CONFIANCE_REGLES, true, 'stop_strict');
        }

        if (Classificateur::stopIncertain($corps) || Classificateur::motDArret($objet)) {
            return null; // un mot d'arrêt dont on ne sait pas qui l'a écrit (citation, objet) : une personne lit, aucune règle ne tranche
        }

        $vue = (Classificateur::objetRepris($objet) ? '' : $objetN) . "\n" . $texte; // l'objet d'une réponse est le nôtre
        $stopLibre = preg_match(self::STOP_LIBRE, $texte) === 1;
        $refus = preg_match(self::REFUS, $texte) === 1;
        $absenceTexte = preg_match(self::ABSENCE, $vue) === 1;
        $absence = $absenceTexte || $classe === 'auto_reponse';
        $sansNegation = (string) preg_replace(self::NEGATION_INTERET, ' ', $texte);
        $doute = preg_match(self::DOUTE, $sansNegation) === 1;
        $signaux = (int) $stopLibre + (int) $refus + (int) $absenceTexte;

        if ($doute || $signaux > 1 || ($stopLibre && $absence)) {
            // Une seule chose se laisse suggérer : un intérêt exprimé, sans autre signal. Tout le reste : une personne lit.
            $interet = $classe === 'reponse_humaine' && $signaux === 0 && preg_match('/interess(e|es|ant)|interested/', $sansNegation) === 1 && ! str_contains($texte, 'mais');

            return $interet ? new ResultatClassement('interesse', self::CONFIANCE_INTERET, false, 'interet') : null;
        }
        if ($stopLibre) {
            return new ResultatClassement('stop', self::CONFIANCE_STOP_LIBRE, false, 'stop_libre');
        }
        if (($refus || $absence) && Classificateur::arretEcrit($corps)) {
            return null; // mot d'arrêt que `STOP_LIBRE` ne connaît pas, ou écrit sous la citation
        }
        if ($refus) {
            return new ResultatClassement('refus', self::CONFIANCE_REGLES, true, 'refus_clair');
        }

        return $absence ? new ResultatClassement('absence', self::CONFIANCE_REGLES, true, 'absence_claire') : null;
    }

    /** Texte sans citation ni signature de citation, en minuscules sans accent, 1 500 caractères au plus. */
    private static function nettoyer(string $corps): string
    {
        $gardees = [];
        foreach (preg_split('/\R/', $corps) ?: [] as $ligne) {
            $t = ltrim($ligne);
            if (str_starts_with($t, '>') || preg_match('/^(-{2,}\s*(original|message d.origine)|le .{5,80} a ecrit|on .{5,80} wrote|de ?:\s|from:\s)/i', Str::ascii($t)) === 1) {
                break;
            }
            $gardees[] = $ligne;
        }

        return mb_substr(self::normaliser(implode("\n", $gardees)), 0, 1500);
    }

    private static function normaliser(string $s): string
    {
        return trim((string) preg_replace('/[ \t]+/', ' ', mb_strtolower(Str::ascii(str_replace(['’', '‘'], "'", $s)))));
    }
}
