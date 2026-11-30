# ------------------------------------------------------------------------------
# 2. Gestion et Avertissements Privilèges (Sudo vs Non-Sudo)
# ------------------------------------------------------------------------------
if [ "$SYSTEM_ONLY" -eq 1 ]; then
    run_system_only
fi

if [ "$IS_ROOT" -eq 1 ]; then
    printf "  %s✔%s %sPrivilèges : ${C_BOLD}${C_GREEN}root${C_RESET} %s(%s, accès complet au système hôte)%s\n" "$C_GREEN" "$C_RESET" "$C_WHITE" "$C_MUTED" "$OS_PRETTY" "$C_RESET"
else
    CAN_SUDO=0
    if command -v sudo >/dev/null 2>&1; then
        CAN_SUDO=1
    fi

    if [ "$USE_SUDO" = "1" ] && [ "$CAN_SUDO" -eq 1 ]; then
        sudo_out=$(sudo -v 2>&1) && sudo_res=0 || sudo_res=$?
        if [ "$sudo_res" -eq 0 ]; then
            SUDO_CMD="sudo"
            printf "  %s✔%s %sPrivilèges : ${C_BOLD}${C_GREEN}%s (mode sudo activé)${C_RESET} %s(%s)%s\n" "$C_GREEN" "$C_RESET" "$C_WHITE" "$CURRENT_USER" "$C_MUTED" "$OS_PRETTY" "$C_RESET"
        else
            if echo "$sudo_out" | grep -qiE 'not in sudoers|may not run sudo'; then
                printf "  %s✖%s %sL'utilisateur '%s' n'est pas sudoer sur ce serveur.%s\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_PINK" "$CURRENT_USER" "$C_RESET"
            else
                printf "  %s!%s %sÉchec de l'authentification sudo. Poursuite en mode applicatif utilisateur.%s\n" "$C_GOLD" "$C_RESET" "$C_MUTED" "$C_RESET"
            fi
            USE_SUDO="0"
            SUDO_CMD=""
        fi
    fi

    if [ "$NON_INTERACTIVE" -eq 0 ] && [ "$USE_SUDO" != "1" ]; then
        printf "\n"
        printf "  %sℹ%s %sUtilisateur non-root détecté : ${C_BOLD}${C_GOLD}%s${C_RESET}\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$CURRENT_USER"
        printf "    %s• Mode Sudo : permet d'automatiser la configuration de l'OS (Docker CE, pare-feu UFW, bascule SSH 22, systemd).%s\n" "$C_MUTED" "$C_RESET"
        printf "    %s• Mode Applicatif : installe l'application dans votre home sans toucher aux fichiers système de l'hôte.%s\n\n" "$C_MUTED" "$C_RESET"

        SUDO_OPTIONS=()
        if [ "$CAN_SUDO" -eq 1 ]; then
            SUDO_OPTIONS+=("Activer le mode sudo (Recommandé : Docker, UFW, SSH 22, systemd)")
        fi
        SUDO_OPTIONS+=(
            "Continuer en mode applicatif utilisateur (Docker sans sudo)"
            "Afficher les conseils d'usage et les impacts de sécurité"
        )

        SHOW_EXPLANATION=1
        while [ "$SHOW_EXPLANATION" -eq 1 ]; do
            gum_choose "Gestion des privilèges d'installation" "${SUDO_OPTIONS[@]}" && SUDO_CHOICE=$? || SUDO_CHOICE=$?
            if [ "$CAN_SUDO" -eq 1 ]; then
                case "$SUDO_CHOICE" in
                    0)
                        sudo_out=$(sudo -v 2>&1) && sudo_res=0 || sudo_res=$?
                        if [ "$sudo_res" -eq 0 ]; then
                            SUDO_CMD="sudo"
                            USE_SUDO="1"
                            SHOW_EXPLANATION=0
                            printf "  %s✔%s %sMode sudo activé avec succès.%s\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_GREEN" "$C_RESET"
                        else
                            if echo "$sudo_out" | grep -qiE 'not in sudoers|may not run sudo'; then
                                printf "  %s✖%s %sL'utilisateur '%s' n'a pas les droits sudo sur ce serveur (non-sudoer).%s\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_PINK" "$CURRENT_USER" "$C_RESET"
                                printf "    %sLes étapes d'administration système hôte seront ignorées pour cette session.%s\n" "$C_MUTED" "$C_RESET"
                            else
                                printf "  %s✖%s %sMot de passe sudo invalide ou annulé. Poursuite en mode applicatif.%s\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_PINK" "$C_RESET"
                            fi
                            USE_SUDO="0"
                            SUDO_CMD=""
                            SHOW_EXPLANATION=0
                        fi
                        ;;
                    1)
                        SHOW_EXPLANATION=0
                        SUDO_CMD=""
                        ;;
                    2)
                        printf "\n"
                        printf "  %sImpacts et conseils d'usage :%s\n" "$C_BOLD$C_CYAN" "$C_RESET"
                        printf "  1. ${C_BOLD}Port 22 vs 2222 :${C_RESET} Réserver le port 22 pour gickers.sh permet des commandes Git standard (${C_GREEN}git clone ssh://domain/repo.git${C_RESET}). Nécessite sudo pour déplacer OpenSSH hôte sur le port 2222.\n"
                        printf "  2. ${C_BOLD}Docker CE :${C_RESET} Si Docker n'est pas installé, sudo est nécessaire pour installer les dépôts officiels Docker CE.\n"
                        printf "  3. ${C_BOLD}Pare-feu UFW :${C_RESET} Sudo est requis pour ouvrir les ports 80, 443 et SSH.\n"
                        printf "  4. ${C_BOLD}Systemd :${C_RESET} Sudo est requis pour enregistrer gickers.service et assurer le redémarrage automatique au boot du serveur.\n"
                        printf "  5. ${C_BOLD}Sans sudo :${C_RESET} Vous pouvez exécuter gickers.sh sur un port non privilégié (ex: 2223) si votre utilisateur est dans le groupe docker.\n\n"
                        ;;
                esac
            else
                case "$SUDO_CHOICE" in
                    0)
                        SHOW_EXPLANATION=0
                        SUDO_CMD=""
                        ;;
                    1)
                        printf "\n  %s(Aucun binaire sudo détecté sur cette machine. Exécution en mode applicatif pur.)%s\n\n" "$C_MUTED" "$C_RESET"
                        SHOW_EXPLANATION=0
                        ;;
                esac
            fi
        done
    fi
fi

# Si l'utilisateur est non-root et non-sudo, avertir sur les étapes ignorées
if [ "$IS_ROOT" -eq 0 ] && [ "$USE_SUDO" != "1" ]; then
    printf "\n"
    printf "  %sℹ%s %sMode Applicatif Utilisateur — Privilèges hôte non activés%s\n" "$C_CYAN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
    printf "  %sSans privilèges root/sudo, les étapes système suivantes sont ignorées :%s\n" "$C_MUTED" "$C_RESET"
    printf "    %s•%s %sInstallation de Docker CE hôte (apt-get)%s\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sDéplacement OpenSSH et réservation du port 22 pour Git%s\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sConfiguration du pare-feu UFW de l'hôte%s\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sService systemd /etc/systemd/system/gickers.service au boot%s\n\n" "$C_CYAN" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "  %s➜ Pour exécuter uniquement ces étapes plus tard en root ou sudo :%s\n" "$C_GOLD" "$C_RESET"
    printf "    %scurl -fsSL https://raw.githubusercontent.com/gickerssh/gickers.sh/main/scripts/install.sh | sudo bash -s -- --system-only%s\n\n" "$C_CYAN" "$C_RESET"
fi

# ==============================================================================
# INVENTAIRE EN AMONT DES INSTANCES GICKERS.SH & CHOIX D'ACTION
# ==============================================================================
EXISTING_INSTALL=0
EXISTING_DETAIL=""
EXISTING_DOMAIN=""
CREATE_NEW_INSTANCE=0

# 1. Recherche et inventaire de toutes les instances applicatives sur la machine
DETECTED_DIRS=()
CANDIDATE_SEARCH_PATHS=("$INSTALL_DIR" "$PWD" "/home/gickers/gickers.sh" "/var/www/gickers" "$HOME/gickers.sh")

# Détection Docker Compose via les labels de conteneurs et les images officielles
if command -v docker >/dev/null 2>&1; then
    while IFS= read -r w_dir; do
        [ -n "$w_dir" ] && [ -d "$w_dir" ] && CANDIDATE_SEARCH_PATHS+=("$w_dir")
    done < <(docker ps -a --filter "ancestor=gickers-sh:latest" --format '{{ index .Labels "com.docker.compose.project.working_dir" }}' 2>/dev/null | grep -v '^$' || true)

    while IFS= read -r w_dir; do
        [ -n "$w_dir" ] && [ -d "$w_dir" ] && CANDIDATE_SEARCH_PATHS+=("$w_dir")
    done < <(docker ps -a --filter "label=com.docker.compose.project=gickers-sh" --format '{{ index .Labels "com.docker.compose.project.working_dir" }}' 2>/dev/null | grep -v '^$' || true)
fi

for c_dir in "${CANDIDATE_SEARCH_PATHS[@]}"; do
    [ -z "$c_dir" ] || [ ! -d "$c_dir" ] && continue
    if [ -f "$c_dir/compose.yaml" ] || [ -f "$c_dir/docker-compose.yml" ] || [ -f "$c_dir/.env.docker" ] || [ -f "$c_dir/.env.local" ]; then
        already_seen=0
        if [ "${#DETECTED_DIRS[@]}" -gt 0 ]; then
            for seen in "${DETECTED_DIRS[@]}"; do
                [ "$seen" = "$c_dir" ] && already_seen=1 && break
            done
        fi
        [ "$already_seen" -eq 0 ] && DETECTED_DIRS+=("$c_dir")
    fi
done

# Collecte des métadonnées et état d'exécution (Runtime State) pour chaque instance
DETECTED_DOMAINS=()
DETECTED_LABELS=()
for d_path in "${DETECTED_DIRS[@]}"; do
    inst_dom=""
    if [ -f "$d_path/.env.docker" ]; then
        inst_dom=$(grep -E '^APP_DOMAIN=' "$d_path/.env.docker" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || true)
    elif [ -f "$d_path/.env.local" ]; then
        inst_dom=$(grep -E '^APP_DOMAIN=' "$d_path/.env.local" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || true)
    fi
    [ -z "$inst_dom" ] && inst_dom="domaine non spécifié"
    DETECTED_DOMAINS+=("$inst_dom")

    inst_state="Arrêté"
    if command -v docker >/dev/null 2>&1; then
        running_cnt=$(docker ps --filter "label=com.docker.compose.project.working_dir=$d_path" -q 2>/dev/null | wc -l | tr -d ' ')
        total_cnt=$(docker ps -a --filter "label=com.docker.compose.project.working_dir=$d_path" -q 2>/dev/null | wc -l | tr -d ' ')
        if [ "$total_cnt" -gt 0 ]; then
            if [ "$running_cnt" -gt 0 ]; then
                inst_state="Docker actif (${running_cnt}/${total_cnt} UP)"
            else
                inst_state="Docker arrêté (0/${total_cnt})"
            fi
        fi
    fi

    inst_ssh="22"
    if [ -f "$d_path/.env.docker" ]; then
        inst_ssh=$(grep -E '^SSH_PORT=' "$d_path/.env.docker" 2>/dev/null | cut -d '=' -f2- | tr -d ' "' || echo "22")
    fi

    DETECTED_LABELS+=("$d_path • $inst_dom [$inst_state] (SSH: $inst_ssh)")
done

# Mise à jour directe si --update est passé en argument
if [ "${DO_UPDATE:-0}" -eq 1 ] && [ "${#DETECTED_DIRS[@]}" -gt 0 ]; then
    manage_instance_update "${DETECTED_DIRS[0]}"
    exit 0
fi

# Affichage du menu amont si une ou plusieurs instances sont trouvées
if [ "${#DETECTED_DIRS[@]}" -gt 0 ] && [ "$NON_INTERACTIVE" -eq 0 ]; then
    TARGET_INDEX=0
    if [ "${#DETECTED_DIRS[@]}" -gt 1 ]; then
        INST_PICKER_OPTS=()
        for (( i=0; i<${#DETECTED_DIRS[@]}; i++ )); do
            if [ "$i" -eq 0 ]; then
                INST_PICKER_OPTS+=("Gérer l'instance : ${DETECTED_LABELS[$i]} [Recommandé]")
            else
                INST_PICKER_OPTS+=("Gérer l'instance : ${DETECTED_LABELS[$i]}")
            fi
        done
        INST_PICKER_OPTS+=("Créer et déployer une NOUVELLE instance gickers.sh indépendante")

        gum_choose "Instances gickers.sh détectées sur cette machine" "${INST_PICKER_OPTS[@]}" && TARGET_INDEX=$? || TARGET_INDEX=$?
        if [ "$TARGET_INDEX" -eq 255 ]; then
            printf "\n  %sOpération annulée.%s\n\n" "$C_MUTED" "$C_RESET"
            exit 0
        fi

        if [ "$TARGET_INDEX" -ge "${#DETECTED_DIRS[@]}" ]; then
            EXISTING_INSTALL=0
            CREATE_NEW_INSTANCE=1
            INSTALL_DIR=""
        else
            EXISTING_INSTALL=1
            INSTALL_DIR="${DETECTED_DIRS[$TARGET_INDEX]}"
            EXISTING_DOMAIN="${DETECTED_DOMAINS[$TARGET_INDEX]}"
            DOMAIN="$EXISTING_DOMAIN"
        fi
    else
        EXISTING_INSTALL=1
        INSTALL_DIR="${DETECTED_DIRS[0]}"
        EXISTING_DOMAIN="${DETECTED_DOMAINS[0]}"
        DOMAIN="$EXISTING_DOMAIN"
    fi

    if [ "$EXISTING_INSTALL" -eq 1 ]; then
        ACTION_OPTS=(
            "Mettre à jour l'application (Update) [Recommandé]"
            "Redémarrer les services (Restart)"
            "Reconstruire les conteneurs (Rebuild)"
            "Redéployer / Réappliquer migrations & cache (Redeploy)"
            "Éditer la configuration (.env.docker / domaine / ports)"
        )
        if [ "$IS_ROOT" -eq 1 ] || [ "$USE_SUDO" = "1" ]; then
            ACTION_OPTS+=("Mettre à jour uniquement l'infrastructure hôte (Port 22 SSH, UFW, Systemd)")
        fi
        ACTION_OPTS+=(
            "Réinitialisation complète / Hard Reset (⚠️  Supprime base de données et dépôts)"
            "Supprimer définitivement cette instance / Delete (⚠️  Détruit conteneurs, volumes et dossier)"
            "Créer et déployer une NOUVELLE instance gickers.sh indépendante"
        )

        target_title="Gestion de l'instance : $EXISTING_DOMAIN ($INSTALL_DIR)"
        gum_choose "$target_title" "${ACTION_OPTS[@]}" && ACTION_SEL=$? || ACTION_SEL=$?
        if [ "$ACTION_SEL" -eq 255 ]; then
            printf "\n  %sOpération annulée.%s\n\n" "$C_MUTED" "$C_RESET"
            exit 0
        fi

        SELECTED_ACTION="${ACTION_OPTS[$ACTION_SEL]}"

        case "$SELECTED_ACTION" in
            *"Update"*)
                manage_instance_update "$INSTALL_DIR"
                ;;
            *"Restart"*)
                manage_instance_restart "$INSTALL_DIR"
                ;;
            *"Rebuild"*)
                manage_instance_rebuild "$INSTALL_DIR"
                ;;
            *"Redeploy"*)
                manage_instance_redeploy "$INSTALL_DIR"
                ;;
            *"Éditer"*)
                manage_instance_edit "$INSTALL_DIR"
                ;;
            *"infrastructure hôte"*)
                run_system_only
                ;;
            *"Hard Reset"*)
                HARD_RESET=1
                ;;
            *"Delete"*)
                manage_instance_delete "$INSTALL_DIR" "$EXISTING_DOMAIN"
                ;;
            *"NOUVELLE instance"*)
                EXISTING_INSTALL=0
                CREATE_NEW_INSTANCE=1
                INSTALL_DIR=""
                EXISTING_DOMAIN=""
                ;;
        esac
    fi
fi

# Double confirmation stricte pour le Hard Reset (interactif)
if [ "$HARD_RESET" -eq 1 ] && [ "$NON_INTERACTIVE" -eq 0 ]; then
    target_reset_domain="${EXISTING_DOMAIN:-$DOMAIN}"
    expected_confirm_phrase="HARD RESET $target_reset_domain"

    printf "\n"
    printf "  %s⚠️  ATTENTION : DEMANDE DE RÉINITIALISATION COMPLÈTE (HARD RESET)%s\n" "$C_BOLD$C_PINK" "$C_RESET"
    printf "  %sCible : %s%s%s (Répertoire : %s%s%s)%s\n" "$C_MUTED" "$C_BOLD$C_WHITE" "$target_reset_domain" "$C_RESET" "$C_CYAN" "$INSTALL_DIR" "$C_RESET" "$C_RESET"
    printf "  %sCette action est %sIRRÉVERSIBLE%s%s et va détruire définitivement :%s\n" "$C_WHITE" "$C_BOLD$C_PINK" "$C_RESET" "$C_WHITE" "$C_RESET"
    printf "    %s•%s %sTous les dépôts Git hébergés et objets Git LFS de cette instance%s\n" "$C_PINK" "$C_RESET" "$C_MUTED" "$C_RESET"
    printf "    %s•%s %sLa base PostgreSQL (utilisateurs, comptes, clés SSH, tickets)%s\n" "$C_PINK" "$C_RESET" "$C_MUTED" "$C_RESET"
    printf "    %s•%s %sLes conteneurs et volumes Docker associés à cette instance%s\n" "$C_PINK" "$C_RESET" "$C_MUTED" "$C_RESET"
    printf "    %s•%s %sLa configuration de production .env.docker actuelle%s\n\n" "$C_PINK" "$C_RESET" "$C_MUTED" "$C_RESET"

    CONFIRM_OPTS=(
        "Non, annuler et conserver mes données intactes (Recommandé)"
        "Oui, je comprends les risques et souhaite réinitialiser"
    )
    gum_choose "Confirmation 1/2 : Êtes-vous sûr de vouloir supprimer TOUTES les données de $target_reset_domain ?" "${CONFIRM_OPTS[@]}" && CONFIRM_1=$? || CONFIRM_1=$?
    if [ "$CONFIRM_1" -ne 1 ]; then
        printf "  %s✔%s %sRéinitialisation annulée. Vos données sont préservées intactes.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
        HARD_RESET=0
        exit 0
    else
        reset_confirm=""
        gum_input "Confirmation 2/2 : Tapez '$expected_confirm_phrase' pour confirmer" reset_confirm "" "$expected_confirm_phrase"
        if [ "$reset_confirm" = "$expected_confirm_phrase" ]; then
            HARD_RESET=1
            printf "  %s✔%s %sDouble confirmation validée. Hard reset enclenché pour %s.%s\n\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_WHITE" "$target_reset_domain" "$C_RESET"
        else
            printf "  %s✔%s %sSaisie non conforme ('%s' != '%s'). Réinitialisation annulée, données préservées.%s\n\n" "$C_GREEN" "$C_RESET" "$C_BOLD$C_WHITE" "$reset_confirm" "$expected_confirm_phrase" "$C_RESET"
            HARD_RESET=0
            exit 0
        fi
    fi
fi

# Choix interactif du mode de déploiement (Docker vs Natif Host) pour nouvelle installation ou Hard Reset
if [ "$NON_INTERACTIVE" -eq 0 ] && [ "$EXISTING_INSTALL" -eq 0 -o "$HARD_RESET" -eq 1 ]; then
    MODE_OPTS=(
        "Production VPS — Docker & Conteneurs Isolés (Let's Encrypt SSL, Postgres, gVisor) [Recommandé]"
        "Instance Légère — Natif Host / Sans Docker (PHP + SQLite + gickers-ssh autonome) [Idéal dev / machine perso]"
    )
    gum_choose "Mode d'exécution de gickers.sh sur cette machine" "${MODE_OPTS[@]}" && MODE_CHOICE=$? || MODE_CHOICE=$?
    if [ "$MODE_CHOICE" -eq 1 ]; then
        MODE="native"
        STEP_DOCKER="skip"
        if [ "$SSH_PORT" = "22" ]; then
            SSH_PORT="2223"
        fi
        if [ "$HTTP_PORT" = "80" ]; then
            HTTP_PORT="23232"
        fi
    else
        MODE="docker"
    fi
fi

# Auto-detect existing Admin SSH Public Key
DETECTED_ADMIN_KEY=""
if [ -z "$ADMIN_SSH_KEY" ]; then
    if [ -f "$HOME/.ssh/id_ed25519.pub" ]; then
        DETECTED_ADMIN_KEY=$(cat "$HOME/.ssh/id_ed25519.pub" 2>/dev/null || true)
    elif [ -f "$HOME/.ssh/id_rsa.pub" ]; then
        DETECTED_ADMIN_KEY=$(cat "$HOME/.ssh/id_rsa.pub" 2>/dev/null || true)
    elif [ -f "$HOME/.ssh/authorized_keys" ]; then
        DETECTED_ADMIN_KEY=$(head -n 1 "$HOME/.ssh/authorized_keys" 2>/dev/null || true)
    elif [ -f "/root/.ssh/authorized_keys" ] && [ "$IS_ROOT" -eq 1 ]; then
        DETECTED_ADMIN_KEY=$(head -n 1 "/root/.ssh/authorized_keys" 2>/dev/null || true)
    fi
fi

