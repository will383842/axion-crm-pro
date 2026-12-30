# Registre des traitements — mention « collecte de coordonnées professionnelles » (V2-12)

> Projet : le texte de la notice et cette mention sont à faire valider par le responsable du projet avant publication
> (`NOTICE_VALIDEE=true`). Le dépôt est public : aucune identité réelle n'est écrite ici.

| Rubrique | Contenu |
|---|---|
| Traitement | Collecte de coordonnées professionnelles publiées sur des sites publics, pour proposer un apport d'affaires |
| Finalité | Prospection de professionnels (apporteurs d'affaires) |
| Base légale | Intérêt légitime (art. 6.1.f), avec droit d'opposition par canal |
| Personnes | Professionnels dont les coordonnées sont publiées |
| Données | Nom, fonction, téléphone, e-mail, ville, page d'origine, date de collecte |
| Source | Pages publiques ; la provenance est conservée par fiche |
| Destinataires | Équipe commerciale habilitée de l'espace concerné ; Anthropic (prestataire du classement par IA), seulement si ce classement est activé (éteint par défaut) et seulement pour les mots décrits plus bas |
| Durée | 3 ans après le dernier contact (valeur à valider), puis trace minimale de l'opposition |
| Information des personnes | Notice publique : route `/notice-collecte` |
| Sécurité | Cloisonnement par espace (RLS), aucune suppression de données |
| Classement par IA (éteint par défaut, V3-11) | Si activé : seuls des mots d'une liste fermée (métier, fonction, clientèle), repérés dans l'intitulé et la page, sont envoyés à Anthropic ; jamais le texte de la page. Limite : un nom de tiers identique à un mot de la liste (« conseil ») peut partir comme ce mot commun, seul. Suggestion corrigeable, une décision humaine prime |

## Relations professionnelles du dirigeant (archive LinkedIn)

| Rubrique | Contenu |
|---|---|
| Finalité | Tenir à jour les relations professionnelles du dirigeant, sans doublon avec les fiches du CRM. |
| Base légale | Intérêt légitime (RGPD, art. 6.1.f). Mise en balance : données minimes, relation acceptée par la personne, aucun envoi automatique. |
| Personnes | Les relations du dirigeant sur LinkedIn. |
| Données | Prénom, nom, lien du profil, date de mise en relation. Ni e-mail, ni messages, ni photo, ni score. Le fichier déposé n'est pas gardé. |
| Source | Archive officielle demandée par le dirigeant à LinkedIn. Le CRM ne lit jamais LinkedIn. |
| Destinataire | Le propriétaire de l'espace seul. Après rattachement à une entreprise : fiche de contact ordinaire. |
| Durée | Tant que la relation existe. Aucun effacement automatique. |
| Information | Notice publique `/notice-collecte` (art. 14), à compléter et valider avant tout ajout réel, redite au premier échange. |
| Droits | « Ne plus garder » ou opposition : la ligne est vidée, le profil entre au registre des refus, seule une empreinte reste. Effacement et portabilité lisent la table. Une relation sans fiche se cherche par son nom sur l'écran des relations. |
