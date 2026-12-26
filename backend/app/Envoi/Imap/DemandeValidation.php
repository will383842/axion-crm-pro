<?php

namespace App\Envoi\Imap;

/**
 * Reconnaît le message automatique d'un filtre anti-spam qui retient notre e-mail tant que l'expéditeur n'a pas cliqué (« pour que votre
 * message soit remis, cliquez ici »). Fonctions pures : aucune base, aucun réseau.
 *
 * INTERDIT : le robot n'ouvre JAMAIS ce lien, ne remplit ni code ni captcha, ne télécharge rien. Le lien est seulement montré à une personne.
 *
 * Au doute, null (le classement d'avant est gardé). Il faut une phrase type ÉCRITE dans le message (hors citation), aucun mot d'arrêt ni de
 * menace, et une preuve que c'est une machine : filtre connu et envoi automatique, ou lien à jeton chez un filtre connu ; filtre inconnu :
 * envoi automatique ET lien https de validation, jamais une absence.
 */
final class DemandeValidation
{
    public const INCONNU = 'Filtre anti-spam non identifié';

    /** Domaine de l'éditeur => nom montré. À compléter ici quand un vrai message d'un autre filtre est vu. */
    private const FILTRES = [
        'mailinblack.com' => 'Mailinblack', 'altospam.com' => 'Altospam', 'vadesecure.com' => 'Vade', 'spamenmoins.com' => 'SpamEnMoins',
        'protecmail.com' => 'Protecmail', 'spamarrest.com' => 'Spam Arrest',
    ];

    private const MESSAGE = '(message|e-?mail|courriel)';

    /** Sur un texte normalisé : minuscules, sans accent, apostrophes changées en espaces. */
    private const PHRASES = [
        'demande de validation (de |du |d un |de l |de votre )?(message|e-?mail|courriel|expediteur)',
        'authentifiez.vous\b.{0,120}' . self::MESSAGE,
        'confirme[rz] votre identite', 'identite d expediteur',
        '(valide[rz]|authentifie[rz]) (l envoi de )?votre ' . self::MESSAGE,
        'votre ' . self::MESSAGE . ' (est|a ete) [^.]{0,60}(validation|confirmation|authentification)',
        'pour que votre ' . self::MESSAGE . ' (soit|puisse etre|me parvienne)',
        'sender (verification|validation|authentication|confirmation)', '(verify|confirm) your identity',
        'confirm (that )?you are (a human|human|a real|the sender|not a robot)',
        'your ' . self::MESSAGE . ' (is|has been) [^.]{0,60}(verif|confirm|validat|authenticat)',
        '(for|before) your ' . self::MESSAGE . ' (to|can) be delivered',
    ];

    /** Slogan d'un éditeur, ou mot dans une adresse (« …/desinscription/… ») : pas un STOP écrit. */
    private const SANS_VALEUR = '#\bstop (au |aux |the |le |les )?(spams?|pourriels?|phishing)\b|https?://\S+#';

    private const ABSENCE = '/\b(absen|conges?\b|vacances|de retour|out of office|on leave|away)/';

    private const ROBOT = '/^<?(no-?reply|do-?not-?reply|ne-?pas-?repondre|robot|validation|verification|anti-?spam|mailer-daemon|postmaster|quarantaine|quarantine)[^@]*@/';

    /** Mots attendus dans le lien de validation d'un filtre inconnu. */
    private const LIEN_PARLANT = '#[/.?&=_-](valid|confirm|verif|authent|captcha|challenge)#i';

    /** @return ?array{filtre: string, lien: ?string} */
    public static function reconnaitre(MessageBrut $m): ?array
    {
        if ($m->ecarte !== null || $m->statutDsn !== null || $m->typeArf !== null || $m->analyseEchouee) {
            return null;
        }
        // L'objet d'une réponse est le nôtre : il ne dit rien du filtre.
        $texte = trim(Citation::normaliser((Classificateur::objetRepris($m->sujet) ? '' : mb_substr($m->sujet, 0, 500) . "\n") . Citation::separer($m->corps)['ecrit']));
        if (! Pcre::correspond('/\b(' . implode('|', self::PHRASES) . ')/', $texte) || Classificateur::motDArret(Pcre::remplacer(self::SANS_VALEUR, ' ', $texte))) {
            return null;
        }
        $de = strtolower(Pcre::groupes('/<([^<>]*)>\s*$/', $m->expediteur)[0] ?? trim($m->expediteur));
        $robot = Pcre::correspond(self::ROBOT, $de) || ! in_array(strtolower(trim($m->enTetes['auto-submitted'] ?? 'no')), ['', 'no'], true)
            || in_array(strtolower(trim($m->enTetes['precedence'] ?? '')), ['bulk', 'junk', 'auto_reply'], true);

        $parlant = null;
        foreach (array_unique([...$m->liens, ...Pcre::tousLesGroupes1('#(https?://[^\s<>"\']+)#i', $m->corps)]) as $url) {
            $lien = self::lienSur(rtrim($url, '.,;:!?)]'));
            if ($lien === null || Pcre::correspond('/desinscri|desabonn|unsubscribe/i', $lien)) {
                continue;
            }
            // Un lien à jeton chez un filtre connu suffit ; l'adresse du site, dans une signature, ne prouve rien.
            $filtre = self::filtre((string) parse_url($lien, PHP_URL_HOST));
            if ($filtre !== null && strlen((string) preg_replace('#^https://[^/?]+#', '', $lien)) > 12) {
                return ['filtre' => $filtre, 'lien' => $lien];
            }
            $parlant ??= Pcre::correspond(self::LIEN_PARLANT, $lien) ? $lien : null;
        }
        if (! $robot) {
            return null;
        }
        $filtre = self::filtre(substr((string) strrchr($de, '@'), 1));

        return match (true) {
            $filtre !== null => ['filtre' => $filtre, 'lien' => $parlant],
            $parlant !== null && ! Pcre::correspond(self::ABSENCE, $texte) => ['filtre' => self::INCONNU, 'lien' => $parlant],
            default => null,
        };
    }

    /** Le lien s'il peut être montré : https, un vrai nom de domaine, rien qui en cache un autre. Sinon null. */
    public static function lienSur(string $url): ?string
    {
        return strlen($url) <= 2000 && preg_match('#^https://([a-z0-9-]+\.)+[a-z][a-z0-9-]*[a-z0-9]([/?][!-;=?-\[\]_a-z~]*)?$#iD', $url) === 1 ? $url : null;
    }

    private static function filtre(string $hote): ?string
    {
        foreach (self::FILTRES as $domaine => $nom) {
            if ($hote === $domaine || str_ends_with(strtolower($hote), '.' . $domaine)) {
                return $nom;
            }
        }

        return null;
    }
}
