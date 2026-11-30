package main

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/hex"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"path/filepath"

	"golang.org/x/crypto/ssh"
)

func ensureHostKey(path string) (ssh.Signer, bool, error) {
	info, err := os.Stat(path)
	if err == nil {
		if info.IsDir() {
			return nil, false, fmt.Errorf("host key path %q is a directory", path)
		}
		pemBytes, readErr := os.ReadFile(path)
		if readErr != nil {
			return nil, false, fmt.Errorf("read host key %q: %w", path, readErr)
		}
		signer, parseErr := ssh.ParsePrivateKey(pemBytes)
		if parseErr != nil {
			return nil, false, fmt.Errorf("parse host key %q: %w", path, parseErr)
		}
		return signer, false, nil
	}
	if !errors.Is(err, os.ErrNotExist) {
		return nil, false, fmt.Errorf("stat host key %q: %w", path, err)
	}

	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, false, fmt.Errorf("create host key directory %q: %w", dir, err)
	}

	pub, priv, err := ed25519.GenerateKey(nil)
	if err != nil {
		return nil, false, fmt.Errorf("generate ed25519 host key: %w", err)
	}

	pemBlock, err := ssh.MarshalPrivateKey(priv, "soft-serve")
	if err != nil {
		return nil, false, fmt.Errorf("marshal host private key: %w", err)
	}
	pemBytes := pem.EncodeToMemory(pemBlock)
	if err := writeFileAtomic(path, pemBytes, 0o600); err != nil {
		return nil, false, fmt.Errorf("write host key %q: %w", path, err)
	}

	sshPub, err := ssh.NewPublicKey(pub)
	if err != nil {
		return nil, false, fmt.Errorf("convert host public key: %w", err)
	}
	pubBytes := ssh.MarshalAuthorizedKey(sshPub)
	if err := writeFileAtomic(path+".pub", pubBytes, 0o644); err != nil {
		return nil, false, fmt.Errorf("write host public key %q: %w", path+".pub", err)
	}

	signer, err := ssh.NewSignerFromKey(priv)
	if err != nil {
		return nil, false, fmt.Errorf("create host key signer: %w", err)
	}
	return signer, true, nil
}

func writeFileAtomic(path string, data []byte, mode os.FileMode) error {
	var rnd [8]byte
	if _, err := rand.Read(rnd[:]); err != nil {
		return err
	}
	tmpPath := fmt.Sprintf("%s.tmp.%s", path, hex.EncodeToString(rnd[:]))

	f, err := os.OpenFile(tmpPath, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode)
	if err != nil {
		return err
	}

	cleanup := func() {
		_ = os.Remove(tmpPath)
	}

	written := 0
	for written < len(data) {
		n, wErr := f.Write(data[written:])
		if wErr != nil {
			_ = f.Close()
			cleanup()
			return wErr
		}
		written += n
	}

	if err := f.Sync(); err != nil {
		_ = f.Close()
		cleanup()
		return err
	}
	if err := f.Close(); err != nil {
		cleanup()
		return err
	}
	if err := os.Rename(tmpPath, path); err != nil {
		cleanup()
		return err
	}
	return nil
}
