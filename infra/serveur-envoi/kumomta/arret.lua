-- « Tout arreter » durable : espaces arretes, ecrits par la passerelle (passerelle/src/Arret.php, memes regles) dans un dossier monte
-- en lecture seule. Les suspensions du moteur sont en memoire ; ce fichier, lui, survit a son redemarrage. Relu a chaque configuration de
-- file : aucune file n'a de configuration avant cette lecture, celles relues du disque au demarrage comprises.
-- Absent (dossier vide, perdu ou non monte), illisible ou abime : TOUT est arrete. L'etat initial « rien d'arrete » vient d'installer.sh.
local DOSSIER = '/var/lib/axion-arret/'
local UUID = '^' .. ('x'):rep(8) .. '%-' .. ('xxxx%-'):rep(3) .. ('x'):rep(12) .. '$'
UUID = UUID:gsub('x', '[0-9a-f]')
local M = {}

-- Table des espaces arretes ; nil = doute.
local function lire()
  local f = io.open(DOSSIER .. 'etat', 'r')
  if not f then
    return nil
  end
  local texte = f:read '*a'
  f:close()
  local corps, total = (texte or ''):match '^axion%-arret 1\n(.*)fin (%d+)\n$'
  if not corps or (corps ~= '' and corps:sub(-1) ~= '\n') then
    return nil
  end
  local espaces, n = {}, 0
  for ligne in corps:gmatch '([^\n]*)\n' do
    if not ligne:match(UUID) then
      return nil
    end
    espaces[ligne], n = true, n + 1
  end
  return total == tostring(n) and espaces or nil
end

-- Vrai si la file de ce tenant (espace.source.ip) doit rester fermee. Une erreur de lecture ferme aussi.
function M.ferme(tenant)
  local ok, espaces = pcall(lire)
  if not ok or not espaces then
    return true
  end
  return espaces[type(tenant) == 'string' and tenant:match '^([^.]+)%.' or ''] == true
end

return M
