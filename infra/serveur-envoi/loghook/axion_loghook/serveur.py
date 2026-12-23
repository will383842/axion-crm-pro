"""Ecouteur LOCAL (127.0.0.1 seulement) du log hook : POST <enregistrement JSON Kumo> -> relais -> puits."""
import hmac
import json
import os
import pathlib
import threading
import time
import urllib.error
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from .file_disque import FilePleine, alerter, sante
from .relais import EvenementRefuse, SecretRefuse

TAILLE_MAX = 1 << 20
TYPES_KUMO = ("Reception", "Delivery", "Bounce", "TransientFailure", "Expiration")  # les 5 du hook Lua
ENTETE_SECRET = "X-Axion-Relais-Secret"  # secret Lua -> relais (distinct du secret relais -> passerelle)
CONNEXIONS_MAX = 32  # connexions simultanees : au-dela, 503 immediat (Kumo reessaie)
ALERTE_SECRET = 300  # secondes entre deux alertes de secret refuse
DELAI_MAX = 10  # secondes : un client lent ou muet ne bloque jamais le relais


def _secret_valide(secret):
    return isinstance(secret, str) and len(secret) >= 32 and not secret[0].isspace()


def lire_secret(chemin):
    """Secret partage local : lu dans un fichier HORS depot (jamais dans le code), droits 0600 (aucun acces groupe/autres)
    et proprietaire = l'utilisateur courant. Absent, court ou mal protege => ValueError (le relais refuse de demarrer)."""
    try:
        st = os.stat(chemin)
        if st.st_mode & 0o077:
            raise ValueError("secret du log hook lisible par d'autres que son proprietaire (chmod 0600)")
        if hasattr(os, "geteuid") and st.st_uid != os.geteuid():
            raise ValueError("secret du log hook : proprietaire inattendu")
        secret = pathlib.Path(chemin).read_bytes().decode("ascii").rstrip()  # blancs de FIN seulement (comme le hook Lua) ; un blanc de tete est refuse plus bas
    except OSError as e:
        raise ValueError("secret du log hook illisible") from e
    except UnicodeDecodeError:  # un en-tete HTTP ne le porterait pas pareil : 403 sans fin. L'erreur cite un octet : non chainee
        raise ValueError("secret du log hook : caractere non ASCII") from None
    if len(secret) < 32:
        raise ValueError("secret du log hook trop court (32 caracteres minimum)")
    if secret[0].isspace():
        raise ValueError("secret du log hook commence par un blanc (refuse, comme cote Lua)")
    return secret


class _SansRedirection(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None  # la redirection devient une HTTPError : jamais suivie


class PuitsHttp:
    """Envoie l'evenement a la passerelle (point d'entree local, secret partage en en-tete).
    Panne, 5xx, redirection ou reponse hors contrat => IOError (l'appelant rejoue) ; 403 => SecretRefuse, rejoue aussi. 400 => EvenementRefuse (definitif, jamais rejoue)."""

    def __init__(self, url, secret):
        if not url.startswith("http://127.0.0.1:"):
            raise ValueError("la passerelle locale n'est joignable que sur 127.0.0.1")
        if not isinstance(secret, str) or len(secret) < 32:
            raise ValueError("secret du log hook absent ou trop court")
        self.url, self._secret = url, secret
        self._ouvrir = urllib.request.build_opener(urllib.request.ProxyHandler({}), _SansRedirection).open  # local : jamais de proxy

    def envoyer(self, evenement):
        req = urllib.request.Request(self.url, json.dumps(evenement).encode(),
                                     {"Content-Type": "application/json", "X-Axion-Loghook-Secret": self._secret})
        try:
            with self._ouvrir(req, timeout=5) as r:
                try:
                    reponse = json.loads(r.read(4096))
                except ValueError:
                    reponse = None
                # Un 200 d'une autre page n'est pas un succes : l'evenement serait retire sans avoir ete range.
                if r.status != 200 or not isinstance(reponse, dict) or reponse.get("statut") not in ("ingere", "doublon"):
                    raise IOError("passerelle: reponse inattendue")
        except urllib.error.HTTPError as e:
            if e.code == 400:
                raise EvenementRefuse("la passerelle refuse cet enregistrement (400)") from e
            if e.code == 403:
                raise SecretRefuse("passerelle: 403") from e
            raise IOError("passerelle: %s" % e.code) from e
        except OSError as e:
            raise IOError("passerelle indisponible") from e


def _controler(rec):
    """Forme attendue d'un enregistrement Kumo. Le motif du refus ne reprend jamais son contenu."""
    if not isinstance(rec, dict) or rec.get("type") not in TYPES_KUMO:
        alerter("loghook_type_inconnu", "enregistrement refuse (400)")
        raise ValueError("type inconnu")
    if not all(isinstance(rec.get(k) or {}, dict) for k in ("meta", "response")):
        alerter("loghook_forme_invalide", "enregistrement refuse (400)")
        raise ValueError("forme invalide")


class _Serveur(ThreadingHTTPServer):
    """Un fil par connexion (un client lent ne bloque pas les autres), au plus `max_connexions` a la fois."""
    daemon_threads = True

    def __init__(self, adresse, gestionnaire, max_connexions):
        self._places = threading.BoundedSemaphore(max_connexions)
        super().__init__(adresse, gestionnaire)

    def process_request(self, request, client_address):
        if not self._places.acquire(blocking=False):
            try:
                request.sendall(b"HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
            except OSError:
                pass
            self.shutdown_request(request)
            return
        super().process_request(request, client_address)

    def handle_error(self, request, client_address):
        alerter("loghook_erreur_connexion")  # pas de trace : elle pourrait porter du contenu

    def process_request_thread(self, request, client_address):
        try:
            super().process_request_thread(request, client_address)
        finally:
            self._places.release()


def creer(relais, secret, port=0, max_connexions=CONNEXIONS_MAX, file=None, taille_max=TAILLE_MAX):
    """Ecouteur local. `secret` obligatoire (>= 32 caracteres) : sans lui, le relais ne demarre pas.
    Avec `file` (service) : ecriture sur disque puis 200 ; sans : transmission synchrone (tests K7)."""
    if not _secret_valide(secret):
        raise ValueError("secret Lua -> relais absent ou trop court (32 caracteres minimum)")
    attendu = secret.encode()
    verrou, derniere_alerte = threading.Lock(), [None]

    def noter_secret(bon):
        """403 = les deux copies du secret different, ou un intrus local : la sonde le dit jusqu'au prochain bon secret."""
        with verrou:
            relais.secret_refuse = 0 if bon else relais.secret_refuse + 1
            t = time.monotonic()
            if bon or (derniere_alerte[0] is not None and t - derniere_alerte[0] < ALERTE_SECRET):
                return
            derniere_alerte[0] = t
        alerter("loghook_secret_refuse", "enregistrements refuses (403) : comparer les deux copies de relais.secret")

    class H(BaseHTTPRequestHandler):
        timeout = DELAI_MAX

        def do_GET(self):
            """Sonde de sante : compteurs seulement. 503 = a regarder."""
            if self.path != "/sante" or file is None:
                return self._rep(404)
            ok, etat = sante(relais, file)
            corps = json.dumps(dict(etat, statut="ok" if ok else "degrade")).encode()
            self.send_response(200 if ok else 503)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(corps)))
            self.end_headers()
            self.wfile.write(corps)

        def do_POST(self):
            # Controle AVANT toute lecture du corps : un autre processus local ne forge ni rebond ni reception.
            recu = self.headers.get(ENTETE_SECRET, "").encode("utf-8", "replace")
            bon = hmac.compare_digest(recu, attendu)
            noter_secret(bon)
            if not bon:
                return self._rep(403)
            try:
                n = int(self.headers.get("Content-Length", "0"))
                if not 0 < n <= taille_max:
                    if n > taille_max:
                        alerter("loghook_charge_trop_grosse", "%d octets refuses (400)" % n)
                    return self._rep(400)  # jamais 413 : Kumo le rejouerait sans fin (451)
                rec = json.loads(self.rfile.read(n))
                if file is None:
                    relais.traiter(rec)
                else:
                    _controler(rec)
                    red = relais.preparer(rec)
                    if red is not None:
                        file.deposer(red)
            except (ValueError, TypeError, AttributeError):
                return self._rep(400)
            except IOError:
                return self._rep(503)  # Kumo reessaie : rien n'est perdu
            self._rep(200)

        def _rep(self, code):
            self.send_response(code)
            self.send_header("Content-Length", "0")
            self.end_headers()

        def log_message(self, *a):
            pass

    return _Serveur(("127.0.0.1", port), H, max_connexions)
