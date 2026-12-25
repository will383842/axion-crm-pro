<?php

namespace App\Envoi\Imap;

/**
 * Classe un message reçu. Fonction pure : aucune base, aucun réseau.
 *
 * Ordre (le premier qui s'applique gagne) :
 *  0. rapport d'abus ARF (JMRP, Yahoo CFL) : plainte pour abuse / fraud / virus ; tout autre type (not-spam,
 *     auth-failure, inconnu, illisible) : jamais une plainte (la relève ne transmet rien) ;
 *  1. rapport de remise (DSN) : 5.7.x = politique/réputation (PAS une adresse morte : aucun effet),
 *     autres 5.x.x = rebond dur, 4.x.x = rebond mou ;
 *  2. analyse échouée (UTF-8 invalide, limite PCRE) : STOP par prudence, jamais « réponse humaine » ;
 *  2b. demande par le lien `mailto:` de désinscription (`demandeParLien`), même « Auto-Submitted » : désinscription ;
 *  3. auto-réponse déclarée par en-tête normalisé (RFC 3834 : Auto-Submitted, X-Autoreply, Precedence: auto_reply) ;
 *  3b. message reçu sur abuse@ : plainte ;
 *  3c. auto-réponse devinée (objet « absent », « congé », « accusé de réception » ; `Precedence: bulk/junk`) dont le
 *     texte est LONG (plus de 40 caractères) : classée en absence AVANT la recherche d'un STOP, car un message
 *     d'absence ou un accusé cite souvent « se désinscrire » dans son pied de page, et un faux STOP arrêterait toute
 *     l'entreprise (D1). Un texte COURT (« STOP ») sous un objet d'absence reste un STOP : prudence. Un mot d'arrêt dans un texte
 *     long est un DOUTE si l'objet a dû être décodé, si rien dans ce texte ne parle d'une absence, ou si le STOP s'adresse à nous ;
 *     L'objet d'une RÉPONSE (« Re: »…) reprend le nôtre : ses mots n'opposent jamais et ne font pas une auto-réponse ;
 *  4. STOP / désinscription (mots-clés fr/en, texte ÉCRIT par la personne seulement, voir `Citation`) : STOP PRIME ;
 *  5. hostile (menace, avocat, « porter plainte »…) — traité comme une plainte ;
 *  5b. doute : mot d'arrêt dans une zone dont on ne sait pas si elle est citée, ou seulement dans un objet repris ou décodé
 *     = réponse humaine (relecture, relance suspendue) ;
 *  6. auto-réponse devinée (mêmes indices, texte court) : heuristique FAIBLE, donc après 4 et 5 ;
 *  7. sinon : réponse humaine.
 *
 * Les erreurs vont toujours dans le sens PRUDENT : un faux « STOP » arrête un
 * envoi de trop, un vrai « STOP » manqué enverrait un message de trop.
 */
final class Classificateur
{
    private const MOTS_HOSTILES = [
        // Pas de « spam », « plainte », « signaler », « illegal » seuls : faux positifs (« aucune plainte »,
        // « dans mes spams »). Seules les formules d'action ou de menace comptent ; un STOP prime de toute façon.
        'porter plainte', 'deposer plainte', 'depose plainte', 'cnil', 'avocat', 'harcelement', 'harceler',
        'poursuite', 'poursuivre', 'signalement', 'lawyer', 'harass', 'harassment',
        'legal action', 'report you', 'reported you', 'sue you', 'scam', 'arnaque',
    ];

    private const MOTS_STOP = [
        'stop', 'desinscri', 'desabonn', 'unsubscribe', 'opt out', 'opt-out', 'optout',
        'ne plus recevoir', 'plus recevoir', 'ne souhaite plus', 'ne veux plus', 'no longer wish', 'no longer want', 'stop emailing', 'stop sending', 'ne plus me contacter', 'ne me contactez plus', 'ne m ecrivez plus',
        'retirez moi', 'retirez-moi', 'ne plus m ecrire', 'retirez mon', 'supprimez mon', 'supprimer mon adresse', 'remove me',
        'remove my', 'take me off', 'do not contact', 'don t contact', 'do not email',
        'arretez', 'cessez de', 'plus jamais',
    ];

    private const OBJETS_AUTO = [
        'absence', 'absent', 'out of office', 'automatic reply', 'auto reply', 'autoreply',
        'auto-reply', 'reponse automatique', 'reponse automatique', 'conge', 'vacation',
        'accuse de reception', 'accuse reception', 'delivery receipt', 'read receipt',
    ];

    /** Objet ENTIER d'une demande par le lien `mailto:` (le nôtre est « STOP » ; certaines messageries écrivent le leur). */
    private const OBJET_LIEN = '/^(stop|unsubscribe|desinscription|se desinscrire|desabonnement|se desabonner|remove)$/';

    /**
     * Notre lien de pied de page : TOUJOURS avec son adresse, celle de la page de désinscription (route `envoi.desinscription.page`, parfois
     * réécrite par une passerelle : « %2F »). Elle peut être à la ligne suivante, après « : » ou « < » seulement. Tout autre
     * « Se désinscrire », même suivi du site d'une signature, a pu être écrit par la personne.
     */
    private const PIED = self::LIEN . '\S*?(?:/|%2f)desinscription(?:/|%2f)\S+[^a-z0-9\n]*$#m';

    /** Le même avec n'importe quelle adresse (passerelle qui réécrit tout) : hors citation reconnue, un doute au lieu d'un STOP. */
    private const PIED_PROBABLE = self::LIEN . '\S+[^a-z0-9\n]*$#m';

    private const LIEN = '#^[^a-z0-9\n]*+se desinscrire(?:[^a-z0-9\n]*+|[^a-z0-9\n:<]*+[:<][^a-z0-9\n]*+\n[^a-z0-9\n]*+)https?:';

    /** Objet d'une réponse ou d'un transfert, après d'éventuelles étiquettes de passerelle (« [EXTERNE] »). */
    private const OBJET_REPRIS = '/^\s*(\[[^\]]{1,40}\]\s*)*(re|rep|ref|reponse|aw|antw|sv|tr|wg|fwd?)(\[\d+\])?\s*:/u';

    /** Ce qu'écrit une vraie réponse automatique : sans rien de tel, un texte long sous un objet d'absence est d'une personne. */
    private const MOTS_ABSENCE = [
        'absen', 'conge', 'vacance', 'de retour', 'mon retour', 'bien ete recu', 'bien recu', 'automati', 'away', 'out of', 'on leave', 'vacation',
        'holiday', 'be back', 'return', 'received', 'maternite', 'deplacement',
    ];

    /** Un STOP qui s'adresse à nous (texte normalisé, ligne à ligne) : aucune réponse automatique ne l'écrit, au contraire de « pour vous désinscrire ». */
    private const STOP_DIRECT = '/^\W*(stop|se desinscrire|unsubscribe)(\W*$|\W+(svp|merci|please|ne|me)\b)|ne m ecrivez plus|ne me contactez plus|ne plus (me contacter|m ecrire)'
        . '|(retirez|desinscrivez|desabonnez).moi|(retirez|supprimez) mon|\bme (desinscrire|desabonner)|arretez|cessez de|(souhaite|veux) plus|(remove|unsubscribe) me|take me off/m';

    /** Au-delà, un message à objet d'absence est une vraie réponse automatique (D1) ; en dessous, c'est peut-être un STOP. */
    private const TEXTE_COURT_MAX = 40;

    /**
     * @param  list<string>  $nosDomaines  domaines d'envoi de l'espace : seuls leurs `abuse@` valent plainte
     *                                     (liste vide = aucun `abuse@` reconnu : jamais de plainte devinée)
     */
    public static function classer(MessageBrut $m, array $nosDomaines = []): ClasseRetour
    {
        try {
            return self::verdict($m, $nosDomaines)[0];
        } catch (EchecAnalyse) {
            return ClasseRetour::Desinscription; // prudence : jamais « réponse humaine » sur un échec d'analyse
        }
    }

    /**
     * Un mot d'arrêt dont on ne sait pas s'il est de la personne : à relire, relances suspendues. Sur une désinscription, le doute dit que
     * SEUL l'objet la porte, au-dessus d'un autre texte : elle vaut pour un envoi reconnu, pas pour en deviner un.
     */
    public static function doute(MessageBrut $m): bool
    {
        try {
            return self::verdict($m, [])[1];
        } catch (EchecAnalyse) {
            return false; // classé STOP
        }
    }

    /**
     * @param  list<string>  $nosDomaines
     * @return array{0: ClasseRetour, 1: bool} la classe, et s'il y a un doute ({@see self::doute()})
     */
    private static function verdict(MessageBrut $m, array $nosDomaines): array
    {
        $classe = self::parEnTetes($m, $nosDomaines);
        if ($classe !== null) {
            return [$classe, false];
        }
        if (! mb_check_encoding($m->corps . $m->sujet, 'UTF-8')) {
            throw new EchecAnalyse('Texte non UTF-8.');
        }
        [$lignes, $citeDouteux] = self::lire($m->corps, $m->sujet);
        $ecrit = Citation::normaliser($lignes);
        $objet = Citation::normaliser($m->sujet);
        $repris = self::objetRepris($m->sujet);
        $parleDAbsence = self::contient($ecrit, self::MOTS_ABSENCE);
        $arret = self::motDArret($ecrit);
        // Un objet encodé vient souvent de nous : seul, face à un texte ordinaire, il ne fait pas une absence.
        $absence = ! $repris && self::contient($objet, self::OBJETS_AUTO) && (! $m->objetDecode || $parleDAbsence || $arret || $citeDouteux);
        $masse = in_array(strtolower(trim($m->enTetes['precedence'] ?? '')), ['bulk', 'junk'], true);

        if (($absence || $masse) && mb_strlen(trim($ecrit)) > self::TEXTE_COURT_MAX) {
            // Absence / accusé : jamais un STOP ni une plainte (D1), au pire un doute.
            $doute = ! $masse && ($citeDouteux || ($arret && ($m->objetDecode || ! $parleDAbsence || Pcre::correspond(self::STOP_DIRECT, $lignes))));

            return [$doute ? ClasseRetour::ReponseHumaine : ClasseRetour::AutoReponse, $doute];
        }
        // L'objet ne parle pour la personne que si elle l'a écrit, en clair : repris ou décodé, il ne vaut qu'un doute.
        $objetEcrit = $repris || $absence || $m->objetDecode ? '' : $objet;
        foreach ([[self::MOTS_STOP, ClasseRetour::Desinscription], [self::MOTS_HOSTILES, ClasseRetour::Hostile]] as [$mots, $classe]) {
            if (self::contient($ecrit, $mots)) {
                return [$classe, false];
            }
            if (self::contient($objetEcrit, $mots)) {
                return [$classe, trim($ecrit) !== ''];
            }
        }
        if ($citeDouteux || self::motDArret($objet)) {
            return [ClasseRetour::ReponseHumaine, true];
        }

        return [$absence || $masse ? ClasseRetour::AutoReponse : ClasseRetour::ReponseHumaine, false];
    }

    /**
     * Ce que l'enveloppe suffit à dire ; null : il faut lire le texte.
     *
     * @param  list<string>  $nosDomaines
     */
    private static function parEnTetes(MessageBrut $m, array $nosDomaines): ?ClasseRetour
    {
        if ($m->statutDsn !== null) {
            if (Pcre::correspond('/^5\.7\.\d{1,3}$/', $m->statutDsn)) {
                return ClasseRetour::AutoReponse; // politique / réputation / « rejected as spam » : pas une adresse morte
            }
            if (Pcre::correspond('/^5\.\d{1,3}\.\d{1,3}$/', $m->statutDsn)) {
                return ClasseRetour::RebondDur;
            }
            if (Pcre::correspond('/^4\.\d{1,3}\.\d{1,3}$/', $m->statutDsn)) {
                return ClasseRetour::RebondMou;
            }

            return ClasseRetour::AutoReponse; // 2.x.x : accusé de remise, aucun effet
        }

        if ($m->typeArf !== null) {
            // Rapport d'abus ARF (JMRP, Yahoo CFL) : un « Auto-Submitted » est ici normal, il ne l'écarte pas.
            // Seuls abuse / fraud / virus sont des plaintes. Type illisible ou INCONNU (« other »…) : jamais une plainte
            // devinée ; la relève le met en « à rattacher ». not-spam / auth-failure : sans effet.
            return in_array($m->typeArf, AnalyseArf::TYPES_PLAINTE, true) ? ClasseRetour::Hostile : ClasseRetour::AutoReponse;
        }

        if ($m->analyseEchouee) {
            return ClasseRetour::Desinscription;
        }

        if (self::demandeParLien($m)) {
            return ClasseRetour::Desinscription;
        }

        if (self::estAutoReponseDeclaree($m)) {
            return ClasseRetour::AutoReponse;
        }

        if (self::recuSurAbuse($m, $nosDomaines)) {
            return ClasseRetour::Hostile; // écrit à abuse@ : plainte (une auto-réponse déclarée a été écartée plus haut)
        }

        return null;
    }

    /** @param list<string> $nosDomaines */
    private static function recuSurAbuse(MessageBrut $m, array $nosDomaines): bool
    {
        foreach ($m->adressesLocales as $a) {
            $g = Pcre::groupes('/^abuse@([a-z0-9.-]+)$/i', trim($a, ' <>'));
            if ($g === null) {
                continue;
            }
            $hote = strtolower($g[0]);
            foreach ($nosDomaines as $d) {
                $d = strtolower(trim($d));
                if ($d !== '' && ($hote === $d || str_ends_with($hote, '.' . $d))) {
                    return true; // notre domaine (ou un sous-domaine, ex. bounce.<domaine>)
                }
            }
        }

        return false;
    }

    /** Objet d'une RÉPONSE (« Re: », « RE : », « Rép : », « AW: », « TR: », « [EXTERNE] RE: »…) : il reprend le nôtre. */
    public static function objetRepris(string $objet): bool
    {
        return Pcre::correspond(self::OBJET_REPRIS, Citation::normaliser($objet));
    }

    private static function estAutoReponseDeclaree(MessageBrut $m): bool
    {
        $auto = strtolower(trim($m->enTetes['auto-submitted'] ?? ''));
        if ($auto !== '' && $auto !== 'no') {
            return true;
        }
        if (isset($m->enTetes['x-autoreply']) || isset($m->enTetes['x-autorespond'])) {
            return true;
        }
        if (in_array(strtolower(trim($m->enTetes['precedence'] ?? '')), ['auto_reply'], true)) {
            return true;
        }

        return false;
    }

    /** L'objet entier est une demande de désinscription : c'est le lien `mailto:` de `List-Unsubscribe` (jamais une réponse « Re: »). */
    public static function demandeParLien(MessageBrut $m): bool
    {
        return Pcre::correspond(self::OBJET_LIEN, trim(Citation::normaliser($m->sujet), ' .!'));
    }

    /**
     * Un STOP (ou une menace) figure là où l'on ne sait pas qui parle : sous un en-tête de citation, dans une citation, ou près de notre pied
     * recopié sans en-tête. Si la personne n'a pas écrit d'autre STOP, une personne doit lire, jamais une règle.
     */
    public static function stopIncertain(string $corps): bool
    {
        try {
            [$ecrit, $doute] = self::lire($corps);

            return $doute && ! self::contient(Citation::normaliser($ecrit), self::MOTS_STOP);
        } catch (EchecAnalyse) {
            return true;
        }
    }

    /** La personne a écrit un mot de STOP ou de menace hors de la citation, au-dessus ou en dessous. */
    public static function arretEcrit(string $corps): bool
    {
        try {
            return self::motDArret(self::lire($corps)[0]);
        } catch (EchecAnalyse) {
            return true;
        }
    }

    /** Un mot de STOP ou de menace figure dans ce texte. */
    public static function motDArret(string $texte): bool
    {
        return self::contient(Citation::normaliser($texte), [...self::MOTS_STOP, ...self::MOTS_HOSTILES]);
    }

    /**
     * Ce que la personne a écrit (lignes normalisées, sans notre pied de page), et s'il y a un doute. L'objet, s'il est donné, est retiré des
     * lignes qui le recopient après une étiquette (« Betreff: … ») : un en-tête de citation d'une langue inconnue n'est pas de la personne.
     *
     * @return array{0: string, 1: bool}
     */
    private static function lire(string $corps, string $objet = ''): array
    {
        $parties = Citation::separer(mb_substr($corps, 0, ExtraitTexte::LIMITE));
        $ecrit = self::lignes($parties['ecrit']);
        $sansPied = Pcre::remplacer(self::PIED_PROBABLE, '', $ecrit);
        $nu = trim(Pcre::remplacer(self::OBJET_REPRIS, '', Citation::normaliser($objet)));

        return [
            $nu === '' ? $sansPied : Pcre::remplacer('/^[^:\n]{1,20}:[^\n]{0,40}' . preg_quote($nu, '/') . '$/m', '', $sansPied),
            $sansPied !== $ecrit || self::motDArret(Pcre::remplacer(self::PIED, '', self::lignes($parties['incertain']))),
        ];
    }

    /** Lignes normalisées, sans marque de citation ni ligne vide. */
    private static function lignes(string $texte): string
    {
        return implode("\n", array_filter(array_map(static fn (string $l): string => trim(Citation::normaliser($l), ' >'), explode("\n", $texte)), static fn (string $l): bool => $l !== ''));
    }

    /** @param list<string> $mots */
    private static function contient(string $texte, array $mots): bool
    {
        foreach ($mots as $mot) {
            // Début de mot seulement : « stop » n'attrape ni « desktop » ni « laptop ».
            if (Pcre::correspond('/(?<![a-z0-9])' . preg_quote($mot, '/') . '/u', $texte)) {
                return true;
            }
        }

        return false;
    }
}
