#!/usr/bin/env bash
# =============================================================================
# Garde la destination de la sauvegarde hors site quand les scripts changent.
#
# Le dépôt est public : `SB_HOST` et `SB_USER` ne sont plus écrits dans les
# scripts, ils se lisent dans le `.env` du serveur. S'ils n'y sont pas, on les
# recopie depuis la dernière version de `backup-postgres.sh` qui les portait,
# lue dans l'historique git du serveur. Le déploiement l'appelle juste après
# avoir posé le nouveau commit ; on peut le rejouer sans risque.
#
# Ne JAMAIS afficher une valeur : le journal de l'atelier est public.
# =============================================================================

valeur_historique_sauvegarde() { # <nom> : première valeur par défaut trouvée, de la plus récente à la plus ancienne
    local nom="$1" sha valeur fichier="infra/scripts/backup-postgres.sh"
    for sha in $(git log --format=%H -n 50 -- "$fichier" 2>/dev/null); do
        valeur="$(git show "$sha:$fichier" 2>/dev/null | sed -n "s/^${nom}=\"\\\${${nom}:-\\([^}]*\\)}\"\$/\\1/p")" || continue
        if [ -n "$valeur" ]; then
            printf '%s' "${valeur%%$'\n'*}"
            return 0
        fi
    done
}

conserver_destination_sauvegarde() { # <fichier .env> ; à lancer depuis la racine du dépôt
    local env="$1" nom valeur
    local motif_valeur='^[A-Za-z0-9._-]+$'
    if [ ! -f "$env" ]; then
        echo "destination de sauvegarde : .env absent, rien fait"
        return 0
    fi
    for nom in SB_HOST SB_USER; do
        # La dernière ligne l'emporte quand les scripts chargent le .env.
        if grep -E "^${nom}=" "$env" | tail -n 1 | grep -Eqv "^${nom}=[[:space:]]*(\"\"|'')?[[:space:]]*\$"; then
            echo "$nom : déjà réglé dans le .env"
            continue
        fi
        valeur="$(valeur_historique_sauvegarde "$nom")" || valeur=""
        if ! [[ "$valeur" =~ $motif_valeur ]]; then
            echo "::warning::$nom : absent du .env, la sauvegarde hors site s'arrêtera tant qu'il n'y est pas écrit"
            continue
        fi
        if [ -s "$env" ] && [ -n "$(tail -c1 "$env")" ]; then
            printf '\n' >> "$env" || return 1
        fi
        printf '%s=%s\n' "$nom" "$valeur" >> "$env" || return 1
        echo "$nom : recopié dans le .env"
    done
}
