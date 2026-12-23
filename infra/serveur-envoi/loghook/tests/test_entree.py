"""K7-D5 : point d'entree du relais, file sur disque, reprise, sonde (passerelle simulee, aucun envoi)."""
import contextlib
import io
import json
import pathlib
import tempfile
import threading
import unittest
import urllib.error
import urllib.request

from axion_loghook.__main__ import monter
from axion_loghook.file_disque import Expediteur, FileDisque
from axion_loghook.regles import charger
from axion_loghook.relais import EvenementRefuse, PuitsMemoire, Relais
from axion_loghook.serveur import ENTETE_SECRET, creer

from .test_loghook import REGLES, SECRET_RELAIS, rec


class Base(unittest.TestCase):
    def setUp(self):
        d = tempfile.TemporaryDirectory()
        self.addCleanup(d.cleanup)
        self.dossier = pathlib.Path(d.name)
        self.journal = io.StringIO()
        capture = contextlib.redirect_stderr(self.journal)
        capture.__enter__()
        self.addCleanup(capture.__exit__, None, None, None)
        self.puits = PuitsMemoire()
        self.demarrer()

    def demarrer(self, **k):
        self.relais = Relais(charger(REGLES), self.puits, source="kumo-test", fichier_etat=self.dossier / "etat.json")
        self.file = FileDisque(self.dossier / "file", **k)
        self.exp = Expediteur(self.relais, self.file)
        srv = creer(self.relais, SECRET_RELAIS, file=self.file, taille_max=4096)
        threading.Thread(target=srv.serve_forever, args=(0.01,), daemon=True).start()
        self.addCleanup(lambda: (srv.shutdown(), srv.server_close()))
        self.url = "http://127.0.0.1:%d/" % srv.server_port

    def poster(self, corps, secret=SECRET_RELAIS):
        corps = corps if isinstance(corps, bytes) else json.dumps(corps).encode()
        try:
            return urllib.request.urlopen(urllib.request.Request(self.url, corps, {ENTETE_SECRET: secret}), timeout=5).status
        except urllib.error.HTTPError as e:
            return e.code

    def sante(self):
        try:
            with urllib.request.urlopen(self.url + "sante", timeout=5) as r:
                return r.status, json.load(r)
        except urllib.error.HTTPError as e:
            return e.code, json.load(e)

    def types(self):
        return [e["type"] for e in self.puits.evenements]


class Entree(Base):
    def test_livre_rebond_plainte_sans_adresse_sur_disque_ni_au_journal(self):
        # « plainte » : KumoMTA n'a ici aucun type de plainte ; le refus 5.7.1 « spam » est un rebond mou.
        for r in (rec("Delivery", 250, "2.0.0", rid="a"), rec("Bounce", 550, "5.1.1", rid="b"),
                  rec("Bounce", 554, "5.7.1", rid="c", texte="spam complaint")):
            self.assertEqual(self.poster(r), 200)
        disque = "".join(f.read_text() for f in self.dossier.rglob("*.json"))
        self.assertNotIn("@", disque + self.journal.getvalue())
        self.assertEqual(self.puits.evenements, [])  # ecrit sur disque AVANT toute transmission
        self.assertTrue(self.exp.passe())
        self.assertEqual(self.types(), ["livre", "rebond_dur", "rebond_mou"])
        self.assertEqual(self.sante()[0], 200)

    def test_rejeu_pas_de_doublon_en_file(self):
        for _ in range(3):
            self.assertEqual(self.poster(rec("Delivery", 250, "2.0.0", rid="a")), 200)
        self.exp.passe()
        self.assertEqual(self.types(), ["livre"])

    def test_crm_en_panne_puis_revenu_reprise_espacee(self):
        self.puits.panne = True
        for i in "ab":
            self.assertEqual(self.poster(rec("Bounce", 550, "5.1.1", rid=i)), 200)
        delais = []
        for _ in range(12):
            self.assertFalse(self.exp.passe())
            delais.append(self.exp.delai)
        self.assertEqual(delais[:3], [2, 4, 8])
        self.assertEqual(delais[-1], 300)
        self.puits.panne = False
        self.assertTrue(self.exp.passe())
        self.assertEqual([(e["id_kumo"], e["src_seq"]) for e in self.puits.evenements], [("a", 1), ("b", 2)])
        self.assertEqual(self.exp.delai, 1)

    def test_redemarrage_avec_file_non_vide(self):
        self.puits.panne = True
        self.poster(rec("Delivery", 250, "2.0.0", rid="a"))
        self.exp.passe()
        self.puits.panne = False
        self.demarrer()
        self.assertEqual(self.poster(rec("Delivery", 250, "2.0.0", rid="a")), 200)
        self.exp.passe()
        self.assertEqual([(e["id_kumo"], e["src_seq"]) for e in self.puits.evenements], [("a", 1)])
        self.assertEqual(self.file.etat()["file"], 0)

    def test_charge_trop_grosse_type_inconnu_et_secret_faux(self):
        self.assertEqual(self.poster(rec("Delivery", 250, "2.0.0", texte="x" * 5000)), 400)
        self.assertEqual(self.poster(rec("Rejection", 550, "5.7.1")), 400)
        self.assertEqual(self.poster(dict(rec("Delivery", 250, "2.0.0"), meta="x")), 400)
        self.assertEqual(self.poster(rec("Delivery", 250, "2.0.0"), secret="z" * 32), 403)
        self.assertEqual(self.file.etat()["file"], 0)
        for code in ("loghook_charge_trop_grosse", "loghook_type_inconnu"):
            self.assertIn("ALERTE " + code, self.journal.getvalue())

    def test_file_pleine_503_alerte_et_sonde_degradee(self):
        self.demarrer(maximum=1)
        self.assertEqual(self.poster(rec("Delivery", 250, "2.0.0", rid="a")), 200)
        self.assertEqual(self.poster(rec("Delivery", 250, "2.0.0", rid="b")), 503)
        self.assertIn("ALERTE loghook_file_pleine", self.journal.getvalue())
        self.assertEqual(self.sante()[0], 503)

    def test_disque_plein_503_et_alerte(self):
        self.demarrer(reserve=1 << 62)
        self.assertEqual(self.poster(rec("Delivery", 250, "2.0.0")), 503)
        self.assertIn("ALERTE loghook_disque_plein", self.journal.getvalue())

    def test_refus_definitif_mis_au_rebut_jamais_efface(self):
        def refuser(_):
            raise EvenementRefuse("400")
        self.puits.envoyer = refuser
        self.poster(rec("Delivery", 250, "2.0.0"))
        self.assertTrue(self.exp.passe())
        self.assertEqual(self.sante()[1]["rebut"], 1)
        self.assertIn("ALERTE loghook_refus_definitif", self.journal.getvalue())

    def test_sans_espace_garde_de_cote_et_signale(self):
        self.poster(rec("Delivery", 250, "2.0.0", espace="ws1"))
        self.exp.passe()
        statut, etat = self.sante()
        self.assertEqual((statut, etat["ecartes"], etat["file"]), (503, 1, 0))


class Lancement(unittest.TestCase):
    def test_monter_depuis_l_environnement(self):
        with tempfile.TemporaryDirectory() as d:
            env = {"AXION_LOGHOOK_ETAT": d + "/etat", "AXION_LOGHOOK_PORT": "0"}
            for cle in ("RELAIS", "PASSERELLE"):
                f = pathlib.Path(d) / cle
                f.write_text("s" * 32)
                f.chmod(0o600)
                env["AXION_LOGHOOK_SECRET_%s_FICHIER" % cle] = str(f)
            srv, _ = monter(env)
            self.addCleanup(srv.server_close)
            self.assertEqual(srv.server_address[0], "127.0.0.1")
            self.assertTrue((pathlib.Path(d) / "etat" / "etat.json").exists())  # cle d'empreinte fixee des le depart


if __name__ == "__main__":
    unittest.main()
