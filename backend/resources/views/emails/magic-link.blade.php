<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light dark">
  <meta name="supported-color-schemes" content="light dark">
  <title>Lien de connexion</title>
  <style>
    :root { color-scheme: light dark; supported-color-schemes: light dark; }
    a:hover { color: #8c3010 !important; }
    .bouton:hover { color: #ffffff !important; background-color: #8c3010 !important; }
    @media (max-width: 480px) { .carte { padding: 24px !important; } }
    @media (prefers-color-scheme: dark) {
      .fond { background-color: #14100e !important; }
      .carte { background-color: #2a2520 !important; }
      .texte { color: #f7f3ea !important; }
      .secondaire { color: #b5aa9c !important; }
      .lien { color: #eb8560 !important; }
    }
  </style>
</head>
<body class="fond" style="margin:0;padding:0;background-color:#faf8f3;font-family:Manrope,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;">
  <table role="presentation" class="fond" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#faf8f3">
    <tr>
      <td align="center" style="padding:32px 16px;">
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;">
          <tr>
            <td class="texte" style="padding:0 8px 16px;font-size:18px;font-weight:800;color:#1a1815;">Axion-IA.com</td>
          </tr>
          <tr>
            <td class="carte" bgcolor="#ffffff" style="background-color:#ffffff;border-radius:24px;padding:40px;">
              <h1 class="texte" style="margin:0 0 16px;font-size:24px;line-height:1.25;font-weight:800;color:#1a1815;">Connexion à {{ config('app.name') }}</h1>
              <p class="texte" style="margin:0 0 24px;font-size:16px;line-height:1.5;color:#1a1815;">
                Cliquez sur le bouton ci-dessous pour vous connecter. Lien à usage unique, valide
                <strong>{{ $ttl }} minutes</strong>.
              </p>
              <table role="presentation" align="center" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px;">
                <tr>
                  <td align="center" bgcolor="#b23f16" style="border-radius:12px;background-color:#b23f16;">
                    <a class="bouton" href="{{ $link }}" style="display:inline-block;height:48px;line-height:48px;padding:0 32px;border-radius:12px;background-color:#b23f16;color:#ffffff;font-size:16px;font-weight:700;text-decoration:none;">Me connecter</a>
                  </td>
                </tr>
              </table>
              <p class="secondaire" style="margin:0 0 16px;font-size:14px;line-height:1.5;color:#524b41;">
                Si le bouton ne fonctionne pas, copiez ce lien dans votre navigateur :<br>
                <a class="lien" href="{{ $link }}" style="color:#b23f16;word-break:break-all;">{{ $link }}</a>
              </p>
              <p class="secondaire" style="margin:0;font-size:14px;line-height:1.5;color:#524b41;">
                Si vous n'êtes pas à l'origine de cette demande, ignorez ce message.
              </p>
            </td>
          </tr>
          <tr>
            <td class="secondaire" style="padding:16px 8px 0;font-size:14px;line-height:1.5;color:#524b41;">
              Axion-IA.com<br>
              Ce message vous est envoyé par AXION IA SAS.
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
