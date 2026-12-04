# ------------------------------------------------------------------------------
# 4. Exécution des Étapes Système Sélectionnées
# ------------------------------------------------------------------------------
EXEC_SUDO=""
if [ "$IS_ROOT" -eq 1 ]; then
    EXEC_SUDO=""
elif [ -n "$SUDO_CMD" ]; then
    EXEC_SUDO="sudo"
fi

# A. Utilisateur système dédié et Docker CE
if [ "$IS_ROOT" -eq 1 ] || [ -n "$EXEC_SUDO" ]; then
    # Création de l'utilisateur système dédié si nécessaire
    if [ "$SYSTEM_USER" != "root" ] && ! id -u "$SYSTEM_USER" >/dev/null 2>&1; then
        (
            if [ "$PKG_MGR" = "apk" ]; then
                $EXEC_SUDO adduser -D -s /bin/sh "$SYSTEM_USER" >/dev/null 2>&1 || true
            else
                $EXEC_SUDO useradd -m -s /bin/bash -U "$SYSTEM_USER" >/dev/null 2>&1 || true
            fi
        ) < /dev/null &
        gum_spin $! "Création de l'utilisateur système dédié ($SYSTEM_USER)..."
    fi
fi

if [ "$STEP_DOCKER" = "auto" ] && [ -n "$EXEC_SUDO" -o "$IS_ROOT" -eq 1 ]; then
    install_docker_if_missing "$(gickers_log_path docker_install)" "Installation et configuration de Docker & Compose" 0 "openssl tar"
    if [ "$SYSTEM_USER" != "root" ] && id -u "$SYSTEM_USER" >/dev/null 2>&1; then
        if [ "$PKG_MGR" = "apk" ]; then
            $EXEC_SUDO addgroup "$SYSTEM_USER" docker 2>/dev/null || true
        elif command -v usermod >/dev/null 2>&1; then
            $EXEC_SUDO usermod -aG docker "$SYSTEM_USER" 2>/dev/null || true
        elif [ "$OS_NAME" = "darwin" ]; then
            $EXEC_SUDO dseditgroup -o edit -a "$SYSTEM_USER" -t user docker 2>/dev/null || true
        fi
    fi
    if [ -n "${SUDO_USER:-}" ] && [ "$SUDO_USER" != "root" ]; then
        if [ "$PKG_MGR" = "apk" ]; then
            $EXEC_SUDO addgroup "$SUDO_USER" docker 2>/dev/null || true
        else
            $EXEC_SUDO usermod -aG docker "$SUDO_USER" 2>/dev/null || true
        fi
    elif [ "$IS_ROOT" -eq 0 ]; then
        if [ "$PKG_MGR" = "apk" ]; then
            $EXEC_SUDO addgroup "$CURRENT_USER" docker 2>/dev/null || true
        else
            $EXEC_SUDO usermod -aG docker "$CURRENT_USER" 2>/dev/null || true
        fi
    fi
fi

# B. Bascule OpenSSH hôte vers le port 2222
if [ "$STEP_SSHD" = "auto" ] && [ -n "$EXEC_SUDO" -o "$IS_ROOT" -eq 1 ]; then
    switch_host_sshd_to_2222 "$(gickers_log_path sshd_switch)" "Bascule sécurisée de OpenSSH hôte vers le port 2222 (port 22 libéré)"
    printf "\n  %s!%s %s[IMPORTANT] OpenSSH hôte écoute désormais sur le port 2222 :%s\n" "$C_GOLD" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
    printf "    %sssh -p 2222 $(whoami)@<IP_VPS>%s\n\n" "$C_CYAN" "$C_RESET"
fi

# C. Règles de pare-feu UFW
if [ "$STEP_FIREWALL" = "auto" ] && [ -n "$EXEC_SUDO" -o "$IS_ROOT" -eq 1 ]; then
    configure_ufw_firewall "$(gickers_log_path ufw)" "Installation et configuration des règles de pare-feu UFW" "$HTTP_PORT" "$HTTPS_PORT" "$SSH_PORT" 1
fi
# ------------------------------------------------------------------------------
# 5. Répertoire Applicatif et Synchronisation du Projet
# ------------------------------------------------------------------------------
if [ "${SKIP_APP_DEPLOY:-0}" -eq 0 ]; then
    mkdir -p "$INSTALL_DIR"
    cd "$INSTALL_DIR"

    # Exécution du Hard Reset si demandé et confirmé
    if [ "${HARD_RESET:-0}" -eq 1 ]; then
        (
            if command -v docker >/dev/null 2>&1; then
                docker compose --env-file .env.docker down -v --remove-orphans >/dev/null 2>&1 || docker compose down -v --remove-orphans >/dev/null 2>&1 || true
                docker volume rm -f gickers-sh_gickers-data gickers-sh_gickers-db gickers-sh_gickers-var gickers-sh_gickers-deploy-engine >/dev/null 2>&1 || true
            fi
            if [ -f .env.docker ]; then
                mv .env.docker .env.docker.reset.$(date +%s).bak 2>/dev/null || rm -f .env.docker
            fi
            rm -rf .data var/cache var/log 2>/dev/null || true
        ) < /dev/null &
        gum_spin $! "Exécution du Hard Reset (destruction des conteneurs, volumes et bases de données)..."
        printf "  %s✔%s %sHard reset terminé avec succès. Démarrage d'une installation vierge.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"

        APP_SECRET=""
        POSTGRES_PASSWORD=""
        ADMIN_CLAIM_TOKEN=""
        ADMIN_SSH_KEY=""
    fi

    git config --global --add safe.directory "$INSTALL_DIR" 2>/dev/null || true

    if [ -d "$INSTALL_DIR/.git" ]; then
        sync_git_repo "$INSTALL_DIR" "$(gickers_log_path git_pull)" "Mise à jour du projet gickers.sh vers la dernière version" 1
    elif [ ! -f "$INSTALL_DIR/compose.yaml" ]; then
        if [ -n "$PROJECT_ROOT" ] && [ -f "$PROJECT_ROOT/compose.yaml" ] && [ "$PROJECT_ROOT" != "$INSTALL_DIR" ]; then
            run_logged_step "Copie des fichiers sources vers $INSTALL_DIR" "$(gickers_log_path source_copy)" "$INSTALL_DIR" \
                bash -c "tar --exclude='.git' --exclude='.data' --exclude='var' -cf - -C '$PROJECT_ROOT' . | tar -xf - -C '$INSTALL_DIR'"
        else
            local repo_url
            repo_url="$(resolve_gickers_repo_url)"
            run_logged_step "Téléchargement du projet gickers.sh" "$(gickers_log_path git_clone)" "$INSTALL_DIR" \
                bash -c "
                    command -v git >/dev/null 2>&1 || { echo 'git introuvable pour cloner le projet'; exit 1; }
                    if [ -d .git ]; then
                        git remote add origin '$repo_url' 2>/dev/null || git remote set-url origin '$repo_url'
                        git fetch --depth 1 origin main && (git reset --hard origin/main 2>/dev/null || git checkout -f -B main origin/main)
                    elif git clone --depth 1 '$repo_url' . 2>/dev/null; then
                        true
                    else
                        git init
                        git remote add origin '$repo_url' 2>/dev/null || git remote set-url origin '$repo_url'
                        git fetch --depth 1 origin main
                        git checkout -f -B main origin/main
                    fi
                    [ -f compose.yaml ] || { echo 'compose.yaml introuvable après téléchargement'; exit 1; }
                "
        fi
    fi

    mkdir -p .data .data/caddy/sites var var/cache var/log
    chmod 755 .data .data/caddy/sites var 2>/dev/null || true
    [ ! -f .env ] && touch .env 2>/dev/null || true

    # Si l'utilisateur actuel peut sudo ou si root, s'assurer que le répertoire appartient à CURRENT_USER
    if [ "$IS_ROOT" -eq 1 ]; then
        if [ "$SYSTEM_USER" != "root" ] && id -u "$SYSTEM_USER" >/dev/null 2>&1; then
            chown -R "$SYSTEM_USER":"$SYSTEM_USER" "$INSTALL_DIR" 2>/dev/null || true
        fi
    elif [ -n "$EXEC_SUDO" ]; then
        $EXEC_SUDO chown -R "$CURRENT_USER" "$INSTALL_DIR" 2>/dev/null || true
    fi

    # --------------------------------------------------------------------------
    # 6. Configuration de l'Environnement (.env.docker ou .env.local)
    # --------------------------------------------------------------------------
    if [ -z "${APP_SECRET:-}" ]; then
        APP_SECRET=$(openssl rand -hex 16 2>/dev/null || date +%s%N | sha256sum | head -c 32)
    fi
    if [ -z "${POSTGRES_PASSWORD:-}" ]; then
        POSTGRES_PASSWORD=$(openssl rand -base64 24 2>/dev/null | tr -dc 'a-zA-Z0-9' | head -c 24 || echo "gickers_secret_pass_$(date +%s)")
    fi
    ADMIN_CLAIM_TOKEN=""
    if [ -z "$ADMIN_SSH_KEY" ]; then
        ADMIN_CLAIM_TOKEN=$(openssl rand -hex 16 2>/dev/null || date +%s%N | sha256sum | head -c 32)
    fi

    if [ "$SSH_PORT" = "22" ]; then
        SOFT_SERVE_SSH_URL="ssh://${DOMAIN}"
    else
        SOFT_SERVE_SSH_URL="ssh://${DOMAIN}:${SSH_PORT}"
    fi

    if [ "$MODE" = "native" ]; then
        # Configuration Native (.env.local)
        cat > .env.local << EOF
# ==============================================================================
# Native Host Environment for Gickers.sh (Domain: ${DOMAIN})
# Generated automatically on $(date -u +"%Y-%m-%dT%H:%M:%SZ" 2>/dev/null || date)
# ==============================================================================

APP_ENV=prod
APP_DEBUG=0
APP_SECRET=${APP_SECRET}
APP_DOMAIN=${DOMAIN}

# Database SQLite locale
DATABASE_URL="sqlite:///%kernel.project_dir%/.data/gickers-sh.db"
MESSENGER_TRANSPORT_DSN="doctrine://default?auto_setup=0"

# Ports et URLs publiques
SOFT_SERVE_NAME="${APP_NAME}"
SOFT_SERVE_SSH_LISTEN_ADDR="0.0.0.0:${SSH_PORT}"
SOFT_SERVE_SSH_PUBLIC_URL="${SOFT_SERVE_SSH_URL}"
SOFT_SERVE_HTTP_LISTEN_ADDR="0.0.0.0:${HTTP_PORT}"
SOFT_SERVE_HTTP_PUBLIC_URL="http://${DOMAIN}:${HTTP_PORT}"

# Politiques & Accès
SOFT_SERVE_LFS_ENABLED=${LFS_ENABLED}
SOFT_SERVE_ANON_ACCESS=${ANON_ACCESS}
SOFT_SERVE_ALLOW_KEYLESS=${ALLOW_KEYLESS}
SOFT_SERVE_INITIAL_ADMIN_KEYS="${ADMIN_SSH_KEY}"
SOFT_SERVE_INITIAL_ADMIN_TOKEN="${ADMIN_CLAIM_TOKEN}"
SOFT_SERVE_ALLOW_SIGNUP=${ALLOW_SIGNUP}
EOF
        chmod 600 .env.local 2>/dev/null || true
        printf "  %s✔%s %sConfiguration native .env.local initialisée.%s
" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"

        # ----------------------------------------------------------------------
        # 7. Build et Démarrage Natif
        # ----------------------------------------------------------------------
        deploy_log="$(gickers_log_path deploy)"
        : > "$deploy_log"

        (
            if [ ! -f vendor/autoload.php ]; then
                composer install --no-dev --optimize-autoloader >> "$deploy_log" 2>&1
            fi
            chmod +x bin/soft bin/console
            if [ ! -x bin/gickers-ssh ]; then
                ( cd cmd/gickers-ssh && go build -o ../../bin/gickers-ssh . >> "$deploy_log" 2>&1 )
            fi
        ) < /dev/null &
        if ! gum_spin $! "Compilation du gateway gickers-ssh et installation Composer..."; then
            printf "
  %s✖%s %sÉchec de la compilation / installation native.%s
" "$C_PINK" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
            tail -n 25 "$deploy_log" | sed 's/^/    /'
            exit 1
        fi

        (
            ./bin/soft doctrine:migrations:migrate --allow-no-migration --no-interaction >> "$deploy_log" 2>&1
        ) < /dev/null &
        if ! gum_spin $! "Exécution des migrations SQLite & initialisation Doctrine..."; then
            printf "
  %s✖%s %sÉchec des migrations Doctrine.%s
" "$C_PINK" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
            tail -n 25 "$deploy_log" | sed 's/^/    /'
            exit 1
        fi
    else
        # Configuration Docker (.env.docker)
        if [ -f .env.docker ]; then
            if [ ! -r .env.docker ]; then
                if [ -n "$EXEC_SUDO" ]; then
                    $EXEC_SUDO chmod 644 .env.docker 2>/dev/null || true
                    $EXEC_SUDO chown "$CURRENT_USER" .env.docker 2>/dev/null || true
                else
                    chmod 644 .env.docker 2>/dev/null || true
                fi
            fi

            if [ -r .env.docker ]; then
                cp .env.docker .env.docker.bak 2>/dev/null || true
                EXISTING_SECRET=$(grep -E '^APP_SECRET=' .env.docker 2>/dev/null | cut -d '=' -f2- || true)
                EXISTING_PG_PASS=$(grep -E '^POSTGRES_PASSWORD=' .env.docker 2>/dev/null | cut -d '=' -f2- || true)
                EXISTING_CLAIM_TOKEN=$(grep -E '^SOFT_SERVE_INITIAL_ADMIN_TOKEN=' .env.docker 2>/dev/null | cut -d '=' -f2- | tr -d '"' || true)
                EXISTING_ADMIN_KEYS=$(grep -E '^SOFT_SERVE_INITIAL_ADMIN_KEYS=' .env.docker 2>/dev/null | cut -d '=' -f2- | tr -d '"' || true)
                EXISTING_ACME_EMAIL=$(grep -E '^ACME_EMAIL=' .env.docker 2>/dev/null | cut -d '=' -f2- | tr -d '"' || true)
                EXISTING_ACME_CA=$(grep -E '^ACME_CA=' .env.docker 2>/dev/null | cut -d '=' -f2- | tr -d '"' || true)
                if [ -n "$EXISTING_SECRET" ]; then
                    APP_SECRET="$EXISTING_SECRET"
                fi
                if [ -n "$EXISTING_PG_PASS" ]; then
                    POSTGRES_PASSWORD="$EXISTING_PG_PASS"
                fi
                if [ -n "$EXISTING_CLAIM_TOKEN" ] && [ -z "$ADMIN_SSH_KEY" ]; then
                    ADMIN_CLAIM_TOKEN="$EXISTING_CLAIM_TOKEN"
                fi
                if [ -n "$EXISTING_ADMIN_KEYS" ] && [ -z "$ADMIN_SSH_KEY" ]; then
                    ADMIN_SSH_KEY="$EXISTING_ADMIN_KEYS"
                fi
                if [ -n "$EXISTING_ACME_EMAIL" ] && [ -z "$ACME_EMAIL" ]; then
                    ACME_EMAIL="$EXISTING_ACME_EMAIL"
                fi
                if [ -n "$EXISTING_ACME_CA" ]; then
                    ACME_CA="$EXISTING_ACME_CA"
                fi
            fi
        fi

        [ -z "${ACME_EMAIL:-}" ] && ACME_EMAIL="admin@${DOMAIN}"

        RESOLVED_CADDY_TLS=""
        if [ -f "certs/${DOMAIN}.pem" ] && [ -f "certs/${DOMAIN}-key.pem" ]; then
            RESOLVED_CADDY_TLS="tls /app/certs/${DOMAIN}.pem /app/certs/${DOMAIN}-key.pem"
        elif [ -f "${DOMAIN}.pem" ] && [ -f "${DOMAIN}-key.pem" ]; then
            RESOLVED_CADDY_TLS="tls /app/${DOMAIN}.pem /app/${DOMAIN}-key.pem"
        elif [ -f "certs/${DOMAIN}+1.pem" ] && [ -f "certs/${DOMAIN}+1-key.pem" ]; then
            RESOLVED_CADDY_TLS="tls /app/certs/${DOMAIN}+1.pem /app/certs/${DOMAIN}+1-key.pem"
        elif [ -f "${DOMAIN}+1.pem" ] && [ -f "${DOMAIN}+1-key.pem" ]; then
            RESOLVED_CADDY_TLS="tls /app/${DOMAIN}+1.pem /app/${DOMAIN}+1-key.pem"
        fi


        write_docker_env_file .env.docker

        chmod 600 .env.docker 2>/dev/null || true
        printf "  %s✔%s %sConfiguration .env.docker initialisée.%s
" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"

        # ----------------------------------------------------------------------
        # 7. Build et Déploiement Docker Compose
        # ----------------------------------------------------------------------
        deploy_log="$(gickers_log_path deploy)"

        # A. Build des conteneurs avec affichage complet BuildKit & live streaming
        sync_app_version_env "$INSTALL_DIR"
        run_logged_step "Construction des conteneurs Docker (PHP, gickers-ssh, FrankenPHP)" "$deploy_log" "$INSTALL_DIR" \
            docker compose --env-file .env.docker build

        # B. Démarrage de PostgreSQL
        run_logged_step "Démarrage de PostgreSQL" "$deploy_log" "$INSTALL_DIR" \
            docker compose --env-file .env.docker up -d postgres

        # Wait for PostgreSQL readiness
        (
            RETRY=0
            MAX_RETRY=30
            until docker compose --env-file .env.docker exec -T postgres pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB" < /dev/null >/dev/null 2>&1 || [ $RETRY -eq $MAX_RETRY ]; do
                sleep 1
                RETRY=$((RETRY + 1))
            done
            [ $RETRY -lt $MAX_RETRY ]
        ) < /dev/null &
        if ! gum_stream_spin $! "Attente de disponibilité de PostgreSQL..."; then
            printf "  %s!%s %sPostgreSQL ne répond pas encore à pg_isready après 30s, poursuite via depends_on...%s\n" "$C_GOLD" "$C_RESET" "$C_MUTED" "$C_RESET"
        fi

        # C. Exécution des migrations Doctrine & initialisation
        run_logged_step "Exécution des migrations Doctrine & initialisation du serveur" "$deploy_log" "$INSTALL_DIR" \
            docker compose --env-file .env.docker run -T --rm init

        # D. Démarrage complet de la stack Docker Compose
        run_logged_step "Démarrage complet de la stack (HTTP, SSH, Worker, Deploy-Engine)" "$deploy_log" "$INSTALL_DIR" \
            docker compose --env-file .env.docker up -d

        # E. Vérification de disponibilité SSL / HTTP et détection d'erreurs TLS Caddy
        # E. Vérification de disponibilité SSL / HTTP et détection d'erreurs TLS Caddy
        verify_caddy_ssl "$DOMAIN" "$HTTPS_PORT"
    fi
fi

# ------------------------------------------------------------------------------
# 8. Service Système de Démarrage (systemd ou openrc)
# ------------------------------------------------------------------------------
if [ "$STEP_SYSTEMD" = "auto" ] && [ -n "$EXEC_SUDO" -o "$IS_ROOT" -eq 1 ]; then
    SYSTEMD_USER_DIRECTIVE=""
    if [ "$SYSTEM_USER" != "root" ] && id -u "$SYSTEM_USER" >/dev/null 2>&1; then
        SYSTEMD_USER_DIRECTIVE="User=${SYSTEM_USER}
Group=${SYSTEM_USER}"
    fi

    (
        if [ "$INIT_SYSTEM" = "openrc" ]; then
            cat << 'INIT_EOF' | $EXEC_SUDO tee /etc/init.d/gickers >/dev/null
#!/sbin/openrc-run
description="Gickers.sh Git Forge & Container Platform"

depend() {
    need docker
    after network-online
}

start() {
    ebegin "Starting Gickers.sh"
    cd ${INSTALL_DIR} && /usr/bin/docker compose --env-file .env.docker up -d
    eend $?
}

stop() {
    ebegin "Stopping Gickers.sh"
    cd ${INSTALL_DIR} && /usr/bin/docker compose --env-file .env.docker down
    eend $?
}
INIT_EOF
            $EXEC_SUDO chmod +x /etc/init.d/gickers
            $EXEC_SUDO rc-update add gickers default >/dev/null 2>&1 || true
            $EXEC_SUDO rc-service gickers start >/dev/null 2>&1 || true
        else
            if [ "$MODE" = "native" ]; then
                echo "[Unit]
Description=Gickers.sh Native Git Forge & Platform
After=network.target

[Service]
Type=simple
${SYSTEMD_USER_DIRECTIVE}
WorkingDirectory=${INSTALL_DIR}
ExecStart=${INSTALL_DIR}/bin/soft serve
Restart=always
TimeoutStartSec=60

[Install]
WantedBy=multi-user.target" | $EXEC_SUDO tee /etc/systemd/system/gickers.service >/dev/null
            else
                echo "[Unit]
Description=Gickers.sh Git Forge & Container Platform
Requires=docker.service
After=docker.service network-online.target
Wants=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
${SYSTEMD_USER_DIRECTIVE}
WorkingDirectory=${INSTALL_DIR}
ExecStart=/usr/bin/docker compose --env-file .env.docker up -d
ExecStop=/usr/bin/docker compose --env-file .env.docker down
ExecReload=/usr/bin/docker compose --env-file .env.docker restart
TimeoutStartSec=300

[Install]
WantedBy=multi-user.target" | $EXEC_SUDO tee /etc/systemd/system/gickers.service >/dev/null
            fi

            $EXEC_SUDO systemctl daemon-reload >/dev/null 2>&1 || true
            $EXEC_SUDO systemctl enable gickers.service >/dev/null 2>&1 || true
        fi
    ) < /dev/null &
    gum_spin $! "Activation du service au boot de la machine ($INIT_SYSTEM)..."
fi

if [ "${SKIP_APP_DEPLOY:-0}" -eq 0 ] && [ -d "$INSTALL_DIR" ]; then
    if [ "$IS_ROOT" -eq 1 ] || [ -n "$EXEC_SUDO" ]; then
        if [ "$SYSTEM_USER" != "root" ] && id -u "$SYSTEM_USER" >/dev/null 2>&1; then
            $EXEC_SUDO chown -R "$SYSTEM_USER":"$SYSTEM_USER" "$INSTALL_DIR" 2>/dev/null || true
        elif [ -n "${SUDO_USER:-}" ] && [ "$SUDO_USER" != "root" ]; then
            $EXEC_SUDO chown -R "$SUDO_USER":"$SUDO_USER" "$INSTALL_DIR" 2>/dev/null || true
        fi
    fi
fi

# ------------------------------------------------------------------------------
# 9. Affichage de la Carte de Succès
# ------------------------------------------------------------------------------
sleep 1
echo ""

# ------------------------------------------------------------------------------
# 9. Auto-déploiement (Webhook Option A : adnanh/webhook + systemd + Caddy)
# ------------------------------------------------------------------------------
AUTO_DEPLOY_SECRET=""
if [ "$STEP_AUTO_DEPLOY" = "auto" ] && [ -n "$EXEC_SUDO" -o "$IS_ROOT" -eq 1 ] && [ "$DRY_RUN" -eq 0 ]; then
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
        else
            printf "  %s!%s Paquet 'webhook' introuvable : auto-déploiement ignoré.\n" "$C_YELLOW" "$C_RESET"
        fi
    fi
fi

FINAL_SSH_URL="ssh://${DOMAIN}"
FINAL_SSH_CMD="ssh ${DOMAIN}"
if [ "$SSH_PORT" != "22" ] && [ -n "$SSH_PORT" ]; then
    FINAL_SSH_URL="ssh://${DOMAIN}:${SSH_PORT}"
    FINAL_SSH_CMD="ssh -p ${SSH_PORT} ${DOMAIN}"
fi

printf "  %s%s✓ Installation et déploiement de %s terminés avec succès !%s\n" "$C_BOLD" "$C_GREEN" "$APP_NAME" "$C_RESET"
printf "  %sVotre forge Git et plateforme de conteneurs est opérationnelle :%s\n" "$C_MUTED" "$C_RESET"
printf "    • %sInterface Web :%s   https://%s\n" "$C_MUTED" "$C_RESET" "$DOMAIN"
printf "    • %sClone SSH :%s       git clone %s/<user>/<repo>.git\n" "$C_MUTED" "$C_RESET" "$FINAL_SSH_URL"
printf "    • %sClone HTTP :%s      https://%s/<user>/<repo>.git\n" "$C_MUTED" "$C_RESET" "$DOMAIN"
printf "    • %sAccès CLI / TUI :%s %s\n" "$C_MUTED" "$C_RESET" "$FINAL_SSH_CMD"
printf "    • %sInfo serveur :%s    %s info\n\n" "$C_MUTED" "$C_RESET" "$FINAL_SSH_CMD"

if [ -n "$ADMIN_CLAIM_TOKEN" ]; then
    SSH_PORT_CMD_OPT=""
    if [ "$SSH_PORT" != "22" ] && [ -n "$SSH_PORT" ]; then
        SSH_PORT_CMD_OPT="-p ${SSH_PORT} "
    fi
    printf "  %s🔑 Initialisation Administrateur (Token sécurisé à usage unique)%s\n" "$C_BOLD$C_GREEN" "$C_RESET"
    printf "  %sInitialisez votre compte administrateur depuis votre poste client :%s\n\n" "$C_MUTED" "$C_RESET"
    printf "    %s%sssh %s%s signup --token %s | bash%s\n\n" "$C_BOLD" "$C_CYAN" "$SSH_PORT_CMD_OPT" "$DOMAIN" "$ADMIN_CLAIM_TOKEN" "$C_RESET"
    printf "  %sSur Windows (PowerShell) :%s\n" "$C_MUTED" "$C_RESET"
    printf "    %s%sssh %s%s signup --token %s | iex%s\n\n" "$C_BOLD" "$C_CYAN" "$SSH_PORT_CMD_OPT" "$DOMAIN" "$ADMIN_CLAIM_TOKEN" "$C_RESET"
fi
}

main "$@"
