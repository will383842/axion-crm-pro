<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta name="color-scheme" content="light">
<title>Notice d'information — coordonnées professionnelles collectées</title>
<style>
body{margin:0;padding:2rem 1rem;background:#faf8f3;color:#1a1815;font-family:Manrope,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;font-size:1rem;line-height:1.5}
main{box-sizing:border-box;max-width:42rem;margin:0 auto;padding:2rem;background:#ffffff;border:1px solid #e6dcc4;border-radius:12px;overflow-wrap:break-word}
h1{margin:0 0 1rem;font-size:1.5rem;line-height:1.25;font-weight:800}
h2{margin:1.5rem 0 .5rem;font-size:1.25rem;line-height:1.25;font-weight:700}
[role=note]{padding:.75rem 1rem;background:#f0e9da;border:1px solid #e6dcc4;border-radius:8px}
a{color:#b23f16}
a:hover{color:#8c3010}
a:focus-visible{outline:3px solid #b23f16;outline-offset:2px}
@media (max-width:480px){body{padding:1rem .75rem}main{padding:1.25rem}}
</style>
</head>
<body>
<main>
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
<h2>Vous faites partie des relations LinkedIn du dirigeant</h2>
<p>Le dirigeant peut garder dans son outil de suivi la liste de ses relations professionnelles, tirée de l'archive officielle qu'il a demandée à LinkedIn : votre prénom, votre nom, le lien de votre profil et la date de mise en relation. Ni votre adresse e-mail, ni vos messages n'en sont repris.</p>
<p>Pourquoi : tenir à jour ses relations professionnelles (intérêt légitime, RGPD, art. 6.1.f). Qui y accède : le dirigeant seul. S'il rattache ensuite cette relation à votre entreprise, elle devient une fiche de contact professionnelle, soumise à cette notice. Aucun message ne part de la liste des relations elle-même.</p>
<p>Combien de temps : tant que la relation existe. Vous pouvez vous y opposer en écrivant à l'adresse de contact ci-dessus : vos prénom, nom et lien sont alors retirés, et une trace minimale est gardée pour que vous n'y reveniez pas.</p>
<h2>Vos droits</h2>
<p>Accès, rectification, limitation du traitement, opposition (par e-mail, par SMS ou par appel, canal par canal), effacement lorsque la loi le permet. Écrivez à l'adresse de contact ci-dessus. Vous pouvez saisir l'autorité de protection des données de votre pays.</p>
</main>
</body>
</html>
