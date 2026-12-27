<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Masquage des coordonnées pour les comptes en LECTURE SEULE (plan §2.10).
 *
 * Un `viewer` doit pouvoir consulter et se repérer, pas repartir avec 665 771
 * adresses lisibles à l'écran. L'export lui est déjà fermé (`data.export`) ;
 * sans masquage, il lui suffirait de faire défiler et de recopier.
 *
 * ── Ce que le masquage N'EST PAS ─────────────────────────────────────────
 * Ce n'est pas une mesure de sécurité au sens fort : la donnée transite
 * toujours par le serveur, et qui a le droit de la lire l'a vraiment. C'est
 * une réduction d'exposition — le principe de minimisation du RGPD appliqué à
 * l'affichage. On le dit ici pour que personne ne s'en croie protégé contre un
 * accès direct à la base.
 *
 * ── Pourquoi laisser le domaine visible ──────────────────────────────────
 *
 * `p***@axion-ia.com` reste utile : un opérateur reconnaît l'entreprise et
 * peut travailler. Masquer le domaine aussi rendrait la liste illisible sans
 * rien protéger de plus — le domaine se déduit de la fiche entreprise.
 *
 * ── Ce qui n'est PAS masqué, à dessein : la joignabilité (2026-10-01) ─────
 *
 * `companies.joignabilite` / `contacts.joignabilite` (chantier D) restent
 * lisibles par un compte en lecture seule — y compris `email_interdit` (une
 * adresse s'est opposée ou a été supprimée), `email_personnel` (l'adresse est
 * une messagerie grand public ou marquée personnelle) et `email_partage`
 * (adresse de cabinet comptable ou de domiciliation portée par plusieurs
 * fiches). Choix
 * assumé (relecture sécurité R2) : ce n'est pas une COORDONNÉE (l'adresse,
 * elle, reste masquée), et le cacher ferait l'inverse de ce qu'il protège —
 * quelqu'un qui prépare une liste doit VOIR qu'une personne ne doit pas être
 * écrite. La même information se lit déjà dans les listes de suppression
 * que la console expose.
 */
final class MasquageCoordonnees
{
    public const PERMISSION = 'contacts.view_pii';

    public const MESSAGE_MASQUE = 'Cette coordonnée est masquée : laissez-la telle quelle, ou saisissez-la en entier.';

    /**
     * Les colonnes JSON qui portent des coordonnées ou une empreinte
     * d'adresse, à des EMPLACEMENTS CONNUS (relecture de la PR #261, S1 et
     * réserves 3-4) — on ne balaie pas toute clé à toute profondeur :
     *
     *  - `signals` (organisation) : `contact_channels.emails` (adresses),
     *    `contact_channels.phones` (numéros), `contact_channels.details`
     *    (CLÉS = adresses ; chaque fiche porte une `empreinte`), et
     *    `email_generic_verification.empreinte` ;
     *  - `metadata` (personne) : `email_verification.empreinte`.
     *
     * L'empreinte de vérification (`crm:emails:verifier`) est retirée : même
     * salée, elle ne doit pas permettre de CONFIRMER une adresse devinée.
     */
    private const COLONNE_SIGNAUX = 'signals';

    private const COLONNE_METADONNEES = 'metadata';

    /** Clé de la fiche de vérification rendue HORS de `signals` (fiche fédération). */
    private const CLE_VERIFICATION_GENERIQUE = 'email_generic_verification';

    /**
     * Colonnes qui portent une adresse e-mail sur les fiches rendues par l'API.
     *
     * `email` : table `contacts`. `email_generic` : table `companies`. Relevé
     * colonne par colonne le 2026-08-20 dans `information_schema.columns` de
     * `axion_crm_test_lot6` — ce sont les DEUX seules colonnes e-mail des deux
     * tables. On ne devine pas un nom de colonne, on le lit.
     */
    private const CHAMPS_EMAIL = ['email', 'email_generic'];

    /** Téléphone : la colonne `phone` existe sur `companies` ET sur `contacts`. */
    private const CHAMPS_TELEPHONE = ['phone'];

    /**
     * Colonnes qui peuvent porter le profil LinkedIn d'une PERSONNE. Masqué, il vaut `null` (jamais un lien mort) et `linkedin_masque`
     * dit qu'il existe, opposition ou pas. La page LinkedIn d'une entreprise reste visible.
     */
    private const CHAMPS_LIEN = ['linkedin_url', 'linkedin_slug', 'url', 'source_url', 'lien_evenement', 'lien_inscription'];

    /** Colonne libre des journalistes et des médias : mêmes emplacements que `signals`. */
    private const COLONNE_RESEAUX = 'socials';

    /** Clés qui, dans une donnée annexe, portent le profil sous n'importe quelle forme, identifiant nu compris. */
    private const CLES_PROFIL = ['linkedin', 'linkedin_url', 'linkedin_slug', 'linkedin_profile', 'profil_linkedin'];

    /**
     * Le lien d'une personne, sous toutes ses formes : profil public, ancien `/pub/`, `profile/view`, outils de vente et de recrutement, versions mobile
     * et courriel, adresse encodée dans une autre. Une publication ou un article porte
     * l'identifiant de son auteur ; un lien court ne dit pas où il mène : masqués aussi. Le sous-domaine est
     * borné : sans borne, un long texte sans espace coûterait le carré de sa longueur. Jamais `/company/`, `/school/`, `/showcase/`.
     */
    private const PROFIL = '~(?:https?(?::|%3A)(?:/|%2F){2})?(?:(?:[\w-]{1,63}\.){0,4}linkedin\.com(?::\d+)?(?:/|%2F)+(?:(?:mwlite|comm|m|[a-z]{2})(?:/|%2F)+)*'
        . '(?:in|pub|profile|posts|pulse|today/(?:author|posts)|sales/(?:lead|people|profile)|(?:talent|recruiter)/profile)(?:/|%2F)|lnkd\.in(?:/|%2F))[^\s"\'<>]*~i';

    /** Adresses qu'une recherche ne parcourt pas sans le droit : tout ce que {@see self::PROFIL} peut masquer (expression Postgres). */
    public const HOTES_PROFIL = '(linkedin\.com|lnkd\.in)';

    /** Ce qu'on lit à la place d'un profil, là où la réponse rend du texte. */
    public const PROFIL_MASQUE = 'linkedin.com/in/***';

    /**
     * L'utilisateur courant doit-il voir des coordonnées masquées ?
     *
     * Ferme par DÉFAUT : sans utilisateur ou sans droit, on masque. Une garde
     * dont l'état inconnu vaut « montre tout » n'est pas une garde.
     */
    public static function requis(): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return true;
        }

        return ! $user->can(self::PERMISSION);
    }

    /**
     * `pierre.durand@acme.fr` → `p***@acme.fr`
     *
     * On garde la première lettre : elle suffit à reconnaître un interlocuteur
     * déjà connu sans livrer l'adresse à qui ne la connaît pas.
     */
    public static function email(?string $email): ?string
    {
        if ($email === null || trim($email) === '') {
            return $email;
        }

        $position = mb_strrpos($email, '@');

        // Pas d'arobase : la valeur n'est pas une adresse (donnée abîmée). On
        // masque TOUT plutôt que de la laisser passer par défaut.
        if ($position === false || $position === 0) {
            return '***';
        }

        $locale = mb_substr($email, 0, $position);
        $domaine = mb_substr($email, $position);

        return mb_substr($locale, 0, 1) . '***' . $domaine;
    }

    /**
     * `+33612345678` → `+336******78`
     *
     * Les deux derniers chiffres suffisent à confirmer un numéro qu'on a déjà
     * sous les yeux — c'est la vérification qu'un lecteur seul peut avoir à
     * faire — sans permettre de le reconstituer.
     */
    public static function telephone(?string $telephone): ?string
    {
        if ($telephone === null || trim($telephone) === '') {
            return $telephone;
        }

        $valeur = trim($telephone);
        $longueur = mb_strlen($valeur);

        // Trop court pour qu'un masque partiel garde quoi que ce soit.
        if ($longueur <= 6) {
            return '***';
        }

        return mb_substr($valeur, 0, 4) . str_repeat('*', max(1, $longueur - 6)) . mb_substr($valeur, -2);
    }

    /**
     * Ce qu'un compte masqué RENVOIE tel qu'il l'a reçu n'est pas une saisie : ces champs sont retirés de l'enregistrement, pour que le masque
     * (ou le vide d'un lien masqué) ne remplace jamais la donnée. Une valeur retapée en entier reste une correction.
     *
     * @param  array<string, mixed>  $saisie
     * @param  array<string, mixed>  $enBase  les valeurs actuelles, en clair
     * @return array<string, mixed>
     */
    public static function sansRenvoisMasques(array $saisie, array $enBase): array
    {
        if (! self::requis()) {
            return $saisie;
        }
        foreach (['email' => self::email(...), 'email_generic' => self::email(...), 'phone' => self::telephone(...)] as $champ => $masque) {
            if (isset($saisie[$champ], $enBase[$champ]) && $saisie[$champ] === $masque(self::enTexte($enBase[$champ]))) {
                unset($saisie[$champ]);
            }
        }
        if (array_key_exists('linkedin_url', $saisie) && $saisie['linkedin_url'] === null && self::aMasquer('linkedin_url', $enBase['linkedin_url'] ?? null, (bool) ($enBase['personne'] ?? false))) {
            unset($saisie['linkedin_url']);
        }

        return $saisie;
    }

    /**
     * Après {@see self::sansRenvoisMasques()} : un masque qui ne correspond plus à la valeur actuelle est refusé, jamais enregistré.
     *
     * @param  array<string, mixed>  $saisie
     */
    public static function porteUnMasque(array $saisie): bool
    {
        if (! self::requis()) {
            return false;
        }
        foreach (['email', 'email_generic', 'phone'] as $champ) {
            if (is_string($saisie[$champ] ?? null) && str_contains($saisie[$champ], '**')) {
                return true;
            }
        }

        return false;
    }

    /** Un texte, sans les profils LinkedIn de personnes qu'il contient. */
    public static function sansProfil(string $texte): string
    {
        return preg_replace(self::PROFIL, self::PROFIL_MASQUE, $texte) ?? self::PROFIL_MASQUE;
    }

    /**
     * Le lien d'une personne, pour une réponse projetée à la main.
     *
     * @return array{linkedin_url: ?string, linkedin_masque?: true}
     */
    public static function lienDePersonne(?string $lien, bool $masquer): array
    {
        return $masquer && self::aMasquer('linkedin_url', $lien, true) ? ['linkedin_url' => null, 'linkedin_masque' => true] : ['linkedin_url' => $lien];
    }

    /** @param  bool  $personne  la ligne est une personne (elle porte `last_name`) : son lien est masqué quelle que soit sa forme */
    private static function aMasquer(string $champ, mixed $valeur, bool $personne): bool
    {
        return is_string($valeur) && trim($valeur) !== ''
            && ($champ === 'linkedin_slug' || ($personne && $champ === 'linkedin_url') || preg_match(self::PROFIL, $valeur) !== 0);   // `false` : le motif a abandonné, on masque
    }

    /**
     * Masque, SI le compte courant l'exige, une fiche déjà chargée — et TOUT ce
     * qui pend dessous.
     *
     * ── Pourquoi cette méthode existe (constat B12-002 / F36-006, S1) ────────
     *
     * Le masquage couvrait TROIS listes (`companies.index`, `contacts.index`,
     * `crm/contacts-hub`) et zéro fiche détaillée. Or les identifiants de
     * `companies` sont des entiers consécutifs et `GET /companies/{id}` ne
     * porte aucune permission supplémentaire (routes/api.php:138) : un `viewer`
     * lisait la liste masquée, relevait les identifiants, puis rappelait chaque
     * fiche EN CLAIR. Le masquage des listes ne coûtait donc rien.
     *
     * La leçon du constat n'est pas « il manquait un quatrième appel » mais
     * « la règle vivait dans les appelants ». Elle vit désormais ICI : un
     * appelant écrit une ligne, et n'a plus à savoir quelles colonnes portent
     * une coordonnée ni quelles relations sont chargées.
     *
     * ── Pourquoi c'est RÉCURSIF ──────────────────────────────────────────────
     *
     * `GET /companies/{id}` fait `->load(['contacts', 'tags'])`. Masquer la
     * société sans masquer `contacts` laisserait passer les coordonnées
     * NOMINATIVES — les plus sensibles des deux. On descend donc dans les
     * relations DÉJÀ chargées (jamais on n'en charge : ce serait transformer un
     * masquage en requêtes N+1).
     *
     * `$vus` coupe les cycles : `contact → company → contacts` boucle sinon
     * indéfiniment dès qu'une relation inverse est chargée.
     *
     * ⚠️ On pose l'attribut sur le modèle en mémoire : il devient « sale ». Rien
     * ne doit le SAUVEGARDER ensuite, sinon le masque remplacerait la donnée.
     * Une garde du dépôt relit la base après la requête pour l'interdire
     * (`MasquageFicheDetailleeTest`, « ne PERSISTE pas »).
     *
     * @template T
     *
     * @param  T  $fiche  modèle Eloquent, collection, tableau — ou null
     * @return T la même instance, mutée sur place
     */
    public static function masquerSiRequis(mixed $fiche): mixed
    {
        if ($fiche === null || ! self::requis()) {
            return $fiche;
        }

        $vus = [];
        self::masquer($fiche, $vus);

        return $fiche;
    }

    /**
     * Masque, SI le compte courant l'exige, une charge déjà PROJETÉE EN TABLEAU.
     *
     * ── Pourquoi une seconde porte d'entrée ─────────────────────────────────
     *
     * `masquerSiRequis()` mute des OBJETS en place. Une projection en tableau
     * associatif — ce que font `CandidatesController::present()`,
     * `PersonTimelineController` et `GlobalSearchController` — ne contient que
     * des chaînes : `foreach` les copie, et une mutation « en place » y est un
     * NO-OP silencieux. Passer un tableau à `masquerSiRequis()` ne masquerait
     * donc rien, sans lever la moindre erreur. On rend ici une NOUVELLE valeur,
     * ce qui rend l'oubli visible : ignorer le retour laisse la donnée en clair
     * de façon évidente à la lecture.
     *
     * La liste des colonnes reste UNE seule (`CHAMPS_EMAIL`,
     * `CHAMPS_TELEPHONE`) : ajouter demain une colonne de coordonnée couvre les
     * deux portes d'un coup.
     *
     * @param  array<array-key, mixed>  $donnees
     * @return array<array-key, mixed>
     */
    public static function masquerTableauSiRequis(array $donnees): array
    {
        if (! self::requis()) {
            return $donnees;
        }

        return self::masquerTableau($donnees, 0, '');
    }

    /**
     * @param  array<array-key, mixed>  $donnees
     * @param  int|string  $parent  la clé qui porte ce tableau : les éléments d'une liste la gardent
     * @return array<array-key, mixed>
     */
    private static function masquerTableau(array $donnees, int $profondeur, int|string $parent): array
    {
        // Un tableau ne peut pas boucler sur lui-même en PHP (copie à
        // l'affectation), mais une charge absurdement imbriquée coûterait la
        // pile. 12 niveaux : la plus profonde de ce dépôt en compte 3.
        if ($profondeur > 12) {
            return $donnees;
        }

        foreach ($donnees as $cle => $valeur) {
            if ($cle === self::COLONNE_SIGNAUX || $cle === self::COLONNE_RESEAUX) {
                $donnees[$cle] = self::signaux($valeur);

                continue;
            }
            if ($cle === self::COLONNE_METADONNEES) {
                $donnees[$cle] = self::metadonnees($valeur);

                continue;
            }
            if ($cle === self::CLE_VERIFICATION_GENERIQUE) {
                $donnees[$cle] = self::sansEmpreinte($valeur);

                continue;
            }
            if (is_array($valeur)) {
                $donnees[$cle] = self::masquerTableau($valeur, $profondeur + 1, is_string($cle) ? $cle : $parent);

                continue;
            }

            // Un modèle ou une ligne brute posée dans un tableau : la porte
            // « objet » sait déjà le faire, et elle mute en place.
            if (is_object($valeur)) {
                $vus = [];
                self::masquer($valeur, $vus);

                continue;
            }

            if (in_array($cle, self::CHAMPS_EMAIL, true)) {
                $donnees[$cle] = self::email(self::enTexte($valeur));
            } elseif (in_array($cle, self::CHAMPS_TELEPHONE, true)) {
                $donnees[$cle] = self::telephone(self::enTexte($valeur));
            } elseif (in_array($cle, self::CHAMPS_LIEN, true)) {
                if (self::aMasquer($cle, $valeur, array_key_exists('last_name', $donnees))) {
                    $donnees[$cle] = null;
                    $donnees['linkedin_masque'] = true;
                }
            } elseif (is_string($valeur)) {
                $donnees[$cle] = self::annexe(is_string($cle) ? $cle : $parent, $valeur);
            }
        }

        return $donnees;
    }

    /**
     * @param  array<int, true>  $vus  identités d'objets déjà traitées
     */
    private static function masquer(mixed $noeud, array &$vus): void
    {
        // Collection Eloquent, tableau de modèles, paginateur déjà déballé…
        if (is_iterable($noeud)) {
            foreach ($noeud as $element) {
                self::masquer($element, $vus);
            }

            return;
        }

        // Ligne brute d'un `DB::table(...)->get()` : un `stdClass`, mutable en
        // place comme un modèle. La moitié des points d'API nominatifs de ce
        // dépôt n'utilisent PAS Eloquent (`GlobalSearchController`,
        // `PersonTimelineController`, `AudiencesController::members`) — sans
        // cette branche, `masquerSiRequis` les traversait SANS RIEN FAIRE et
        // rendait un vert silencieux. C'est très exactement la forme de panne
        // que le constat B12-002 décrit : une pièce correcte, non appelée là
        // où il fallait — ou appelée, et sans effet.
        if ($noeud instanceof \stdClass) {
            $identite = spl_object_id($noeud);
            if (isset($vus[$identite])) {
                return;
            }
            $vus[$identite] = true;

            foreach (self::CHAMPS_EMAIL as $champ) {
                // `property_exists` et non `isset` : une colonne sélectionnée
                // mais NULLE existe, et `isset` la dirait absente.
                if (property_exists($noeud, $champ)) {
                    $noeud->{$champ} = self::email(self::enTexte($noeud->{$champ}));
                }
            }

            foreach (self::CHAMPS_TELEPHONE as $champ) {
                if (property_exists($noeud, $champ)) {
                    $noeud->{$champ} = self::telephone(self::enTexte($noeud->{$champ}));
                }
            }

            foreach (self::CHAMPS_LIEN as $champ) {
                if (self::aMasquer($champ, $noeud->{$champ} ?? null, property_exists($noeud, 'last_name'))) {
                    $noeud->{$champ} = null;
                    $noeud->linkedin_masque = true;
                }
            }

            foreach ([self::COLONNE_SIGNAUX, self::COLONNE_RESEAUX] as $colonne) {
                if (property_exists($noeud, $colonne)) {
                    $noeud->{$colonne} = self::signaux($noeud->{$colonne});
                }
            }
            if (property_exists($noeud, self::COLONNE_METADONNEES)) {
                $noeud->{self::COLONNE_METADONNEES} = self::metadonnees($noeud->{self::COLONNE_METADONNEES});
            }
            // Tout autre texte : titre, contenu ou note d'un échange, message d'erreur, charge JSON.
            foreach (get_object_vars($noeud) as $champ => $valeur) {
                if (is_string($valeur)) {
                    $noeud->{$champ} = self::texteOuJson($valeur);
                }
            }

            return;
        }

        if (! $noeud instanceof Model) {
            return;
        }

        $identite = spl_object_id($noeud);
        if (isset($vus[$identite])) {
            return; // déjà masqué : relation inverse, on ne boucle pas
        }
        $vus[$identite] = true;

        // `getAttributes()` et non `getAttribute()` : on ne veut toucher que
        // les colonnes RÉELLEMENT présentes. Poser `email` sur une société
        // ajouterait une clé inventée au JSON de la réponse.
        $attributs = $noeud->getAttributes();

        foreach (self::CHAMPS_EMAIL as $champ) {
            if (array_key_exists($champ, $attributs)) {
                $noeud->setAttribute($champ, self::email(self::enTexte($noeud->getAttribute($champ))));
            }
        }

        foreach (self::CHAMPS_TELEPHONE as $champ) {
            if (array_key_exists($champ, $attributs)) {
                $noeud->setAttribute($champ, self::telephone(self::enTexte($noeud->getAttribute($champ))));
            }
        }

        foreach (self::CHAMPS_LIEN as $champ) {
            if (self::aMasquer($champ, $attributs[$champ] ?? null, array_key_exists('last_name', $attributs))) {
                $noeud->setAttribute($champ, null);
                $noeud->setAttribute('linkedin_masque', true);
            }
        }
        // Toute autre colonne, texte ou JSON : la valeur brute, comme pour une ligne brute.
        $noeud->setRawAttributes(array_map(static fn (mixed $brut): mixed => match (true) {
            is_string($brut) => self::texteOuJson($brut),
            is_array($brut) => self::sansProfils($brut),
            default => $brut,
        }, $noeud->getAttributes()));

        // Relations DÉJÀ chargées uniquement — `getRelations()` ne déclenche
        // aucune requête. `tags` n'a aucune colonne de coordonnée : la descente
        // y est un passage à vide, pas une erreur.
        foreach ([self::COLONNE_SIGNAUX, self::COLONNE_RESEAUX] as $colonne) {
            if (array_key_exists($colonne, $attributs)) {
                $noeud->setAttribute($colonne, self::signaux($noeud->getAttribute($colonne)));
            }
        }
        if (array_key_exists(self::COLONNE_METADONNEES, $attributs)) {
            $noeud->setAttribute(self::COLONNE_METADONNEES, self::metadonnees($noeud->getAttribute(self::COLONNE_METADONNEES)));
        }

        foreach ($noeud->getRelations() as $relation) {
            self::masquer($relation, $vus);
        }
    }

    /**
     * `signals` d'une organisation, masqué : adresses et numéros des canaux,
     * CLÉS de `details` (des adresses), empreintes de vérification. Accepte le
     * tableau (modèle casté) ou le texte JSON (ligne brute) et rend la même
     * forme. Toute autre clé est rendue telle quelle.
     */
    private static function signaux(mixed $valeur): mixed
    {
        return self::surJson($valeur, static function (array $signals): array {
            $signals = self::sansProfils($signals);
            if (array_key_exists(self::CLE_VERIFICATION_GENERIQUE, $signals)) {
                $signals[self::CLE_VERIFICATION_GENERIQUE] = self::sansEmpreinte($signals[self::CLE_VERIFICATION_GENERIQUE]);
            }
            $canaux = $signals['contact_channels'] ?? null;
            if (! is_array($canaux)) {
                return $signals;
            }
            if (is_array($canaux['emails'] ?? null)) {
                $canaux['emails'] = array_map(static fn (mixed $e): ?string => self::email(self::enTexte($e)), $canaux['emails']);
            }
            if (is_array($canaux['phones'] ?? null)) {
                $canaux['phones'] = array_map(static fn (mixed $t): ?string => self::telephone(self::enTexte($t)), $canaux['phones']);
            }
            if (is_array($canaux['details'] ?? null)) {
                $details = [];
                foreach ($canaux['details'] as $adresse => $fiche) {
                    // Deux adresses peuvent se masquer pareil (`j***@x.fr`) :
                    // la seconde garde sa fiche sous une clé suffixée.
                    $cle = (string) self::email((string) $adresse);
                    $n = 2;
                    while (array_key_exists($cle, $details)) {
                        $cle = self::email((string) $adresse) . ' (' . $n++ . ')';
                    }
                    $details[$cle] = self::sansEmpreinte($fiche);
                }
                $canaux['details'] = $details;
            }
            $signals['contact_channels'] = $canaux;

            return $signals;
        });
    }

    /** `metadata` d'une personne, sans l'empreinte de sa fiche de vérification. */
    private static function metadonnees(mixed $valeur): mixed
    {
        return self::surJson($valeur, static function (array $meta): array {
            $meta = self::sansProfils($meta);
            if (array_key_exists('email_verification', $meta)) {
                $meta['email_verification'] = self::sansEmpreinte($meta['email_verification']);
            }

            return $meta;
        });
    }

    /**
     * Une donnée annexe (colonne JSON, détail du journal) sans aucun profil, à toute profondeur.
     *
     * @param  array<array-key, mixed>  $donnees
     * @param  int|string  $parent  la clé qui porte ce tableau : les éléments d'une liste la gardent
     * @return array<array-key, mixed>
     */
    public static function sansProfils(array $donnees, int|string $parent = ''): array
    {
        foreach ($donnees as $cle => $v) {
            $porteuse = is_string($cle) ? $cle : $parent;
            $donnees[$cle] = match (true) {
                is_array($v) => self::sansProfils($v, $porteuse),
                is_string($v) => self::annexe($porteuse, $v),
                default => $v,
            };
        }

        return $donnees;
    }

    /** Un texte rangé sous cette clé : l'identifiant nu y est masqué comme le lien complet. */
    private static function annexe(int|string $cle, string $valeur): string
    {
        return in_array(strtolower((string) $cle), self::CLES_PROFIL, true) && LinkedinSlug::normalize($valeur) !== null ? self::PROFIL_MASQUE : self::sansProfil($valeur);
    }

    /** Une valeur brute de la base : du JSON y est lu comme du JSON, et rendu tel quel si rien n'y est masqué. */
    private static function texteOuJson(string $valeur): string
    {
        // En objets d'abord : `{}` reste `{}`. PHP y refuse une clé qui commence par un caractère nul : second essai en tableaux.
        $lu = preg_match('/^\s*[\[{"]/', $valeur) === 1 ? (json_decode($valeur) ?? json_decode($valeur, true)) : null;
        if ($lu === null) {
            return self::sansProfil($valeur);
        }
        $change = false;
        $masque = self::noeudJson($lu, '', $change);

        return $change ? (json_encode($masque, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) ?: self::PROFIL_MASQUE) : $valeur;
    }

    /** Un nœud de JSON décodé, clés comprises. Un nombre hors limites, que JSON ne sait pas réécrire, devient `null`. */
    private static function noeudJson(mixed $noeud, string $parent, bool &$change): mixed
    {
        if (is_string($noeud)) {
            $masque = self::annexe($parent, $noeud);
            $change = $change || $masque !== $noeud;

            return $masque;
        }
        if (! is_array($noeud) && ! $noeud instanceof \stdClass) {
            return is_float($noeud) && is_infinite($noeud) ? null : $noeud;
        }
        $lu = [];
        foreach ((array) $noeud as $cle => $element) {
            $nom = $base = is_int($cle) ? $cle : self::sansProfil($cle);
            $change = $change || $nom !== $cle;
            for ($n = 2; array_key_exists($nom, $lu); $n++) {
                $nom = "{$base} ({$n})";   // deux clés masquées pareil : aucune valeur perdue
            }
            $lu[$nom] = self::noeudJson($element, is_int($cle) ? $parent : $cle, $change);
        }

        return is_array($noeud) ? $lu : (object) $lu;
    }

    /** Une fiche de vérification, sans son `empreinte`. */
    private static function sansEmpreinte(mixed $fiche): mixed
    {
        if (is_array($fiche)) {
            unset($fiche['empreinte']);
        }

        return $fiche;
    }

    /**
     * Applique `$f` à un tableau, ou à un texte JSON décodé puis réencodé.
     *
     * @param  callable(array<array-key, mixed>): array<array-key, mixed>  $f
     */
    private static function surJson(mixed $valeur, callable $f): mixed
    {
        if (is_array($valeur)) {
            return $f($valeur);
        }
        if (is_string($valeur)) {
            $decode = json_decode($valeur, true);

            return is_array($decode) ? json_encode($f($decode), JSON_UNESCAPED_UNICODE) : $valeur;
        }

        return $valeur;
    }

    /**
     * Une colonne de coordonnée peut remonter autre chose qu'une chaîne (cast,
     * donnée abîmée). `email()` et `telephone()` sont typés `?string` : sans ce
     * passage, un entier lèverait un TypeError EN PLEINE RÉPONSE et le 500
     * masquerait… le masquage.
     */
    private static function enTexte(mixed $valeur): ?string
    {
        if ($valeur === null) {
            return null;
        }

        return is_scalar($valeur) ? (string) $valeur : '***';
    }
}
