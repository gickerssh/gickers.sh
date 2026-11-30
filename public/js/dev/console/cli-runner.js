(function (window) {
    'use strict';

    /**
     * SSH CLI command bar, history navigation, execution profiling, and CLI/TUI mode switching.
     */
    window.createConsoleCliRunner = function createConsoleCliRunner(ctx) {
        const commandHistory = [];
        let historyIndex = -1;

        function getSelectedUser() {
            const userEl = document.getElementById('user-select');
            return userEl ? (userEl.value || 'admin') : 'admin';
        }

        function focusCliInput() {
            const input = document.getElementById('cli-input');
            if (input && ctx.getMode() === 'cli') {
                input.focus();
            }
        }

        function printCliWelcome() {
            const term = ctx.studio.state.term;
            const user = getSelectedUser();
            term.write('\x1b[1;34m⚡ Gickers.sh Developer Console\x1b[0m — Authenticated as \x1b[1;32m@' + user + '\x1b[0m\r\n');
            term.write('\x1b[90mConnected to authentic SSH CLI dispatcher with live profiler.\r\n');
            term.write('Try: \x1b[36mhelp\x1b[90m, \x1b[36mrepo list\x1b[90m, \x1b[36minfo\x1b[90m, or \x1b[35mtui\x1b[90m to launch the full-screen TUI.\x1b[0m\r\n\r\n');
            focusCliInput();
        }

        function onUserChanged() {
            const user = getSelectedUser();
            const promptEl = document.getElementById('cli-prompt-user');
            if (promptEl) {
                promptEl.textContent = `${user}@gickers.sh:~$`;
            }
            if (ctx.getMode() === 'tui') {
                ctx.studio.restartSession();
            } else {
                ctx.studio.state.term.write(`\r\n\x1b[90m[Switched active actor to @${user}]\x1b[0m\r\n`);
            }
        }

        function setMode(mode) {
            ctx.setModeValue(mode);

            document.getElementById('mode-btn-cli').classList.toggle('active', mode === 'cli');
            document.getElementById('mode-btn-tui').classList.toggle('active', mode === 'tui');

            const cliBar = document.getElementById('cli-bar');
            const timelineBar = document.getElementById('timeline-bar');
            const modeInd = document.getElementById('mode-indicator-text');
            const connMode = document.getElementById('conn-mode');
            const statusEl = document.getElementById('conn-status');
            const titleEl = document.getElementById('terminal-title');
            const user = getSelectedUser();
            const state = ctx.studio.state;

            if (mode === 'cli') {
                ctx.studio.closeStream();
                cliBar.style.display = 'flex';
                timelineBar.style.display = 'none';
                modeInd.textContent = 'CLI Mode';
                connMode.textContent = 'SSH CLI';
                statusEl.textContent = 'Ready';
                statusEl.style.color = 'var(--green)';
                titleEl.textContent = `${user}@gickers.sh — (${state.cols}×${state.rows})`;
                state.term.clear();
                state.term.reset();
                printCliWelcome();
            } else {
                cliBar.style.display = 'none';
                timelineBar.style.display = 'flex';
                modeInd.textContent = 'Live TUI';
                connMode.textContent = 'Interactive TUI';
                titleEl.textContent = `ssh gickers.sh — (${state.cols}×${state.rows}) [TUI]`;
                state.term.clear();
                state.term.reset();
                ctx.studio.connectStream();
            }

            ctx.studio.syncStateToUrlAndUI();
        }

        function updateCliProfiler(p) {
            document.getElementById('prof-cmd').textContent = p.command || '-';
            document.getElementById('prof-actor').textContent = `@${p.actor}`;
            document.getElementById('prof-duration').textContent = `${p.duration_ms} ms`;
            document.getElementById('prof-ram').textContent = `${p.memory_peak_mb} MB`;
            document.getElementById('prof-ram-delta').textContent = p.memory_delta_kb ? `+${p.memory_delta_kb} KB` : '-';
            document.getElementById('prof-env').textContent = `${p.term} ${p.no_color ? '(NO_COLOR)' : ''}`;

            const exitEl = document.getElementById('prof-exit');
            exitEl.textContent = p.error ? `Error: ${p.error}` : '0 (OK)';
            exitEl.style.color = p.error ? 'var(--red)' : 'var(--green)';

            ctx.logEvent('command', `${p.command} (${p.duration_ms}ms)`, 'SSH CLI');
        }

        function runCliCommand(cmd) {
            const user = getSelectedUser();
            const termEnv = document.getElementById('sim-term-select').value;
            const noColor = document.getElementById('sim-nocolor-toggle').checked;
            const state = ctx.studio.state;
            const term = state.term;

            term.write(`\r\n\x1b[1;32m${user}@gickers.sh:~$\x1b[0m ${cmd}\r\n`);

            if (cmd === 'clear' || cmd === 'cls') {
                term.clear();
                term.reset();
                focusCliInput();
                return;
            }

            if (cmd === 'tui' || cmd.startsWith('tui ')) {
                const repo = cmd.substring(3).trim();
                if (repo) {
                    state.repo = repo;
                    state.tab = '0';
                }
                setMode('tui');
                return;
            }

            fetch(ctx.execUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    command: cmd,
                    user: user,
                    cols: state.cols,
                    rows: state.rows,
                    term: termEnv,
                    no_color: noColor,
                }),
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.tui) {
                    if (data.repo) {
                        state.repo = data.repo;
                    }
                    setMode('tui');
                    return;
                }
                if (data.clear) {
                    term.clear();
                    term.reset();
                    focusCliInput();
                    return;
                }
                if (data.output) {
                    const formatted = data.output.replace(/\r?\n/g, '\r\n');
                    term.write(formatted);
                    if (!formatted.endsWith('\r\n')) {
                        term.write('\r\n');
                    }
                }
                if (data.profile) {
                    updateCliProfiler(data.profile);
                }
                focusCliInput();
            })
            .catch(function (err) {
                term.write(`\r\n\x1b[31mNetwork error: ${err.message}\x1b[0m\r\n`);
                focusCliInput();
            });
        }

        function submitCliCommand() {
            const input = document.getElementById('cli-input');
            const cmd = input.value.trim();
            if (!cmd) return;

            commandHistory.push(cmd);
            historyIndex = commandHistory.length;
            input.value = '';
            runCliCommand(cmd);
        }

        function bindEvents() {
            const cliInput = document.getElementById('cli-input');
            if (!cliInput) return;

            cliInput.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    submitCliCommand();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (commandHistory.length > 0) {
                        if (historyIndex > 0) {
                            historyIndex--;
                        }
                        e.target.value = commandHistory[historyIndex] || '';
                    }
                } else if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (historyIndex < commandHistory.length - 1) {
                        historyIndex++;
                        e.target.value = commandHistory[historyIndex] || '';
                    } else {
                        historyIndex = commandHistory.length;
                        e.target.value = '';
                    }
                }
            });
        }

        return {
            bindEvents: bindEvents,
            getSelectedUser: getSelectedUser,
            focusCliInput: focusCliInput,
            printCliWelcome: printCliWelcome,
            onUserChanged: onUserChanged,
            setMode: setMode,
            runCliCommand: runCliCommand,
            submitCliCommand: submitCliCommand,
            runQuick: function (cmd) { runCliCommand(cmd); },
        };
    };
})(window);
