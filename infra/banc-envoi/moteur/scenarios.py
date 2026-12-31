"""Scénarios K10 contre le moteur du banc. Code 0 = tout vert. Aucun envoi réel : réseau internal."""
import base64, email, hashlib, hmac, imaplib, json, os, pathlib, sys, time, uuid
import urllib.error, urllib.request

import temoins

WS = "11111111-1111-4111-8111-111111111111"
WS_B = "22222222-2222-4222-8222-222222222222"
BASE = os.environ.get("PASSERELLE_URL", "http://kumomta:8080")
DOMAINE = "client.example.test"


def appeler(chemin, corps, ws=WS):
    donnees, ts, nonce = json.dumps(corps), str(int(time.time())), str(uuid.uuid4())
    charge = "\n".join(["POST", chemin, ts, nonce, ws, donnees])
    sig = hmac.new(os.environ["BANC_CLE"].encode(), charge.encode(), hashlib.sha256).hexdigest()
    req = urllib.request.Request(BASE + chemin, donnees.encode(), {
        "X-Envoi-Workspace": ws, "X-Envoi-Timestamp": ts, "X-Envoi-Nonce": nonce, "X-Envoi-Signature": "k=1,sha256=" + sig})
    try:
        with urllib.request.urlopen(req, timeout=15) as r:
            return r.status
    except urllib.error.HTTPError as e:
        return e.code


# Syntaxe de gabarit : doit arriver intacte (le moteur ne doit rien interpréter).
GABARIT = "Bonjour {{ prenom }} {% x a{#b"


def alternative():
    """Seule forme admise par les garde-fous (ENV-L1B). HTML sans balise : l'analyseur HTML5 n'est pas monté au banc."""
    parties = "".join(f"--=_banc\r\nContent-Type: text/{t}; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
                      f"{GABARIT}\r\n" for t in ("plain", "html"))
    return f'MIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary="=_banc"\r\n\r\n{parties}--=_banc--\r\n'


def gabarit_intact(m):
    return m.is_multipart() and [GABARIT in p.get_payload(decode=True).decode() for p in m.get_payload()] == [True, True]


def injecter(ident, domaine=DOMAINE, source=None, **ws):
    """Message RECOMPOSÉ à chaque appel (nouveau Message-ID), comme le fait le CRM à chaque passage."""
    a = temoins.TEMOINS["gmail"]["adresse"]
    message = (f"From: <contact@{domaine}>\r\nTo: <{a}>\r\nSubject: banc {ident}\r\n"
               f"Message-ID: <{uuid.uuid4()}@{domaine}>\r\nList-Unsubscribe: <mailto:u@{domaine}>\r\n"
               "List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n" + alternative())
    return appeler("/v1/injections", {"id_injection": ident, "mail_from": f"rb-{'0' * 42}@bounce.{domaine}",
                                      "rcpt_to": a, "message": base64.b64encode(message.encode()).decode(),
                                      **({"source": source} if source else {})}, **ws)


def commande(nom, ws=None, **plus):
    return appeler("/v1/commandes/" + nom, {"commande_id": str(uuid.uuid4()), "commande": nom, **plus}, **({"ws": ws} if ws else {}))


def outil(nom):
    """Outil du banc (moteur/passerelle.php) : code et texte ; 0 si rien ne répond."""
    try:
        with urllib.request.urlopen(BASE + "/banc/" + nom, timeout=30) as r:
            return r.status, r.read().decode()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode()
    except OSError:
        return 0, ""


def attendre_pret(essais=60):
    for _ in range(essais):
        if outil("pret")[0] == 200:
            return True
        time.sleep(1)
    return False


def boite():
    """Tous les messages reçus par la boîte témoin."""
    a = temoins.TEMOINS["gmail"]["adresse"]
    b = imaplib.IMAP4("imap-banc", 143)
    b.login(a, temoins.mot_de_passe(os.environ["BANC_SECRET"], a))
    b.select("INBOX")
    _, parts = b.fetch("1:*", "(BODY[])")
    b.logout()
    return [email.message_from_bytes(p[1]) for p in parts if isinstance(p, tuple)]


def recu(ident, essais=30):
    for _ in range(essais):
        for m in boite():
            if m["Subject"] == "banc " + ident:
                return m
        time.sleep(1)
    return None


def etiquettes_absentes(m):
    return m is not None and m["From"] is not None and m["DKIM-Signature"] is not None and not [
        n for n in m.keys() if n.lower() in ("x-tenant", "x-campaign", "x-kumoref") or n.lower().startswith("x-envoi-")]


def annonce_son_nom(m, source):
    """Vu par le serveur d'en face : le message vient de l'IP de la source ET le moteur y a annoncé le nom de cette IP."""
    return m is not None and (m["X-Banc-Ip"], m["X-Banc-Ehlo"]) == (source["ip"], source["ehlo"])


def sources(fichier):
    return json.loads(pathlib.Path(__file__).with_name(fichier).read_text())


def noms_deux():
    resultats = {}
    for nom, source in sources("sources-deux.json").items():
        ident = str(uuid.uuid4())
        resultats[f"K10-11 deux IP : {nom} annonce son nom"] = injecter(ident, source=source["ip"]) == 202 and annonce_son_nom(recu(ident), source)
    return resultats


def ident_de(phase, ws):
    """Même identifiant d'une phase à l'autre (chaque phase est un conteneur neuf) ; BANC_CLE change à chaque banc."""
    return str(uuid.uuid5(uuid.UUID(ws), os.environ["BANC_CLE"] + phase))


def fois(ident):
    return sum(m["Subject"] == "banc " + ident for m in boite())


def rien_ne_part(idents, duree=75):
    """Plus d'une minute (le moteur relit la configuration d'une file chaque minute), en lui demandant sans cesse d'essayer."""
    fin = time.monotonic() + duree
    while time.monotonic() < fin:
        if outil("relancer")[0] != 200 or any(fois(i) for i in idents):
            return False
        time.sleep(5)
    return True


def part_une_seule_fois(ident, delai=150):
    fin = time.monotonic() + delai
    while fois(ident) == 0:
        if time.monotonic() > fin or outil("relancer")[0] != 200:
            return False
        time.sleep(5)
    for _ in range(4):  # d'autres essais demandés au moteur ne doivent rien renvoyer
        outil("relancer")
        time.sleep(5)
    return fois(ident) == 1


def depot(phase):
    """Destinataire coupé : un message par espace, accepté par le moteur, qui attend en file."""
    return injecter(ident_de(phase, WS)) == 202 and injecter(ident_de(phase, WS_B), ws=WS_B) == 202


def arret_depot():
    return {"K10-8 deux messages en file, puis arrêt du premier espace": depot("arret") and commande("pause") == 200}


def arret_tient():
    a, b = ident_de("arret", WS), ident_de("arret", WS_B)
    # Le second espace d'abord : son message parti prouve que la file a survécu et que le moteur livre.
    return {"K10-8 moteur tué puis redémarré : le second espace n'est pas touché": part_une_seule_fois(b) and injecter(str(uuid.uuid4()), ws=WS_B) == 202,
            "K10-8 moteur tué puis redémarré : rien ne part de l'espace arrêté": injecter(str(uuid.uuid4())) == 503 and rien_ne_part([a])}


def arret_reprise():
    return {"K10-8 reprise : le message part une seule fois": commande("reprise") == 200 and part_une_seule_fois(ident_de("arret", WS))}


def absent_depot():
    return {"K10-9 deux messages en file, aucun arrêt demandé": depot("absent")}


def absent_tient():
    ids = [ident_de("absent", WS), ident_de("absent", WS_B)]
    return {"K10-9 état absent : tout reste arrêté": injecter(str(uuid.uuid4())) == 503 and injecter(str(uuid.uuid4()), ws=WS_B) == 503 and rien_ne_part(ids)}


def absent_reprise():
    a, b = ident_de("absent", WS), ident_de("absent", WS_B)
    return {"K10-9 reprise d'un espace : son message part une seule fois": commande("reprise") == 200 and part_une_seule_fois(a),
            "K10-9 l'autre espace reste arrêté": injecter(str(uuid.uuid4()), ws=WS_B) == 503 and fois(b) == 0,
            "K10-9 sa propre reprise le rouvre": commande("reprise", ws=WS_B) == 200 and part_une_seule_fois(b)}


def base():
    resultats, ident = {}, str(uuid.uuid4())
    accepte = injecter(ident) == 202
    m = recu(ident) if accepte else None
    resultats["K10-1 reçu, signé, sans étiquette"] = etiquettes_absentes(m) and gabarit_intact(m)
    resultats["K10-11 une seule IP : elle annonce son nom"] = annonce_son_nom(m, sources("sources.json")["ip-1"])
    # Le MÊME identifiant, refusé pendant la pause, repart après la reprise ; une fois accepté, il ne repart plus (409).
    repris = str(uuid.uuid4())
    resultats["K10-2 double pause puis reprise du même identifiant"] = (
        commande("pause") == 200 and commande("pause") == 200 and injecter(repris) == 503
        and commande("reprise") == 200 and injecter(repris) == 202 and injecter(repris) == 409 and recu(repris) is not None)
    # Chaque refus attendu n'a de sens que si le moteur accepte par ailleurs : pas de vert quand tout échoue.
    a_retirer = str(uuid.uuid4())
    resultats["K10-3 retrait accepté, rejeu refusé"] = (
        injecter(a_retirer) == 202 and commande("retrait", cibles=[a_retirer]) == 200 and injecter(a_retirer) == 409)
    sans_cle = str(uuid.uuid4())
    resultats["K10-6 sans clé DKIM : refusé"] = (injecter(sans_cle, "sans-cle.example.test") == 503
                                                 and recu(sans_cle, essais=5) is None)
    return resultats


PHASES = {"base": base, "noms-deux": noms_deux, "arret-depot": arret_depot, "arret-tient": arret_tient, "arret-reprise": arret_reprise,
          "absent-depot": absent_depot, "absent-tient": absent_tient, "absent-reprise": absent_reprise}


def main(phase="base"):
    if not attendre_pret():
        print(f"ROUGE moteur ou passerelle muets (dernier code : {outil('pret')[0]})")
        return 1
    if phase == "base":
        print("FORME des réponses du moteur (jamais leur contenu) :\n" + outil("formes")[1])
    resultats = PHASES[phase]()
    for nom, ok in resultats.items():
        print(("ok    " if ok else "ROUGE ") + nom)
    return 0 if all(resultats.values()) else 1


if __name__ == "__main__":
    sys.exit(main(*sys.argv[1:]))
