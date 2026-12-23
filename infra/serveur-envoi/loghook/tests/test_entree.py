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
from http.server import BaseHTTPRequestHandler, HTTPServer
from unittest import mock

from axion_loghook.__main__ import main as principal, monter
from axion_loghook.file_disque import Expediteur, FileDisque
from axion_loghook.regles import charger
from axion_loghook.relais import EvenementRefuse, PuitsMemoire, Relais, SecretRefuse
from axion_loghook.serveur import ENTETE_SECRET, PuitsHttp, creer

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

    def test_secret_refuse_alerte_espacee_et_sonde_degradee_jusqu_a_un_bon_secret(self):
        faux = "z" * 40
        for _ in range(20):
            self.assertEqual(self.poster(rec("Bounce", 550, "5.1.1"), secret=faux), 403)
        statut, etat = self.sante()
        self.assertEqual((statut, etat["statut"], etat["secret_refuse"], etat["file"]), (503, "degrade", 20, 0))
        self.assertEqual(self.journal.getvalue().count("ALERTE loghook_secret_refuse"), 1)  # espacee, pas une par refus
        for secret in (faux, SECRET_RELAIS):
            self.assertNotIn(secret, self.journal.getvalue() + json.dumps(etat))
        self.assertEqual(self.poster(rec("Bounce", 550, "5.1.1")), 200)  # copies de nouveau egales
        self.assertEqual((self.sante()[0], self.sante()[1]["secret_refuse"]), (200, 0))

    def test_secret_refuse_par_la_passerelle_alerte_et_sonde_degradee(self):
        def refuser(_):
            raise SecretRefuse("403")
        envoyer, self.puits.envoyer = self.puits.envoyer, refuser
        self.poster(rec("Delivery", 250, "2.0.0"))
        self.assertFalse(self.exp.passe())
        self.assertFalse(self.exp.passe())
        statut, etat = self.sante()
        self.assertEqual((statut, etat["passerelle_refuse"], etat["file"]), (503, True, 1))  # rien n'est retire
        self.assertIn("ALERTE loghook_passerelle_refuse", self.journal.getvalue())
        self.puits.envoyer = envoyer
        self.assertTrue(self.exp.passe())
        self.assertEqual(self.sante()[0], 200)

    def test_ordre_garde_si_l_horloge_recule(self):
        for i, heure in enumerate((2_000_000_000, 1_000_000_000, 1_500_000_000)):
            with mock.patch("axion_loghook.file_disque.time.time_ns", return_value=heure * 10**9):
                self.assertEqual(self.poster(rec("Delivery", 250, "2.0.0", rid="r%d" % i)), 200)
                if i == 1:
                    self.demarrer()  # la suite tient aussi apres un redemarrage
        self.exp.passe()
        self.assertEqual([e["id_kumo"] for e in self.puits.evenements], ["r0", "r1", "r2"])

    def test_fichier_de_file_qui_n_est_pas_un_enregistrement_va_au_rebut_sans_bloquer(self):
        contenus = (b"[]", b"3", b"null", b"{}", b'{"id": 1, "classe": "livre", "empreinte": "e", "meta": {}}',
                    b'{"id": "a", "classe": "livre", "empreinte": "e", "meta": []}', b"\xff", b"{")
        for i, contenu in enumerate(contenus):
            (self.dossier / "file" / ("%020d-%064x.json" % (i + 1, i))).write_bytes(contenu)
        self.demarrer()
        self.poster(rec("Delivery", 250, "2.0.0", rid="apres"))
        self.assertTrue(self.exp.passe())
        self.assertEqual([e["id_kumo"] for e in self.puits.evenements], ["apres"])
        self.assertEqual((self.file.etat()["file"], self.sante()[1]["rebut"]), (0, len(contenus)))
        self.assertIn("ALERTE loghook_fichier_illisible", self.journal.getvalue())

    def test_nom_de_fichier_inattendu_au_rebut_des_le_demarrage(self):
        (self.dossier / "file" / "copie.json").write_text("{}")
        self.demarrer()
        self.assertEqual((self.file.etat()["file"], self.sante()[1]["rebut"]), (0, 1))
        self.assertTrue((self.dossier / "file" / "rebut" / "copie.json").exists())


class Passerelle(unittest.TestCase):
    """PuitsHttp face a une passerelle qui redirige ou repond autre chose que le contrat."""

    def servir(self, code, corps=b"", entetes=None):
        recus = []

        class F(BaseHTTPRequestHandler):
            def do_POST(self):
                self.rfile.read(int(self.headers["Content-Length"]))
                self._r(code, corps, entetes or {})

            def do_GET(self):
                recus.append(self.path)
                self._r(200, b'{"statut":"ingere"}', {})

            def _r(self, c, b, h):
                self.send_response(c)
                for k, v in dict(h, **{"Content-Length": str(len(b))}).items():
                    self.send_header(k, v)
                self.end_headers()
                self.wfile.write(b)

            def log_message(self, *a):
                pass
        srv = HTTPServer(("127.0.0.1", 0), F)
        threading.Thread(target=srv.serve_forever, args=(0.01,), daemon=True).start()
        self.addCleanup(lambda: (srv.shutdown(), srv.server_close()))
        return PuitsHttp("http://127.0.0.1:%d/loghook.php" % srv.server_port, "p" * 32), recus

    def test_redirection_refusee_et_jamais_suivie(self):
        for code in (301, 302, 303, 307, 308):
            puits, recus = self.servir(code, entetes={"Location": "/accueil"})
            with self.assertRaises(IOError):
                puits.envoyer({})
            self.assertEqual(recus, [])

    def test_200_sans_statut_attendu_n_est_pas_un_succes(self):
        for corps in (b"", b"<html>ok</html>", b"[]", b'{"statut":"autre"}', b'{"statut":[]}', b"\xff"):
            with self.assertRaises(IOError):
                self.servir(200, corps)[0].envoyer({})
        for statut in ("ingere", "doublon"):
            self.servir(200, json.dumps({"statut": statut}).encode())[0].envoyer({})

    def test_403_est_un_secret_refuse_a_rejouer(self):
        with self.assertRaises(SecretRefuse):
            self.servir(403, b'{"erreur":"interdit"}')[0].envoyer({})
        self.assertTrue(issubclass(SecretRefuse, IOError))


class Lancement(unittest.TestCase):
    def environnement(self, d, secret="s" * 32, mode=0o600):
        env = {"AXION_LOGHOOK_ETAT": d + "/etat", "AXION_LOGHOOK_PORT": "0"}
        for cle in ("RELAIS", "PASSERELLE"):
            f = pathlib.Path(d) / cle
            f.write_bytes(secret.encode("latin-1"))
            f.chmod(mode)
            env["AXION_LOGHOOK_SECRET_%s_FICHIER" % cle] = str(f)
        return env

    def test_refus_de_demarrer_laisse_une_alerte_sans_le_secret(self):
        for secret, mode in (("court-mais-secret", 0o600), ("s" * 32, 0o644), ("\xe9" * 40, 0o600)):
            with tempfile.TemporaryDirectory() as d, contextlib.redirect_stderr(io.StringIO()) as err:
                with mock.patch.dict("os.environ", self.environnement(d, secret, mode)), self.assertRaises(SystemExit) as fin, \
                        mock.patch.object(Expediteur, "tourner"):  # s'il demarrait quand meme, le test echouerait au lieu d'attendre
                    principal()
            self.assertEqual(fin.exception.code, 1)
            self.assertIn("ALERTE loghook_demarrage_refuse", err.getvalue())
            self.assertNotIn(secret, err.getvalue())
            self.assertNotIn("0xe9", err.getvalue())

    def test_monter_depuis_l_environnement(self):
        with tempfile.TemporaryDirectory() as d:
            srv, _ = monter(self.environnement(d))
            self.addCleanup(srv.server_close)
            self.assertEqual(srv.server_address[0], "127.0.0.1")
            self.assertTrue((pathlib.Path(d) / "etat" / "etat.json").exists())  # cle d'empreinte fixee des le depart


if __name__ == "__main__":
    unittest.main()
