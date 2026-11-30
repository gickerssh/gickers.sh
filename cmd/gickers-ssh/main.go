package main

import (
	"context"
	"flag"
	"log"
	"net"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"strings"
	"syscall"
	"time"
)

const (
	defaultListenAddr     = "127.0.0.1:2223"
	handshakeTimeout      = 10 * time.Second
	maxConcurrentSessions = 128
	ptyKillGrace          = 2 * time.Second
	shutdownKillGrace     = 3 * time.Second
	maxClientEnvVars      = 16
	maxClientEnvValueLen  = 256
	maxClientVersionLen   = 256
	maxTerminalDimension  = 9999
)

// extraAllowedBaseEnv is only populated by tests (main_test.go) to pass test-helper
// control variables to the mock child binary. Production builds leave it nil.

func main() {
	defaultDataPath := os.Getenv("SOFT_SERVE_DATA_PATH")
	if strings.TrimSpace(defaultDataPath) == "" {
		defaultDataPath = ".data"
	}
	defaultHostKey := filepath.Join(defaultDataPath, "ssh", "soft_serve_host_ed25519")
	defaultPHP, err := exec.LookPath("php")
	if err != nil || defaultPHP == "" {
		defaultPHP = "php"
	}

	listenAddr := flag.String("listen", defaultListenAddr, "TCP address to listen on (host:port)")
	hostKeyPath := flag.String("host-key", defaultHostKey, "Path to the Ed25519 SSH host private key")
	phpBin := flag.String("php", defaultPHP, "Path to the PHP CLI binary")
	consoleBin := flag.String("console", "bin/console", "Path to Symfony bin/console")
	flag.Parse()

	logger := log.New(os.Stderr, "", 0)

	absHostKey, err := filepath.Abs(*hostKeyPath)
	if err != nil {
		logger.Fatalf("resolve host-key path: %v", err)
	}
	absConsole, err := filepath.Abs(*consoleBin)
	if err != nil {
		logger.Fatalf("resolve console path: %v", err)
	}
	resolvedPHP := *phpBin
	if strings.ContainsRune(resolvedPHP, filepath.Separator) {
		if absPHP, absErr := filepath.Abs(resolvedPHP); absErr == nil {
			resolvedPHP = absPHP
		}
	}

	hostSigner, generated, err := ensureHostKey(absHostKey)
	if err != nil {
		logger.Fatalf("host key error: %v", err)
	}
	if generated {
		logger.Printf("generated SSH host key %s", absHostKey)
	}

	ln, err := net.Listen("tcp", *listenAddr)
	if err != nil {
		logger.Fatalf("listen %s: %v", *listenAddr, err)
	}
	logger.Printf("listening on %s", ln.Addr().String())

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	srv := newServer(newSSHServerConfig(hostSigner), resolvedPHP, absConsole, logger)
	if err := srv.serve(ctx, ln); err != nil {
		logger.Fatalf("server error: %v", err)
	}
}
