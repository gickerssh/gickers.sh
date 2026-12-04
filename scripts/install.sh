#!/usr/bin/env bash
# ==============================================================================
#  gickers.sh — One-Shot Standalone Installer Bootstrapper
#  Works both offline from a local checkout and remotely via `curl ... | bash`
# ==============================================================================
set -euo pipefail

BASE_URL="${GICKERS_RAW_BASE:-https://raw.githubusercontent.com/gickerssh/gickers.sh/main}"

GUM_PARTS=(
    "00_theme.sh"
    "10_syntax.sh"
    "20_choose_and_checklist.sh"
    "30_prompts.sh"
    "40_runner.sh"
)

INSTALL_PARTS=(
    "00_prelude.sh"
    "10_helpers.sh"
    "20_system_only.sh"
    "30_instance_manager.sh"
    "40_bootstrap_and_args.sh"
    "45_instance_discovery.sh"
    "50_wizard_checklist.sh"
    "55_wizard_prompts.sh"
    "60_provision_and_deploy.sh"
)

# Resolve local template root when executed from inside a cloned repository
LOCAL_ROOT=""
SCRIPT_SOURCE="${BASH_SOURCE[0]:-}"
if [ -n "$SCRIPT_SOURCE" ] && [ -f "$SCRIPT_SOURCE" ]; then
    CANDIDATE_ROOT="$(cd "$(dirname "$SCRIPT_SOURCE")/.." 2>/dev/null && pwd || true)"
    if [ -f "$CANDIDATE_ROOT/templates/ssh/install/bash/00_prelude.sh" ]; then
        LOCAL_ROOT="$CANDIDATE_ROOT"
    fi
fi
if [ -z "$LOCAL_ROOT" ] && [ -f "$PWD/templates/ssh/install/bash/00_prelude.sh" ]; then
    LOCAL_ROOT="$PWD"
fi

fetch_part() {
    local rel_path="$1"
    if [ -n "$LOCAL_ROOT" ] && [ -f "$LOCAL_ROOT/$rel_path" ]; then
        cat "$LOCAL_ROOT/$rel_path"
        return 0
    fi
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL "$BASE_URL/$rel_path"
        return 0
    fi
    if command -v wget >/dev/null 2>&1; then
        wget -qO- "$BASE_URL/$rel_path"
        return 0
    fi
    printf "Erreur : curl ou wget est requis pour télécharger les modules d'installation.\n" >&2
    return 1
}

TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/gickers-installer.XXXXXX")"
trap 'rm -rf "$TMP_DIR"' EXIT

GUM_FILE="$TMP_DIR/gum.sh"
RAW_FILE="$TMP_DIR/raw.sh"
FINAL_FILE="$TMP_DIR/install.sh"

: > "$GUM_FILE"
for part in "${GUM_PARTS[@]}"; do
    fetch_part "templates/ssh/lib/gum/$part" >> "$GUM_FILE"
    printf '\n' >> "$GUM_FILE"
done

: > "$RAW_FILE"
for part in "${INSTALL_PARTS[@]}"; do
    fetch_part "templates/ssh/install/bash/$part" >> "$RAW_FILE"
    printf '\n' >> "$RAW_FILE"
done

# Inject __GUM_LIB__ and __HEADER_CARD__ without passing multi-line blocks on sed cmdline
awk -v gum_path="$GUM_FILE" '
    $0 == "__GUM_LIB__" {
        while ((getline gline < gum_path) > 0) print gline
        close(gum_path)
        next
    }
    $0 == "__HEADER_CARD__" {
        print "  🚀 Gickers.sh — Installation & Déploiement One-Shot [Production VPS & Local]"
        print "  Cible : gickers.sh • Git Forge & Containers Isolés • Caddy SSL Auto"
        print ""
        next
    }
    { print }
' "$RAW_FILE" > "$TMP_DIR/expanded.sh"

# Apply standalone defaults matching InstallScriptGenerator
sed \
    -e 's|__DOMAIN__|gickers.sh|g' \
    -e "s|__SOURCE_HOST__|${GICKERS_SOURCE_HOST:-}|g" \
    -e 's|__APP_NAME__|Gickers.sh|g' \
    -e 's|__ACME_EMAIL__||g' \
    -e 's|__SSH_PORT__|22|g' \
    -e 's|__HTTP_PORT__|80|g' \
    -e 's|__HTTPS_PORT__|443|g' \
    -e 's|__INSTALL_DIR__||g' \
    -e 's|__MODE__|docker|g' \
    -e 's|__ADMIN_KEY__||g' \
    -e 's|__ADMIN_USER__|admin|g' \
    -e 's|__POSTGRES_USER__|gickers|g' \
    -e 's|__POSTGRES_DB__|gickers|g' \
    -e 's|__POSTGRES_PASSWORD__||g' \
    -e 's|__ANON_ACCESS__|read-only|g' \
    -e 's|__ALLOW_SIGNUP__|true|g' \
    -e 's|__ALLOW_KEYLESS__|true|g' \
    -e 's|__LFS_ENABLED__|true|g' \
    -e 's|__NON_INTERACTIVE__|0|g' \
    -e 's|__DRY_RUN__|0|g' \
    -e 's|__USE_SUDO__|0|g' \
    -e 's|__STEP_DOCKER__|auto|g' \
    -e 's|__STEP_SSHD__|auto|g' \
    -e 's|__STEP_FIREWALL__|auto|g' \
    -e 's|__STEP_SYSTEMD__|auto|g' \
    -e 's|__STEP_AUTO_DEPLOY__|skip|g' \
    -e 's|__AUTO_DEPLOY_DOMAIN__||g' \
    -e 's|__SYSTEM_USER__||g' \
    -e 's|__SYSTEM_ONLY__|0|g' \
    -e 's|__HARD_RESET__|0|g' \
    "$TMP_DIR/expanded.sh" > "$FINAL_FILE"

chmod +x "$FINAL_FILE"
bash "$FINAL_FILE" "$@"
