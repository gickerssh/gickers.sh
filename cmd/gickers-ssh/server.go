package main

import (
	"context"
	"errors"
	"log"
	"net"
	"strings"
	"sync"
	"time"

	"golang.org/x/crypto/ssh"
)

type ptyReqPayload struct {
	Term     string
	Width    uint32
	Height   uint32
	WidthPx  uint32
	HeightPx uint32
	Modes    string
}

type windowChangePayload struct {
	Width    uint32
	Height   uint32
	WidthPx  uint32
	HeightPx uint32
}

type execPayload struct {
	Command string
}

type envPayload struct {
	Name  string
	Value string
}

type exitStatusPayload struct {
	Status uint32
}

type sessionState struct {
	env      map[string]string
	hasPty   bool
	ptyTerm  string
	width    uint32
	height   uint32
	widthPx  uint32
	heightPx uint32
	modes    string
}

type server struct {
	cfg        *ssh.ServerConfig
	phpBin     string
	consoleBin string
	logger     *log.Logger
	sessionSem chan struct{}
	sessionWg  sync.WaitGroup
	connWg     sync.WaitGroup

	mu      sync.Mutex
	preAuth map[net.Conn]struct{}
	authed  map[net.Conn]struct{}
}

func newServer(cfg *ssh.ServerConfig, phpBin, consoleBin string, logger *log.Logger) *server {
	return &server{
		cfg:        cfg,
		phpBin:     phpBin,
		consoleBin: consoleBin,
		logger:     logger,
		sessionSem: make(chan struct{}, maxConcurrentSessions),
		preAuth:    make(map[net.Conn]struct{}),
		authed:     make(map[net.Conn]struct{}),
	}
}

func newSSHServerConfig(hostSigner ssh.Signer) *ssh.ServerConfig {
	cfg := &ssh.ServerConfig{
		NoClientAuth:                false,
		MaxAuthTries:                6,
		PasswordCallback:            nil,
		KeyboardInteractiveCallback: nil,
		PublicKeyCallback: func(_ ssh.ConnMetadata, key ssh.PublicKey) (*ssh.Permissions, error) {
			if _, ok := key.(*ssh.Certificate); ok {
				return nil, errors.New("ssh certificates not supported")
			}
			authKey := strings.TrimSpace(string(ssh.MarshalAuthorizedKey(key)))
			if authKey == "" {
				return nil, errors.New("invalid public key")
			}
			return &ssh.Permissions{
				Extensions: map[string]string{
					"pubkey": authKey,
				},
			}, nil
		},
	}
	cfg.AddHostKey(hostSigner)
	return cfg
}

func (s *server) serve(ctx context.Context, ln net.Listener) error {
	go func() {
		<-ctx.Done()
		_ = ln.Close()
		s.closePreAuthConns()
	}()

	for {
		conn, err := ln.Accept()
		if err != nil {
			if ctx.Err() != nil || errors.Is(err, net.ErrClosed) {
				break
			}
			var ne net.Error
			if errors.As(err, &ne) && ne.Timeout() {
				continue
			}
			return err
		}

		s.trackPreAuth(conn)
		s.connWg.Add(1)
		go func(c net.Conn) {
			defer s.connWg.Done()
			s.handleConn(ctx, c)
		}(conn)
	}

	s.sessionWg.Wait()
	s.closeAllConns()
	s.connWg.Wait()
	return nil
}

func (s *server) trackPreAuth(c net.Conn) {
	s.mu.Lock()
	s.preAuth[c] = struct{}{}
	s.mu.Unlock()
}

func (s *server) promoteAuthed(c net.Conn) {
	s.mu.Lock()
	delete(s.preAuth, c)
	s.authed[c] = struct{}{}
	s.mu.Unlock()
}

func (s *server) untrackConn(c net.Conn) {
	s.mu.Lock()
	delete(s.preAuth, c)
	delete(s.authed, c)
	s.mu.Unlock()
}

func (s *server) closePreAuthConns() {
	s.mu.Lock()
	conns := make([]net.Conn, 0, len(s.preAuth))
	for c := range s.preAuth {
		conns = append(conns, c)
	}
	s.mu.Unlock()

	for _, c := range conns {
		_ = c.Close()
	}
}

func (s *server) closeAllConns() {
	s.mu.Lock()
	conns := make([]net.Conn, 0, len(s.preAuth)+len(s.authed))
	for c := range s.preAuth {
		conns = append(conns, c)
	}
	for c := range s.authed {
		conns = append(conns, c)
	}
	s.mu.Unlock()

	for _, c := range conns {
		_ = c.Close()
	}
}

func (s *server) handleConn(ctx context.Context, netConn net.Conn) {
	_ = netConn.SetDeadline(time.Now().Add(handshakeTimeout))
	sshConn, chans, reqs, err := ssh.NewServerConn(netConn, s.cfg)
	if err != nil {
		s.untrackConn(netConn)
		_ = netConn.Close()
		return
	}
	_ = netConn.SetDeadline(time.Time{})
	s.promoteAuthed(netConn)
	defer func() {
		s.untrackConn(netConn)
		_ = sshConn.Close()
	}()

	go handleGlobalRequests(reqs)

	var pubkey string
	if sshConn.Permissions != nil {
		pubkey = sshConn.Permissions.Extensions["pubkey"]
	}

	for newChan := range chans {
		if newChan.ChannelType() != "session" {
			_ = newChan.Reject(ssh.Prohibited, "channel type not allowed")
			continue
		}
		if pubkey == "" {
			_ = newChan.Reject(ssh.Prohibited, "missing public key")
			continue
		}

		select {
		case s.sessionSem <- struct{}{}:
		default:
			_ = newChan.Reject(ssh.ResourceShortage, "too many concurrent sessions")
			continue
		}

		ch, chanReqs, err := newChan.Accept()
		if err != nil {
			<-s.sessionSem
			continue
		}

		s.sessionWg.Add(1)
		go func(c ssh.Channel, r <-chan *ssh.Request, key string) {
			defer func() {
				<-s.sessionSem
				s.sessionWg.Done()
			}()
			s.handleSession(ctx, sshConn, c, r, key)
		}(ch, chanReqs, pubkey)
	}
}

func handleGlobalRequests(reqs <-chan *ssh.Request) {
	for req := range reqs {
		switch req.Type {
		case "keepalive@openssh.com":
			_ = req.Reply(true, nil)
		default:
			_ = req.Reply(false, nil)
		}
	}
}
