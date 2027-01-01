-- ENV-L1-ETIQ : la passerelle compose X-Tenant (espace.source.ip) et X-Campaign (id_injection) ; ici on les verifie,
-- on en fait des metas (file « campaign:tenant@domaine ») puis on les RETIRE avant la signature DKIM.
-- X-Nom-Annonce : nom que la passerelle dit au CRM pour cette IP ; il doit etre celui que CE moteur annonce, sinon 451.
-- Appele par les deux handlers de dkim.lua (un second kumo.on remplacerait le premier). Absent, double ou malforme : 550.
-- Source ou IP qui n'est pas celle de NOTRE liste (sources.json change, KumoMTA pas redemarre) : 451, a reessayer.
local kumo = require 'kumo'
local sources = require 'sources'

local UUID = '^' .. ('x'):rep(8) .. '%-' .. ('xxxx%-'):rep(3) .. ('x'):rep(12) .. '$'
UUID = UUID:gsub('x', '[0-9a-f]')

local function unique(msg, nom)
  local valeurs = msg:get_all_named_header_values(nom)
  if #valeurs ~= 1 then
    kumo.reject(550, '5.7.1 etiquette d envoi absente ou en double')
  end
  return valeurs[1]
end

local M = {}

function M.poser(msg)
  local tenant, campagne = unique(msg, 'X-Tenant'), unique(msg, 'X-Campaign')
  local espace = tenant:match('^([^.]+)%.')
  if not espace or not espace:match(UUID) or not campagne:match(UUID) then
    kumo.reject(550, '5.7.1 etiquette d envoi invalide')
  end
  if not sources.du_tenant(tenant) then
    kumo.reject(451, '4.7.1 IP d envoi differente de sources.json vu par KumoMTA : le redemarrer')
  end
  local _, annonce = sources.ip(sources.du_tenant(tenant))
  local dits = msg:get_all_named_header_values('X-Nom-Annonce')
  if #dits ~= 1 or dits[1] ~= annonce then
    kumo.reject(451, '4.7.1 nom annonce different de sources.json vu par KumoMTA : le redemarrer')
  end
  msg:set_meta('tenant', tenant)
  msg:set_meta('campaign', campagne)
  msg:set_meta('espace', espace) -- lue par loghook.lua
  msg:set_meta('id_injection', campagne)
  msg:remove_all_named_headers('X-Tenant')
  msg:remove_all_named_headers('X-Campaign')
  msg:remove_all_named_headers('X-Nom-Annonce')
end

return M
