# ADR — `canaux_disponibles` ne suffit jamais à autoriser un envoi

**Statut** : accepté (PR #883).

## Contexte
`commerciaux_collectes.canaux_disponibles` (e-mail, SMS, appel) est une liste DÉRIVÉE par un déclencheur, au moment où la fiche
(ou une opposition par canal posée sur elle) est écrite. Une opposition peut arriver ailleurs sans toucher la fiche : table globale
`opt_out`, liste de suppression (rebond, plainte), registre manuel d'opposition, désinscription par lien, registre durable des fiches effacées.

## Décision
- La liste sert à **filtrer et préparer** (segments, critère « canal disponible »). Elle n'**autorise** rien.
- Tout envoi (e-mail, SMS préparé) et tout appel futur **revérifie les oppositions au moment d'envoyer** :
  `OppositionParCanal::peutContacter()` (même vérification que les campagnes pour l'e-mail : `EligibiliteCampagne::peutRecevoir`).
- En cas de doute (numéro illisible, canal inconnu) : **fermé**.
- Les numéros sont ramenés à la forme internationale de l'ingestion (DOM compris) et empreints en HMAC (`EmpreinteTelephone`).

## Conséquences
- Une liste périmée ne peut pas déclencher un envoi ; test : `OppositionParCanalTest` (« canaux_disponibles ne suffit pas »).
- Limite connue : le registre durable de #868 (`commerciaux_collectes_oppositions`) stocke des empreintes sha256 sans clé pour
  téléphone/url/e-mail (calculées en SQL, la clé HMAC n'est pas en base). À traiter à part (décision de sécurité).
