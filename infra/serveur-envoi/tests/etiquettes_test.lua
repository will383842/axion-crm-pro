-- ENV-L1-ETIQ : tests de sources.lua et etiquettes.lua avec un FAUX module kumo (aucun KumoMTA, aucun envoi).
local D = arg[1]
package.path = D .. '/kumomta/?.lua;' .. package.path
local contenu = {}
local refus = function(code) error('refus ' .. code, 0) end
package.loaded.kumo = { reject = refus, json_load = function() return contenu end }
local sources = require 'sources'
local etiquettes = require 'etiquettes'
local WS, ID = '11111111-1111-4111-8111-111111111111', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'

local function message(entetes)
  local m = { meta = {}, entetes = entetes }
  function m:get_all_named_header_values(n) return self.entetes[n] or {} end
  function m:remove_all_named_headers(n) self.entetes[n] = nil end
  function m:set_meta(k, v) self.meta[k] = v end
  return m
end
local ko = 0
local function chk(nom, cond) print((cond and 'ok   ' or 'ROUGE ') .. nom); if not cond then ko = 1 end end
local function pose(t, c)
  local m = message { ['X-Tenant'] = t, ['X-Campaign'] = c }
  return pcall(etiquettes.poser, m), m
end

contenu = { ['ip-1'] = '192.0.2.1' }
local ok, m = pose({ WS .. '.ip-1' }, { ID })
chk('metas tenant, campaign, espace, id_injection', ok and m.meta.tenant == WS .. '.ip-1' and m.meta.campaign == ID
  and m.meta.espace == WS and m.meta.id_injection == ID)
chk('en-tetes retires', ok and next(m.entetes) == nil)
for nom, cas in pairs {
  absent = { nil, { ID } }, double = { { WS .. '.ip-1', WS .. '.ip-1' }, { ID } },
  ['sans campagne'] = { { WS .. '.ip-1' }, nil }, ['campagne invalide'] = { { WS .. '.ip-1' }, { 'x' } },
  ['source inconnue'] = { { WS .. '.ip-9' }, { ID } }, ['sans source'] = { { WS }, { ID } },
} do
  chk('refus : ' .. nom, not pose(cas[1], cas[2]))
end
chk('source du tenant', sources.du_tenant(WS .. '.ip-1') == 'ip-1' and sources.du_tenant('x') == nil and sources.du_tenant(nil) == nil)
-- Meme table de cas que passerelle/tests/EtiquettesTest.php : Lua et PHP acceptent et refusent les MEMES adresses.
local n = 0
for ligne in io.lines(D .. '/tests/cas-ip.txt') do
  local attendu, ip = ligne:match('^(%l%l) (.+)$')
  if attendu == 'ok' or attendu == 'ko' then
    n = n + 1
    contenu = { ['ip-1'] = ip }
    if (sources.charger() ~= nil) ~= (attendu == 'ok') then chk('IP ' .. ligne, false) end
  end
end
chk('controle des IP identique a PHP', n > 20 and ko == 0)
contenu = { ['ip-1'] = '192.0.2.1', ['ip-2'] = '192.0.2.300' }
chk('une seule IP fausse = aucune source', sources.charger() == nil and sources.du_tenant(WS .. '.ip-1') == nil)
contenu = { ['A.b'] = '192.0.2.1' }
chk('liste invalide = aucune source', sources.charger() == nil and not pose({ WS .. '.ip-1' }, { ID }))
contenu = {}
chk('liste vide = echec ferme', sources.charger() == nil)
os.exit(ko)
