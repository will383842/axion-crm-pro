"""Scénarios K10 contre le moteur du banc. Code 0 = tout vert. Aucun envoi réel : réseau internal."""
import base64, email, hashlib, hmac, imaplib, json, os, sys, time, uuid
import urllib.error, urllib.request

import temoins

WS = "11111111-1111-4111-8111-111111111111"
BASE = os.environ.get("PASSERELLE_URL", "http://kumomta:8080")
DOMAINE = "client.example.test"


def appeler(chemin, corps):
    donnees, ts, nonce = json.dumps(corps), str(int(time.time())), str(uuid.uuid4())
    charge = "\n".join(["POST", chemin, ts, nonce, WS, donnees])
    sig = hmac.new(os.environ["BANC_CLE"].encode(), charge.encode(), hashlib.sha256).hexdigest()
    req = urllib.request.Request(BASE + chemin, donnees.encode(), {
        "X-Envoi-Workspace": WS, "X-Envoi-Timestamp": ts, "X-Envoi-Nonce": nonce, "X-Envoi-Signature": "k=1,sha256=" + sig})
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


def injecter(ident, domaine=DOMAINE):
    """Message RECOMPOSÉ à chaque appel (nouveau Message-ID), comme le fait le CRM à chaque passage."""
    a = temoins.TEMOINS["gmail"]["adresse"]
    message = (f"From: <contact@{domaine}>\r\nTo: <{a}>\r\nSubject: banc {ident}\r\n"
               f"Message-ID: <{uuid.uuid4()}@{domaine}>\r\nList-Unsubscribe: <mailto:u@{domaine}>\r\n"
               "List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n" + alternative())
    return appeler("/v1/injections", {"id_injection": ident, "mail_from": f"rb-{'0' * 42}@bounce.{domaine}",
                                      "rcpt_to": a, "message": base64.b64encode(message.encode()).decode()})


def commande(nom, **plus):
    return appeler("/v1/commandes/" + nom, {"commande_id": str(uuid.uuid4()), "commande": nom, **plus})


def recu(ident, essais=30):
    a = temoins.TEMOINS["gmail"]["adresse"]
    for _ in range(essais):
        boite = imaplib.IMAP4("imap-banc", 143)
        boite.login(a, temoins.mot_de_passe(os.environ["BANC_SECRET"], a))
        boite.select("INBOX")
        _, parts = boite.fetch("1:*", "(BODY[])")
        boite.logout()
        for p in parts:
            if isinstance(p, tuple):
                m = email.message_from_bytes(p[1])
                if m["Subject"] == "banc " + ident:
                    return m
        time.sleep(1)
    return None


def etiquettes_absentes(m):
    return m is not None and m["From"] is not None and m["DKIM-Signature"] is not None and not [
        n for n in m.keys() if n.lower() in ("x-tenant", "x-campaign", "x-kumoref") or n.lower().startswith("x-envoi-")]


def main():
    resultats, ident = {}, str(uuid.uuid4())
    accepte = injecter(ident) == 202
    m = recu(ident) if accepte else None
    resultats["K10-1 reçu, signé, sans étiquette"] = etiquettes_absentes(m) and gabarit_intact(m)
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
    for nom, ok in resultats.items():
        print(("ok    " if ok else "ROUGE ") + nom)
    return 0 if all(resultats.values()) else 1


if __name__ == "__main__":
    sys.exit(main())
