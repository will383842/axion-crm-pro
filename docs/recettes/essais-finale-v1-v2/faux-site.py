# Faux annuaire local en HTTPS sur 192.0.2.10 (adresse de documentation), joint à la boucle locale.
import http.server,ssl,sys
P={'/robots.txt':('text/plain','User-agent: *\nDisallow: /interdit\nSitemap: https://annuaire-essai.exemple.test/sitemap.xml\n')}
P['/sitemap.xml']=('application/xml','<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'+''.join(f'<url><loc>https://annuaire-essai.exemple.test/fiche/{i}</loc></url>' for i in range(1,9))+'</urlset>')
P['/']=('text/html; charset=utf-8','<html><body><h1>Annuaire inventé</h1>'+''.join(f'<a href="/fiche/{i}">Fiche {i}</a> ' for i in range(1,9))+'</body></html>')
for i in range(1,9): P[f'/fiche/{i}']=('text/html; charset=utf-8',f'<html><body><h1 class="nom">Vendeur Inventé {i}</h1><a class="tel" href="tel:+3363998100{i}">06 39 98 10 0{i}</a><span class="cp">6900{i}</span></body></html>')
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(s):
        t=P.get(s.path); s.send_response(200 if t else 404); s.send_header('Content-Type',t[0] if t else 'text/plain'); b=(t[1] if t else 'absent').encode(); s.send_header('Content-Length',str(len(b))); s.end_headers(); s.wfile.write(b)
v=http.server.ThreadingHTTPServer(('192.0.2.10',443),H); c=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER); c.load_cert_chain(sys.argv[1],sys.argv[2]); v.socket=c.wrap_socket(v.socket,server_side=True); v.serve_forever()
