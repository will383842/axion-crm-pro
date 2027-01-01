# Message d'information seul (article 14 du RGPD)

Un contact professionnel gardé depuis 30 jours ou plus sans avoir été informé reste fermé à la prospection. Ce lot permet de lui envoyer
**un** message qui l'informe, et rien d'autre. **Tout est éteint par défaut**, rien n'est planifié. Une migration : une fonction de lecture, aucune table touchée.

## Ce que fait le code

| Règle | Où |
|---|---|
| Texte `information-article-14/v5`, écrit dans le code ; l'étape en base ne change rien à ce qui part | `App\Envoi\Information\MessageInformation` |
| Qui peut le recevoir | `App\Envoi\Information\EligibiliteInformation`, **en plus** de la porte `EnvoiAutorise` |
| Mise en file, ou compte à blanc | `App\Envoi\Information\FileInformation`, commande `envoi:information` |
| Départ, avec toutes les gardes habituelles | `Sequenceur`, puis la passerelle |
| Date d'information, posée à la livraison et retirée au rebond | `InformationDonnee` (existait déjà) |

- **Un seul message** par contact et par adresse, tous espaces confondus, corbeille comprise. Une inscription existe : plus jamais d'autre, même après
  un rebond, un refus ou une adresse corrigée.
- **La prospection s'ouvre** après la livraison et 15 jours pleins : le jour de l'information ne compte pas, elle rouvre le 16e jour suivant.
  Une personne informée avant son 30e jour garde la règle d'avant (aucun délai). Date de collecte inconnue : traitée comme un retard.
- **Tous les domaines prêts** le portent : chaque message va au domaine qui a le plus de place aujourd'hui, dans ses plafonds
  (`DomainesInformation`). Un domaine qui n'est pas en état est passé ; aucun en état, ou tous pleins : le message attend, sans compteur.
- **Une campagne attend la personne**, elle ne l'arrête plus : si ses 30 jours tombent avant son départ, son inscription attend sans compteur.
  À la mise en file du message d'information, elle est mise de côté (motif `attente_information`, une seule inscription active par adresse),
  puis revient d'elle-même au passage suivant du séquenceur. Campagne arrêtée ou terminée : elle ne revient pas (`AttenteInformation`).
- **Le choix des destinataires** juge à la date de départ de la campagne, et les personnes dont les 30 jours approchent partent en premier.
- **Le délai vaut pour l'adresse**, quelle que soit la fiche ou l'espace. Message parti sans preuve de livraison, ou revenu en rebond : l'adresse
  reste fermée. Lecture impossible : l'envoi commercial attend.
- **Restent fermés, sans message** : opposition à quelque titre que ce soit (toutes portées, registres de tous les espaces, numéro, profil, demande
  RGPD en cours), entreprise à ne pas démarcher, plus de trois ans sans échange, adresse générique ou déduite, messagerie grand public,
  entreprise individuelle, presse, client de la console, commercial collecté sur un site d'annonces, **source inconnue**.
- **Sources connues** : la liste `MessageInformation::SOURCES`. Une fiche dont une seule origine n'y est pas ne reçoit rien.

## Contacts transmis par un tiers

Même message, dès que la transmission est validée par un humain, sans attendre 30 jours. Hors campagnes tant que ce message n'est pas
livré, ou si la version du texte transmise est inférieure à 5. Sans e-mail : exclus, et `envoi:information --appliquer` alerte à partir de
25 jours. La commande n'étant pas planifiée, il faut la lancer au moins une fois par semaine pour tenir le délai d'un mois.

## Mettre en service

1. `php artisan envoi:information` : compte à blanc, sans nom ni adresse. Fonctionne interrupteur éteint.
2. Poser `NOTICE_RESPONSABLE`, `NOTICE_ADRESSE`, `NOTICE_CONTACT`, `NOTICE_DUREE`, puis `NOTICE_VALIDEE=true`. Le contact ne doit pas être une
   adresse du site principal : le contrôle du contenu refuserait le message. La même notice est publiée sur `/notice-collecte`.
3. Poser `ENVOI_INFORMATION_ACTIVE=true`.
4. `php artisan envoi:information <espace> --appliquer` : met en file au plus une journée de plafond, et jamais plus que ce que les
   domaines en état portent en un jour. Relancer pour la suite.
5. L'envoi suit alors les règles communes : `ENVOI_REEL_ACTIF`, feu vert, témoins, plafonds, freins, pauses. La séquence
   « Information des personnes (article 14) » se met en pause comme une autre.

Éteindre : `ENVOI_INFORMATION_ACTIVE=false`. Les messages en file attendent, sans compteur ; rien n'est effacé.

## Lire le compte

- `seraient_informes` / `mis_en_file` ; `au_prochain_passage` : le plafond du jour, ou celui des domaines, est atteint.
- `dans_les_temps` : moins de 30 jours, règle d'avant.
- `ferme:<motif>` : reste fermé. `segment_inconnu` et `segment_ferme` viennent de la porte : le message d'information la suit aussi.
- `en_attente:<motif>` : réglage de l'espace à corriger, ou adresse à contrôler (contrôlée lors de la mise en file).
- `sans_email`, `transmis_sans_email_j25`.
