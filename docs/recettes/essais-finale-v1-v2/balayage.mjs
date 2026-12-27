import {lancer,ouvrir} from './session.mjs'; import fs from 'node:fs'; import {createRequire} from 'node:module';
const axe=createRequire(process.env.DEPOT+'/frontend/package.json')('@axe-core/playwright').default;
const q=JSON.parse(fs.readFileSync(new URL('./ids.json',import.meta.url)));
const E=['/','/companies','/companies?page=2',`/companies/${q.cie}`,'/contacts','/console/contacts','/a-traiter','/doublons','/taches','/affaires','/evenements',`/evenements/${q.evt}`,'/federations',`/federations/${q.fed}`,'/prospects-apporteurs',`/prospects-apporteurs/${q.pro}`,'/prospects-apporteurs/a-verifier','/listes','/audiences','/audiences/new','/medias',`/media/${q.med}`,'/journalists',`/journalists/${q.jou}`,'/presse/envois','/coverage','/collecte','/collecte/passages','/collectes','/collectes/new','/collecte/sites',`/collecte/sites/${q.site}`,'/rgpd/requests','/rgpd/effacements','/audit-logs','/users','/settings','/reglages/secteurs','/tags','/apporteurs','/console/journal','/console/droits','/console/arbitrage','/console/propositions',`/console/personnes/${q.pers}`,'/compte','/llm/router','/contacts-a-valider','/console/lettre-et-guide'];
const b=await lancer(); const [,,role]=process.argv; const S=[];
for(const l of [1440,390]){ const p0=await ouvrir(b,role,l); await p0.close(); const file=[...E]; 
 await Promise.all([1,2].map(async()=>{ const p=await ouvrir(b,role,l); let e; while((e=file.shift())){ p.erreurs.length=0; p.dehors.length=0;
  try{ await p.goto(e); await p.waitForLoadState('networkidle',{timeout:7000}).catch(()=>{}); await p.waitForTimeout(300);
   const o=await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth); const t=(await p.locator('main').innerText().catch(()=>'')).replace(/\s+/g,' ');
   const v=l===390&&role==='proprietaire'||l===1440&&role==='proprietaire'? (await new axe({page:p}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze()).violations.map(x=>x.id+'×'+x.nodes.length):[];
   S.push({role,l,e,url:new URL(p.url()).pathname,o,err:[...p.erreurs],dehors:[...new Set(p.dehors)],axe:v,t}); if(l===390||role==='proprietaire') await p.screenshot({path:`../captures/${role}-${l}${e.replace(/[/?=]/g,'_')}.png`}); }catch(x){S.push({role,l,e,exc:x.message.slice(0,200)})} } })); }
fs.writeFileSync(`../balayage-${role}.json`,JSON.stringify(S,null,1)); await b.close();
for(const r of S.sort((a,b)=>a.e<b.e?-1:1)) if(r.exc||r.o>0||r.err.length||r.dehors.length||r.axe?.length||r.url!==r.e.split('?')[0]) console.log(r.role,r.l,r.e,'->',r.url,'o='+r.o,r.err.join(' | '),r.dehors.join(),r.axe?.join(),r.exc??'');
