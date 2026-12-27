import json,subprocess,collections,datetime
l=[json.loads(x) for x in open('/srv/recette/banc/donnees/recus.jsonl')]
q=lambda s: [r.split('|') for r in subprocess.run(['/srv/recette/banc/sql','-t','-c',s],capture_output=True,text=True).stdout.split('\n') if r]
# date du refus : arrêt de l'inscription ou registre (par empreinte), + refus posés avant toute campagne
refus={a:float(t) for a,t in q("select c.email::text, extract(epoch from min(coalesce(i.arretee_le,o.cree_le))) from contacts c left join envoi_inscriptions i on i.contact_id=c.id and i.motif_arret ilike '%opposition%' left join envoi_oppositions_registre o on o.empreinte=empreinte_adresse_sql(c.email::text) where i.id is not null or o.id is not null group by 1") if t}
for a in ['basile.fictifba@client02.zz','camille.fictifca@client03.zz','dominique.fictifda@client04.zz','gaby.fictifga@client07.zz','hanae.fictifha@client08.zz','ismael.fictifia@client09.zz','jade.fictifja@client10.zz']: refus.setdefault(a,0)
pros=[x for x in l if 'temoin' not in x['a']]; par=collections.Counter(x['a'] for x in pros)
print('messages',len(l),'dont témoins',len(l)-len(pros),'; personnes',len(par)); print('refus suivis',len(refus)); mal=[(x['a'],x['objet']) for x in pros if x['a'] in refus and x['t']>refus[x['a']]]; print('REÇU APRÈS REFUS :',mal)
print('relances',sum(x['objet'].startswith('Re:') for x in pros),'; objets',collections.Counter(x['objet'].split(' Atelier')[0] for x in pros)); d=collections.Counter((x['a'],x['texte'].split('--')[0]) for x in pros); print('même texte deux fois :',[k[0] for k,v in d.items() if v>1]); print('accolades :',[x['a'] for x in l if '{' in x['texte']+x['objet']])
j=collections.Counter(datetime.datetime.fromtimestamp(x['t'],datetime.timezone(datetime.timedelta(hours=1))).strftime('%d/%m %a') for x in l); print(dict(j)); h=[datetime.datetime.fromtimestamp(x['t'],datetime.timezone(datetime.timedelta(hours=1))).hour for x in pros]; print('heures',min(h),max(h)); print('dans le fil :',all(x['reponse_a'] for x in pros if x['objet'].startswith('Re:')))
print([ (x['a'],x['objet']) for x in pros if 'agence' in x['a'] or 'bureau' in x['a']])
