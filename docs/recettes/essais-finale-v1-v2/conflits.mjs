import {lancer,ouvrir} from './session.mjs'; import fs from 'node:fs'; import {execSync} from 'node:child_process';
const q=JSON.parse(fs.readFileSync('ids.json')); const L=+(process.argv[2]??1440); const x=Date.now().toString(36).slice(-4);
const sql=(s)=>execSync(`su postgres -c "psql axion_crm -At"`,{input:s}).toString().trim();
const aud='7';
const lst=sql(`insert into listes_manuelles(workspace_id,nom,created_at,updated_at) select id,'Conflit ${x}',now(),now() from workspaces where slug='axion-ia' returning id`).split('\n')[0];
const b=await lancer(); const A0=await ouvrir(b,'proprietaire',L); const B0=await ouvrir(b,'proprietaire2',L); await A0.close(); await B0.close();
const lab=(p,n)=>p.locator('main').getByLabel(n).first();
const T={
 reglages:{u:'/settings',a:p=>lab(p,'Nom').fill('Axion-IA '+x),b:p=>lab(p,'Budget IA mensuel (€)').fill('777'),champB:[p=>lab(p,'Budget IA mensuel (€)'),'777'],voitA:[p=>lab(p,'Nom'),'Axion-IA '+x],db:`select name||'|'||cost_cap_eur::int from workspaces where slug='axion-ia'`},
 liste:{u:'/listes/'+lst,ouvrir:p=>p.getByRole('button',{name:'Renommer'}).click(),a:p=>lab(p,'Nom').fill('Liste A '+x),b:p=>lab(p,'Description').fill('desc B '+x),champB:[p=>lab(p,'Description'),'desc B '+x],voitA:[p=>lab(p,'Nom'),'Liste A '+x],db:`select nom||'|'||coalesce(description,'') from listes_manuelles where id=${lst}`},
 evenement:{u:'/evenements/2',a:p=>lab(p,/^Note/).fill('note A '+x),b:p=>lab(p,'Prochaine relance').fill('2027-03-0'+(1+Date.now()%8)),voitA:[p=>lab(p,/^Note/),'note A '+x],db:`select demarche_note||'|'||prochaine_relance_at::date from events where id=2`},
 federation:{u:'/federations/'+(q.fed+1),a:p=>lab(p,/^Note/).fill('note A '+x),b:p=>lab(p,'Prochaine relance').fill('2027-04-0'+(1+Date.now()%8)),voitA:[p=>lab(p,/^Note/),'note A '+x],db:`select partenariat_note||'|'||partenariat_relance_at::date from federations where company_id=${q.fed+1}`},
 site:{u:'/collecte/sites/'+q.site,ouvrir:p=>p.getByRole('tab',{name:'Réglages'}).click(),a:p=>lab(p,'Nom affiché').fill('Annuaire A '+x),b:p=>lab(p,/^Pause entre/).fill(String(3000+Date.now()%900)),voitA:[p=>lab(p,'Nom affiché'),'Annuaire A '+x],db:`select nom||'|'||delai_ms from collecte_sites where id='${q.site}'`},
 secteur:{u:'/reglages/secteurs',ouvrir:p=>p.locator('li',{hasText:'Automobile'}).getByRole('button',{name:'Renommer'}).click(),a:p=>p.getByLabel(/^Nom de Automobile/).fill('Automobile A '+x),b:p=>p.getByLabel(/^Nom de Automobile/).fill('Automobile B '+x),voitA:[p=>p.getByLabel(/^Nom de Automobile/),'Automobile A '+x],db:`select libelle from referentiel_secteurs where code='automobile'`},
 segment:{u:'/audiences/'+aud,ouvrir:p=>p.getByRole('tab',{name:/Destinataires/}).click(),a:p=>p.locator('main fieldset input[type=radio]:not(:checked), main fieldset input[type=checkbox]').first().click(),b:p=>p.locator('main fieldset input[type=radio]:not(:checked), main fieldset input[type=checkbox]').nth(1).click(),db:`select destinataires_mode||'|'||destinataires_personnes_listees||'|'||destinataires_avec_adresses_partagees from email_audiences where id='${aud}'`},
};
const choix=process.argv[3]?process.argv[3].split(','):Object.keys(T);
await Promise.all(choix.map(async(n)=>{const t=T[n]; const out=[n,L]; const A=await ouvrir(b,'proprietaire',L),B=await ouvrir(b,'proprietaire2',L); try{
 for(const p of [A,B]){await p.goto(t.u); await p.waitForLoadState('networkidle').catch(()=>{}); await t.ouvrir?.(p);}
 const save=p=>p.locator('main').getByRole('button',{name:/^Enregistrer( le réglage)?$/}).first().click();
 await t.a(A); let r=A.waitForResponse(r=>/PUT|PATCH/.test(r.request().method())); await save(A); out.push('A='+(await r).status());
 await t.b(B); r=B.waitForResponse(r=>/PUT|PATCH/.test(r.request().method())); await save(B); out.push('B='+(await r).status());
 out.push('alerte='+await B.getByText('modifiée par quelqu’un d’autre').first().waitFor({timeout:5000}).then(()=>1,()=>0));
 if(t.champB) out.push('saisieB gardée='+((await t.champB[0](B).inputValue())===t.champB[1]));
 await B.screenshot({path:`../captures/conflit-${n}-${L}.png`}); out.push('base après B: '+sql(t.db));
 await B.getByRole('button',{name:'Recharger la fiche'}).click(); await B.waitForTimeout(900);
 if(t.voitA) out.push('B voit A='+((await t.voitA[0](B).inputValue())===t.voitA[1]));
 await t.b(B); r=B.waitForResponse(r=>/PUT|PATCH/.test(r.request().method())); await save(B); out.push('B2='+(await r).status()); out.push('base fin: '+sql(t.db));
 }catch(e){out.push('EXC '+e.message.split('\n').slice(0,3).join(' ')); await B.screenshot({path:`../captures/exc-${n}.png`});} console.log(out.join(' ; ')); }));
await b.close();
