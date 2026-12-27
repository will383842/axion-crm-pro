-- Un message ne part JAMAIS par une autre IP que celle demandee : etiquettes composees par la VRAIE passerelle (etiquettes-passerelle.php),
-- lues par la vraie politique Lua (init.lua, dkim.lua, etiquettes.lua, sources.lua) avec un faux module kumo. Aucun KumoMTA, aucun envoi.
local D, FICHIER = arg[1], arg[2]
local gestes = {}
local function table_de(v) return v end
local kumo = {
  on = function(nom, f) gestes[nom] = f end,
  reject = function(code) error('refus ' .. code, 0) end,
  make_queue_config = table_de, make_egress_pool = table_de, make_egress_source = table_de,
  -- Comme KumoMTA : le fichier est relu a chaque appel (ici, celui que voit le conteneur).
  json_load = function()
    local f = assert(io.open(FICHIER))
    local t = {}
    for nom, ip in f:read('*a'):gmatch('"([^"]+)"%s*:%s*"([^"]+)"') do t[nom] = ip end
    f:close()
    return t
  end,
}
package.loaded.kumo = kumo
local ouvrir = io.open
io.open = function(chemin, mode) -- etat « rien d'arrete », pose par installer.sh : sans lui, toute file est fermee (arret_test.lua)
  if chemin ~= '/var/lib/axion-arret/etat' then return ouvrir(chemin, mode) end
  local f = io.tmpfile(); f:write 'axion-arret 1\nfin 0\n'; f:seek 'set'
  return f
end
package.path = D .. '/kumomta/?.lua;' .. package.path
dofile(D .. '/kumomta/init.lua')
local etiquettes = require 'etiquettes'

local ko = 0
local function chk(nom, cond) print((cond and 'ok   ' or 'ROUGE ') .. nom); if not cond then ko = 1 end end
local function liste(contenu) local f = assert(io.open(FICHIER, 'w')); f:write(contenu); f:close() end

-- Ce que la passerelle ecrit en tete du message, avec SA liste, pour l'IP demandee.
local function composer(contenu, ip)
  liste(contenu)
  local p = assert(io.popen(("php '%s/tests/etiquettes-passerelle.php' '%s' '%s'"):format(D, FICHIER, ip)))
  local m = { meta = {}, entetes = {} }
  for ligne in p:lines() do
    local nom, valeur = ligne:gsub('\r', ''):match('^([^:]+): (.+)$')
    if nom then m.entetes[nom] = { valeur } end
  end
  p:close()
  function m:get_all_named_header_values(n) return self.entetes[n] or {} end
  function m:remove_all_named_headers(n) self.entetes[n] = nil end
  function m:set_meta(k, v) self.meta[k] = v end
  return m
end
local function entrer(m) return pcall(etiquettes.poser, m) end
-- Adresse de depart d'un message en file ; nil s'il ne part pas.
local function depart(m)
  local ok, source = pcall(function()
    local pool = gestes.get_egress_pool(gestes.get_queue_config('dest.example.test', m.meta.tenant, m.meta.campaign, nil).egress_pool)
    return gestes.get_egress_source(pool.entries[1].name)
  end)
  return ok and source.source_address or nil
end

-- Journal local : sans duree maximale de segment, le moteur ne ferme un fichier qu'a pleine taille et le suivi en direct reste vide.
local journal
kumo.define_spool, kumo.start_http_listener = function() end, function() end
kumo.configure_local_logs = function(p) journal = p end
gestes.init()
chk('journal local : segment ferme toutes les 10 secondes', journal and journal.log_dir == '/var/log/kumomta' and journal.max_segment_duration == '10 seconds')

local ANCIEN = '{"ip-1":"192.0.2.1","ip-2":"192.0.2.2"}'
for nom, cas in pairs {
  ['IP remplacee'] = { '{"ip-1":"192.0.2.1","ip-2":"192.0.2.3"}', '192.0.2.3' },
  ['deux IP echangees'] = { '{"ip-1":"192.0.2.2","ip-2":"192.0.2.1"}', '192.0.2.1' },
  ['source ajoutee'] = { '{"ip-1":"192.0.2.1","ip-2":"192.0.2.2","ip-3":"192.0.2.3"}', '192.0.2.3' },
  ['IPv6'] = { '{"ip-1":"192.0.2.1","ip-2":"2001:db8::3"}', '2001:db8::3' },
} do
  local m = composer(cas[1], cas[2])
  liste(ANCIEN) -- le conteneur garde l'ancien fichier jusqu'au redemarrage
  local ok, motif = entrer(m)
  chk(nom .. ' : moteur pas redemarre = refus TEMPORAIRE', not ok and motif == 'refus 451')
  m = composer(cas[1], cas[2]) -- redemarre : il lit la nouvelle liste
  chk(nom .. ' : apres redemarrage, part par l IP demandee', entrer(m) and depart(m) == cas[2] and next(m.entetes) == nil)
end

local m = composer(ANCIEN, '192.0.2.2')
chk('liste identique : part par l IP demandee', entrer(m) and depart(m) == '192.0.2.2')
local cache = gestes.get_queue_config('dest.example.test', m.meta.tenant, m.meta.campaign, nil).egress_pool
liste '{"ip-1":"192.0.2.1","ip-2":"192.0.2.3"}'
chk('message deja en file, IP changee ensuite : ne part pas', depart(m) == nil)
chk('pool deja en cache : pas d autre IP non plus', not pcall(gestes.get_egress_source, cache))
liste(ANCIEN)
chk('IP remise : le message en file repart', depart(m) == '192.0.2.2')
os.exit(ko)
