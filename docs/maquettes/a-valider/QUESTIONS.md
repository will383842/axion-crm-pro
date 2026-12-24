# Écran « À valider » : 5 questions au responsable du projet

Maquette : ouvrir `index.html`, puis choisir un « État à montrer » en haut.

1. **Où ranger l'écran ?** Une page à part dans « À faire », ou un onglet de « À traiter » ?
   **Recommandation : une page à part**, comme sur la maquette. Elle a déjà deux onglets (À valider, Journal) et vous êtes seul à la voir.

2. **Valider un lot sans ouvrir chaque ligne ?**
   **Recommandation : oui, 50 lignes au plus**, et seulement celles sans doute. Les lignes « À vous de choisir » s'ouvrent une par une. L'API ne fixe pas ce plafond de 50 : l'écran le poserait.

3. **Afficher le nom des fiches dans le journal et avant d'annuler ?** Aujourd'hui l'API ne donne que des numéros (« Personne n° 801 »).
   **Recommandation : oui**, nom lu au moment de l'affichage, jamais recopié, et masqué si la personne a été effacée.

4. **Après un effacement, montrer quelle ligne est « à vérifier » ?** Aujourd'hui l'API ne donne qu'un nombre.
   **Recommandation : oui**, avec un lien vers la ligne, pour vous seul. Sans cela, vous ne pouvez pas la retrouver.

5. **Prévenir avant de créer une fiche si un numéro ou une adresse est fermé ?** Aujourd'hui l'API le dit pour une personne déjà connue, pas pour une nouvelle : la coordonnée n'est pas écrite, sans message.
   **Recommandation : oui**, un simple « ne sera pas écrit », sans dire qui s'est opposé.
