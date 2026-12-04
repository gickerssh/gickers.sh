# Return a user-scoped log file path in /tmp so root and non-root runs never collide on sticky /tmp permissions.
gickers_log_path() {
    local name="$1"
    printf "/tmp/gickers_%s_%s.log" "${EUID:-$(id -u)}" "$name"
}

# Sync APP_VERSION in .env.docker from host git describe (since .git is excluded from Docker builds).
sync_app_version_env() {
    local dir="$1"
    local env_file="$dir/.env.docker"
    [ -f "$env_file" ] || return 0
    local ver=""
    if [ -d "$dir/.git" ] && command -v git >/dev/null 2>&1; then
        ver=$(git -C "$dir" describe --tags --exact-match HEAD 2>/dev/null | tr -d '\r\n' || true)
        if [ -z "$ver" ]; then
            local short_hash latest_tag
            short_hash=$(git -C "$dir" rev-parse --short HEAD 2>/dev/null | tr -d '\r\n' || true)
            latest_tag=$(git -C "$dir" tag --sort=-v:refname 2>/dev/null | head -n 1 | tr -d '\r\n' || true)
            if [ -n "$latest_tag" ] && [ -n "$short_hash" ]; then
                ver="${latest_tag}-${short_hash}"
            elif [ -n "$short_hash" ]; then
                ver="$short_hash"
            fi
        fi
    fi
    [ -z "$ver" ] && ver="dev"
    printf "  %sℹ%s Version gickers.sh : %s%s%s\n" "$C_CYAN" "$C_RESET" "$C_BOLD$C_WHITE" "$ver" "$C_RESET"
    if grep -q '^APP_VERSION=' "$env_file" 2>/dev/null; then
        sed -i.bak "s|^APP_VERSION=.*|APP_VERSION=${ver}|" "$env_file" && rm -f "${env_file}.bak"
    else
        echo "APP_VERSION=${ver}" >> "$env_file"
    fi
}

# Package Name Resolver per Package Manager
pkg_resolve() {
    local generic_pkg="$1"
    case "$PKG_MGR" in
        apk)
            case "$generic_pkg" in
                docker)          echo "docker docker-cli-compose" ;;
                base-prereqs)    echo "ca-certificates curl gnupg git git-lfs jq ufw" ;;
                system-user-add) echo "shadow" ;;
                *)               echo "$generic_pkg" ;;
            esac
            ;;
        apt)
            case "$generic_pkg" in
                docker)          echo "docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin" ;;
                base-prereqs)    echo "ca-certificates curl gnupg git git-lfs jq ufw" ;;
                *)               echo "$generic_pkg" ;;
            esac
            ;;
        dnf|yum)
            case "$generic_pkg" in
                docker)          echo "docker-ce docker-ce-cli containerd.io docker-compose-plugin" ;;
                base-prereqs)    echo "ca-certificates curl gnupg2 git git-lfs jq" ;;
                *)               echo "$generic_pkg" ;;
            esac
            ;;
        pacman)
            case "$generic_pkg" in
                docker)          echo "docker docker-compose" ;;
                base-prereqs)    echo "ca-certificates curl gnupg git git-lfs jq ufw" ;;
                *)               echo "$generic_pkg" ;;
            esac
            ;;
        zypper)
            case "$generic_pkg" in
                docker)          echo "docker docker-compose" ;;
                base-prereqs)    echo "ca-certificates curl gpg2 git git-lfs jq" ;;
                *)               echo "$generic_pkg" ;;
            esac
            ;;
        brew)
            case "$generic_pkg" in
                docker)
                    if [ "$OS_NAME" = "darwin" ]; then
                        echo "--cask docker"
                    else
                        echo "docker docker-compose"
                    fi
                    ;;
                base-prereqs)    echo "git git-lfs jq curl openssl" ;;
                *)               echo "$generic_pkg" ;;
            esac
            ;;
        *)
            echo "$generic_pkg"
            ;;
    esac
}

pkg_update_cmd() {
    case "$PKG_MGR" in
        apt)    echo "apt-get update -y" ;;
        apk)    echo "apk update" ;;
        dnf)    echo "dnf check-update -y" ;;
        yum)    echo "yum check-update -y" ;;
        pacman) echo "pacman -Sy" ;;
        zypper) echo "zypper refresh -y" ;;
        brew)   echo "brew update" ;;
        *)      echo "true" ;;
    esac
}

pkg_install_cmd() {
    local pkgs=("$@")
    local resolved=()
    for p in "${pkgs[@]}"; do
        resolved+=($(pkg_resolve "$p"))
    done
    case "$PKG_MGR" in
        apt)    echo "apt-get install -y --no-install-recommends ${resolved[*]}" ;;
        apk)    echo "apk add --no-cache ${resolved[*]}" ;;
        dnf)    echo "dnf install -y ${resolved[*]}" ;;
        yum)    echo "yum install -y ${resolved[*]}" ;;
        pacman) echo "pacman -S --noconfirm ${resolved[*]}" ;;
        zypper) echo "zypper install -y ${resolved[*]}" ;;
        brew)   echo "brew install ${resolved[*]}" ;;
        *)      echo "true" ;;
    esac
}

# ------------------------------------------------------------------------------
# Routines Dédiées : Gestion d'Instance Détectée (Update/Restart/Rebuild/etc.)
# ------------------------------------------------------------------------------
preserve_dir_owner() {
    local target_dir="$1"
    [ ! -d "$target_dir" ] && return 0
    local owner
    owner=$(stat -c '%U' "$target_dir" 2>/dev/null || stat -f '%Su' "$target_dir" 2>/dev/null || echo "")
    if [ -n "$owner" ] && [ "$owner" != "root" ] && id -u "$owner" >/dev/null 2>&1; then
        if [ "$IS_ROOT" -eq 1 ]; then
            chown -R "$owner":"$owner" "$target_dir" 2>/dev/null || true
        elif [ -n "${SUDO_CMD:-}" ]; then
            $SUDO_CMD chown -R "$owner":"$owner" "$target_dir" 2>/dev/null || true
        fi
    fi
}


# Synchronisation idempotente d'un dépôt Git vers origin/main
sync_git_repo() {
    local target_dir="$1"
    local log_file="$2"
    local step_title="$3"
    local require_compose="${4:-0}"
    local compose_guard="true"
    if [ "$require_compose" -eq 1 ]; then
        compose_guard="[ -f compose.yaml ] || { echo 'compose.yaml introuvable après mise à jour'; exit 1; }"
    fi

    local repo_url
    repo_url="$(resolve_gickers_repo_url)"

    run_logged_step "$step_title" "$log_file" "$target_dir" \
        bash -c "
            git remote add origin '$repo_url' 2>/dev/null || git remote set-url origin '$repo_url'
            if ! git fetch --depth 1 --tags --force origin main; then
                echo 'Reconfiguration complète du dépôt Git...'
                rm -rf .git
                git init
                git remote add origin '$repo_url'
                git fetch --depth 1 --tags --force origin main
            fi
            git reset --hard origin/main 2>/dev/null || git checkout -f -B main origin/main
            ${compose_guard}
        "
}

resolve_gickers_repo_url() {
    local candidate_host="${GICKERS_SOURCE_HOST:-${SOURCE_HOST:-}}"
    local primary_mirror_url="https://gickers.sh/gickers.sh.git"
    local primary_mirror_ssh="ssh://gickers.sh/gickers.sh.git"
    local fallback_url="https://github.com/gickerssh/gickers.sh.git"
    local ssh_cmd="ssh -o BatchMode=yes -o ConnectTimeout=5"

    if [ -n "$candidate_host" ] && [ "$candidate_host" != "github.com" ] && [ "$candidate_host" != "gickers.sh" ] && [ "$candidate_host" != "localhost" ] && [ "$candidate_host" != "127.0.0.1" ]; then
        local host_url="https://${candidate_host}/gickers.sh.git"
        if GIT_TERMINAL_PROMPT=0 git ls-remote --exit-code "$host_url" HEAD >/dev/null 2>&1; then
            printf '%s\n' "$host_url"
            return 0
        fi
        local host_ssh="ssh://${candidate_host}/gickers.sh.git"
        if GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND="$ssh_cmd" git ls-remote --exit-code "$host_ssh" HEAD >/dev/null 2>&1; then
            printf '%s\n' "$host_ssh"
            return 0
        fi
    fi

    if GIT_TERMINAL_PROMPT=0 git ls-remote --exit-code "$primary_mirror_url" HEAD >/dev/null 2>&1; then
        printf '%s\n' "$primary_mirror_url"
        return 0
    fi

    if GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND="$ssh_cmd" git ls-remote --exit-code "$primary_mirror_ssh" HEAD >/dev/null 2>&1; then
        printf '%s\n' "$primary_mirror_ssh"
        return 0
    fi

    printf '%s\n' "$fallback_url"
}

# Installation partagée de Docker CE, Compose et des dépendances hôte
install_docker_if_missing() {
    local log_file="$1"
    local step_title="$2"
    local skip_if_present="${3:-0}"
    local extra_apt_pkgs="${4:-}"

    if [ "$skip_if_present" -eq 1 ] && command -v docker >/dev/null 2>&1; then
        printf "  %s✔%s %sDocker : déjà opérationnel sur l'hôte%s\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
        return 0
    fi

    run_logged_step "$step_title" "$log_file" "$PWD" \
        bash -c "
            set -e
            case '$PKG_MGR' in
                apk)
                    $EXEC_SUDO apk update
                    $EXEC_SUDO apk add --no-cache ca-certificates curl git git-lfs jq ufw docker docker-cli-compose
                    $EXEC_SUDO rc-update add docker boot || true
                    $EXEC_SUDO service docker start || true
                    ;;
                dnf)
                    $EXEC_SUDO dnf install -y dnf-plugins-core
                    $EXEC_SUDO dnf config-manager --add-repo https://download.docker.com/linux/fedora/docker-ce.repo
                    $EXEC_SUDO dnf install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin git git-lfs jq curl ca-certificates
                    $EXEC_SUDO systemctl enable --now docker
                    ;;
                yum)
                    $EXEC_SUDO yum install -y yum-utils
                    $EXEC_SUDO yum-config-manager --add-repo https://download.docker.com/linux/centos/docker-ce.repo || true
                    $EXEC_SUDO yum install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin git git-lfs jq curl ca-certificates
                    $EXEC_SUDO systemctl enable --now docker
                    ;;
                pacman)
                    $EXEC_SUDO pacman -Sy --noconfirm docker docker-compose git git-lfs curl jq ufw
                    $EXEC_SUDO systemctl enable --now docker
                    ;;
                zypper)
                    $EXEC_SUDO zypper refresh -y || true
                    $EXEC_SUDO zypper install -y ca-certificates curl gpg2 git git-lfs jq docker docker-compose
                    $EXEC_SUDO systemctl enable --now docker
                    ;;
                brew)
                    brew update || true
                    brew install git git-lfs jq curl openssl || true
                    if ! command -v docker >/dev/null 2>&1; then
                        if [ '$OS_NAME' = 'darwin' ]; then
                            brew install --cask docker || brew install colima docker docker-compose
                            open -a Docker 2>/dev/null || true
                        else
                            brew install docker docker-compose
                        fi
                    fi
                    ;;
                *)
                    if command -v apt-get >/dev/null 2>&1; then
                        if [ ! -f /etc/apt/keyrings/docker.gpg ]; then
                            $EXEC_SUDO rm -f /etc/apt/sources.list.d/docker.list /etc/apt/sources.list.d/docker.sources 2>/dev/null || true
                        fi
                        $EXEC_SUDO apt-get update -y
                        $EXEC_SUDO apt-get install -y --no-install-recommends \
                            ca-certificates curl gnupg git git-lfs jq ufw $extra_apt_pkgs
                    fi
                    if ! command -v docker >/dev/null 2>&1 && [ -d /etc/apt ]; then
                        $EXEC_SUDO install -m 0755 -d /etc/apt/keyrings
                        curl -fsSL 'https://download.docker.com/linux/$OS_NAME/gpg' | $EXEC_SUDO gpg --dearmor -o /etc/apt/keyrings/docker.gpg --yes
                        $EXEC_SUDO chmod a+r /etc/apt/keyrings/docker.gpg
                        CODENAME=\$(. /etc/os-release 2>/dev/null && echo \"\$VERSION_CODENAME\" || echo 'stable')
                        [ -z \"\$CODENAME\" ] && CODENAME='stable'
                        echo \"deb [arch=\$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/$OS_NAME \$CODENAME stable\" \
                            | $EXEC_SUDO tee /etc/apt/sources.list.d/docker.list >/dev/null
                        $EXEC_SUDO apt-get update -y
                        $EXEC_SUDO apt-get install -y --no-install-recommends docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
                        $EXEC_SUDO systemctl enable --now docker
                    fi
                    ;;
            esac
            command -v docker >/dev/null 2>&1 || { echo 'Docker introuvable après tentative d installation'; exit 1; }
        "
}

# Bascule sécurisée du démon OpenSSH hôte vers le port 2222 (libération du port 22)
switch_host_sshd_to_2222() {
    local log_file="$1"
    local step_title="$2"
    local init_sys="${INIT_SYSTEM:-systemd}"

    run_logged_step "$step_title" "$log_file" "$PWD" \
        bash -c "
            if command -v ufw >/dev/null 2>&1; then
                $EXEC_SUDO ufw allow 2222/tcp comment 'OpenSSH System (moved from 22)' || true
            fi
            if [ -d /etc/ssh/sshd_config.d ]; then
                echo 'Port 2222' | $EXEC_SUDO tee /etc/ssh/sshd_config.d/99-gickers-ssh-port.conf >/dev/null
                $EXEC_SUDO chmod 644 /etc/ssh/sshd_config.d/99-gickers-ssh-port.conf
            fi
            if [ -f /etc/ssh/sshd_config ]; then
                $EXEC_SUDO sed -i -E 's/^[#[:space:]]*Port[[:space:]]+22[[:space:]]*$/Port 2222/' /etc/ssh/sshd_config
            fi
            if [ '$init_sys' = 'openrc' ]; then
                $EXEC_SUDO rc-service sshd restart || true
            elif systemctl is-active --quiet ssh.socket 2>/dev/null; then
                $EXEC_SUDO mkdir -p /etc/systemd/system/ssh.socket.d
                echo -e '[Socket]\nListenStream=\nListenStream=2222' | $EXEC_SUDO tee /etc/systemd/system/ssh.socket.d/listen-2222.conf >/dev/null
                $EXEC_SUDO systemctl daemon-reload
                $EXEC_SUDO systemctl restart ssh.socket || true
            else
                $EXEC_SUDO systemctl restart ssh || $EXEC_SUDO systemctl restart sshd || true
            fi
        "
}

# Installation et application des règles de pare-feu UFW
configure_ufw_firewall() {
    local log_file="$1"
    local step_title="$2"
    local http_port="${3:-80}"
    local https_port="${4:-443}"
    local ssh_port="${5:-22}"
    local detect_active_ssh="${6:-1}"

    run_logged_step "$step_title" "$log_file" "$PWD" \
        bash -c "
            if ! command -v ufw >/dev/null 2>&1; then
                case '$PKG_MGR' in
                    apk)    $EXEC_SUDO apk add --no-cache ufw ;;
                    dnf)    $EXEC_SUDO dnf install -y ufw ;;
                    pacman) $EXEC_SUDO pacman -S --noconfirm ufw ;;
                    *)      $EXEC_SUDO apt-get update -y && $EXEC_SUDO apt-get install -y --no-install-recommends ufw ;;
                esac
            fi

            if command -v ufw >/dev/null 2>&1; then
                if [ '$detect_active_ssh' -eq 1 ]; then
                    CURRENT_SSH=\$(ss -tlnp 2>/dev/null | grep -E 'sshd|ssh' | awk '{print \$4}' | awk -F: '{print \$NF}' | head -n 1 || echo '2222')
                    [ -z \"\$CURRENT_SSH\" ] && CURRENT_SSH='2222'
                    $EXEC_SUDO ufw allow \"\$CURRENT_SSH\"/tcp comment 'Host SSH daemon' || true
                    $EXEC_SUDO ufw allow '$http_port'/tcp comment 'Gickers HTTP' || true
                    $EXEC_SUDO ufw allow '$https_port'/tcp comment 'Gickers HTTPS' || true
                    if [ '$ssh_port' != \"\$CURRENT_SSH\" ]; then
                        $EXEC_SUDO ufw allow '$ssh_port'/tcp comment 'Gickers Git SSH' || true
                    fi
                else
                    $EXEC_SUDO ufw allow 2222/tcp comment 'Host SSH daemon' || true
                    $EXEC_SUDO ufw allow '$http_port'/tcp comment 'Gickers HTTP' || true
                    $EXEC_SUDO ufw allow '$https_port'/tcp comment 'Gickers HTTPS' || true
                    $EXEC_SUDO ufw allow '$ssh_port'/tcp comment 'Gickers Git SSH' || true
                fi
                $EXEC_SUDO ufw --force enable || true
            fi
        "
}

# Génération du contenu .env.docker et écriture avec gestion des droits
render_docker_env_content() {
    cat << EOF
# ==============================================================================
# Production Environment for Gickers.sh (Domain: ${DOMAIN})
# Generated automatically on $(date -u +"%Y-%m-%dT%H:%M:%SZ" 2>/dev/null || date)
# ==============================================================================

APP_ENV=prod
APP_DEBUG=0
APP_SECRET=${APP_SECRET}

# Database
POSTGRES_USER=${POSTGRES_USER}
POSTGRES_PASSWORD=${POSTGRES_PASSWORD}
POSTGRES_DB=${POSTGRES_DB}

# Host Ports
HTTP_PORT=${HTTP_PORT}
HTTPS_PORT=${HTTPS_PORT}
SSH_PORT=${SSH_PORT}

# Public Host & URLs (Production Target: ${DOMAIN})
APP_DOMAIN=${DOMAIN}
SOFT_SERVE_HTTP_PUBLIC_URL=https://${DOMAIN}
SOFT_SERVE_SSH_PUBLIC_URL=${SOFT_SERVE_SSH_URL}

# TLS & ACME (Let's Encrypt with ZeroSSL automatic fallback)
CADDY_TLS="${RESOLVED_CADDY_TLS}"
ACME_EMAIL="${ACME_EMAIL}"
ACME_CA="${ACME_CA:-https://acme-v02.api.letsencrypt.org/directory}"

# Server branding & policy
SOFT_SERVE_NAME=${APP_NAME}
SOFT_SERVE_LFS_ENABLED=${LFS_ENABLED}
SOFT_SERVE_ANON_ACCESS=${ANON_ACCESS}
SOFT_SERVE_ALLOW_KEYLESS=${ALLOW_KEYLESS}
SOFT_SERVE_INITIAL_ADMIN_KEYS="${ADMIN_SSH_KEY}"
SOFT_SERVE_INITIAL_ADMIN_TOKEN="${ADMIN_CLAIM_TOKEN}"
SOFT_SERVE_ALLOW_SIGNUP=${ALLOW_SIGNUP}
SOFT_SERVE_WEBHOOK_ALLOW_LIST=

# Isolated Deploy Engine (Docker-in-Docker with gVisor sandbox & anti-SSRF)
DOCKER_HOST=tcp://deploy-dockerd:2375
DEPLOY_GATEWAY_HOST=deploy-dockerd
DEPLOY_DOCKER_RUNTIME=runsc
DEPLOY_GVISOR_PLATFORM=systrap
EOF
}

write_docker_env_file() {
    local target_file="${1:-.env.docker}"
    if [ -w . ] || [ -w "$target_file" 2>/dev/null ]; then
        render_docker_env_content > "$target_file"
    else
        render_docker_env_content | $EXEC_SUDO tee "$target_file" >/dev/null
        if [ -n "${EXEC_SUDO:-}" ]; then
            $EXEC_SUDO chown "$CURRENT_USER" "$target_file" 2>/dev/null || true
        fi
    fi
}

# Vérification de l'émission SSL Caddy et de la connectivité HTTPS locale
verify_caddy_ssl() {
    local check_dom="${1:-gickers.sh}"
    local check_https="${2:-443}"
    local ssl_ready=0
    local http_code=""

    printf "  %s⏳ Vérification de l'émission SSL et de la connectivité Web...%s\n" "$C_CYAN" "$C_RESET"
    for _ in $(seq 1 20); do
        sleep 2
        http_code=$(curl -s -o /dev/null -w "%{http_code}" --connect-timeout 3 -k --resolve "${check_dom}:${check_https}:127.0.0.1" "https://${check_dom}:${check_https}" 2>/dev/null || true)
        if [ -z "$http_code" ] || [ "$http_code" = "000" ]; then
            http_code=$(curl -s -o /dev/null -w "%{http_code}" --connect-timeout 3 -k "https://127.0.0.1:${check_https}" -H "Host: ${check_dom}" 2>/dev/null || true)
        fi
        if [ -n "$http_code" ] && [ "$http_code" != "000" ]; then
            ssl_ready=1
            break
        fi
        if docker compose --env-file .env.docker logs --tail=50 http 2>/dev/null | grep -q "certificate obtained successfully"; then
            ssl_ready=1
            http_code="200"
            break
        fi
    done

    if [ "$ssl_ready" -eq 1 ]; then
        printf "  %s✔%s %sServeur Web et négociation SSL validés (HTTP %s).%s\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$http_code" "$C_RESET"
    else
        printf "  %s⚠%s %sAvertissement : La négociation SSL directe n'a pas répondu immédiatement.%s\n" "$C_GOLD" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
        printf "    %sSi vous utilisez Let's Encrypt / ZeroSSL, assurez-vous que le port 80/443 est ouvert et pointe bien vers ce VPS.%s\n" "$C_MUTED" "$C_RESET"
        local caddy_err
        caddy_err=$(docker compose --env-file .env.docker logs --tail=60 http 2>/dev/null | grep -iE '("level":"error"|"level":"fatal"|rateLimited|failed)' | grep -v "certificate obtained successfully" | tail -n 4 || true)
        if [ -n "$caddy_err" ]; then
            printf "    %sDétail Caddy / SSL :%s\n" "$C_PINK" "$C_RESET"
            echo "$caddy_err" | sed 's/^/      /'
        fi
    fi
}
