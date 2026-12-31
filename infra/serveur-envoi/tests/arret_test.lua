-- « Tout arreter » survit au redemarrage du moteur : la VRAIE politique (init.lua et ses modules) est rechargee comme au demarrage,
-- avec l'etat ecrit par la VRAIE passerelle (passerelle/src/Arret.php). Faux module kumo : aucun KumoMTA, aucun envoi.
local D, TMP = arg[1], arg[2]
local A, B = '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222'
local SOURCES = { ['ip-1'] = { ip = '192.0.2.1', ehlo = 'mx1.example.test' } }
local gestes, panne
local function table_de(v) return v end
local ouvrir = io.open
io.open = function(chemin, mode) -- le dossier du serveur, vu dans un dossier jetable
  if panne and chemin:find '^/var/lib/axion%-arret/' then return nil, 'refus', panne end
  return ouvrir((chemin:gsub('^/var/lib/axion%-arret', TMP)), mode)
end
package.path = D .. '/kumomta/?.lua;' .. package.path

-- Demarrage : tous les modules relus, puis `init` (aucune file n'est lue avant).
local function redemarrer()
  gestes = {}
  for _, m in ipairs { 'dkim', 'loghook', 'sources', 'etiquettes', 'arret' } do package.loaded[m] = nil end
  package.loaded.kumo = {
    on = function(nom, f) gestes[nom] = f end, json_load = function() return SOURCES end,
    make_queue_config = table_de, make_egress_pool = table_de, make_egress_source = table_de,
    define_spool = table_de, configure_local_logs = table_de, start_http_listener = table_de,
  }
  dofile(D .. '/kumomta/init.lua')
  gestes.init()
end
-- Documentation du moteur : un pool sans source = echec temporaire 451, le message reste en file et sera reessaye.
local function part(ws)
  local file = gestes.get_queue_config('dest.example.test', ws .. '.ip-1.192-0-2-1', 'c', nil)
  local pool = gestes.get_egress_pool(file.egress_pool)
  if #pool.entries == 0 then return false, file end
  return gestes.get_egress_source(pool.entries[1].name).source_address == '192.0.2.1', file
end
local function php(...)
  local p = assert(io.popen(("php '%s/passerelle/tests/arret-essai.php' %s"):format(D, table.concat({ ... }, ' '))))
  local sortie = p:read '*a'
  return p:close() and sortie
end
local function ecrire(contenu) local f = assert(ouvrir(TMP .. '/etat', 'w')); f:write(contenu); f:close() end
local ko = 0
local function chk(nom, cond) print((cond and 'ok   ' or 'ROUGE ') .. nom); if not cond then ko = 1 end end

local function shell(commande) return os.execute(("bash -c 'umask 022; %s'"):format(commande)) end
local function tout_ferme() redemarrer(); return not part(A) and not part(B) and php('juger', TMP, A) == 'ferme' and php('juger', TMP, B) == 'ferme' end

chk('dossier vide : rien ne part', tout_ferme())
os.remove(TMP)
chk('dossier non monte : rien ne part', tout_ferme())
shell(('source "%s/lib/rendu.sh"; docker() { :; }; etat_initial "%s" /absente/init.lua 0'):format(D, TMP))
redemarrer()
chk('vraie premiere installation, etat ecrit par l installateur : la file part', part(A) and part(B) and php('juger', TMP, A) == 'ouvert')
chk('etat ecrit par la passerelle', php('ecrire', TMP, A))
local ouvert, file = part(A)
chk('meme sans redemarrage : la file arretee ne part plus', not ouvert)
chk('file arretee : essais bornes', file.max_retry_interval == '20 minutes')
redemarrer()
chk('redemarrage : la file de l espace arrete ne part pas', not part(A))
chk('redemarrage : l autre espace part', (part(B)))
php('ecrire', TMP)
chk('reprise : la file repart', (part(A)))

local entete = 'axion-arret 1\n'
for nom, contenu in pairs {
  ['vide'] = '', ['coupe'] = entete .. A .. '\nfin', ['sans fin'] = entete .. A .. '\n', ['compte faux'] = entete .. A .. '\nfin 2\n',
  ['ligne fausse'] = entete .. 'x\nfin 1\n', ['autre version'] = 'axion-arret 2\nfin 0\n', ['suite'] = entete .. 'fin 0\nx',
  ['octets nuls'] = ('\0'):rep(40), ['fin CRLF'] = 'axion-arret 1\r\nfin 0\r\n',
} do
  ecrire(contenu)
  redemarrer()
  chk('abime (' .. nom .. ') : rien ne part, meme avis de la passerelle', not part(A) and not part(B) and php('juger', TMP, B) == 'ferme')
end
ecrire(entete .. B .. '\nfin 1\n')
chk('bien forme : meme avis de la passerelle', part(A) and not part(B) and php('juger', TMP, A) == 'ouvert' and php('juger', TMP, B) == 'ferme')
panne = 13
chk('illisible (droits) : rien ne part', not part(A))
panne = nil
os.remove(TMP .. '/etat')
chk('disparu : rien ne part', tout_ferme())
php('ecrire', TMP)
for _, cible in ipairs { TMP .. '/etat', TMP } do -- KumoMTA a un autre compte : ce qu'il ne peut pas lire est ferme pour lui, la passerelle doit le savoir
  shell(('chmod o-rx "%s"'):format(cible))
  chk('illisible par le moteur : la passerelle le dit ferme', php('juger', TMP, A) == 'ferme')
  php('ecrire', TMP)
  chk('... et une ecriture rend les droits', php('juger', TMP, A) == 'ouvert')
end
os.remove(TMP .. '/etat')
os.execute(("mkdir '%s/etat'"):format(TMP))
chk('un dossier a la place du fichier : rien ne part', not part(A) and php('juger', TMP, A) == 'ferme')
os.exit(ko)
