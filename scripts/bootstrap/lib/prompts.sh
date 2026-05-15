#!/usr/bin/env bash
# Interactive prompts for bootstrap scripts. Each prompt:
#   - Honours an env-var override if set (so the script runs unattended in CI).
#   - Falls back to a default if the user just hits enter.
#   - Echoes the chosen value for log clarity (except prompt_secret which masks).

# prompt_default <env_var_name> <prompt_text> [default]
# Reads from env if the named var is set + non-empty; else asks. The chosen
# value is exported into the named var for downstream use.
prompt_default() {
    local var_name="$1" prompt_text="$2" default_value="${3:-}"
    local current="${!var_name:-}"
    if [ -n "$current" ]; then
        log_info "$var_name = $current ${_C_YELLOW}(from env)${_C_RESET}"
        return 0
    fi

    local answer
    if [ -n "$default_value" ]; then
        read -r -p "  $prompt_text [$default_value]: " answer
        answer="${answer:-$default_value}"
    else
        read -r -p "  $prompt_text: " answer
    fi
    eval "$var_name=\$answer"
    export "$var_name"
}

# prompt_secret <env_var_name> <prompt_text>
# Same as prompt_default but doesn't echo input. No default — secrets must be
# typed or passed via env.
prompt_secret() {
    local var_name="$1" prompt_text="$2"
    local current="${!var_name:-}"
    if [ -n "$current" ]; then
        log_info "$var_name = ${_C_YELLOW}(from env)${_C_RESET}"
        return 0
    fi

    local answer
    read -r -s -p "  $prompt_text: " answer
    echo
    eval "$var_name=\$answer"
    export "$var_name"
}

# prompt_yes_no <prompt_text> [default y|n]
# Returns 0 for yes, 1 for no.
prompt_yes_no() {
    local prompt_text="$1" default_value="${2:-y}"
    local hint
    case "$default_value" in
        y|Y|yes) hint="Y/n" ;;
        n|N|no)  hint="y/N" ;;
        *)       hint="y/n" ;;
    esac
    local answer
    read -r -p "  $prompt_text [$hint]: " answer
    answer="${answer:-$default_value}"
    case "$answer" in
        y|Y|yes|YES) return 0 ;;
        *)           return 1 ;;
    esac
}

# prompt_multiline <env_var_name> <prompt_text>
# Reads multiple lines until the user enters EOF on a line alone (or ^D).
# Useful for SSH pubkeys (single line but easier to paste with this) or any
# multi-line content.
prompt_multiline() {
    local var_name="$1" prompt_text="$2"
    local current="${!var_name:-}"
    if [ -n "$current" ]; then
        log_info "$var_name = ${_C_YELLOW}(from env, ${#current} chars)${_C_RESET}"
        return 0
    fi

    echo "  $prompt_text"
    echo "  (paste content; type EOF on a line alone, then enter, when done)"
    local line content=""
    while IFS= read -r line; do
        [ "$line" = "EOF" ] && break
        content+="${line}"$'\n'
    done
    # Trim trailing newline
    eval "$var_name=\${content%$'\n'}"
    export "$var_name"
}

# pause_for_human <message>
# Blocks until the user hits Enter. Used at handoff points where a human
# action is required (e.g. add a deploy key to GitHub) before the script
# can continue.
pause_for_human() {
    local message="$1"
    echo
    echo "  ${_C_YELLOW}${_C_BOLD}HUMAN ACTION REQUIRED${_C_RESET}"
    echo "  $message"
    read -r -p "  Press Enter when done... " _
}
