package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/creack/pty"
	"golang.org/x/crypto/ssh"
)

func (s *server) handleSession(
	ctx context.Context,
	sshConn *ssh.ServerConn,
	ch ssh.Channel,
	reqs <-chan *ssh.Request,
	pubkey string,
) {
	state := &sessionState{
		env: make(map[string]string),
	}

	for {
		select {
		case <-ctx.Done():
			_ = ch.Close()
			return
		case req, ok := <-reqs:
			if !ok {
				_ = ch.Close()
				return
			}

			switch req.Type {
			case "env":
				var p envPayload
				if err := ssh.Unmarshal(req.Payload, &p); err != nil || !isAllowedEnvVar(p.Name) || !isValidEnvValue(p.Name, p.Value) {
					_ = req.Reply(false, nil)
					continue
				}
				if _, exists := state.env[p.Name]; !exists && len(state.env) >= maxClientEnvVars {
					_ = req.Reply(false, nil)
					continue
				}
				state.env[p.Name] = p.Value
				_ = req.Reply(true, nil)

			case "pty-req":
				if state.hasPty {
					_ = req.Reply(false, nil)
					continue
				}
				var p ptyReqPayload
				if err := ssh.Unmarshal(req.Payload, &p); err != nil || (p.Term != "" && !isValidTerm(p.Term)) {
					_ = req.Reply(false, nil)
					continue
				}
				state.hasPty = true
				state.ptyTerm = p.Term
				state.width = p.Width
				state.height = p.Height
				state.widthPx = p.WidthPx
				state.heightPx = p.HeightPx
				state.modes = p.Modes
				_ = req.Reply(true, nil)

			case "window-change":
				var p windowChangePayload
				if err := ssh.Unmarshal(req.Payload, &p); err != nil {
					_ = req.Reply(false, nil)
					continue
				}
				state.width = p.Width
				state.height = p.Height
				state.widthPx = p.WidthPx
				state.heightPx = p.HeightPx
				_ = req.Reply(state.hasPty, nil)

			case "subsystem":
				_ = req.Reply(false, nil)

			case "exec":
				var p execPayload
				if err := ssh.Unmarshal(req.Payload, &p); err != nil || containsNul(p.Command) {
					_ = req.Reply(false, nil)
					_ = ch.Close()
					return
				}
				s.executeSession(ctx, sshConn, ch, reqs, req, pubkey, state, true, p.Command)
				return

			case "shell":
				s.executeSession(ctx, sshConn, ch, reqs, req, pubkey, state, false, "")
				return

			default:
				_ = req.Reply(false, nil)
			}
		}
	}
}

func (s *server) executeSession(
	ctx context.Context,
	sshConn *ssh.ServerConn,
	ch ssh.Channel,
	reqs <-chan *ssh.Request,
	startReq *ssh.Request,
	pubkey string,
	state *sessionState,
	isExec bool,
	execCmd string,
) {
	if state.hasPty {
		s.runPTYSession(ctx, sshConn, ch, reqs, startReq, pubkey, state, isExec, execCmd)
		return
	}
	s.runPipeSession(ctx, sshConn, ch, reqs, startReq, pubkey, state, isExec, execCmd)
}

func (s *server) runPTYSession(
	ctx context.Context,
	sshConn *ssh.ServerConn,
	ch ssh.Channel,
	reqs <-chan *ssh.Request,
	startReq *ssh.Request,
	pubkey string,
	state *sessionState,
	isExec bool,
	execCmd string,
) {
	ptmx, tty, err := pty.Open()
	if err != nil {
		_ = startReq.Reply(false, nil)
		_, _ = fmt.Fprintf(ch.Stderr(), "pty open failed: %v\n", err)
		sendExitStatus(ch, 1)
		_ = ch.Close()
		return
	}

	var ptyMu sync.Mutex
	ptyClosed := false
	closePtmx := func() {
		ptyMu.Lock()
		if !ptyClosed {
			ptyClosed = true
			_ = ptmx.Close()
		}
		ptyMu.Unlock()
	}

	_ = pty.Setsize(ptmx, &pty.Winsize{
		Rows: clampUint16(state.height, 24),
		Cols: clampUint16(state.width, 80),
		X:    clampUint16(state.widthPx, 0),
		Y:    clampUint16(state.heightPx, 0),
	})

	ttyName := tty.Name()
	args := []string{s.consoleBin, "soft:ssh:dispatch", "--key=" + pubkey}
	if u := strings.TrimSpace(sshConn.User()); u != "" {
		args = append(args, "--user="+u)
	}
	cmd := exec.Command(s.phpBin, args...)
	cmd.Env = buildChildEnv(os.Environ(), state.env, sshConn.RemoteAddr(), sshConn.LocalAddr(), state.ptyTerm, ttyName, isExec, execCmd, sshConn.User(), string(sshConn.ClientVersion()), state.width, state.height)
	cmd.Stdin = tty
	cmd.Stdout = tty
	cmd.Stderr = tty
	cmd.SysProcAttr = &syscall.SysProcAttr{
		Setsid:  true,
		Setctty: true,
		Ctty:    0,
	}

	if err := cmd.Start(); err != nil {
		_ = tty.Close()
		closePtmx()
		_ = startReq.Reply(false, nil)
		_, _ = fmt.Fprintf(ch.Stderr(), "start failed: %v\n", err)
		sendExitStatus(ch, 1)
		_ = ch.Close()
		return
	}
	_ = tty.Close()
	_ = startReq.Reply(true, nil)

	chanClosed := make(chan struct{})
	go func() {
		defer close(chanClosed)
		for req := range reqs {
			switch req.Type {
			case "window-change":
				var wc windowChangePayload
				if err := ssh.Unmarshal(req.Payload, &wc); err == nil {
					ptyMu.Lock()
					if !ptyClosed {
						_ = pty.Setsize(ptmx, &pty.Winsize{
							Rows: clampUint16(wc.Height, 24),
							Cols: clampUint16(wc.Width, 80),
							X:    clampUint16(wc.WidthPx, 0),
							Y:    clampUint16(wc.HeightPx, 0),
						})
					}
					ptyMu.Unlock()
					_ = req.Reply(true, nil)
				} else {
					_ = req.Reply(false, nil)
				}
			default:
				_ = req.Reply(false, nil)
			}
		}
	}()

	procDone := make(chan struct{})
	watchDone := startDisconnectWatcher(ctx, cmd.Process.Pid, procDone, chanClosed, ptyKillGrace, shutdownKillGrace)

	outDone := make(chan struct{})
	go func() {
		defer close(outDone)
		_, _ = io.Copy(ch, ptmx)
	}()

	go func() {
		_, _ = io.Copy(ptmx, ch)
	}()

	<-outDone
	waitErr := cmd.Wait()
	close(procDone)
	<-watchDone
	closePtmx()

	_ = ch.CloseWrite()
	sendExitStatus(ch, exitCodeFromErr(waitErr))
	_ = ch.Close()
}

func (s *server) runPipeSession(
	ctx context.Context,
	sshConn *ssh.ServerConn,
	ch ssh.Channel,
	reqs <-chan *ssh.Request,
	startReq *ssh.Request,
	pubkey string,
	state *sessionState,
	isExec bool,
	execCmd string,
) {
	args := []string{s.consoleBin, "soft:ssh:dispatch", "--key=" + pubkey}
	if u := strings.TrimSpace(sshConn.User()); u != "" {
		args = append(args, "--user="+u)
	}
	cmd := exec.Command(s.phpBin, args...)
	cmd.Env = buildChildEnv(os.Environ(), state.env, sshConn.RemoteAddr(), sshConn.LocalAddr(), "", "", isExec, execCmd, sshConn.User(), string(sshConn.ClientVersion()), 0, 0)
	cmd.SysProcAttr = &syscall.SysProcAttr{
		Setpgid: true,
	}

	stdinPipe, err := cmd.StdinPipe()
	if err != nil {
		_ = startReq.Reply(false, nil)
		_, _ = fmt.Fprintf(ch.Stderr(), "stdin pipe failed: %v\n", err)
		sendExitStatus(ch, 1)
		_ = ch.Close()
		return
	}
	stdoutPipe, err := cmd.StdoutPipe()
	if err != nil {
		_ = startReq.Reply(false, nil)
		_, _ = fmt.Fprintf(ch.Stderr(), "stdout pipe failed: %v\n", err)
		sendExitStatus(ch, 1)
		_ = ch.Close()
		return
	}
	stderrPipe, err := cmd.StderrPipe()
	if err != nil {
		_ = startReq.Reply(false, nil)
		_, _ = fmt.Fprintf(ch.Stderr(), "stderr pipe failed: %v\n", err)
		sendExitStatus(ch, 1)
		_ = ch.Close()
		return
	}

	if err := cmd.Start(); err != nil {
		_ = startReq.Reply(false, nil)
		_, _ = fmt.Fprintf(ch.Stderr(), "start failed: %v\n", err)
		sendExitStatus(ch, 1)
		_ = ch.Close()
		return
	}
	_ = startReq.Reply(true, nil)

	chanClosed := make(chan struct{})
	go func() {
		defer close(chanClosed)
		for req := range reqs {
			_ = req.Reply(false, nil)
		}
	}()

	procDone := make(chan struct{})
	watchDone := startDisconnectWatcher(ctx, cmd.Process.Pid, procDone, chanClosed, 0, shutdownKillGrace)

	var ioWg sync.WaitGroup
	ioWg.Add(2)
	go func() {
		defer ioWg.Done()
		_, _ = io.Copy(ch, stdoutPipe)
	}()
	go func() {
		defer ioWg.Done()
		_, _ = io.Copy(ch.Stderr(), stderrPipe)
	}()

	go func() {
		_, _ = io.Copy(stdinPipe, ch)
		_ = stdinPipe.Close()
	}()

	ioWg.Wait()
	waitErr := cmd.Wait()
	close(procDone)
	<-watchDone

	_ = ch.CloseWrite()
	sendExitStatus(ch, exitCodeFromErr(waitErr))
	_ = ch.Close()
}

func startDisconnectWatcher(
	ctx context.Context,
	pid int,
	procDone <-chan struct{},
	chanClosed <-chan struct{},
	disconnectGrace time.Duration,
	shutdownGrace time.Duration,
) <-chan struct{} {
	done := make(chan struct{})
	go func() {
		defer close(done)
		select {
		case <-procDone:
			return
		case <-chanClosed:
			killProcessGroup(pid, procDone, disconnectGrace)
		case <-ctx.Done():
			killProcessGroup(pid, procDone, shutdownGrace)
		}
	}()
	return done
}

func killProcessGroup(pid int, procDone <-chan struct{}, grace time.Duration) {
	if pid <= 0 {
		return
	}
	if grace <= 0 {
		_ = syscall.Kill(-pid, syscall.SIGKILL)
		return
	}

	_ = syscall.Kill(-pid, syscall.SIGTERM)
	timer := time.NewTimer(grace)
	defer timer.Stop()

	select {
	case <-procDone:
		return
	case <-timer.C:
		select {
		case <-procDone:
			return
		default:
			_ = syscall.Kill(-pid, syscall.SIGKILL)
		}
	}
}

func sendExitStatus(ch ssh.Channel, code uint32) {
	payload := ssh.Marshal(exitStatusPayload{Status: code})
	_, _ = ch.SendRequest("exit-status", false, payload)
}

func exitCodeFromErr(err error) uint32 {
	if err == nil {
		return 0
	}
	var exitErr *exec.ExitError
	if errors.As(err, &exitErr) {
		code := exitErr.ExitCode()
		if code >= 0 {
			return uint32(code)
		}
		if ws, ok := exitErr.Sys().(syscall.WaitStatus); ok && ws.Signaled() {
			return uint32(128 + int(ws.Signal()))
		}
	}
	return 1
}
