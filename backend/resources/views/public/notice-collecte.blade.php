<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Notice d'information — coordonnées professionnelles collectées</title>
</head>
<body>
<main style="max-width:42rem;margin:2rem auto;padding:0 1rem;font-family:sans-serif;line-height:1.5">
<h1>Notice d'information</h1>
@unless ($valide)
<p role="note"><strong>Projet de texte, en attente de validation par le responsable du projet.</strong></p>
@endunless
<p>Dernière mise à jour : {{ $maj }}.</p>
<h2>Qui traite vos données ?</h2>
<p>{{ $responsable }} — contact : {{ $contact }}.</p>
<h2>Quelles données, d'où viennent-elles ?</h2>
<p>Nous collectons uniquement des coordonnées professionnelles (nom, fonction, téléphone, e-mail, ville) publiées sur des sites publics. Chaque fiche conserve l'adresse de la page d'origine et la date de collecte.</p>
<h2>Pourquoi, sur quel fondement ?</h2>
<p>Pour proposer une collaboration d'apport d'affaires à des professionnels. Fondement : intérêt légitime (RGPD, art. 6.1.f).</p>
<h2>Combien de temps ?</h2>
<p>Les données sont conservées {{ $duree }}@unless ($valide) (durée à valider)@endunless. En cas d'opposition, une trace minimale (l'opposition) est gardée pour la respecter.</p>
<h2>Qui reçoit vos données ?</h2>
<p>Destinataires (art. 14.1.e) : l'équipe commerciale habilitée de l'espace concerné, au sein du responsable de traitement. Aucune vente ni cession à des tiers.</p>
<h2>Vos droits</h2>
<p>Accès, rectification, limitation du traitement, opposition (par e-mail, par SMS ou par appel, canal par canal), effacement lorsque la loi le permet. Écrivez à l'adresse de contact ci-dessus. Vous pouvez saisir l'autorité de protection des données de votre pays.</p>
</main>
</body>
</html>
