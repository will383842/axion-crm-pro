#!/usr/bin/env python3
"""courrier.py <genre> <adresse du prospect> [texte] [adresse d'expédition] : dépose un vrai fichier de courriel dans la boîte paul@ (lu par la vraie relève)."""
import sys,json,time,pathlib,email.utils,uuid
g,a=sys.argv[1:3]; txt=sys.argv[3] if len(sys.argv)>3 else ''; de=sys.argv[4] if len(sys.argv)>4 else a
R=pathlib.Path('/srv/recette/banc/donnees'); now=time.time()+int(open('/srv/recette/banc/horloge').read())
l=[json.loads(x) for x in open(R/'recus.jsonl')]; m=next((x for x in reversed(l) if x['a']==a),None)
date=email.utils.formatdate(now); mid=f'<{uuid.uuid4().hex}@{de.split("@")[1]}>'
boite=(m['de'].split('<')[1].rstrip('>') if m else 'paul@prospection-essai.zz')
if g in('reponse','absence','inconnu'):
    h=[f'From: Essai <{de}>',f'To: {boite}',f'Subject: Re: {m["objet"] if m and g!="inconnu" else "Bonjour"}',f'Message-ID: {mid}',f'Date: {date}','MIME-Version: 1.0','Content-Type: text/plain; charset=UTF-8','Content-Transfer-Encoding: 8bit']
    if m and g!='inconnu': h+=[f'In-Reply-To: {m["mid"]}',f'References: {m["mid"]}']
    if g=='absence': h+=['Auto-Submitted: auto-replied']
    b='\r\n'.join(h)+'\r\n\r\n'+txt+'\r\n'
elif g=='rebond':
    b=f'''From: MAILER-DAEMON@mx.clients.zz\r
To: {m["mail_from"]}\r
Subject: Undelivered Mail Returned to Sender\r
Message-ID: {mid}\r
Date: {date}\r
Auto-Submitted: auto-replied\r
MIME-Version: 1.0\r
Content-Type: multipart/report; report-type=delivery-status; boundary="xx"\r
\r
--xx\r
Content-Type: text/plain\r
\r
User unknown\r
--xx\r
Content-Type: message/delivery-status\r
\r
Reporting-MTA: dns; mx.clients.zz\r
\r
Final-Recipient: rfc822; {a}\r
Action: failed\r
Status: 5.1.1\r
Diagnostic-Code: smtp; 550 5.1.1 User unknown\r
\r
--xx\r
Content-Type: text/rfc822-headers\r
\r
Message-ID: {m["mid"]}\r
From: {m["de"]}\r
To: {a}\r
Subject: test\r
\r
--xx--\r
'''
elif g=='plainte':
    b=f'''From: plaintes@messagerie.zz\r
To: {boite}\r
Subject: Email Feedback Report\r
Message-ID: {mid}\r
Date: {date}\r
MIME-Version: 1.0\r
Content-Type: multipart/report; report-type=feedback-report; boundary="xx"\r
\r
--xx\r
Content-Type: text/plain\r
\r
This is an email abuse report.\r
--xx\r
Content-Type: message/feedback-report\r
\r
Feedback-Type: abuse\r
User-Agent: Essai/1.0\r
Version: 1\r
Original-Mail-From: <{m["mail_from"]}>\r
Original-Rcpt-To: <{a}>\r
\r
--xx\r
Content-Type: message/rfc822\r
\r
Message-ID: {m["mid"]}\r
From: {m["de"]}\r
To: {a}\r
Subject: test\r
\r
corps\r
--xx--\r
'''
d=R/'imap'/boite; d.mkdir(parents=True,exist_ok=True); n=int((d/'uid').read_text())+1 if (d/'uid').exists() else 1
(d/f'{n}.eml').write_bytes(b.encode()); (d/f'{n}.t').write_text(str(now)); (d/'uid').write_text(str(n)); print(g,a,'->',boite,n)
