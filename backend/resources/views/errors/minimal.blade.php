{{-- Remplace la page d'erreur par défaut du cadriciel : mêmes rubriques, couleurs de la charte, aucune ressource distante. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>@yield('title')</title>
<style>
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1rem;box-sizing:border-box;background:#faf8f3;color:#1a1815;font-family:Manrope,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;line-height:1.5}
main{background:#ffffff;border:1px solid #e6dcc4;border-radius:12px;padding:2rem;max-width:32rem;width:100%;box-sizing:border-box;text-align:center}
h1{margin:0 0 .5rem;font-size:1.5rem;font-weight:800}
p{margin:0;font-size:1rem;color:#524b41}
</style>
</head>
<body>
<main>
<h1>@yield('code')</h1>
<p>@yield('message')</p>
</main>
</body>
</html>
