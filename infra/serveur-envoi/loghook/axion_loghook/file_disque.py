"""File sur disque du relais (K7-D5) : tout enregistrement est ECRIT avant d'etre acquitte a KumoMTA.

Un fichier par enregistrement, sous sa forme REDUITE (ni adresse, ni texte de reponse). Identifiant stable
(id Kumo, classe) : un rejeu ne cree pas de doublon. Un fichier n'est retire qu'apres un envoi reussi ;
un refus definitif va dans `rebut/`, jamais efface. Disque plein ou file pleine : refus (503) et ALERTE.
"""
import hashlib
import json
import os
import pathlib
import re
import shutil
import sys
import threading
import time

from .relais import EcartesPleins, EvenementRefuse, SecretRefuse

MAXIMUM = 100_000
SEUIL_ALERTE = 1000
AGE_ALERTE = 3600  # secondes ; bien sous le max_age de 2 jours de la file KumoMTA (K7-D11)
RESERVE = 100 << 20  # octets gardes libres pour le fichier d'etat
DELAI_MIN, DELAI_MAX = 1, 300
NOM = re.compile(r"^[0-9]{20}-[0-9a-f]{64}\.json$")


def alerter(code, detail=""):
    """Alerte claire sur stderr (journald). Jamais de contenu d'enregistrement ici."""
    print("ALERTE %s %s" % (code, detail), file=sys.stderr, flush=True)


class FilePleine(IOError):
    """File pleine ou disque plein : l'enregistrement n'est PAS acquitte, KumoMTA le garde."""


def _sync_dossier(chemin):
    fd = os.open(chemin, os.O_RDONLY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


class FileDisque:
    def __init__(self, dossier, maximum=MAXIMUM, reserve=RESERVE):
        self.dossier, self.maximum, self.reserve = pathlib.Path(dossier), maximum, reserve
        self.rebut = self.dossier / "rebut"
        for d in (self.dossier, self.rebut):
            d.mkdir(mode=0o700, parents=True, exist_ok=True)
        self._verrou = threading.Lock()
        self._noms = {}  # empreinte -> nom (reconstruit au demarrage)
        for f in self.dossier.glob("*.json"):
            if not NOM.match(f.name):  # jamais ecrit par le relais : mis de cote, il ne bloque rien
                alerter("loghook_fichier_illisible", "nom inattendu, garde dans rebut/")
                self.mettre_au_rebut(f.name)
        self._noms = {n.split("-", 1)[1]: n for n in self.lister()}
        self._dernier = max((int(n[:20]) for n in self._noms.values()), default=0)

    def lister(self):
        return sorted(f.name for f in self.dossier.glob("*.json") if NOM.match(f.name))  # ordre d'arrivee

    def deposer(self, red):
        cle = hashlib.sha256(("%s|%s" % (red["id"], red["classe"])).encode()).hexdigest() + ".json"
        with self._verrou:
            if cle in self._noms:
                return
            if len(self._noms) >= self.maximum:
                alerter("loghook_file_pleine", "%d enregistrements en attente" % len(self._noms))
                raise FilePleine("file pleine")
            numero = max(time.time_ns(), self._dernier + 1)  # l'ordre d'arrivee tient meme si l'horloge recule
            nom = "%020d-%s" % (numero, cle)
            tmp = self.dossier / (nom + ".tmp")
            try:
                if shutil.disk_usage(self.dossier).free < self.reserve:
                    raise OSError("reserve entamee")
                with os.fdopen(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w") as f:
                    json.dump(red, f)
                    f.flush()
                    os.fsync(f.fileno())
                os.replace(tmp, self.dossier / nom)
                _sync_dossier(self.dossier)
            except OSError as e:
                tmp.unlink(missing_ok=True)  # jamais acquitte : KumoMTA garde l'original
                alerter("loghook_disque_plein", "ecriture de la file impossible")
                raise FilePleine("ecriture impossible") from e
            self._noms[cle], self._dernier = nom, numero

    def lire(self, nom):
        """Enregistrement reduit ; ValueError si le fichier n'en est pas un (JSON valide compris)."""
        red = json.loads((self.dossier / nom).read_text())
        if not (isinstance(red, dict) and isinstance(red.get("meta"), dict)
                and all(isinstance(red.get(k), str) for k in ("id", "classe", "empreinte"))):
            raise ValueError("pas un enregistrement")
        return red

    def retirer(self, nom):
        with self._verrou:
            (self.dossier / nom).unlink(missing_ok=True)
            self._noms.pop(nom.split("-", 1)[1], None)

    def mettre_au_rebut(self, nom):
        with self._verrou:
            cible = self.rebut / nom
            if cible.exists():  # rien n'est jamais ecrase
                cible = self.rebut / ("%d-%s" % (time.time_ns(), nom))
            os.replace(self.dossier / nom, cible)
            self._noms.pop(nom.split("-", 1)[-1], None)

    def etat(self):
        noms = self.lister()
        return {
            "file": len(noms),
            "plus_ancien_s": int((time.time_ns() - int(noms[0].split("-")[0])) / 1e9) if noms else 0,
            "rebut": sum(1 for _ in self.rebut.glob("*.json")),
            "disque_libre": shutil.disk_usage(self.dossier).free,
        }


def sante(relais, file):
    """(ok, etat) : compteurs seulement, aucune donnee d'enregistrement."""
    e = file.etat()
    e["ecartes"], e["secret_refuse"], e["passerelle_refuse"] = len(relais.ecartes), relais.secret_refuse, relais.passerelle_refuse
    ok = (e["file"] < min(SEUIL_ALERTE, file.maximum) and e["plus_ancien_s"] < AGE_ALERTE and not e["rebut"] and not e["ecartes"]
          and not e["secret_refuse"] and not e["passerelle_refuse"] and e["disque_libre"] >= file.reserve)
    return ok, e


class Expediteur:
    """Vide la file vers la passerelle, dans l'ordre, avec reprise espacee (1 s a 5 min)."""

    def __init__(self, relais, file):
        self.relais, self.file, self.delai = relais, file, DELAI_MIN

    def passe(self):
        """Une passe. Rend False s'il reste a reessayer."""
        try:
            complet = self._vider()
        except SecretRefuse:
            alerter("loghook_passerelle_refuse", "secret ou source refuse par la passerelle (403), rien n'est retire")
            complet = False
        except Exception as e:  # le fil d'envoi ne meurt jamais ; rien n'a ete retire
            alerter("loghook_envoi_differe", type(e).__name__)
            complet = False
        self.delai = DELAI_MIN if complet else min(self.delai * 2, DELAI_MAX)
        return complet

    def _vider(self):
        complet = True
        self.relais.rejouer_ecartes()
        for nom in self.file.lister():
            try:
                red = self.file.lire(nom)
            except ValueError:  # fichier abime : mis de cote, il ne bloque pas les suivants
                alerter("loghook_fichier_illisible", "garde dans rebut/")
                self.file.mettre_au_rebut(nom)
                continue
            try:
                self.relais.relayer(red)
            except EvenementRefuse:
                alerter("loghook_refus_definitif", "enregistrement garde dans rebut/")
                self.file.mettre_au_rebut(nom)
                continue
            except EcartesPleins:
                complet = False  # celui-la attend la carte des espaces ; les suivants passent
                continue
            self.file.retirer(nom)
        return complet

    def tourner(self, arret, intervalle_alerte=300):
        derniere = 0.0
        while not arret.is_set():
            self.passe()
            ok, e = sante(self.relais, self.file)
            if not ok and time.monotonic() - derniere >= intervalle_alerte:
                alerter("loghook_degrade", json.dumps(e))
                derniere = time.monotonic()
            arret.wait(self.delai)
