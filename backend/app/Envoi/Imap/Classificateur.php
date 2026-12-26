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
 *  2c. demande de validation d'un filtre anti-spam ({@see DemandeValidation}) : jamais si un mot d'arrêt est écrit, jamais au doute ;
 *  3. auto-réponse déclarée par en-tête normalisé (RFC 3834 : Auto-Submitted, X-Autoreply, Precedence: auto_reply) ;
 *  3b. message reçu sur abuse@ : plainte ;
 *  3c. auto-réponse devinée (objet « absent », « congé », « accusé de réception » ; `Precedence: bulk/junk`) dont le
 *     texte est LONG (plus de 40 caractères) : classée en absence AVANT la recherche d'un STOP, car un message
 *     d'absence ou un accusé cite souvent « se désinscrire » dans son pied de page, et un faux STOP arrêterait toute
 *     l'entreprise (D1). Un texte COURT (« STOP ») sous un objet d'absence reste un STOP : prudence. Tout mot d'arrêt d'un texte long,
 *     hors des formules connues d'un pied de page, est un DOUTE ;
 *  4. STOP / désinscription (mots-clés fr/en, texte ÉCRIT par la personne seulement, voir `Citation`) : STOP PRIME ;
 *  5. hostile (menace, avocat, « porter plainte »…) — traité comme une plainte ;
 *  5b. DOUTE : un mot d'arrêt qu'on ne peut attribuer avec certitude, ni à la personne ni à nous (citation, notre objet, objet repris ou
 *     décodé) = réponse humaine, relue par une personne, relances suspendues. Mieux vaut un doute de trop qu'une règle de plus ;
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

    /** Demande EXACTE : l'objet entier (le lien `mailto:` écrit « STOP », certaines messageries le leur) ou tout le texte écrit. */
    private const DEMANDE = '/^(stop|unsubscribe( me)?|desinscription|((me|se) )?desinscrire|desinscrivez.moi|desabonnement|((me|se) )?desabonner|desabonnez.moi|remove( me)?)( svp| merci| please)*$/';

    /**
     * Notre lien de pied de page : TOUJOURS avec son adresse, celle de la page de désinscription (route `envoi.desinscription.page`, parfois
     * réécrite par une passerelle : « %2F »). Elle peut être à la ligne suivante, introduite par « : » ou « < » seulement. Tout autre
     * « Se désinscrire », même suivi du site d'une signature, a pu être écrit par la personne.
     */
    private const PIED = self::LIEN . '\S*?(?:/|%2f)desinscription(?:/|%2f)\S+[^a-z0-9\n]*$#m';

    /** Le même avec n'importe quelle adresse (passerelle qui réécrit tout) : hors citation reconnue, un doute au lieu d'un STOP. */
    private const PIED_PROBABLE = self::LIEN . '\S+[^a-z0-9\n]*$#m';

    private const LIEN = '#^[^a-z0-9\n]*+se desinscrire(?:[^a-z0-9\n]*+|[^a-z0-9\n:<]*+[:<][^a-z0-9\n]*+\n[^a-z0-9\n]*+|[^a-z0-9\n]*+\n[^a-z0-9\n:<]*+[:<][^a-z0-9\n]*+)https?:';

    /** Objet d'une réponse ou d'un transfert : une étiquette de quatre lettres au plus (« Re: », « RES: », « TR: »), après celles d'une passerelle. */
    private const OBJET_REPRIS = '/^\W*((\[[^\]]{0,40}\]|\([^)]{0,40}\)|extern\w*+|spam)\W*)*([a-z]{1,4}|reponse)(\[\d+\])? ?:/';

    /** Ce qu'écrit une vraie réponse automatique : un objet décodé, seul, ne suffit pas à en faire une. */
    private const MOTS_ABSENCE = [
        'absen', 'conge', 'vacance', 'de retour', 'mon retour', 'bien ete recu', 'bien recu', 'automati', 'away', 'out of', 'on leave', 'vacation',
        'holiday', 'be back', 'return', 'received', 'maternite', 'deplacement',
    ];

    /** Formules de pied de page d'une réponse automatique (D1) : elles parlent de SES lettres, pas de nos envois. Rien d'autre n'est toléré. */
    private const FORMULES_PIED = '/\b(pour vous (desinscrire|desabonner)|to unsubscribe|vous pouvez demander a ne plus recevoir|please stop by)\b|\bunsubscribe ?: ?(?=https?:)/';

    /** Ce qu'une messagerie ajoute seule sous une demande : cela n'est pas « écrit ». */
    private const AJOUTS_MESSAGERIE = '/^(envoye (de|depuis|a partir de) |sent from |get outlook |telecharge[rz] outlook |--$|.*(automatically generated|genere automatiquement))[^\n]*$/m';

    /** Taille au-delà de laquelle un objet n'apprend plus rien. */
    private const OBJET_MAX = 1000;

    /** Au-delà, un message à objet d'absence est une vraie réponse automatique (D1) ; en dessous, c'est peut-être un STOP. */
    private const TEXTE_COURT_MAX = 40;

    /**
     * @param  list<string>  $nosDomaines  domaines d'envoi de l'espace : seuls leurs `abuse@` valent plainte
     *                                     (liste vide = aucun `abuse@` reconnu : jamais de plainte devinée)
     */
    public static function classer(MessageBrut $m, array $nosDomaines = []): ClasseRetour
    {
        return self::juger($m, $nosDomaines)['classe'];
    }

    /**
     * Le jugement complet. `doute` (toujours avec « réponse humaine ») : à relire, relances suspendues. `exact` : la personne n'a écrit QUE sa
     * demande d'arrêt ; sans envoi reconnu, c'est la seule désinscription qui oppose.
     *
     * @param  list<string>  $nosDomaines
     * @param  bool  $validation  faux : une demande de validation n'est pas cherchée (message rattaché à aucun envoi)
     * @return array{classe: ClasseRetour, doute: bool, exact: bool}
     */
    public static function juger(MessageBrut $m, array $nosDomaines = [], bool $validation = true): array
    {
        try {
            $classe = $validation && ! self::demandeParLien($m) && ! self::recuSurAbuse($m, $nosDomaines) && DemandeValidation::reconnaitre($m) !== null ? ClasseRetour::ValidationDemandee : self::parEnTetes($m, $nosDomaines);
            [$classe, $doute] = $classe !== null ? [$classe, false] : self::parTexte($m);

            return ['classe' => $classe, 'doute' => $doute, 'exact' => $classe === ClasseRetour::Desinscription && ! $m->analyseEchouee && self::demandeExacte($m)];
        } catch (EchecAnalyse) {
            return ['classe' => ClasseRetour::Desinscription, 'doute' => false, 'exact' => false]; // prudence : jamais « réponse humaine » sur un échec d'analyse
        }
    }

    /** @return array{0: ClasseRetour, 1: bool} */
    private static function parTexte(MessageBrut $m): array
    {
        if (! mb_check_encoding($m->corps . $m->sujet, 'UTF-8')) {
            throw new EchecAnalyse('Texte non UTF-8.');
        }
        [$lignes, $citeDouteux] = self::lire($m->corps);
        $ecrit = Citation::normaliser($lignes);
        $objet = self::objet($m);
        $repris = self::objetRepris($m->sujet);
        $arret = self::motDArret($ecrit);
        $absence = ! $repris && self::contient($objet, self::OBJETS_AUTO)
            && (! $m->objetDecode || $arret || $citeDouteux || self::contient($ecrit, self::MOTS_ABSENCE));
        $masse = in_array(strtolower(trim($m->enTetes['precedence'] ?? '')), ['bulk', 'junk'], true);

        if (($absence || $masse) && mb_strlen(trim($ecrit)) > self::TEXTE_COURT_MAX) {
            // Absence / accusé : jamais un STOP ni une plainte (D1), au pire un doute.
            $doute = $citeDouteux || ($m->objetDecode ? $arret : self::motDArret(Pcre::remplacer(self::FORMULES_PIED, ' ', $ecrit)));

            return [$doute ? ClasseRetour::ReponseHumaine : ClasseRetour::AutoReponse, $doute];
        }
        // Un mot d'arrêt écrit oppose, sauf s'il peut venir de notre objet. L'objet ne parle pour la personne que si elle l'a écrit, en clair.
        $sien = self::sansNotreObjet($ecrit, $objet);
        $objetEcrit = $repris || $absence || $m->objetDecode ? '' : $objet;
        foreach ([[self::MOTS_STOP, ClasseRetour::Desinscription], [self::MOTS_HOSTILES, ClasseRetour::Hostile]] as [$mots, $classe]) {
            // Le MÊME mot, aussi dans le texte d'origine : `$sien` a perdu la ponctuation (« en savoir plus, recevoir… » n'est pas « plus recevoir »).
            $ecrits = array_filter($mots, static fn (string $mot): bool => self::contient($ecrit, [$mot]));
            if (self::contient($sien, array_values(str_replace('-', ' ', $ecrits))) || self::contient($objetEcrit, $mots)) {
                return [$classe, false];
            }
        }
        // Dernier regard sans les signes de mise en valeur (« ne *plus *me contacter ») : n'oppose jamais. « , . ; : » restent.
        if ($citeDouteux || $arret || self::motDArret($objet) || self::motDArret(Pcre::remplacer('~[*_/"«»“”‘ʼ\x{200B}\x{2010}-\x{2015}]+~u', ' ', $ecrit))) {
            return [ClasseRetour::ReponseHumaine, true];
        }

        return [$absence || $masse ? ClasseRetour::AutoReponse : ClasseRetour::ReponseHumaine, false];
    }

    private static function objet(MessageBrut $m): string
    {
        return Citation::normaliser(mb_substr($m->sujet, 0, self::OBJET_MAX));
    }

    /**
     * Le texte écrit, sans les suites de deux mots qui figurent aussi dans l'objet : quels que soient le préfixe, l'en-tête ou la coupure de
     * ligne qui l'entourent, un mot d'arrêt qui disparaît ici peut venir de nous. Sert à cette seule question : rien n'est retiré ailleurs.
     */
    private static function sansNotreObjet(string $ecrit, string $objet): string
    {
        $mots = Pcre::decouper('/[^a-z0-9]+/', trim($ecrit));
        $nous = Pcre::decouper('/[^a-z0-9]+/', trim($objet));
        $paires = [];
        foreach ($nous as $i => $mot) {
            $paires[$mot . ' ' . ($nous[$i + 1] ?? '')] = true;
        }
        $a_nous = [];
        foreach ($mots as $i => $mot) {
            if (isset($mots[$i + 1], $paires[$mot . ' ' . $mots[$i + 1]])) {
                $a_nous[$i] = $a_nous[$i + 1] = true;
            }
        }

        return implode(' ', array_map(static fn (string $mot, int $i): string => isset($a_nous[$i]) ? '|' : $mot, $mots, array_keys($mots)));
    }

    /** Tout ce que la personne a écrit est une demande d'arrêt : le texte entier, ou l'objet entier sans autre texte que celui de la messagerie. */
    private static function demandeExacte(MessageBrut $m): bool
    {
        $texte = trim(Citation::normaliser(Pcre::remplacer(self::AJOUTS_MESSAGERIE, '', self::lire($m->corps)[0])), ' .!_-');

        return Pcre::correspond(self::DEMANDE, $texte)
            || (self::demandeParLien($m) && ($texte === '' || self::estAutoReponseDeclaree($m)));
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
        return Pcre::correspond(self::OBJET_REPRIS, Citation::normaliser(mb_substr($objet, 0, self::OBJET_MAX)));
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
        return Pcre::correspond(self::DEMANDE, trim(self::objet($m), ' .!'));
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

    /** @return array{0: string, 1: bool} ce que la personne a écrit (lignes normalisées, sans notre pied de page), et s'il y a un doute */
    private static function lire(string $corps): array
    {
        $parties = Citation::separer(mb_substr($corps, 0, ExtraitTexte::LIMITE));
        $ecrit = self::lignes($parties['ecrit']);
        $sansPied = Pcre::remplacer(self::PIED_PROBABLE, '', $ecrit);

        return [$sansPied, $sansPied !== $ecrit || self::motDArret(Pcre::remplacer(self::PIED, '', self::lignes($parties['incertain'])))];
    }

    /**
     * Lignes normalisées, sans marque de citation ni ligne vide. Le gras de Gmail et de Thunderbird (« ne *plus* me contacter »), les accents mis
     * pour une apostrophe et le trait d'union insécable ne cachent pas un mot d'arrêt ; la ponctuation, elle, reste.
     */
    private static function lignes(string $texte): string
    {
        $texte = Pcre::remplacer('/(?<![\w*])([*_])(\S(?:[^*_\n]*\S)?)\1(?![\w*])/u', '$2', strtr($texte, ['´' => "'", '`' => "'", "\u{2011}" => '-']));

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
