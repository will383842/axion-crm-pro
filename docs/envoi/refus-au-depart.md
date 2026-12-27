# Personne qui a refusé, connue sous une autre fiche : ce que fait la garde, et ses limites

Code : `backend/app/Envoi/Gardes/RessembleAUnRefus.php`. Elle sert deux fois : au choix des destinataires, puis juste avant chaque départ.

## Ce qu'elle fait

Un refus suit l'adresse qui l'a donné. La garde cherche donc si le destinataire ressemble à une personne du **même espace** qui a refusé sous une autre
fiche. Au doute, l'envoi est **retenu** et compté à part (« Ressemble à une personne qui a refusé, à vérifier »). Aucun refus n'est inscrit à son nom.

Sont tenus pour la même personne :
- le même nom et un même numéro (« ß » et « ss » restent deux personnes) ;
- un même **portable** et un nom contenu dans l'autre : nom marital, « Dr », nom de famille seul ;
- le même profil LinkedIn. Une valeur sans « /in/ » (« inconnu », « néant ») n'est jamais un profil ;
- deux fiches réunies par une fusion ;
- la fiche contact reliée à un journaliste, ou à un abonné de la lettre, reconnu par l'un des moyens ci-dessus.

Un champ qui porte deux numéros est lu numéro par numéro, dans toutes les tables. Une demande d'effacement compte aussi quand la fiche n'a gardé que
l'empreinte de l'adresse.

## En cas de panne

- **Au choix des destinataires** : le choix est refusé, aucun destinataire n'est rendu.
- **Au départ** : rien ne part, le serveur d'envoi n'est pas appelé, l'inscription reste active. Le cycle s'arrête au premier échec et une alerte
  critique `envoi.refus_illisibles` est écrite, une par heure et par espace. L'inscription en échec attend une heure de plus ; les autres sont reprises au
  cycle suivant.
- **Code servi avant la migration `2026_12_27_000898`** : même effet, l'envoi est retenu jusqu'à ce qu'elle soit jouée.

## Limites connues

1. **STOP reçu entre la réservation et l'injection.** La garde lit les refus au moment de réserver le message, puis le message est remis au serveur.
   - STOP donné par **l'adresse qui va recevoir** : relu une dernière fois juste avant la remise, le message ne part pas.
   - STOP donné pendant ce court intervalle par **une autre adresse de la même personne** : il n'est pas relu. Ce message-là peut partir ; tous les
     suivants sont retenus. Le STOP lui-même est inscrit normalement, il n'est jamais perdu.
   - Un message réservé dont la remise n'a pas eu lieu, repris plus tard, repasse par la garde.
   - Un message déjà accepté par le serveur ne se rappelle pas.
2. **L'estimation de l'assistant n'est pas le compte final.**
   - Cible « liste », « audience » ou « étiquette », ou avec « Exclure aussi » : l'assistant joue le vrai choix des destinataires, ces doutes compris, mais
     s'arrête au bout de quelques secondes ou de quelques lots. Il dit alors « au moins N sur M examinés ».
   - Cible « tous » ou une fiche seule, sans « Exclure aussi » : il ne retire que les adresses opposées. Les personnes retenues par un doute n'y sont **pas**
     déduites : le nombre affiché peut être trop haut.
   - Dans tous les cas, un refus reçu ensuite compte. Seuls font foi le compte de la préparation, puis la relecture à chaque départ.
3. **Ce que la garde ne voit pas** : un nom entièrement changé sans profil commun ; un nom contenu dans l'autre quand le numéro commun est un fixe
   (standard partagé) ; une fiche sans nom ; deux fiches sans numéro, profil ni fusion en commun.
4. **Elle peut retenir à tort** deux proches qui partagent un portable et un nom de famille, quand l'une des fiches n'a pas de prénom. C'est voulu : un
   envoi retenu se rattrape, un message à qui a refusé non.
