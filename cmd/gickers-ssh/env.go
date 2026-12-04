package main

import (
	"fmt"
	"math"
	"net"
	"strconv"
	"strings"
)

var extraAllowedBaseEnv map[string]bool

func isAllowedEnvVar(name string) bool {
	switch name {
	case "TERM", "COLORTERM", "TERM_PROGRAM", "LC_TERMINAL", "KITTY_WINDOW_ID", "TERMSTRAP_IMAGE_PROTOCOL",
		"LANG", "COLUMNS", "LINES",
		"LC_ALL", "LC_CTYPE", "LC_COLLATE", "LC_MESSAGES", "LC_MONETARY", "LC_NUMERIC", "LC_TIME":
		return true
	}
	return false
}

func isValidTerm(val string) bool {
	if len(val) == 0 || len(val) > 64 {
		return false
	}
	for i := 0; i < len(val); i++ {
		c := val[i]
		isAlphaNum := (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9')
		if !isAlphaNum && c != '_' && c != '.' && c != '+' && c != '-' {
			return false
		}
	}
	return true
}

func isValidLocale(val string) bool {
	if len(val) == 0 || len(val) > 64 {
		return false
	}
	for i := 0; i < len(val); i++ {
		c := val[i]
		isAlphaNum := (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9')
		if !isAlphaNum && c != '_' && c != '.' && c != '@' && c != '+' && c != '-' {
			return false
		}
	}
	return true
}

func isValidEnvValue(name, val string) bool {
	if len(val) > maxClientEnvValueLen || containsControlOrNul(val) {
		return false
	}
	switch name {
	case "TERM", "COLORTERM", "TERM_PROGRAM", "LC_TERMINAL":
		return isValidTerm(val)
	case "TERMSTRAP_IMAGE_PROTOCOL":
		switch strings.ToLower(val) {
		case "kitty", "iterm2", "iterm", "sixel", "sextant", "halfblock", "auto":
			return true
		default:
			return false
		}
	case "KITTY_WINDOW_ID":
		n, err := strconv.Atoi(val)
		return err == nil && n >= 0
	case "COLUMNS", "LINES":
		n, err := strconv.Atoi(val)
		return err == nil && n >= 1 && n <= maxTerminalDimension
	case "LANG", "LC_ALL", "LC_CTYPE", "LC_COLLATE", "LC_MESSAGES", "LC_MONETARY", "LC_NUMERIC", "LC_TIME":
		return isValidLocale(val)
	default:
		return false
	}
}

func containsNul(s string) bool {
	return strings.IndexByte(s, 0) >= 0
}

func containsControlOrNul(s string) bool {
	for i := 0; i < len(s); i++ {
		if s[i] < 0x20 || s[i] == 0x7f {
			return true
		}
	}
	return false
}

func sanitizeClientVersion(v string) string {
	var b strings.Builder
	b.Grow(min(len(v), maxClientVersionLen))
	for i := 0; i < len(v) && b.Len() < maxClientVersionLen; i++ {
		c := v[i]
		if c >= 0x20 && c < 0x7f {
			b.WriteByte(c)
		}
	}
	return b.String()
}

func isAllowedBaseEnvVar(name string) bool {
	if extraAllowedBaseEnv != nil && extraAllowedBaseEnv[name] {
		return true
	}
	// Never inherit session/auth/client spoofing variables from the server process env.
	if name == "GICKERS_TOKEN" || strings.HasPrefix(name, "SSH_") {
		return false
	}
	switch name {
	case "PATH", "HOME", "USER", "LOGNAME", "TMPDIR", "TZ", "LANG", "LC_ALL",
		"APP_ENV", "APP_VERSION", "APP_DEBUG", "APP_SECRET", "DATABASE_URL", "MESSENGER_TRANSPORT_DSN",
		"DOCKER_HOST", "DOCKER_TLS_VERIFY", "DOCKER_CERT_PATH",
		"NO_COLOR", "CLICOLOR_FORCE", "COMPOSER_HOME",
		"HTTP_PROXY", "HTTPS_PROXY", "NO_PROXY", "http_proxy", "https_proxy", "no_proxy":
		return true
	}
	for _, prefix := range []string{"SOFT_SERVE_", "CADDY_", "DEPLOY_", "PHP_", "SYMFONY_", "XDG_"} {
		if strings.HasPrefix(name, prefix) {
			return true
		}
	}
	return false
}

func buildChildEnv(
	base []string,
	sessionEnv map[string]string,
	remoteAddr net.Addr,
	localAddr net.Addr,
	ptyTerm string,
	ttyName string,
	isExec bool,
	execCmd string,
	sshUser string,
	clientVersion string,
	cols uint32,
	lines uint32,
) []string {
	overrides := make(map[string]string, len(sessionEnv)+12)
	for k, v := range sessionEnv {
		if !isAllowedEnvVar(k) || !isValidEnvValue(k, v) {
			continue
		}
		overrides[k] = v
		if k == "COLORTERM" {
			overrides["SSH_CLIENT_COLORTERM"] = v
		}
	}
	if ttyName != "" {
		overrides["SSH_TTY"] = ttyName
		if ptyTerm != "" && isValidTerm(ptyTerm) {
			overrides["TERM"] = ptyTerm
		}
	} else {
		overrides["SSH_PIPED"] = "1"
	}
	if isExec {
		overrides["SSH_ORIGINAL_COMMAND"] = execCmd
	}
	if u := strings.TrimSpace(sshUser); u != "" {
		overrides["SSH_USER"] = u
	}
	sanitizedVersion := sanitizeClientVersion(clientVersion)
	if strings.Contains(sanitizedVersion, "for_Windows") || strings.Contains(sanitizedVersion, "Windows") {
		overrides["SSH_CLIENT_OS"] = "windows"
	}
	if sanitizedVersion != "" {
		overrides["SSH_CLIENT_VERSION"] = sanitizedVersion
	}
	if cols > 0 {
		overrides["COLUMNS"] = strconv.Itoa(int(min(cols, maxTerminalDimension)))
	}
	if lines > 0 {
		overrides["LINES"] = strconv.Itoa(int(min(lines, maxTerminalDimension)))
	}

	clientIP, clientPort := splitHostPort(remoteAddr)
	serverIP, serverPort := splitHostPort(localAddr)
	overrides["SSH_CONNECTION"] = fmt.Sprintf("%s %s %s %s", clientIP, clientPort, serverIP, serverPort)
	overrides["SSH_CLIENT"] = fmt.Sprintf("%s %s %s", clientIP, clientPort, serverPort)

	out := make([]string, 0, len(overrides)+16)
	for _, entry := range base {
		k, _, ok := strings.Cut(entry, "=")
		if !ok {
			continue
		}
		if !isAllowedBaseEnvVar(k) {
			continue
		}
		if _, replaced := overrides[k]; replaced {
			continue
		}
		out = append(out, entry)
	}
	for k, v := range overrides {
		out = append(out, k+"="+v)
	}
	return out
}

func splitHostPort(addr net.Addr) (string, string) {
	if addr == nil {
		return "127.0.0.1", "0"
	}
	host, port, err := net.SplitHostPort(addr.String())
	if err != nil {
		return "127.0.0.1", "0"
	}
	if host == "" {
		host = "127.0.0.1"
	}
	if port == "" {
		port = "0"
	}
	return host, port
}

func clampUint16(val uint32, fallback uint16) uint16 {
	if val == 0 {
		return fallback
	}
	if val > math.MaxUint16 {
		return math.MaxUint16
	}
	return uint16(val)
}
