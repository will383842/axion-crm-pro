-- KumoMTA : configuration minimale du lot K3. Aucun listener SMTP entrant,
-- aucune injection : l'API d'administration est LOCALE seulement.
local kumo = require 'kumo'

-- K5 : signature DKIM par le serveur (dkim.lua monte a cote de ce fichier).
package.path = '/opt/kumomta/etc/policy/?.lua;' .. package.path
require 'dkim'
-- K7 : log hook vers le relais local (classification des rebonds). loghook.lua est monte ET installe comme dkim.lua.
local loghook = require 'loghook'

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
  }
  loghook.configurer() -- un seul handler `init` : c'est celui-ci
  kumo.start_http_listener {
    listen = "127.0.0.1:8000",
    trusted_hosts = { "127.0.0.1", "::1" },
  }
end)

-- ENV-POOL-C : choix de l'IP de sortie. L'ecouteur d'injection (injection/) a controle l'en-tete X-Envoi-Source
-- (source autorisee pour le domaine, sinon 550), l'a RETIRE du message, et depose le nom de la source comme `tenant`.
-- Table nom de source -> IP d'envoi dediee (une ligne par IP ; marqueur remplace a l'installation, valeurs d'exemple ici).
-- AUCUN repli : une source absente de la table n'a pas de pool, donc le message ne part pas (jamais d'IP par defaut).
-- UN SEUL handler `get_queue_config` (jamais un second dans loghook.lua) : il demande d'abord la file du log hook a
-- loghook.config_file(), puis applique la table SOURCES. Aucun chemin ne rend une configuration sans egress_pool pour un message.
local SOURCES = {
  ['ip-1'] = '<ip-envoi>',
}

kumo.on('get_queue_config', function(domain, tenant, campaign, routing_domain)
  local file_hook = loghook.config_file(domain)
  if file_hook ~= nil then
    return file_hook -- file du log hook (hook actif) : jamais un message d'envoi
  end
  if tenant == nil or SOURCES[tenant] == nil then
    return kumo.make_queue_config { egress_pool = 'axion_sans_source' } -- pool inexistant : refus, pas de repli
  end
  return kumo.make_queue_config { egress_pool = tenant }
end)

kumo.on('get_egress_pool', function(pool_name)
  if SOURCES[pool_name] == nil then
    error('source de sortie inconnue : ' .. tostring(pool_name))
  end
  return kumo.make_egress_pool { name = pool_name, entries = { { name = pool_name } } }
end)

-- Adresse source = l'IP d'envoi dediee de la source demandee.
kumo.on('get_egress_source', function(source_name)
  local ip = SOURCES[source_name]
  if ip == nil then
    error('source de sortie inconnue : ' .. tostring(source_name))
  end
  return kumo.make_egress_source {
    name = source_name,
    source_address = ip,
  }
end)
