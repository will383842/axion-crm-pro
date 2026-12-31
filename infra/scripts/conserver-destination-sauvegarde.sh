#!/usr/bin/env bash
# =============================================================================
# Garde la destination de la sauvegarde hors site quand les scripts changent.
#
# Le dépôt est public : `SB_HOST` et `SB_USER` ne sont plus écrits dans les
# scripts, ils se lisent dans le `.env` du serveur. Le déploiement charge ce
# fichier depuis le commit attendu (`git show`) et l'appelle AVANT le
# `git reset` : la copie du serveur porte encore l'ancienne version, d'où la
# valeur est recopiée dans le `.env` si elle n'y est pas.
#
# Ne JAMAIS afficher une valeur : le journal de l'atelier est public.
# =============================================================================

conserver_destination_sauvegarde() { # <fichier .env> <ancien backup-postgres.sh>
    local env="$1" ancien="$2" nom valeur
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
        valeur=""
        if [ -f "$ancien" ]; then
            valeur="$(sed -n "s/^${nom}=\"\\\${${nom}:-\\([^}]*\\)}\"\$/\\1/p" "$ancien" | head -n 1)"
        fi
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
