# Boîtes e-mail reliées (EM-15, EM-16) : avant l'allumage

Livré **éteint**. Chacun peut relier SA boîte Gmail ou Zoho pour retrouver au registre des envois les e-mails qu'il a envoyés à des contacts déjà
présents dans le CRM. Code : `backend/app/Crm/SuiviBoites/`. Écran : « Mon compte et sécurité », carte « Ma boîte e-mail », absente tant que c'est éteint.

## Ce qu'il faut faire, dans l'ordre

1. **Créer la clé**, une seule fois, sur le serveur : `echo "base64:$(openssl rand -base64 32)"`. La poser dans `CRM_SUIVI_BOITES_KEY`, jamais dans le dépôt,
   et la garder avec les autres secrets. Elle doit être différente de `APP_KEY` : la même valeur est refusée.
   `ENVOI_CLE_EMPREINTE_PERSONNES` (déjà demandée par le registre) doit aussi être posée.
2. **Faire publier la mention de confidentialité par le site** (décision et relecture du responsable du projet). Elle dit au moins : les membres de l'équipe
   peuvent relier leur boîte professionnelle ; pour une personne déjà présente dans le CRM, la date et l'objet des e-mails qui lui ont été envoyés sont
   gardés, chiffrés, et le texte seulement si l'auteur l'a choisi ; les messages reçus ne sont pas lus ; comment demander l'accès, l'effacement ou s'opposer.
   Mettre aussi à jour le registre des traitements.
3. **Prévenir les utilisateurs** : on relie une boîte professionnelle, avec un mot de passe d'application (double authentification active chez Google ou Zoho),
   jamais son mot de passe habituel.
4. **Activer** : `CRM_SUIVI_BOITES_ACTIF=true`, puis déployer (un simple redémarrage ne relit pas l'environnement).
5. **Essayer avec une seule boîte** : brancher, vérifier « Branchée », une ligne `boite_externe` au registre, puis débrancher.

## Quand la boîte est-elle lue ?

- quand on la branche, et avec « Lire maintenant » ou « Réessayer » ;
- quand une campagne est lancée dans l'espace : la lecture part en file, sans effet sur le lancement ;
- avec `php artisan crm:suivi-boites-relever --workspace=<identifiant>`.

**Aucune planification n'est active.** Une lecture régulière serait une ligne à ajouter dans `backend/routes/console.php` (avec NR-07 et NR-08), après l'essai.

## Ce qui est garanti

| Sujet | Règle |
|---|---|
| Dans la boîte | `EXAMINE` et `BODY.PEEK` seulement, dossier des messages envoyés ; rien n'est marqué lu, déplacé ou modifié |
| Hôtes | `imap.gmail.com`, `imap.zoho.eu`, `imappro.zoho.eu`, `imap.zoho.com`, `imappro.zoho.com` ; port 993, certificat vérifié |
| Mot de passe | chiffré par `CRM_SUIVI_BOITES_KEY`, lu en mémoire au moment de la connexion, jamais rendu ni journalisé ; effacé au débranchement |
| Destinataires | inconnu du CRM, opposé ou effacé : rien n'est écrit, pas même dans un journal |
| Qui voit quoi | le titulaire de la boîte voit l'objet et le texte ; toute autre personne, propriétaire de l'espace compris, n'a ni l'un ni l'autre |
| Demande d'accès | l'export fait par une autre personne que le titulaire montre la ligne sans l'objet : pour répondre à la personne, le titulaire doit fournir l'objet |
| Doublons | clé `sha256(message_id \| empreinte_destinataire)`, unique par espace |
| Envois | rien ne part, aucun plafond consommé, aucune séquence touchée |
| Mot de passe refusé | arrêt jusqu'à une nouvelle saisie |
| Boîte qui ne répond pas | point rouge et cloche pour son propriétaire ; au plus trois demandes automatiques de suite, puis « Réessayer » |

Au branchement, les 30 derniers jours sont repris (`DepotSuiviBoites::HISTORIQUE_JOURS`). Un message de plus de 256 Ko garde son objet, pas son texte.
Le texte est limité à 4 000 caractères.

## Éteindre, changer la clé

- Éteindre : `CRM_SUIVI_BOITES_ACTIF=false`. Plus rien n'est lu ; chacun peut encore débrancher sa boîte ; le registre reste.
- Clé perdue ou changée : les mots de passe ne s'ouvrent plus et la lecture s'arrête sans rien écrire. Chacun saisit de nouveau le sien. Le registre
  n'en dépend pas : ses contenus sont chiffrés par la clé de chaque personne.
- Un compte fermé ou sorti de l'espace n'est plus lu.
