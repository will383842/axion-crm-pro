# Personne qui a refusé, connue sous une autre fiche : ce que fait la garde, et ses limites

Code : `backend/app/Envoi/Gardes/RessembleAUnRefus.php`. Elle sert deux fois : au choix des destinataires, puis juste avant chaque départ.

## Ce qu'elle fait

Un refus suit l'adresse qui l'a donné. La garde cherche donc si le destinataire ressemble à une personne du **même espace** qui a refusé sous une autre
fiche. Au doute, l'envoi est **retenu** et compté à part (« Ressemble à une personne qui a refusé, à vérifier »). Aucun refus n'est inscrit à son nom.

Sont tenus pour la même personne :
- le même nom et un même numéro, titres ôtés (« Dr », « Me », « Pr »…), fixe ou portable. « ß » et « ss » restent deux personnes ;
- un même **portable** et un nom contenu dans l'autre (nom marital, nom de famille seul), ou écrit collé d'un côté et séparé de l'autre
  (« Le Goff » / « Legoff », « Jean-Paul » / « Jeanpaul »), ou avec « ue » pour « ü » ;
- le même profil LinkedIn, en URL ou écrit nu (« zoe-fictif-1a2b3c »). Un faux mot (« inconnu », « néant », « aucun »…) n'est jamais un profil ;
- deux fiches réunies par une fusion ;
- la fiche contact reliée à un journaliste ou à un abonné de la lettre reconnu ainsi ; et, dans l'autre sens, le journaliste ou l'abonné relié au
  destinataire.

Ce qui compte comme un refus : les registres d'opposition, une demande d'effacement, la marque de la fiche contact, et la marque portée par la ligne
elle-même, même sans adresse : `personnes.opposition_at`, `commerciaux_collectes.oppose_le` et `efface_le`, qui veulent dire « plus aucun envoi », et
`journalists.opt_out`. Cette dernière ne dit pas ce qui a été refusé : elle est traitée comme un doute, qui retient sans rien inscrire. Un refus d'appel
seul s'écrit ailleurs (registre des numéros, canaux fermés) et ne retient pas l'e-mail.

Un champ qui porte deux numéros est lu numéro par numéro, dans toutes les tables. Une demande d'effacement compte aussi quand la fiche n'a gardé que
l'empreinte de l'adresse.

## En cas de panne

- **Au choix des destinataires** : le choix est refusé, aucun destinataire n'est rendu.
- **Au départ** : rien ne part, le serveur d'envoi n'est pas appelé, l'inscription reste active. Le cycle s'arrête au premier échec et une alerte
  critique `envoi.refus_illisibles` est écrite, une par heure et par espace, avec l'identifiant de l'inscription. L'inscription en échec attend une
  heure de plus ; les autres sont reprises au cycle suivant.
- **Code servi avant la migration `2026_12_27_000898`** : même effet, l'envoi est retenu jusqu'à ce qu'elle soit jouée.
- **Erreur propre à une seule personne** : la garde rejoue ses lectures pour personne. Si elles passent, ce n'est pas une panne : la suite du cycle est
  lue une inscription à la fois, celle qui échoue est retenue et les autres partent. L'alerte `envoi.refus_illisibles_une_inscription` donne son
  identifiant (`inscription_id`), jamais un nom ni une adresse. Au choix des destinataires, une telle erreur fait refuser tout le choix.

## Doute levé : réinscrire la personne

Un envoi retenu par doute arrête l'inscription (`garde:ressemble_a_un_refus`). Une fois le doute levé :
- **nouvelle campagne** : la personne est de nouveau choisie et servie ;
- **même séquence de campagne** : aujourd'hui, ni écran ni commande ne permet de la reprendre. Le code saurait reprendre la même inscription à son
  étape, sans renvoyer ce qui est déjà parti ;
- **message d'information** : elle est remise en file toute seule au passage suivant.

Rien n'est ouvert pour autant : le doute et toutes les gardes sont rejugés au départ. Une inscription arrêtée pour une autre raison ne reprend jamais,
ni une inscription sur laquelle une réponse ou un arrêt a été tracé.
Un message de repli vers l'adresse générale d'une entreprise, lui, ne se fait qu'une fois : retenu par doute, il n'est pas refait.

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
3. **Ce que la garde ne voit pas** : un nom entièrement changé sans profil commun ; un nom contenu dans l'autre, ou collé d'un côté, quand le numéro
   commun est un fixe (standard partagé) ; des initiales réunies (« JP » pour « Jean-Paul ») ; une fiche sans nom, dont un prospect effacé et vidé ;
   deux fiches sans numéro, profil, lien ni fusion en commun. Aucune colonne ne relie un praticien à une fiche contact : il n'est reconnu que par son
   nom et son numéro.
4. **Elle peut retenir à tort** : deux proches qui partagent un portable et un nom de famille, quand l'une des fiches n'a pas de prénom ; deux
   confrères du même nom au même fixe, connus seulement par un titre (« Dr Martin », « Mme Martin ») ; deux personnes dont le champ du profil porte le
   même mot, qui n'est ni un profil ni un faux mot connu (le nom d'une société) ; une fiche reliée par erreur à un journaliste ou à un abonné. C'est
   voulu : un envoi retenu se rattrape, un message à qui a refusé non.
5. **Les numéros mal écrits coûtent du temps.** Ils sont tous relus à chaque cycle et à chaque lot. À compter en production avant l'envoi réel (plus bas).
6. **Praticien effacé, sans adresse sur sa ligne** : aucune marque de la ligne n'est lue ; elle ne retient pas l'envoi à elle seule.
7. **Contact sans entreprise** : une réponse n'est pas tracée sur son inscription, et n'empêche donc pas à elle seule une reprise.

## À lancer en production avant l'envoi réel : compter les numéros mal écrits

Après la migration `2026_12_27_000898`, dans `psql`, en lecture seule. Le résultat ne contient que des nombres : aucun nom, numéro ni adresse. À refaire
pour chaque espace (`SELECT id FROM workspaces;`).

```sql
\set espace '00000000-0000-0000-0000-000000000000'
BEGIN READ ONLY;
SELECT set_config('app.current_workspace_id', :'espace', true) <> '' AS espace_pose;
SELECT 'contacts' AS table_lue, count(DISTINCT id) AS numeros_mal_ecrits FROM public.contacts_portant_identite(:'espace', '{0}', '{}') AS id
UNION ALL
SELECT origine, count(DISTINCT ligne) FROM public.autres_fiches_au_numero(:'espace', '{0}') GROUP BY origine;
ROLLBACK;
```

Une table absente du résultat n'en a aucun.

Repère, sur une base inventée (1,33 million de contacts, 122 000 avec numéro, 2 850 numéros mal écrits) : environ 95 ms pour un contact, 130 ms pour un
cycle de 100, 0,5 s pour un lot de 500, puis 9 ms de relecture à chaque départ. Production non mesurée. Bien plus de numéros mal écrits : mesurer un
cycle avant d'ouvrir l'envoi.
