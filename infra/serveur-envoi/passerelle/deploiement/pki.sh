#!/usr/bin/env bash
# Autorite de certification PRIVEE et certificats de la passerelle. A sourcer (installateur ET tests) ; ne fait rien a la source.
# Tout est cree SUR le serveur, dans un dossier 0600/0700 ; aucune cle n'est affichee ni passee en argument.
JOURS_AC=3650; JOURS_CERT=365

_req() { # _req <args openssl req> : configuration vide, pour ne dependre d'aucun reglage du systeme
  openssl req -x509 -config <(printf '[req]\ndistinguished_name=dn\n[dn]\n') -sha256 "$@" 2>/dev/null; }

pki_ac() { # pki_ac <racine> : cree l'AC si elle manque, jamais ecrasee
  local r="$1"
  [[ ! -s $r/ac/ac.key || ! -s $r/tls/ac.pem ]] || return 0
  [[ ! -e $r/ac/ac.key && ! -e $r/tls/ac.pem ]] || { echo "AC incomplete dans $r (cle ou certificat absent) : rien n'est remplace" >&2; return 1; }
  ( umask 077
    _req -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days "$JOURS_AC" -subj "/CN=AC privee passerelle envoi" \
      -addext basicConstraints=critical,CA:TRUE,pathlen:0 -addext keyUsage=critical,keyCertSign \
      -keyout "$r/ac/ac.key.tmp" -out "$r/tls/ac.pem.tmp" ) || { echo "creation de l'AC impossible" >&2; return 1; }
  chmod 0644 "$r/tls/ac.pem.tmp"
  mv "$r/tls/ac.pem.tmp" "$r/tls/ac.pem"; mv "$r/ac/ac.key.tmp" "$r/ac/ac.key"
}

# pki_cert <racine> <serveur|client> <IP du certificat serveur, separees par des virgules>
# Serveur : la cle existante est GARDEE (le CRM peut epingler son empreinte, ENVOI_SERVEUR_EMPREINTE_CLE). Client : cle neuve.
# L'ancien certificat reste en « .precedent » : le remettre = retour arriere.
pki_cert() {
  local r="$1" role="$2" ips="$3" d usage nouvelle=1 f; local -a cle san=()
  case "$role" in
    serveur) d="$r/tls"; usage=serverAuth; san=(-addext "subjectAltName=IP:${ips//,/,IP:}"); [[ ! -s $d/serveur.key ]] || nouvelle=0 ;;
    client)  d="$r/client"; usage=clientAuth ;;
    *) echo "role inconnu : $role" >&2; return 1 ;;
  esac
  if [[ $nouvelle == 1 ]]; then cle=(-newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -keyout "$d/$role.key.tmp"); else cle=(-key "$d/$role.key"); fi
  ( umask 077
    _req -CA "$r/tls/ac.pem" -CAkey "$r/ac/ac.key" "${cle[@]}" -days "$JOURS_CERT" -subj "/CN=passerelle-envoi-$role" "${san[@]}" \
      -addext basicConstraints=critical,CA:FALSE -addext keyUsage=critical,digitalSignature -addext "extendedKeyUsage=$usage" \
      -out "$d/$role.pem.tmp" ) || { echo "certificat $role impossible a creer" >&2; return 1; }
  chmod 0644 "$d/$role.pem.tmp"
  for f in pem key; do
    [[ -e $d/$role.$f.tmp ]] || continue
    [[ ! -e $d/$role.$f ]] || cp -p "$d/$role.$f" "$d/$role.$f.precedent"
    mv "$d/$role.$f.tmp" "$d/$role.$f"
  done
}

# pki_jetable <racine> <dossier 0700> : certificat client valable 5 minutes, pour les controles. Rien n'est ecrit dans <racine>.
pki_jetable() {
  local r="$1" d="$2"
  ( umask 077; cd "$d" || exit 1; : >index; echo 01 >serie
    printf '[ca]\ndefault_ca=c\n[c]\ndatabase=index\nserial=serie\nnew_certs_dir=.\ndefault_md=sha256\npolicy=p\nx509_extensions=e\n[p]\ncommonName=supplied\n[e]\nbasicConstraints=critical,CA:FALSE\nextendedKeyUsage=clientAuth\n[req]\ndistinguished_name=dn\n[dn]\n' >ca.cnf
    openssl req -new -config ca.cnf -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -subj /CN=controle-jetable -keyout jetable.key -out jetable.csr \
      && openssl ca -batch -notext -config ca.cnf -cert "$r/tls/ac.pem" -keyfile "$r/ac/ac.key" -in jetable.csr -out jetable.pem \
        -startdate "$(date -u -d '-1 minute' +%Y%m%d%H%M%SZ)" -enddate "$(date -u -d '+5 minutes' +%Y%m%d%H%M%SZ)" ) >/dev/null 2>&1
}
