"""Service du relais : `python3 -m axion_loghook`. Ecoute sur 127.0.0.1 seulement ; voir INSTALLATION.md."""
import json
import os
import pathlib
import signal
import sys
import threading

from .file_disque import Expediteur, FileDisque, alerter
from .regles import charger
from .relais import EtatCorrompu, Relais
from .serveur import PuitsHttp, creer, lire_secret

REGLES = pathlib.Path(__file__).resolve().parent.parent / "rebonds" / "rebonds.toml"


def monter(env):
    """(serveur, expediteur) depuis l'environnement. Secret, regles ou etat invalide : exception, rien ne demarre."""
    etat = pathlib.Path(env.get("AXION_LOGHOOK_ETAT", "/var/lib/axion-loghook"))
    puits = PuitsHttp(env.get("AXION_LOGHOOK_PUITS_URL", "http://127.0.0.1:8081/loghook.php"),
                      lire_secret(env.get("AXION_LOGHOOK_SECRET_PASSERELLE_FICHIER", "/etc/axion-loghook/passerelle.secret")))
    carte = env.get("AXION_LOGHOOK_CARTE")
    relais = Relais(charger(env.get("AXION_LOGHOOK_REGLES", REGLES)), puits, source=env.get("AXION_LOGHOOK_SOURCE", "kumo-envoi"),
                    fichier_etat=etat / "etat.json", carte_espaces=json.loads(pathlib.Path(carte).read_text()) if carte else None)
    etat.mkdir(mode=0o700, parents=True, exist_ok=True)
    relais.sauver()
    file = FileDisque(etat / "file")
    secret = lire_secret(env.get("AXION_LOGHOOK_SECRET_RELAIS_FICHIER", "/etc/axion-loghook/relais.secret"))
    srv = creer(relais, secret, port=int(env.get("AXION_LOGHOOK_PORT", "2580")), file=file)
    return srv, Expediteur(relais, file)


def main():
    try:
        srv, expediteur = monter(os.environ)
    except (ValueError, OSError, EtatCorrompu) as e:  # secret, regles, carte, etat ou port ; jamais le contenu d'un secret
        alerter("loghook_demarrage_refuse", str(e))
        sys.exit(1)
    arret = threading.Event()
    for s in (signal.SIGTERM, signal.SIGINT):
        signal.signal(s, lambda *a: arret.set())
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    expediteur.tourner(arret)
    srv.shutdown()
    srv.server_close()


if __name__ == "__main__":
    main()
