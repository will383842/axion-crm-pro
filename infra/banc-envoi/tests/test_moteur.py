"""Gardes STATIQUES du moteur du banc (ENV-L1-BANC) : isolement, images figées, même politique que le serveur."""
import json, pathlib, re, sys, unittest
from unittest import mock
import yaml

BANC = pathlib.Path(__file__).resolve().parents[1]
sys.path[:0] = [str(BANC / "services"), str(BANC / "moteur")]
S = yaml.safe_load((BANC / "docker-compose.moteur.yml").read_text())["services"]


class TestMoteur(unittest.TestCase):
    def test_isole_et_images_figees(self):
        for nom, s in S.items():
            self.assertNotIn("ports", s, nom)
            self.assertRegex(s["image"], r"@sha256:[0-9a-f]{64}$", nom)
            self.assertEqual(s.get("network_mode", "service:kumomta"), "service:kumomta", nom)
            self.assertTrue(set(s.get("networks", [])) <= {"banc"}, nom)

    def test_meme_moteur_et_meme_politique_que_le_serveur(self):
        serveur = yaml.safe_load((BANC.parent / "serveur-envoi/docker-compose.yml").read_text())["services"]["kumomta"]
        self.assertEqual(S["kumomta"]["image"], serveur["image"])
        self.assertIn("../serveur-envoi/kumomta:/opt/kumomta/etc/policy:ro", S["kumomta"]["volumes"])

    def test_etat_tout_arreter_monte_et_lisible(self):
        """Sans etat, la politique ferme TOUTES les files : aucun scenario ne livrerait."""
        self.assertIn("./.etat-banc/arret:/var/lib/axion-arret:ro", S["kumomta"]["volumes"])
        self.assertIn("./.etat-banc/arret:/var/lib/axion-arret", S["passerelle"]["volumes"])  # le MÊME dossier, en écriture
        self.assertIn("arret: new Passerelle\\Arret(", (BANC / "moteur/passerelle.php").read_text())
        self.assertIn("install -m 0644 moteur/arret/etat", (BANC / "lancer-moteur.sh").read_text())
        etat = BANC / "moteur/arret/etat"
        self.assertEqual(etat.read_text(), "axion-arret 1\nfin 0\n")
        self.assertEqual(etat.stat().st_mode & 0o004, 0o004)

    def test_la_file_du_moteur_survit_a_un_kill(self):
        """Un tmpfs perdrait la file : « rien ne part » serait vrai pour une mauvaise raison."""
        self.assertIn("/var/spool/kumomta", S["kumomta"]["volumes"])
        self.assertFalse([t for t in S["kumomta"]["tmpfs"] if t.startswith("/var/spool")])

    def test_arret_durable_rouge_si_le_message_part_trop_tot_deux_fois_ou_jamais(self):
        import scenarios
        with mock.patch.dict("os.environ", BANC_CLE="x"), mock.patch.object(scenarios.time, "sleep"), \
                mock.patch.object(scenarios.time, "monotonic", side_effect=range(0, 10**6, 10)), \
                mock.patch.object(scenarios, "outil", return_value=(200, "")), mock.patch.object(scenarios, "commande", return_value=200), \
                mock.patch.object(scenarios, "injecter", side_effect=lambda *a, ws=scenarios.WS, **k: 503 if ws == scenarios.WS else 202):
            for copies, tient, reprise in ((0, False, False), (1, False, True), (2, False, False)):
                with mock.patch.object(scenarios, "fois", return_value=copies):
                    self.assertEqual(all(scenarios.arret_tient().values()), tient, copies)
                    self.assertEqual(all(scenarios.arret_reprise().values()), reprise, copies)
            b = scenarios.ident_de("arret", scenarios.WS_B)
            with mock.patch.object(scenarios, "fois", side_effect=lambda i: int(i == b)):
                self.assertTrue(all(scenarios.arret_tient().values()))

    def test_capacites_minimales_au_banc_et_sur_le_serveur(self):
        serveur = yaml.safe_load((BANC.parent / "serveur-envoi/docker-compose.yml").read_text())["services"]["kumomta"]
        for s in (S["kumomta"], serveur):
            self.assertEqual(s["cap_drop"], ["ALL"])
            self.assertEqual(sorted(s.get("cap_add", [])), ["NET_BIND_SERVICE", "SETGID", "SETUID"])
            self.assertNotIn("privileged", s)
        for nom in ("passerelle", "scenarios"):
            self.assertNotIn("cap_add", S[nom], nom)

    def test_pas_de_faux_vert_quand_toute_injection_echoue(self):
        import io, contextlib, scenarios
        def jouer(code):
            sauve = (scenarios.injecter, scenarios.commande, scenarios.recu)
            scenarios.injecter = lambda *a, **k: code
            scenarios.commande = lambda *a, **k: 200
            scenarios.recu = lambda *a, **k: None
            sortie = io.StringIO()
            try:
                with contextlib.redirect_stdout(sortie), mock.patch.object(scenarios, "outil", return_value=(200, "")):
                    scenarios.main()
            finally:
                scenarios.injecter, scenarios.commande, scenarios.recu = sauve
            return sortie.getvalue()
        # 422 partout : K10-3 n'a rien injecté et K10-6 n'a pas le refus attendu.
        sortie = jouer(422)
        self.assertIn("ROUGE K10-3", sortie)
        self.assertIn("ROUGE K10-6", sortie)

    def test_k10_2_reprend_le_meme_identifiant_avec_un_message_recompose(self):
        import base64, email, io, contextlib, scenarios
        vus, pauses = [], []
        def appeler(chemin, corps):
            if chemin.startswith("/v1/commandes/"):
                pauses.append(chemin.rsplit("/", 1)[1])
                return 200
            vus.append((corps["id_injection"], email.message_from_bytes(base64.b64decode(corps["message"]))["Message-ID"], pauses[-1:]))
            return 503 if pauses[-1:] == ["pause"] else 202
        sauve = (scenarios.appeler, scenarios.recu)
        scenarios.appeler, scenarios.recu = appeler, lambda *a, **k: None
        try:
            with contextlib.redirect_stdout(io.StringIO()), mock.patch.object(scenarios, "outil", return_value=(200, "")):
                scenarios.main()
        finally:
            scenarios.appeler, scenarios.recu = sauve
        refuse = [v for v in vus if v[2] == ["pause"]]
        self.assertEqual(len(refuse), 1)
        repris = [v for v in vus if v[0] == refuse[0][0] and v[2] == ["reprise"]]
        self.assertGreaterEqual(len(repris), 1, "K10-2 doit reprendre le MÊME identifiant après la reprise")
        self.assertNotEqual(repris[0][1], refuse[0][1], "message recomposé : autre Message-ID")

    def test_lancer_moteur_s_arrete_si_le_banc_ne_demarre_pas(self):
        import os, shutil, subprocess, tempfile
        with tempfile.TemporaryDirectory() as d:
            d = pathlib.Path(d)
            shutil.copy(BANC / "lancer-moteur.sh", d)
            (d / "bin").mkdir()
            faux = {"demarrer-banc.sh": "exit 7", "bin/docker": f"touch {d}/docker-appele", "bin/sleep": "exit 0", "bin/openssl": "echo 00"}
            for nom, corps in faux.items():
                (d / nom).write_text("#!/bin/sh\n" + corps + "\n")
                (d / nom).chmod(0o755)
            (d / ".env.banc").write_text("BANC_SECRET=x\n")
            r = subprocess.run(["bash", str(d / "lancer-moteur.sh")], env={**os.environ, "PATH": f"{d}/bin:{os.environ['PATH']}"}, capture_output=True)
            self.assertEqual(r.returncode, 7)
            self.assertFalse((d / "docker-appele").exists(), "le moteur ne doit pas démarrer sans le banc")

    def test_envoi_reel_jamais_pose(self):
        for f in [BANC / "docker-compose.moteur.yml", BANC / "lancer-moteur.sh", *(BANC / "moteur").glob("*")]:
            if f.is_file():
                self.assertNotIn("ENVOI_REEL_ACTIF", f.read_text(), f.name)

    def test_controle_des_en_tetes_recus(self):
        import email, scenarios
        bon = "From: a@x.test\nDKIM-Signature: v=1\n\nx"
        self.assertTrue(scenarios.etiquettes_absentes(email.message_from_string(bon)))
        for entete in ("X-Tenant: e.ip-1\n", "X-Campaign: c\n", "X-Envoi-Source: ip-1\n", "X-KumoRef: eyI=\n"):
            self.assertFalse(scenarios.etiquettes_absentes(email.message_from_string(entete + bon)))
        self.assertFalse(scenarios.etiquettes_absentes(email.message_from_string("X: 1\n\n" + bon)))

    def test_injections_du_banc_admises_par_les_garde_fous(self):
        """La VRAIE passerelle (sans vendor, comme au banc) accepte la forme des messages et les domaines des scénarios."""
        import base64, shutil, subprocess, scenarios
        if shutil.which("php") is None:
            self.fail("php absent")
        vus, sauve = [], scenarios.appeler
        scenarios.appeler = lambda chemin, corps: vus.append(corps) or 202
        try:
            scenarios.injecter("a")
            scenarios.injecter("b", "sans-cle.example.test")
        finally:
            scenarios.appeler = sauve
        src = BANC.parent / "serveur-envoi/passerelle/src"
        code = f"""require '{src}/Abus/Limites.php'; require '{src}/Abus/ControleAbus.php';
            $l = Passerelle\\Abus\\Limites::lire('{BANC}/moteur/limites.json'); if ($l === null) {{ exit(3); }}
            $c = new Passerelle\\Abus\\ControleAbus($l);
            exit($c->domaineAutorise($argv[1]) && $c->liensAutorises(base64_decode($argv[2])) ? 0 : 1);"""
        for corps in vus:
            r = subprocess.run(["php", "-r", code, "--", corps["mail_from"].split("@bounce.")[1], corps["message"]], capture_output=True, text=True)
            self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.assertIn("limites: '/banc/limites.json'", (BANC / "moteur/passerelle.php").read_text())

    def test_source_du_banc_est_l_ip_du_moteur(self):
        sources = json.loads((BANC / "moteur/sources.json").read_text())
        self.assertEqual([s["ip"] for s in sources.values()], [S["kumomta"]["networks"]["banc"]["ipv4_address"]])

    def test_deux_ip_au_banc_chacune_son_nom(self):
        deux = json.loads((BANC / "moteur/sources-deux.json").read_text())
        une = json.loads((BANC / "moteur/sources.json").read_text())
        self.assertEqual(deux["ip-1"], une["ip-1"])
        self.assertEqual(len({s["ehlo"] for s in deux.values()}), 2)
        self.assertIn(deux["ip-2"]["ip"] + "/32", S["adresse"]["command"])
        self.assertEqual((S["adresse"]["network_mode"], S["adresse"]["cap_drop"], S["adresse"]["cap_add"]), ("service:kumomta", ["ALL"], ["NET_ADMIN"]))
        for nom in ("kumomta", "passerelle"):  # le moteur et la passerelle lisent la MÊME liste
            self.assertIn("${BANC_SOURCES:-./moteur/sources.json}:/etc/axion-envoi/sources.json:ro", S[nom]["volumes"])

    def test_nom_annonce_rouge_si_absent_partage_ou_d_une_autre_ip(self):
        import email, scenarios
        deux = scenarios.sources("sources-deux.json")
        def jouer(vu):  # vu : IP demandée -> (IP, nom) montrés au serveur d'en face
            demandees = []
            with mock.patch.object(scenarios, "injecter", side_effect=lambda i, source: demandees.append(source) or 202), \
                    mock.patch.object(scenarios, "recu", side_effect=lambda i: vu(demandees[-1])):
                return list(scenarios.noms_deux().values())
        m = lambda ip, nom: email.message_from_string(f"X-Banc-Ip: {ip}\nX-Banc-Ehlo: {nom}\nSubject: x\n\nx")
        noms = {s["ip"]: s["ehlo"] for s in deux.values()}
        self.assertEqual(jouer(lambda ip: m(ip, noms[ip])), [True, True])
        self.assertEqual(jouer(lambda ip: m(ip, "machine.example.test")), [False, False])
        self.assertEqual(jouer(lambda ip: m("10.99.0.20", "mx1.example.test")), [True, False])
        self.assertEqual(jouer(lambda ip: None), [False, False])


if __name__ == "__main__":
    unittest.main()
