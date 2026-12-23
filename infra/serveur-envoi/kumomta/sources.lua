-- Liste UNIQUE des sources d'envoi (hors depot, lecture seule) : {"nom": "ip", ...}, 8 au plus.
-- Memes regles que passerelle/src/Sources.php. Absente ou invalide : nil (echec ferme).
local kumo = require 'kumo'

local FICHIER = '/etc/axion-envoi/sources.json'
local M = {}

function M.charger()
  local charger_json = (kumo.serde and kumo.serde.json_load) or kumo.json_load
  local ok, liste = pcall(charger_json, FICHIER)
  if not ok or type(liste) ~= 'table' then
    return nil
  end
  local n = 0
  for nom, ip in pairs(liste) do
    n = n + 1
    if type(nom) ~= 'string' or #nom > 31 or not nom:match('^[a-z0-9][a-z0-9-]*$')
      or type(ip) ~= 'string' or not ip:match('^[0-9a-fA-F.:]+$') then
      return nil
    end
  end
  if n < 1 or n > 8 then
    return nil
  end
  return liste
end

-- « espace.source » -> source, seulement si elle est dans la liste ; sinon nil.
function M.du_tenant(tenant)
  local source = type(tenant) == 'string' and tenant:match('^[^.]+%.([^.]+)$')
  local liste = source and M.charger()
  if liste and liste[source] then
    return source
  end
  return nil
end

return M
