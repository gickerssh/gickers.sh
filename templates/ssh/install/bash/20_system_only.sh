# ------------------------------------------------------------------------------
# Routine Dédiée : Intégration Système Hôte & Sudoers (--system-only)
# ------------------------------------------------------------------------------
run_system_only() {
    printf "\n"
    printf "  %s🚀 Gickers.sh — Intégration Système Hôte & Sudoers%s\n" "$C_BOLD$C_CYAN" "$C_RESET"
    printf "  %sConfiguration exclusive de l'infrastructure hôte (ports, Docker, OS) :%s\n" "$C_MUTED" "$C_RESET"
    printf "    %s•%s %sDépendances & Docker CE officiel (si manquant)%s\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sLibération port 22 pour Git & bascule OpenSSH vers 2222%s\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sRègles de pare-feu UFW (80, 443, 22, 2222)%s\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sService systemd /etc/systemd/system/gickers.service au boot%s\n\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "  %s✔ Les conteneurs, base de données et données restent inchangés.%s\n\n" "$C_GREEN" "$C_RESET"

    local EXEC_SUDO=""
    if [ "$IS_ROOT" -eq 1 ]; then
        EXEC_SUDO=""
    else
        if command -v sudo >/dev/null 2>&1; then
            local sudo_out
            sudo_out=$(sudo -v 2>&1) && local sudo_res=0 || local sudo_res=$?
            if [ "$sudo_res" -eq 0 ]; then
                EXEC_SUDO="sudo"
            else
                if echo "$sudo_out" | grep -qiE 'not in sudoers|may not run sudo'; then
                    printf "  %s✖%s %sL'utilisateur '%s' n'est pas dans les sudoers sur ce serveur.%s\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_PINK" "$CURRENT_USER" "$C_RESET"
                else
                    printf "  %s✖%s %sAuthentification sudo échouée.%s\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_PINK" "$C_RESET"
                fi
                printf "    %sExécutez cette commande avec un compte administrateur :%s\n" "$C_MUTED" "$C_RESET"
                printf "    %scurl -fsSL https://.../install.sh | sudo bash -s -- --system-only%s\n\n" "$C_CYAN" "$C_RESET"
                exit 1
            fi
        else
            printf "  %s✖%s %sPrivilèges root requis (sudo absent).%s\n\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_PINK" "$C_RESET"
            exit 1
        fi
    fi

    # Localisation du répertoire applicatif
    if [ -z "$INSTALL_DIR" ] || [ ! -f "$INSTALL_DIR/compose.yaml" ]; then
        if [ -f "$PWD/compose.yaml" ]; then
            INSTALL_DIR="$PWD"
        elif [ -n "${SUDO_USER:-}" ] && [ -f "/home/$SUDO_USER/gickers.sh/compose.yaml" ]; then
            INSTALL_DIR="/home/$SUDO_USER/gickers.sh"
        elif [ -f "/var/www/gickers/compose.yaml" ]; then
            INSTALL_DIR="/var/www/gickers"
        else
            local candidate
            candidate=$(find /home -maxdepth 3 -name "compose.yaml" 2>/dev/null | grep -i "gickers" | head -n 1 || true)
            if [ -n "$candidate" ]; then
                INSTALL_DIR="$(dirname "$candidate")"
            fi
        fi
    fi

    if [ -z "$INSTALL_DIR" ] || [ ! -f "$INSTALL_DIR/compose.yaml" ]; then
        if [ "$NON_INTERACTIVE" -eq 0 ]; then
            gum_input "Répertoire de l'application gickers.sh existante" INSTALL_DIR "${INSTALL_DIR:-/home/${SUDO_USER:-$CURRENT_USER}/gickers.sh}"
        fi
    fi

    if [ ! -f "$INSTALL_DIR/compose.yaml" ]; then
        printf "  %s✖%s %sFichier compose.yaml introuvable dans '%s'.%s\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_PINK" "$INSTALL_DIR" "$C_RESET"
        printf "    %sPrécisez le chemin avec : --dir <chemin>%s\n\n" "$C_MUTED" "$C_RESET"
        exit 1
    fi

    printf "  %s✔%s %sApplication détectée dans : ${C_BOLD}${C_GOLD}%s${C_RESET}\n" "$C_GREEN" "$C_RESET" "$C_WHITE" "$INSTALL_DIR"

    # Charger APP_DOMAIN depuis .env.docker
    if [ -f "$INSTALL_DIR/.env.docker" ]; then
        local cfg_domain
        cfg_domain=$(grep -E '^APP_DOMAIN=' "$INSTALL_DIR/.env.docker" | cut -d '=' -f2- | tr -d ' "' || true)
        [ -n "$cfg_domain" ] && DOMAIN="$cfg_domain"
    fi

    local app_owner
    app_owner=$(stat -c '%U' "$INSTALL_DIR" 2>/dev/null || stat -f '%Su' "$INSTALL_DIR" 2>/dev/null || echo "${SUDO_USER:-$CURRENT_USER}")
    [ "$app_owner" = "root" ] && [ -n "${SUDO_USER:-}" ] && app_owner="$SUDO_USER"
    SYSTEM_USER="$app_owner"
    SSH_PORT="22"

    if [ "$NON_INTERACTIVE" -eq 0 ]; then
        gum_confirm "Appliquer la configuration système hôte pour $DOMAIN ($INSTALL_DIR) ?" 1 || {
            printf "\n  %sℹ%s %sOpération annulée.%s\n\n" "$C_CYAN" "$C_RESET" "$C_MUTED" "$C_RESET"
            exit 0
        }
    fi

    if [ "$DRY_RUN" -eq 1 ]; then
        printf "\n  %s✔%s %s[DRY-RUN] Validation réussie. Aucune modification système effectuée.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_GREEN" "$C_RESET"
        exit 0
    fi

# 1. Groupe docker
if id -u "$SYSTEM_USER" >/dev/null 2>&1; then
    if [ "$PKG_MGR" = "apk" ]; then
        $EXEC_SUDO addgroup "$SYSTEM_USER" docker 2>/dev/null || true
    elif command -v usermod >/dev/null 2>&1; then
        $EXEC_SUDO usermod -aG docker "$SYSTEM_USER" 2>/dev/null || true
    elif [ "$OS_NAME" = "darwin" ]; then
        $EXEC_SUDO dseditgroup -o edit -a "$SYSTEM_USER" -t user docker 2>/dev/null || true
    fi
fi


    # 2. Docker si non installé
    install_docker_if_missing "$(gickers_log_path system_docker)" "Installation officielle de Docker & Compose" 1 ""

    # 3. Bascule OpenSSH vers 2222
    switch_host_sshd_to_2222 "$(gickers_log_path system_sshd)" "Bascule de OpenSSH hôte sur le port 2222 (port 22 libéré)"

    # Mise à jour du port dans .env.docker
    if [ -f "$INSTALL_DIR/.env.docker" ]; then
        sed -i -E 's/^SOFT_SERVE_SSH_PORT=.*/SOFT_SERVE_SSH_PORT=22/' "$INSTALL_DIR/.env.docker" 2>/dev/null || true
        sed -i -E "s|^SOFT_SERVE_SSH_URL=.*|SOFT_SERVE_SSH_URL=ssh://${DOMAIN}|" "$INSTALL_DIR/.env.docker" 2>/dev/null || true
    fi


    # 4. Pare-feu UFW
    configure_ufw_firewall "$(gickers_log_path system_ufw)" "Installation et application des règles UFW (80, 443, 22, 2222)" 80 443 22 0

    # 5. Service systemd
    local systemd_user_line=""
    if [ "$SYSTEM_USER" != "root" ] && id -u "$SYSTEM_USER" >/dev/null 2>&1; then
        systemd_user_line="User=${SYSTEM_USER}
Group=${SYSTEM_USER}"
    fi

    run_logged_step "Enregistrement et activation de gickers.service" "$(gickers_log_path system_service)" "$PWD" \
        bash -c "
            echo '[Unit]
Description=Gickers.sh Git Forge & Container Platform
Requires=docker.service
After=docker.service network-online.target
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
${systemd_user_line}
WorkingDirectory=${INSTALL_DIR}
ExecStart=/usr/bin/docker compose --env-file .env.docker up -d
ExecStop=/usr/bin/docker compose --env-file .env.docker down
ExecReload=/usr/bin/docker compose --env-file .env.docker restart
TimeoutStartSec=300

[Install]
WantedBy=multi-user.target' | $EXEC_SUDO tee /etc/systemd/system/gickers.service >/dev/null

            $EXEC_SUDO systemctl daemon-reload || true
            $EXEC_SUDO systemctl enable gickers.service || true
        "

    # Recharger les conteneurs pour appliquer le port 22
    if command -v docker >/dev/null 2>&1; then
        run_logged_step "Actualisation des conteneurs pour le port 22" "$(gickers_log_path system_containers)" "$INSTALL_DIR" \
            docker compose --env-file .env.docker up -d
    fi

    # 5. Auto-déploiement (Webhook Option A : adnanh/webhook + systemd + Caddy)
    if [ "${STEP_AUTO_DEPLOY:-skip}" = "skip" ] && [ "${NON_INTERACTIVE:-0}" -eq 0 ]; then
        if gum_confirm "Activer l'auto-déploiement par webhook (adnanh/webhook + systemd + Caddy) ?" 0; then
            STEP_AUTO_DEPLOY="auto"
            AUTO_DEPLOY_DOMAIN="${AUTO_DEPLOY_DOMAIN:-deploy.$DOMAIN}"
            AUTO_DEPLOY_DOMAIN=$(gum_input "Domaine du webhook d'auto-déploiement" "$AUTO_DEPLOY_DOMAIN" "$AUTO_DEPLOY_DOMAIN")
        fi
    fi

    if [ "${STEP_AUTO_DEPLOY:-skip}" = "auto" ]; then
        AUTO_DEPLOY_DOMAIN="${AUTO_DEPLOY_DOMAIN:-deploy.$DOMAIN}"
        DEPLOY_SELF_DIR="$INSTALL_DIR/scripts/deploy-self"
        if [ -d "$DEPLOY_SELF_DIR" ]; then
            if ! command -v webhook >/dev/null 2>&1 && command -v apt-get >/dev/null 2>&1; then
                $EXEC_SUDO apt-get update -qq >/dev/null 2>&1 || true
                $EXEC_SUDO apt-get install -y -qq webhook >/dev/null 2>&1 || true
            fi

            if command -v webhook >/dev/null 2>&1; then
                AUTO_DEPLOY_SECRET="$(openssl rand -hex 32 2>/dev/null || head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
                chmod +x "$DEPLOY_SELF_DIR/deploy.sh" 2>/dev/null || true

                sed \
                    -e "s|/opt/gickers.sh/scripts/deploy-self/deploy.sh|$DEPLOY_SELF_DIR/deploy.sh|g" \
                    -e "s|REMPLACER_PAR_SECRET_HMAC|$AUTO_DEPLOY_SECRET|g" \
                    "$DEPLOY_SELF_DIR/hooks.json" > "$DEPLOY_SELF_DIR/hooks.local.json"

                sed \
                    -e "s|/opt/gickers.sh/scripts/deploy-self/hooks.json|$DEPLOY_SELF_DIR/hooks.local.json|g" \
                    "$DEPLOY_SELF_DIR/gickers-deploy.service" | $EXEC_SUDO tee /etc/systemd/system/gickers-deploy.service >/dev/null

                $EXEC_SUDO systemctl daemon-reload >/dev/null 2>&1 || true
                $EXEC_SUDO systemctl enable --now gickers-deploy >/dev/null 2>&1 || true

                if [ -f /etc/caddy/Caddyfile ] && ! grep -q "$AUTO_DEPLOY_DOMAIN" /etc/caddy/Caddyfile 2>/dev/null; then
                    printf "\n%s {\n    reverse_proxy 127.0.0.1:9000\n}\n" "$AUTO_DEPLOY_DOMAIN" | $EXEC_SUDO tee -a /etc/caddy/Caddyfile >/dev/null
                    $EXEC_SUDO systemctl reload caddy >/dev/null 2>&1 || true
                fi

                printf "  %s✓%s Auto-déploiement configuré sur %shttps://%s/hooks/deploy-gickers%s\n" "$C_GREEN" "$C_RESET" "$C_CYAN" "$AUTO_DEPLOY_DOMAIN" "$C_RESET"
                printf "  %sℹ%s Secret HMAC : %s%s%s\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$AUTO_DEPLOY_SECRET" "$C_RESET"
            else
                printf "  %s!%s Paquet 'webhook' introuvable : auto-déploiement ignoré.\n" "$C_YELLOW" "$C_RESET"
            fi
        fi
    fi

    # Bannière finale de succès
    printf "\n"
    printf "  %s✔ Gickers.sh — Intégration Système Hôte & Sudoers Terminée%s\n" "$C_BOLD$C_GREEN" "$C_RESET"
    printf "  %sLes privilèges et services hôte sont désormais configurés :%s\n" "$C_MUTED" "$C_RESET"
    printf "    %s•%s %sPort Git SSH     : Port 22 réservé pour Git%s\n" "$C_GREEN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sOpenSSH Système  : Port 2222 (ssh -p 2222 user@host)%s\n" "$C_GREEN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sPare-feu UFW     : Ports 80, 443, 22 et 2222 autorisés%s\n" "$C_GREEN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sService systemd  : /etc/systemd/system/gickers.service au boot%s\n\n" "$C_GREEN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "  %sRépertoire applicatif : %s%s\n" "$C_MUTED" "$INSTALL_DIR" "$C_RESET"
    printf "  %s✔ Vos données, base de données et utilisateurs sont restés intacts.%s\n\n" "$C_GREEN" "$C_RESET"
    exit 0
}

