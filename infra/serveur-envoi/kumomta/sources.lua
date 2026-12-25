-- Liste UNIQUE des sources d'envoi (hors depot, lecture seule) : {"nom": "ip", ...}, 8 au plus.
-- Memes regles que passerelle/src/Sources.php, IP comprises (cas communs : tests/cas-ip.txt).
-- Absente ou invalide, meme pour une seule IP : nil (echec ferme).
local kumo = require 'kumo'

local FICHIER = '/etc/axion-envoi/sources.json'
local M = {}

-- Comme filter_var(FILTER_VALIDATE_IP) de PHP : quatre nombres de 0 a 255, sans zero en tete.
local function ipv4(s)
  local parties = { s:match('^(%d+)%.(%d+)%.(%d+)%.(%d+)$') }
  for _, p in ipairs(parties) do
    if #p > 3 or tonumber(p) > 255 or (#p > 1 and p:sub(1, 1) == '0') then
      return false
    end
  end
  return #parties == 4
end

-- Nombre de blocs de 16 bits d'un cote du double deux-points (vide = 0) ; nil si un bloc est faux.
local function blocs(s)
  local n = 0
  if s == '' then
    return n
  end
  for b in (s .. ':'):gmatch('([^:]*):') do
    if #b > 4 or not b:match('^%x+$') then
      return nil
    end
    n = n + 1
  end
  return n
end

local function ipv6(s)
  local debut, v4 = s:match('^(.*:)([^:]*%.[^:]*)$')
  if v4 then -- IPv4 finale : deux blocs
    if not ipv4(v4) then
      return false
    end
    s = debut .. '0:0'
  end
  local i, j = s:find((':'):rep(2), 1, true)
  if not i then
    return blocs(s) == 8
  end
  local a, b = blocs(s:sub(1, i - 1)), blocs(s:sub(j + 1))
  return a ~= nil and b ~= nil and a + b <= 7
end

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
      or type(ip) ~= 'string' or not (ipv4(ip) or ipv6(ip)) then
      return nil
    end
  end
  if n < 1 or n > 8 then
    return nil
  end
  return liste
end

-- Meme ecriture que Sources::etiquette de la passerelle : « ip-1.192-0-2-1 » (IPv6 : les deux-points deviennent des _).
local function etiquette(nom, ip)
  return nom .. '.' .. (ip:gsub('%.', '-'):gsub(':', '_'))
end

-- Etiquette -> IP, seulement si CE fichier donne encore cette IP a ce nom ; sinon nil. Controle a l'entree ET au depart :
-- un nom dont l'IP change (fichier remplace, moteur redemarre) ne fait jamais partir un message par une autre IP.
function M.ip(attendue)
  local nom = type(attendue) == 'string' and attendue:match('^([^.]+)%.[^.]+$')
  local liste = nom and M.charger()
  local ip = liste and liste[nom]
  if ip and etiquette(nom, ip) == attendue then
    return ip
  end
  return nil
end

-- « espace.source.ip » -> etiquette « source.ip », seulement si elle est dans la liste ; sinon nil.
function M.du_tenant(tenant)
  local attendue = type(tenant) == 'string' and tenant:match('^[^.]+%.([^.]+%.[^.]+)$')
  if attendue and M.ip(attendue) then
    return attendue
  end
  return nil
end

return M
