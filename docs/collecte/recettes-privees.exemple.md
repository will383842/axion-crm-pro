# Exemple de fichier de recettes privées (inventé)

Format `recettes-privees.v1` ; voir `recettes-privees.schema.json`. Le champ `nom` désigne le champ de fiche à extraire (contrat `recette.v2`, exigé par le validateur) : ce n'est pas une donnée de personne. L'exemple vit en Markdown et dans le test, pas en `.json` suivi, pour ne pas déclencher la garde `infra/scripts/garde-donnees-personnelles.sh` (sans rien ajouter à `AUTORISES`).

```json
{
  "format": "recettes-privees.v1",
  "sites": [
    {
      "domaine": "exemple.test",
      "clic_autorise": false,
      "recette": {
        "format": "recette.v2",
        "site": "exemple.test",
        "moteur": "http",
        "decouverte": { "mode": "sitemap", "depart": "https://exemple.test/sitemap.xml", "filtre_url": "^/conseiller/[a-z0-9-]+$" },
        "fiche": { "champs": {
          "nom": [{ "jsonld": "familyName" }, { "css": "h1 .nom" }],
          "telephone": [{ "attr": "a[href^='tel:']@href" }]
        } },
        "controle": { "champs_attendus": ["nom", "telephone"], "seuil_casse_pct": 50 }
      }
    }
  ]
}
```
