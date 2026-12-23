# Installer le relais du log hook (K7-D5)

Trajet : KumoMTA → relais `127.0.0.1:2580` → **file sur disque** → passerelle `loghook.php` (locale) → SQLite ← le CRM **tire** `/v1/evenements` (HTTPS signé HMAC). Le relais ne parle jamais au CRM (décision D7) et n'envoie aucun message. `ENVOI_REEL_ACTIF` n'est pas concerné.

## Une fois, sur le serveur d'envoi (en root)
1. Compte et dossiers :
   `useradd --system --no-create-home --shell /usr/sbin/nologin axion-loghook`
   `install -d -m 0755 /etc/axion-loghook /etc/axion-envoi`
   `install -d -m 0750 -o root -g 10025 /etc/axion-envoi/loghook`
2. Deux secrets différents (`openssl rand -hex 32`), jamais dans le dépôt ni dans une commande journalisée :

| Secret | Fichier | Droits |
|---|---|---|
| Lua → relais | `/etc/axion-envoi/loghook/relais.secret` | `0640 root:10025` |
| le même, côté relais | `/etc/axion-loghook/relais.secret` | `0600 axion-loghook` |
| relais → passerelle | `/etc/axion-loghook/passerelle.secret` | `0600 axion-loghook` |
| le même, côté passerelle | `/etc/passerelle/loghook.secret` | `0600`, compte php-fpm de la passerelle |

3. Servir `loghook.php` **en local seulement** (à adapter ; non essayé sous nginx) :
```
server {
  listen 127.0.0.1:8081;
  location = /loghook.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME <dossier-passerelle>/public/loghook.php;
    fastcgi_pass unix:<socket-php-fpm-de-la-passerelle>;
  }
}
```
4. Réglages facultatifs dans `/etc/axion-loghook/relais.env` : `AXION_LOGHOOK_PUITS_URL` (défaut `http://127.0.0.1:8081/loghook.php`, `127.0.0.1` imposé), `AXION_LOGHOOK_SOURCE` (défaut `kumo-envoi`, à lister dans `PASSERELLE_LOGHOOK_SOURCES`), `AXION_LOGHOOK_CARTE` (JSON `{"étiquette":"uuid d'espace"}`, K7-D8).
5. `./installer.sh --oui --avec-loghook`. **Garder `--avec-loghook` à chaque relance** : sans lui le hook est désactivé et le relais n'est pas mis à jour.

## Surveiller
- Sonde : `curl -fsS http://127.0.0.1:2580/sante`. Échec (503) si la file atteint 1000, si le plus ancien a plus d'1 h, si `rebut` ou `ecartes` ne sont pas vides, ou si le disque libre passe sous 100 Mo.
- Alertes : `journalctl -u axion-loghook | grep ALERTE`. **Rien ne les envoie ailleurs** : brancher la sonde sur la supervision.
- File pleine (100 000) ou disque plein : 503, KumoMTA garde l'enregistrement et réessaie **2 jours au plus**, puis il expire (K7-D11). Agir avant.
- `/var/lib/axion-loghook` : `file/` (en attente), `file/rebut/` (refus définitifs, gardés, à examiner), `etat.json` (numéros et clé d'empreinte : le sauvegarder, ne jamais repartir de zéro).
- Une charge de plus d'1 Mo ou un type inconnu est refusé (400, alerte) et **n'est pas conservé**.
- Le puits n'a pas de type « plainte » : les retours de boucle de rétroaction ne sont pas remontés par ce hook.

## Retour arrière
`./installer.sh --oui` (sans le drapeau) désactive le hook ; le relais continue de vider sa file.
