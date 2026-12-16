-- K7 : log hook KumoMTA -> relais LOCAL (127.0.0.1) -> passerelle. Lecture seule : aucun envoi, aucune action.
-- Le relais classe (regles TOML validees en CI) ; la passerelle numerote. Si le relais est injoignable, on leve
-- une erreur : KumoMTA reessaie l'enregistrement (rien n'est perdu, la passerelle dedoublonne).
--
-- DETTE K7-D2 (à prouver au banc K10) : ce fichier est ecrit d'apres la documentation de reference de KumoMTA
-- (configure_log_hook, should_enqueue_log_record, get_queue_config, custom_lua), sans KumoMTA reel ici : seul un test
-- STATIQUE le garde. A prouver au banc K10 : (1) le handler `get_queue_config` UNIQUE d'init.lua appelle bien M.config_file(),
-- (2) la garde anti-boucle suffit, (3) le 451 declenche bien un nouvel essai, (4) la meta `espace` arrive au relais.
local kumo = require 'kumo'

local RELAIS = 'http://127.0.0.1:2580/'
local FILE = 'axion_loghook'
-- Secret Lua -> relais : lu dans un fichier HORS depot (monte en lecture seule, voir docker-compose.yml), envoye en
-- en-tete. Le relais le compare AVANT de lire le corps (403 sinon). Absent ou < 32 caracteres : rien n'est envoye.
local FICHIER_SECRET = '/etc/axion-envoi/loghook/relais.secret'

-- INTERRUPTEUR : le hook est DESACTIVE par defaut (le relais n'a ni main ni unite systemd : K7-D5). Il ne s'active que si
-- AXION_LOGHOOK_ACTIF=1 est pose pour le conteneur (docker-compose.yml ; installer.sh seulement avec --avec-loghook).
local ACTIF = os.getenv('AXION_LOGHOOK_ACTIF') == '1'

local M = {}

local function lire_secret()
  local f = io.open(FICHIER_SECRET, 'r')
  if not f then
    return nil
  end
  local secret = (f:read '*a' or ''):gsub('%s+$', '')
  f:close()
  if #secret < 32 or secret:match('^%s') then
    return nil -- trop court, ou blanc de TETE : meme regle que le relais (serveur.py lire_secret), jamais de secret « rogne »
  end
  return secret
end

-- Appele UNE fois par init.lua depuis SON handler `init` (jamais un second handler `init` ici : cet
-- evenement n'en accepte qu'un). `espace` = espace de la session d'injection K4, remonte pour ne jamais melanger.
function M.configurer()
  if not ACTIF then
    return -- hook desactive : aucun journal vers le relais, aucune file axion_loghook
  end
  kumo.configure_log_hook {
    name = FILE,
    meta = { 'id_injection', 'jeton', 'espace' },
    per_record = {
      Reception = { enable = true },
      Delivery = { enable = true },
      Bounce = { enable = true },
      TransientFailure = { enable = true },
      Expiration = { enable = true },
      Any = { enable = false },
    },
  }
end

-- ENV-POOL-C : configuration de la file du log hook, APPELEE par l'unique handler `get_queue_config` d'init.lua.
-- Renvoie la configuration pour la file `axion_loghook` (hook actif seulement), sinon nil : init.lua applique alors son propre choix.
function M.config_file(domain)
  if not ACTIF or domain ~= FILE then
    return nil
  end
  return kumo.make_queue_config {
    protocol = { custom_lua = { constructor = 'make.axion_loghook' } },
    -- Expiration : un enregistrement que le relais n'accepte jamais ne reste pas en file indefiniment.
    -- PERTE ASSUMEE (K7-D11) : passe 2 jours, un enregistrement non livre au relais EXPIRE sans alerte cote hook (la file
    -- du hook n'est pas journalisee : garde anti-boucle). Surveiller la profondeur de la file `axion_loghook` (metrique
    -- KumoMTA scheduled_count{queue="axion_loghook"}) au banc K10 ; voir README.
    max_age = '2 days',
    max_retry_interval = '10 minutes',
  }
end

if ACTIF then
  -- Renvoie TOUJOURS true ou false (jamais nil). Garde anti-boucle : un enregistrement de la file du hook lui-meme
  -- n'est jamais re-journalise vers le hook.
  kumo.on('should_enqueue_log_record', function(msg, hook_name)
    if hook_name ~= FILE then
      return false
    end
    local log_record = msg:get_meta 'log_record'
    if log_record.queue ~= 'axion_loghook' then
      msg:set_meta('queue', FILE)
      return true
    end
    return false
  end)

  -- (ENV-POOL-C) PAS de handler `get_queue_config` ici : un seul existe, celui d'init.lua, qui appelle M.config_file().

  kumo.on('make.axion_loghook', function(domain, tenant, campaign)
    local connection = {}
    local client = kumo.http.build_client {}
    function connection:send(message)
      local secret = lire_secret()
      if not secret then
        kumo.reject(451, 'secret du relais du log hook absent ou trop court') -- reessai : rien ne part sans secret
      end
      local r = client:post(RELAIS):header('Content-Type', 'application/json'):header('X-Axion-Relais-Secret', secret):body(message:get_data()):send()
      if r:status_code() == 200 then
        return
      end
      if r:status_code() == 400 then
        return -- refus DEFINITIF (enregistrement mal forme) : on n'insiste pas, sinon relance sans fin
      end
      kumo.reject(451, 'relais du log hook indisponible') -- reessai par KumoMTA
    end
    function connection:close() end
    return connection
  end)
end

return M
