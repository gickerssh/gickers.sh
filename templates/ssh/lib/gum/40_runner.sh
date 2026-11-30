format_duration() {
    local s=$1
    if [ "$s" -ge 60 ]; then
        local m=$((s / 60))
        local rem=$((s % 60))
        printf "%dm %02ds" "$m" "$rem"
    else
        printf "%ds" "$s"
    fi
}

detect_error_cause() {
    local log_file="$1"
    [ ! -f "$log_file" ] && return 0
    if grep -iqE "Could not get lock|Unable to acquire the dpkg frontend lock|/var/lib/dpkg/lock" "$log_file" 2>/dev/null; then
        echo "Gestionnaire de paquets verrouillé (un autre processus apt/dpkg est en cours)"
    elif grep -iqE "command not found" "$log_file" 2>/dev/null; then
        local missing_cmd
        missing_cmd=$(grep -i "command not found" "$log_file" | head -n 1 | sed -E 's/.*: ([^:]+): command not found.*/\1/' || true)
        if [ -n "$missing_cmd" ]; then
            echo "Commande système requise manquante ($missing_cmd)"
        else
            echo "Une commande système requise est introuvable"
        fi
    elif grep -iqE "bind: address already in use|port is already allocated" "$log_file" 2>/dev/null; then
        echo "Port réseau en conflit (un service occupe déjà le port demandé)"
    elif grep -iqE "no space left on device" "$log_file" 2>/dev/null; then
        echo "Espace disque insuffisant sur la partition hôte"
    elif grep -iqE "postmaster\.pid.*already exists" "$log_file" 2>/dev/null; then
        echo "Fichier verrou PostgreSQL résiduel détecté dans les données"
    elif grep -iqE "failed to solve.*process.*returned non-zero exit code" "$log_file" 2>/dev/null; then
        echo "Échec d'une étape de compilation ou dépendance dans le conteneur Docker"
    elif grep -iqE "Could not resolve host|Temporary failure in name resolution" "$log_file" 2>/dev/null; then
        echo "Erreur réseau ou échec de résolution DNS"
    elif grep -iqE "Killed|signal: 9" "$log_file" 2>/dev/null; then
        echo "Processus arrêté par l'OOM Killer (mémoire RAM insuffisante)"
    elif grep -iqE "Permission denied \(publickey\)" "$log_file" 2>/dev/null; then
        echo "Authentification SSH refusée : la clé SSH n'est pas reconnue par le serveur"
    elif grep -iqE "Connection refused" "$log_file" 2>/dev/null; then
        echo "Connexion SSH refusée : vérifiez que le serveur écoute bien sur ce port"
    elif grep -iqE "permission denied" "$log_file" 2>/dev/null; then
        echo "Erreur de permissions d'accès au fichier ou au socket"
    fi
}

# Step counter management
STEP_INDEX=0
STEP_TOTAL=0

set_step_total() {
    STEP_TOTAL="${1:-0}"
    STEP_INDEX=0
}

get_step_badge() {
    if [ "$STEP_TOTAL" -gt 0 ]; then
        echo "[$STEP_INDEX/$STEP_TOTAL]"
    elif [ "$STEP_INDEX" -gt 0 ]; then
        echo "[$STEP_INDEX]"
    else
        echo ""
    fi
}

# Gum-styled dynamic streaming spinner with viewport for command and live logs
# Line 1: Spinner + [n/total] Step title [duration]
# Line 2: Executed command ($ <cmd>)
# Line 3..N: Streaming stdout/stderr preserving ANSI colors up to available terminal height
# On Success: Erases command & logs, prints: ✔ [n/total] Step title (duration)
# On Failure: Keeps failed title, command, diagnostic, and full logs
gum_stream_spin() {
    local pid=$1
    local title="$2"
    local log_file="${3:-}"
    local cmd_display="${4:-}"
    local step_badge="${5:-}"

    if [ -z "$step_badge" ]; then
        step_badge=$(get_step_badge)
    fi

    # Ensure cmd_display has no newlines or carriage returns
    if [ -n "$cmd_display" ]; then
        local first_cmd
        first_cmd=$(printf "%s" "$cmd_display" | sed -e '/^[[:space:]]*$/d' -e 's/^[[:space:]]*//' | head -n 1)
        if [ -n "$first_cmd" ]; then
            cmd_display="$first_cmd"
        else
            cmd_display=$(printf "%s" "$cmd_display" | tr '\r\n' '  ' | sed -E 's/[[:space:]]+/ /g' | sed 's/^ *//;s/ *$//')
        fi
        cmd_display=$(printf "%s" "$cmd_display" | tr '\r\n' '  ' | sed -E 's/[[:space:]]+/ /g' | sed 's/^ *//;s/ *$//')
    fi

    local spin_chars=('⠋' '⠙' '⠹' '⠸' '⠼' '⠴' '⠦' '⠧' '⠇' '⠏')
    local spin_len=${#spin_chars[@]}
    local spin_idx=0
    local start_time
    start_time=$(date +%s)
    local prev_rendered_lines=0

    # Non-interactive / fallback mode
    if [ -z "$TTY_INPUT" ] || [ ! -t 1 ]; then
        local badge_prefix=""
        [ -n "$step_badge" ] && badge_prefix="${C_CYAN}${step_badge}${C_RESET} "
        printf "  %s%s%s...%s\n" "$badge_prefix" "$C_BOLD$C_WHITE" "$title" "$C_RESET"
        if [ -n "$cmd_display" ]; then
            printf "    %s$ %s%s\n" "$C_DIM" "$cmd_display" "$C_RESET"
        fi
        local exit_code=0
        wait "$pid" || exit_code=$?
        local end_time
        end_time=$(date +%s)
        local total_duration
        total_duration=$(format_duration "$(( end_time - start_time ))")
        if [ "$exit_code" -eq 0 ]; then
            printf "  %s✔%s %s%s%s %s(%s)%s\n" "$C_GREEN" "$C_RESET" "$badge_prefix" "$C_BOLD$C_WHITE$title$C_RESET" "$C_RESET" "$C_DIM" "$total_duration" "$C_RESET"
        else
            printf "  %s✖%s %s%s%s %s(code %d)%s\n" "$C_PINK" "$C_RESET" "$badge_prefix" "$C_BOLD$C_WHITE$title$C_RESET" "$C_RESET" "$C_DIM" "$exit_code" "$C_RESET"
            if [ -n "$log_file" ] && [ -s "$log_file" ]; then
                cat "$log_file"
            fi
        fi
        return "$exit_code"
    fi

    # Hide cursor
    printf "\033[?25l"

    while kill -0 "$pid" 2>/dev/null; do
        local now
        now=$(date +%s)
        local elapsed=$(( now - start_time ))
        local duration_str
        duration_str=$(format_duration "$elapsed")

        local term_cols
        term_cols=$(tput cols 2>/dev/null || echo 80)
        [ -z "$term_cols" ] || [ "$term_cols" -le 0 ] && term_cols=80
        local term_lines
        term_lines=$(tput lines 2>/dev/null || echo 24)
        [ -z "$term_lines" ] || [ "$term_lines" -le 0 ] && term_lines=24

        local max_log_lines=$(( term_lines - 5 ))
        [ "$max_log_lines" -lt 3 ] && max_log_lines=3
        [ "$max_log_lines" -gt 35 ] && max_log_lines=35

        # 1. Read dynamic log tail FIRST into an array while previous frame remains on screen
        local log_lines=()
        if [ -n "$log_file" ] && [ -s "$log_file" ]; then
            while IFS= read -r rline; do
                log_lines+=("${rline%$'\r'}")
            done < <(tail -n "$max_log_lines" "$log_file" 2>/dev/null)
        fi

        # 2. Build full frame in an atomic memory buffer (zero terminal strobing/blanking)
        local frame_buffer=""
        local chunk=""
        local current_rendered=0

        # Reposition cursor directly to top of previous frame without blanking
        if [ "$prev_rendered_lines" -gt 0 ]; then
            printf -v chunk "\r\033[%dA" "$prev_rendered_lines"
            frame_buffer+="$chunk"
        fi

        # Disable auto-wrap during frame output
        frame_buffer+=$'\033[?7l'

        # Line 1: Spinner + badge + title + duration
        local spinner="${spin_chars[spin_idx]}"
        local badge_str=""
        if [ -n "$step_badge" ]; then
            badge_str="${C_CYAN}${step_badge}${C_RESET} "
        fi
        printf -v chunk "\r\033[2K  %b%s%b %b%b%s%b %b[%s]%b\n" \
            "$C_PINK" "$spinner" "$C_RESET" \
            "$badge_str" \
            "$C_BOLD$C_WHITE" "$title" "$C_RESET" \
            "$C_DIM" "$duration_str" "$C_RESET"
        frame_buffer+="$chunk"
        current_rendered=$(( current_rendered + 1 ))

        # Line 2: Executed command (strictly 1 single row, capped to term_cols - 8 and at most 70 chars)
        if [ -n "$cmd_display" ]; then
            local max_cmd_len=$(( term_cols - 8 ))
            [ "$max_cmd_len" -lt 20 ] && max_cmd_len=20
            [ "$max_cmd_len" -gt 70 ] && max_cmd_len=70
            local safe_cmd="$cmd_display"
            if [ ${#safe_cmd} -gt "$max_cmd_len" ]; then
                safe_cmd="${safe_cmd:0:$(( max_cmd_len - 3 ))}..."
            fi
            printf -v chunk "\r\033[2K    %b$%b %b%s%b\n" "$C_CYAN" "$C_RESET" "$C_MUTED" "$safe_cmd" "$C_RESET"
            frame_buffer+="$chunk"
            current_rendered=$(( current_rendered + 1 ))
        fi

        # Lines 3..N: Dynamic tail of log output with original ANSI colors preserved
        for rline in "${log_lines[@]}"; do
            printf -v chunk "\r\033[2K    %s\033[0m\n" "$rline"
            frame_buffer+="$chunk"
            current_rendered=$(( current_rendered + 1 ))
        done

        # If previous frame had more lines than current, clear only leftover lines at the bottom
        if [ "$prev_rendered_lines" -gt "$current_rendered" ]; then
            local diff=$(( prev_rendered_lines - current_rendered ))
            for ((l=0; l<diff; l++)); do
                frame_buffer+=$'\r\033[2K\n'
            done
            printf -v chunk "\r\033[%dA" "$diff"
            frame_buffer+="$chunk"
        fi

        # Re-enable auto-wrap
        frame_buffer+=$'\033[?7h'

        # Atomic terminal flush
        printf "%s" "$frame_buffer"

        prev_rendered_lines="$current_rendered"
        spin_idx=$(( (spin_idx + 1) % spin_len ))
        sleep 0.1
    done

    local exit_code=0
    wait "$pid" || exit_code=$?
    local end_time
    end_time=$(date +%s)
    local total_duration
    total_duration=$(format_duration "$(( end_time - start_time ))")

    # Erase dynamic viewport
    if [ "$prev_rendered_lines" -gt 0 ]; then
        printf "\r\033[%dA" "$prev_rendered_lines"
        for ((l=0; l<prev_rendered_lines; l++)); do
            printf "\r\033[2K\n"
        done
        printf "\r\033[%dA" "$prev_rendered_lines"
    fi

    # Show cursor
    printf "\033[?25h"

    local badge_str=""
    if [ -n "$step_badge" ]; then
        badge_str="${C_CYAN}${step_badge}${C_RESET} "
    fi

    if [ "$exit_code" -eq 0 ]; then
        # SUCCESS: Clean outputs, keep only step title with duration
        printf "\r\033[2K  %s✔%s %s%s%s%s %s(%s)%s\n" \
            "$C_GREEN" "$C_RESET" \
            "$badge_str" \
            "$C_BOLD$C_WHITE" "$title" "$C_RESET" \
            "$C_DIM" "$total_duration" "$C_RESET"
    else
        # FAILURE: Keep failed title, command, and print diagnostic/full logs
        printf "\r\033[2K  %s✖%s %s%s%s%s %s(Échec, code %d après %s)%s\n" \
            "$C_PINK" "$C_RESET" \
            "$badge_str" \
            "$C_BOLD$C_WHITE" "$title" "$C_RESET" \
            "$C_PINK" "$exit_code" "$total_duration" "$C_RESET"
        if [ -n "$cmd_display" ]; then
            printf "    %s$%s %s%s%s\n" "$C_CYAN" "$C_RESET" "$C_MUTED" "$cmd_display" "$C_RESET"
        fi
    fi
    return "$exit_code"
}

# Gestionnaire d'erreur interactif & sans bordure (Borderless TokyoNight)
handle_step_error() {
    local step_title="$1"
    local log_file="$2"
    local work_dir="${3:-$PWD}"
    local cmd_display="${4:-}"

    printf "\n"
    if [ -f "$log_file" ] && [ -s "$log_file" ]; then
        local cause
        cause=$(detect_error_cause "$log_file")
        if [ -n "$cause" ]; then
            printf "  %sℹ%s %sDiagnostic : %s%s%s\n" "$C_GOLD" "$C_RESET" "$C_BOLD$C_WHITE" "$C_GOLD" "$cause" "$C_RESET"
        fi

        printf "  %s•%s %sDernières lignes du journal :%s\n" "$C_PINK" "$C_RESET" "$C_MUTED" "$C_RESET"
        tail -n 25 "$log_file" | while IFS= read -r eline; do
            printf "      %s\033[0m\n" "$eline"
        done
        printf "\n"
        printf "  %sℹ%s %sJournal complet enregistré dans : %s%s%s\n\n" "$C_CYAN" "$C_RESET" "$C_MUTED" "$C_BOLD$C_WHITE" "$log_file" "$C_RESET"
    fi

    local actions=(
        "[Rétenter] Relancer immédiatement cette étape"
        "[Shell de secours] Ouvrir un sous-shell de débogage (bash)"
        "[Voir le journal] Parcourir les logs complets (less)"
        "[Ignorer] Poursuivre l'installation malgré l'erreur"
        "[Abandonner] Quitter l'installation"
    )

    while true; do
        gum_choose "Action souhaitée pour résoudre cette erreur" "${actions[@]}"
        local choice=$?

        case "$choice" in
            0) # Rétenter
                return 1 # Code 1 = l'appelant relance son exécution
                ;;
            1) # Shell de secours
                printf "\n  %sℹ Entrée dans le shell de secours dans : %s%s%s\n" "$C_CYAN" "$C_BOLD$C_WHITE" "$work_dir" "$C_RESET"
                printf "  %s  Tapez 'exit' pour revenir au menu d'installation.%s\n\n" "$C_MUTED" "$C_RESET"
                ( cd "$work_dir" && bash < /dev/tty > /dev/tty 2>&1 ) || true
                ;;
            2) # Voir le journal
                if command -v less >/dev/null 2>&1; then
                    less "$log_file" < /dev/tty > /dev/tty || true
                else
                    cat "$log_file"
                fi
                ;;
            3) # Ignorer
                printf "  %s!%s %sÉtape ignorée par l'administrateur.%s\n" "$C_GOLD" "$C_RESET" "$C_MUTED" "$C_RESET"
                return 0 # Code 0 = continuer
                ;;
            4|255|*) # Abandonner
                printf "\n  %s✖%s %sOpération interrompue par l'utilisateur.%s\n\n" "$C_PINK" "$C_RESET" "$C_BOLD$C_WHITE" "$C_RESET"
                exit 1
                ;;
        esac
    done
}

# Gum-styled braille spinner (alias vers gum_stream_spin)
gum_spin() {
    local pid=$1
    local msg="$2"
    local log_file="${3:-}"
    local cmd_display="${4:-}"
    local step_badge="${5:-}"
    gum_stream_spin "$pid" "$msg" "$log_file" "$cmd_display" "$step_badge"
}

# Direct logged command execution with live streaming and auto-retry error handling
run_logged_step() {
    local title="$1"
    local log_file="$2"
    local work_dir="$3"
    shift 3

    STEP_INDEX=$(( STEP_INDEX + 1 ))
    local current_badge
    current_badge=$(get_step_badge)

    local cmd_display="$*"
    if [ "$1" = "bash" ] && [ "$2" = "-c" ] && [ -n "${3:-}" ]; then
        local first_cmd
        first_cmd=$(printf "%s" "$3" | sed -e '/^[[:space:]]*#/d' -e '/^[[:space:]]*set [+-]/d' -e '/^[[:space:]]*$/d' -e 's/^[[:space:]]*//' | head -n 1)
        if [ -n "$first_cmd" ]; then
            cmd_display="$first_cmd"
        else
            cmd_display=$(printf "%s" "$*" | tr '\r\n' '  ' | sed -E 's/[[:space:]]+/ /g' | sed 's/^ *//;s/ *$//')
        fi
    else
        local first_cmd
        first_cmd=$(printf "%s" "$cmd_display" | sed -e '/^[[:space:]]*$/d' -e 's/^[[:space:]]*//' | head -n 1)
        if [ -n "$first_cmd" ]; then
            cmd_display="$first_cmd"
        else
            cmd_display=$(printf "%s" "$*" | tr '\r\n' '  ' | sed -E 's/[[:space:]]+/ /g' | sed 's/^ *//;s/ *$//')
        fi
    fi
    cmd_display=$(printf "%s" "$cmd_display" | tr '\r\n' '  ' | sed -E 's/[[:space:]]+/ /g' | sed 's/^ *//;s/ *$//')

    while true; do
        mkdir -p "$(dirname "$log_file")" 2>/dev/null || true
        : > "$log_file"

        set +e
        (
            export FORCE_COLOR=1
            export CLICOLOR_FORCE=1
            export BUILDKIT_PROGRESS=plain
            export GIT_CONFIG_COUNT=1
            export GIT_CONFIG_KEY_0="safe.directory"
            export GIT_CONFIG_VALUE_0="*"
            cd "$work_dir"
            "$@"
        ) > "$log_file" 2>&1 &
        local sub_pid=$!

        local exit_code=0
        if gum_stream_spin "$sub_pid" "$title" "$log_file" "$cmd_display" "$current_badge"; then
            set -e
            return 0
        else
            exit_code=$?
            set -e
            if handle_step_error "$title" "$log_file" "$work_dir" "$cmd_display"; then
                return 0
            fi
            # If handle_step_error returns 1 (Retry), the while loop repeats
        fi
    done
}

# Backwards compatibility aliases
select_menu() { gum_choose "$@"; }
prompt() { gum_input "$1" "$2" "${3:-}"; }
prompt_secret() { gum_password "$1" "$2"; }
spin() { gum_spin "$@"; }
