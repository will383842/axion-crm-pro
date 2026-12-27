# DNS local de l'espace réseau fermé : une seule réponse, le faux annuaire.
import socket,struct,sys,fcntl
ip=sys.argv[1]
if not ip.startswith('127.'):
    s=socket.socket(socket.AF_INET,socket.SOCK_DGRAM); fcntl.ioctl(s,0x8916,struct.pack('16sHH4s8s',b'lo:2',socket.AF_INET,0,socket.inet_aton(ip),b'\0'*8))
u=socket.socket(socket.AF_INET,socket.SOCK_DGRAM); u.bind((ip,53))
while True:
    d,a=u.recvfrom(1500); i=12; n=[]
    while d[i]: n.append(d[i+1:i+1+d[i]].decode()); i+=d[i]+1
    q=d[12:i+5]; t=struct.unpack('>H',d[i+1:i+3])[0]; ok='.'.join(n).lower()=='annuaire-essai.exemple.test'
    r=b'\xc0\x0c'+struct.pack('>HHIH',1,1,60,4)+socket.inet_aton('192.0.2.10') if ok and t==1 else b''
    u.sendto(d[:2]+(b'\x81\x80' if ok else b'\x81\x83')+struct.pack('>HHHH',1,1 if r else 0,0,0)+q+r,a)
