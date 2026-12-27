-- « Tout arreter » durable : espaces arretes, ecrits par la passerelle (passerelle/src/Arret.php, memes regles) dans un dossier monte
-- en lecture seule. Les suspensions du moteur sont en memoire ; ce fichier, lui, survit a son redemarrage. Relu a chaque configuration de
-- file : aucune file n'a de configuration avant cette lecture, celles relues du disque au demarrage comprises.
-- Jamais ecrit (premiere installation) : rien n'est arrete. Illisible, abime ou disparu : TOUT est arrete.
local DOSSIER = '/var/lib/axion-arret/'
local ABSENT = 2 -- ENOENT ; toute autre erreur est un doute
local UUID = '^' .. ('x'):rep(8) .. '%-' .. ('xxxx%-'):rep(3) .. ('x'):rep(12) .. '$'
UUID = UUID:gsub('x', '[0-9a-f]')
local M = {}

-- Contenu ; sinon nil, et vrai si le fichier n'existe pas.
local function contenu(nom)
  local f, _, code = io.open(DOSSIER .. nom, 'r')
  if not f then
    return nil, code == ABSENT
  end
  local texte = f:read '*a'
  f:close()
  return texte, false
end

-- Table des espaces arretes ; nil = doute.
local function lire()
  local texte, absent = contenu 'etat'
  if absent then
    local _, jamais = contenu 'pose'
    return jamais and {} or nil
  end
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
