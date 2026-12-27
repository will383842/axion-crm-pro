// Une seule origine : la console construite et l'API, comme le Caddy de la pile.
import http from 'node:http'; import fs from 'node:fs'; import path from 'node:path';
const [,, dist, port='5180', api='8000'] = process.argv;
const T={'.html':'text/html; charset=utf-8','.js':'text/javascript','.css':'text/css','.svg':'image/svg+xml','.json':'application/json','.woff2':'font/woff2','.txt':'text/plain'};
http.createServer((q,r)=>{
  const u=new URL(q.url,'http://x').pathname;
  if (/^\/(api|sanctum|docs|broadcasting|desinscription)\/|^\/(up|notice-collecte)$/.test(u)) {
    const p=http.request({host:'127.0.0.1',port:api,path:q.url,method:q.method,headers:q.headers},(a)=>{r.writeHead(a.statusCode,a.headers);a.pipe(r);});
    p.on('error',()=>{r.writeHead(502);r.end();}); q.pipe(p); return;
  }
  let f=path.join(dist,path.normalize(u)); if(!fs.existsSync(f)||fs.statSync(f).isDirectory()) f=path.join(dist,'index.html');
  r.writeHead(200,{'content-type':T[path.extname(f)]??'application/octet-stream'}); fs.createReadStream(f).pipe(r);
}).listen(+port,'127.0.0.1');
