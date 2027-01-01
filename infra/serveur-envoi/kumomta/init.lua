-- KumoMTA : configuration minimale du lot K3. Aucun listener SMTP entrant,
-- aucune injection : l'API d'administration est LOCALE seulement.
local kumo = require 'kumo'

-- K5 : signature DKIM par le serveur (dkim.lua monte a cote de ce fichier).
package.path = '/opt/kumomta/etc/policy/?.lua;' .. package.path
require 'dkim'
-- K7 : log hook vers le relais local (classification des rebonds). loghook.lua est monte ET installe comme dkim.lua.
local loghook = require 'loghook'
local sources = require 'sources'
local arret = require 'arret'

-- Pool SANS source : la voie du moteur pour une file toujours suspendue (sa documentation, FAQ « How do I create an always-suspended queue? »).
-- Chaque essai recoit un 451 interne, le message reste en file, aucune connexion n'est ouverte.
local POOL_ARRET = 'axion_arret'

kumo.on('init', function()
  kumo.define_spool {
    name = 'data',
    path = '/var/spool/kumomta/data',
  }
  kumo.define_spool {
    name = 'meta',
    path = '/var/spool/kumomta/meta',
  }
  kumo.configure_local_logs {
    log_dir = '/var/log/kumomta',
    -- Sans duree maximale, un fichier n'est ferme (donc lisible en direct) qu'a pleine taille. Suivi du journal : JOUR-J, « preuve des rebonds ».
    max_segment_duration = '10 seconds',
  }
  loghook.configurer() -- un seul handler `init` : c'est celui-ci
  kumo.start_http_listener {
    listen = "127.0.0.1:8000",
    trusted_hosts = { "127.0.0.1", "::1" },
  }
end)

-- ENV-L1-ETIQ : l'IP de sortie vient de la source portee par `tenant` = espace.source.ip (etiquettes.lua) et de la liste
-- unique sources.json (hors depot). AUCUN repli : source absente ou liste invalide = pas de pool, le message ne part pas.
-- UN SEUL handler `get_queue_config` (jamais un second dans loghook.lua) : la file du log hook d'abord, puis la source.
kumo.on('get_queue_config', function(domain, tenant, campaign, routing_domain)
  local file_hook = loghook.config_file(domain)
  if file_hook ~= nil then
    return file_hook -- file du log hook (hook actif) : jamais un message d'envoi
  end
  if arret.ferme(tenant) then
    return kumo.make_queue_config { egress_pool = POOL_ARRET, max_retry_interval = '20 minutes' } -- repart au plus ~20 min apres la reprise
  end
  local source = sources.du_tenant(tenant)
  if source == nil then
    return kumo.make_queue_config { egress_pool = 'axion_sans_source' } -- pool inexistant : refus, pas de repli
  end
  -- Les essais faits pendant un arret comptent : sans plafond, le premier report apres la reprise attendrait des jours, puis expirerait.
  return kumo.make_queue_config { egress_pool = source, max_retry_interval = '4 hours' }
end)

-- Le nom du pool et de la source porte l'IP (« ip-1.192-0-2-1 ») : un nom garde en cache ne peut pas designer une autre IP.
local function ip_de(nom)
  local ip, annonce = sources.ip(nom)
  if ip == nil then
    error('source de sortie inconnue : ' .. tostring(nom))
  end
  return ip, annonce
end

kumo.on('get_egress_pool', function(pool_name)
  if pool_name == POOL_ARRET then
    return kumo.make_egress_pool { name = POOL_ARRET, entries = {} }
  end
  ip_de(pool_name)
  return kumo.make_egress_pool { name = pool_name, entries = { { name = pool_name } } }
end)

-- Adresse source = l'IP d'envoi dediee de la source demandee ; nom annonce = celui de CETTE IP (son DNS inverse). Sans `ehlo_domain`,
-- le moteur annoncerait le nom de la machine, le meme pour toutes les IP. Un `ehlo_domain` de make_egress_path l'emporterait : n'en poser aucun.
kumo.on('get_egress_source', function(source_name)
  return kumo.make_egress_source {
    name = source_name,
    source_address = ip_de(source_name),
    ehlo_domain = select(2, ip_de(source_name)),
  }
end)
