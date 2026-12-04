manage_instance_update() {
    local dir="$1"
    local log_file
    log_file="$(gickers_log_path update)"
    printf "\n  %s🔄 Mise à jour de l'instance gickers.sh : %s%s\n\n" "$C_BOLD$C_CYAN" "$dir" "$C_RESET"

    if [ -d "$dir/.git" ]; then
        sync_git_repo "$dir" "$log_file" "Récupération du dernier code source (git pull)" 0
    fi
    if [ -f "$dir/compose.yaml" ] && command -v docker >/dev/null 2>&1; then
        if [ -f "$dir/.env.docker" ] && ! grep -q '^ACME_EMAIL=' "$dir/.env.docker"; then
            local dom
            dom=$(grep -E '^APP_DOMAIN=' "$dir/.env.docker" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || echo "gickers.sh")
            [ -z "$dom" ] && dom="gickers.sh"
            echo "ACME_EMAIL=admin@${dom}" >> "$dir/.env.docker"
        fi

        sync_app_version_env "$dir"
        run_logged_step "Construction / Mise à jour des images Docker" "$(gickers_log_path update)" "$dir" \
            docker compose --env-file .env.docker build
        run_logged_step "Application des migrations Doctrine" "$log_file" "$dir" \
            docker compose --env-file .env.docker run -T --rm init
        run_logged_step "Redémarrage de la stack applicative" "$log_file" "$dir" \
            docker compose --env-file .env.docker up -d --force-recreate --remove-orphans

        # Vérification SSL / HTTP et émission automatique Let's Encrypt / ZeroSSL
        local upd_dom upd_https
        upd_dom=$(grep -E '^APP_DOMAIN=' "$dir/.env.docker" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || echo "gickers.sh")
        upd_https=$(grep -E '^HTTPS_PORT=' "$dir/.env.docker" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || echo "443")
        verify_caddy_ssl "$upd_dom" "$upd_https"
    elif [ ! -f "$dir/compose.yaml" ] || ! command -v docker >/dev/null 2>&1; then
        if command -v php >/dev/null 2>&1; then
            run_logged_step "Application des migrations Doctrine & vidage du cache" "$log_file" "$dir" \
                bash -c "php bin/console doctrine:migrations:migrate --no-interaction && php bin/console cache:clear"
        fi
        if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet gickers.service 2>/dev/null; then
            run_logged_step "Redémarrage du service systemd" "$log_file" "$dir" \
                systemctl restart gickers.service
        fi
    fi

    printf "  %s✔%s %sInstance mise à jour avec succès.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
    preserve_dir_owner "$dir"
    exit 0
}

manage_instance_restart() {
    local dir="$1"
    local log_file
    log_file="$(gickers_log_path restart)"
    printf "\n  %s🔁 Redémarrage des services : %s%s\n\n" "$C_BOLD$C_CYAN" "$dir" "$C_RESET"

    if [ -f "$dir/compose.yaml" ] && command -v docker >/dev/null 2>&1; then
        run_logged_step "Redémarrage des conteneurs Docker" "$log_file" "$dir" \
            docker compose --env-file .env.docker restart
    elif command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet gickers.service 2>/dev/null; then
        run_logged_step "Redémarrage du service systemd gickers" "$log_file" "$dir" \
            systemctl restart gickers.service
    fi

    printf "  %s✔%s %sServices redémarrés avec succès.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
    exit 0
}

manage_instance_rebuild() {
    local dir="$1"
    local log_file
    log_file="$(gickers_log_path rebuild)"
    printf "\n  %s🏗️  Reconstruction complète des conteneurs : %s%s\n\n" "$C_BOLD$C_CYAN" "$dir" "$C_RESET"

    if [ -f "$dir/compose.yaml" ] && command -v docker >/dev/null 2>&1; then
        sync_app_version_env "$dir"
        run_logged_step "Reconstruction des images Docker (--no-cache)" "$log_file" "$dir" \
            docker compose --env-file .env.docker build --no-cache
        run_logged_step "Redémarrage des conteneurs avec les nouvelles images" "$log_file" "$dir" \
            docker compose --env-file .env.docker up -d --force-recreate
    fi

    printf "  %s✔%s %sImages reconstruites et conteneurs relancés avec succès.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
    exit 0
}

manage_instance_redeploy() {
    local dir="$1"
    local log_file
    log_file="$(gickers_log_path redeploy)"
    printf "\n  %s🚀 Redéploiement (cache, migrations & stack) : %s%s\n\n" "$C_BOLD$C_CYAN" "$dir" "$C_RESET"

    if [ -f "$dir/compose.yaml" ] && command -v docker >/dev/null 2>&1; then
        run_logged_step "Exécution des migrations & warmup cache (init)" "$log_file" "$dir" \
            docker compose --env-file .env.docker run -T --rm init
        run_logged_step "Redéploiement de la stack" "$log_file" "$dir" \
            docker compose --env-file .env.docker up -d
    fi

    printf "  %s✔%s %sRedéploiement terminé avec succès.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
    exit 0
}

manage_instance_edit() {
    local dir="$1"
    local env_file="$dir/.env.docker"
    [ ! -f "$env_file" ] && env_file="$dir/.env.local"
    if [ ! -f "$env_file" ]; then
        printf "  %s✖%s %sFichier de configuration introuvable dans %s%s\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_PINK" "$dir" "$C_RESET"
        exit 1
    fi

    printf "\n  %s⚙️  Édition de la configuration : %s%s\n\n" "$C_BOLD$C_CYAN" "$env_file" "$C_RESET"

    local cur_domain cur_ssh cur_http cur_https cur_signup
    cur_domain=$(grep -E '^APP_DOMAIN=' "$env_file" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || echo "gickers.sh")
    cur_ssh=$(grep -E '^SSH_PORT=' "$env_file" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || echo "22")
    cur_http=$(grep -E '^HTTP_PORT=' "$env_file" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || echo "80")
    cur_https=$(grep -E '^HTTPS_PORT=' "$env_file" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || echo "443")
    cur_signup=$(grep -E '^SOFT_SERVE_ALLOW_SIGNUP=' "$env_file" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || echo "true")

    gum_input "Domaine public (FQDN)" cur_domain "$cur_domain"
    gum_input "Port SSH public" cur_ssh "$cur_ssh"
    gum_input "Port HTTP public" cur_http "$cur_http"
    gum_input "Port HTTPS public" cur_https "$cur_https"

    local SIGN_OPTS=("Inscriptions ouvertes (true)" "Inscriptions fermées (false)")
    gum_choose "Politique d'inscriptions" "${SIGN_OPTS[@]}" && local s_idx=$? || local s_idx=$?
    [ "$s_idx" -eq 1 ] && cur_signup="false" || cur_signup="true"

    local new_ssh_url="ssh://${cur_domain}"
    if [ "$cur_ssh" != "22" ] && [ -n "$cur_ssh" ]; then
        new_ssh_url="ssh://${cur_domain}:${cur_ssh}"
    fi

    sed -i.bak -E \
        -e "s|^APP_DOMAIN=.*|APP_DOMAIN=${cur_domain}|" \
        -e "s|^SSH_PORT=.*|SSH_PORT=${cur_ssh}|" \
        -e "s|^HTTP_PORT=.*|HTTP_PORT=${cur_http}|" \
        -e "s|^HTTPS_PORT=.*|HTTPS_PORT=${cur_https}|" \
        -e "s|^SOFT_SERVE_ALLOW_SIGNUP=.*|SOFT_SERVE_ALLOW_SIGNUP=${cur_signup}|" \
        -e "s|^SOFT_SERVE_SSH_PUBLIC_URL=.*|SOFT_SERVE_SSH_PUBLIC_URL=${new_ssh_url}|" \
        -e "s|^SOFT_SERVE_HTTP_PUBLIC_URL=.*|SOFT_SERVE_HTTP_PUBLIC_URL=https://${cur_domain}|" \
        "$env_file"
    rm -f "${env_file}.bak"

    printf "\n  %s✔%s %sConfiguration mise à jour dans %s%s\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$env_file" "$C_RESET"

    if [ -f "$dir/compose.yaml" ] && command -v docker >/dev/null 2>&1; then
        run_logged_step "Application de la nouvelle configuration aux conteneurs" "$(gickers_log_path edit_apply)" "$dir" \
            docker compose --env-file .env.docker up -d
    fi

    printf "  %s✔%s %sModifications appliquées avec succès.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
    preserve_dir_owner "$dir"
    exit 0
}

manage_instance_delete() {
    local dir="$1"
    local dom="$2"
    [ -z "$dom" ] && dom="cette instance"
    local expected_confirm="DELETE $dom"

    printf "\n"
    printf "  %s⚠️  ATTENTION : DEMANDE DE SUPPRESSION DÉFINITIVE (DELETE)%s\n" "$C_BOLD$C_PINK" "$C_RESET"
    printf "  %sCible : %s%s%s (Répertoire : %s%s%s)%s\n" "$C_MUTED" "$C_BOLD$C_WHITE" "$dom" "$C_RESET" "$C_CYAN" "$dir" "$C_RESET" "$C_RESET"
    printf "  %sCette action est %sIRRÉVERSIBLE%s%s et va détruire définitivement :%s\n" "$C_WHITE" "$C_BOLD$C_PINK" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sTous les conteneurs, réseaux et volumes Docker de cette instance%s\n" "$C_PINK" "$C_RESET" "$C_MUTED" "$C_RESET"
    printf "    %s•%s %sLa base de données PostgreSQL, les dépôts Git et configurations%s\n" "$C_PINK" "$C_RESET" "$C_MUTED" "$C_RESET"
    printf "    %s•%s %sLe dossier d'installation %s sur le serveur%s\n\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_WHITE" "$dir" "$C_RESET"

    local CONFIRM_OPTS=(
        "Non, annuler et conserver mon instance intacte (Recommandé)"
        "Oui, je veux détruire et supprimer définitivement cette instance"
    )
    gum_choose "Confirmation 1/2 : Êtes-vous certain de vouloir supprimer cette instance ?" "${CONFIRM_OPTS[@]}" && local c1=$? || local c1=$?
    if [ "$c1" -ne 1 ]; then
        printf "  %s✔%s %sSuppression annulée. L'instance reste intacte.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
        exit 0
    fi

    local del_confirm=""
    gum_input "Confirmation 2/2 : Tapez '$expected_confirm' pour confirmer" del_confirm "" "$expected_confirm"
    if [ "$del_confirm" != "$expected_confirm" ]; then
        printf "  %s✔%s %sSaisie non conforme ('%s' != '%s'). Suppression annulée, données préservées.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$del_confirm" "$expected_confirm" "$C_RESET"
        exit 0
    fi

    printf "\n  %s🗑️  Suppression définitive en cours pour %s...%s\n" "$C_BOLD$C_PINK" "$dom" "$C_RESET"

    if [ -d "$dir" ] && command -v docker >/dev/null 2>&1; then
        run_logged_step "Arrêt et destruction des conteneurs et volumes Docker" "$(gickers_log_path delete_docker)" "$dir" \
            bash -c "docker compose --env-file .env.docker down -v --remove-orphans || docker compose down -v --remove-orphans || true"
    fi

    if command -v docker >/dev/null 2>&1; then
        docker volume rm -f gickers-sh_gickers-data gickers-sh_gickers-db gickers-sh_gickers-var gickers-sh_gickers-deploy-engine >/dev/null 2>&1 || true
    fi

    if [ -d "$dir" ] && [ "$dir" != "/" ] && [ "$dir" != "$HOME" ]; then
        case "$PWD" in
            "$dir"|"$dir"/*) cd /tmp ;;
        esac
        run_logged_step "Suppression du répertoire $dir" "$(gickers_log_path delete_fs)" "/tmp" \
            rm -rf "$dir"
    fi

    local sudo_bin=""
    [ "$IS_ROOT" -eq 0 ] && [ "$USE_SUDO" = "1" ] && sudo_bin="sudo"
    if [ "$IS_ROOT" -eq 1 ] || [ -n "$sudo_bin" ]; then
        if [ -f /etc/systemd/system/gickers.service ] && grep -qxF "WorkingDirectory=${dir}" /etc/systemd/system/gickers.service 2>/dev/null; then
            $sudo_bin systemctl disable --now gickers.service >/dev/null 2>&1 || true
            $sudo_bin rm -f /etc/systemd/system/gickers.service 2>/dev/null || true
            $sudo_bin systemctl daemon-reload >/dev/null 2>&1 || true
        fi
    fi

    printf "  %s✔%s %sInstance %s supprimée définitivement avec succès. Ports et ressources libérés.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$dom" "$C_RESET"
    exit 0
}

