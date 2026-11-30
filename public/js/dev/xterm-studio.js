(function (window) {
    'use strict';

    const XTERM_TOKYONIGHT_THEME = {
        background: '#1a1b26',
        foreground: '#c0caf5',
        cursor: '#bb9af7',
        cursorAccent: '#1a1b26',
        selectionBackground: '#33467C',
        black: '#15161e',
        red: '#f7768e',
        green: '#9ece6a',
        yellow: '#e0af68',
        blue: '#7aa2f7',
        magenta: '#bb9af7',
        cyan: '#7dcfff',
        white: '#a9b1d6',
        brightBlack: '#414868',
        brightRed: '#f7768e',
        brightGreen: '#9ece6a',
        brightYellow: '#e0af68',
        brightBlue: '#7aa2f7',
        brightMagenta: '#bb9af7',
        brightCyan: '#7dcfff',
        brightWhite: '#c0caf5',
    };

    /**
     * Reusable xterm.js + SSE studio controller shared by Live TUI Studio and Developer Console.
     */
    window.createXtermStudio = function createXtermStudio(options) {
        const cfg = Object.assign({
            sessionId: '',
            sessionPrefix: 'tui_',
            streamUrl: '',
            inputUrl: '',
            cols: 80,
            rows: 24,
            includeModeInUrl: false,
            reconnectOnError: false,
            isTuiActive: function () { return true; },
            getMode: function () { return 'tui'; },
            getUserValue: function () {
                const el = document.getElementById('user-select');
                return el ? el.value : '';
            },
            onLeftClick: null,
            onEscape: null,
            onCliSendKey: null,
            onOutputFrame: null,
            onCustomMessage: null,
            onSectionBeforeNavigate: null,
            onResizeTitle: null,
            onAfterRestart: null,
            onInitComplete: null,
        }, options || {});

        const urlParams = new URLSearchParams(window.location.search);
        const state = {
            sessionId: cfg.sessionId,
            cols: cfg.cols,
            rows: cfg.rows,
            tab: urlParams.get('tab') !== null ? urlParams.get('tab') : '0',
            repo: urlParams.get('repo') || '',
            view: '',
            eventSource: null,
            term: null,
        };
        state.view = state.repo ? 'repo' : 'selection';

        function syncStateToUrlAndUI() {
            const params = new URLSearchParams(window.location.search);
            if (cfg.includeModeInUrl) {
                params.set('mode', cfg.getMode());
            }
            if (state.repo) {
                params.set('repo', state.repo);
            } else {
                params.delete('repo');
            }
            params.set('tab', state.tab);

            const newUrl = window.location.pathname + '?' + params.toString();
            window.history.replaceState(null, '', newUrl);

            const pageSelect = document.getElementById('page-select');
            if (pageSelect) {
                const targetVal = state.repo ? `repo:${state.repo}:${state.tab}` : `selection:${state.tab}`;
                for (let i = 0; i < pageSelect.options.length; i++) {
                    if (pageSelect.options[i].value === targetVal) {
                        pageSelect.selectedIndex = i;
                        break;
                    }
                }
            }
        }

        function switchSection(val) {
            const parts = val.split(':');
            if (parts[0] === 'selection') {
                state.repo = '';
                state.tab = parts[1] || '0';
                state.view = 'selection';
            } else if (parts[0] === 'repo') {
                state.repo = parts[1] || '';
                state.tab = parts[2] || '0';
                state.view = 'repo';
            }
            if (typeof cfg.onSectionBeforeNavigate === 'function') {
                cfg.onSectionBeforeNavigate(state);
            }
            syncStateToUrlAndUI();
            restartSession();
        }

        function postInput(payload) {
            return fetch(cfg.inputUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(Object.assign({ session_id: state.sessionId }, payload)),
            }).catch(function (err) {
                console.error('Error posting terminal input', err);
            });
        }

        function sendKey(data) {
            if (!cfg.isTuiActive()) {
                if (typeof cfg.onCliSendKey === 'function') {
                    cfg.onCliSendKey(data);
                }
                return;
            }
            postInput({ key: data });
        }

        function connectStream() {
            if (state.eventSource) {
                state.eventSource.close();
            }

            const params = new URLSearchParams({
                session_id: state.sessionId,
                user: cfg.getUserValue(),
                cols: state.cols,
                rows: state.rows,
                tab: state.tab,
                view: state.view,
            });
            if (state.repo) {
                params.set('repo', state.repo);
            }

            const url = `${cfg.streamUrl}?${params.toString()}`;
            const statusEl = document.getElementById('conn-status');
            if (statusEl) {
                statusEl.textContent = 'Connecting...';
            }

            state.eventSource = new EventSource(url);
            state.eventSource.onopen = function () {
                if (statusEl) {
                    statusEl.textContent = 'Connected (SSE)';
                    statusEl.style.color = 'var(--green)';
                }
            };

            state.eventSource.onmessage = function (event) {
                try {
                    const payload = JSON.parse(event.data);
                    if (payload.type === 'output' && payload.data) {
                        if (typeof cfg.onOutputFrame === 'function') {
                            cfg.onOutputFrame(payload, state.term);
                        } else {
                            state.term.write(payload.data);
                        }
                    } else if (payload.type === 'state') {
                        state.tab = payload.tab;
                        state.repo = payload.repo || '';
                        state.view = payload.view;
                        syncStateToUrlAndUI();
                    } else if (typeof cfg.onCustomMessage === 'function') {
                        cfg.onCustomMessage(payload);
                    }
                } catch (err) {
                    console.error('Failed to parse SSE chunk', err);
                }
            };

            state.eventSource.onerror = function () {
                if (statusEl) {
                    statusEl.textContent = 'Reconnecting...';
                    statusEl.style.color = 'var(--red)';
                }
                if (cfg.reconnectOnError) {
                    if (state.eventSource) {
                        state.eventSource.close();
                        state.eventSource = null;
                    }
                    setTimeout(function () {
                        if (cfg.isTuiActive()) {
                            connectStream();
                        }
                    }, 1500);
                }
            };
        }

        function closeStream() {
            if (state.eventSource) {
                state.eventSource.close();
                state.eventSource = null;
            }
        }

        function setSize(cols, rows, triggerBtn) {
            state.cols = cols;
            state.rows = rows;

            document.querySelectorAll('.btn-group .btn').forEach(function (btn) {
                btn.classList.remove('active');
                if (btn.textContent.replace(/\s+/g, '') === `${cols}×${rows}` || btn === triggerBtn) {
                    btn.classList.add('active');
                }
            });

            const sizeEl = document.getElementById('terminal-size');
            if (sizeEl) {
                sizeEl.textContent = `${cols} × ${rows}`;
            }

            const titleEl = document.getElementById('terminal-title');
            if (titleEl) {
                titleEl.textContent = typeof cfg.onResizeTitle === 'function'
                    ? cfg.onResizeTitle(cols, rows)
                    : `ssh gickers.sh — (${cols}×${rows})`;
            }

            if (state.term) {
                state.term.resize(cols, rows);
            }

            if (cfg.isTuiActive()) {
                postInput({ resize: { cols: cols, rows: rows } });
            }
        }

        function restartSession() {
            state.sessionId = cfg.sessionPrefix + Math.random().toString(36).substring(2, 10);
            const sidDisplay = document.getElementById('session-id-display');
            if (sidDisplay) {
                sidDisplay.textContent = state.sessionId;
            }
            if (state.term) {
                state.term.clear();
                state.term.reset();
            }
            if (typeof cfg.onRestart === 'function') {
                cfg.onRestart(state);
            } else {
                connectStream();
            }
            if (state.term) {
                state.term.focus();
            }
            if (typeof cfg.onAfterRestart === 'function') {
                cfg.onAfterRestart(state);
            }
        }

        function initTerminal() {
            const term = new window.Terminal({
                cols: state.cols,
                rows: state.rows,
                cursorBlink: true,
                cursorStyle: 'block',
                fontFamily: '"JetBrains Mono", "Fira Code", Menlo, Monaco, Consolas, monospace',
                fontSize: 14,
                lineHeight: 1.2,
                theme: XTERM_TOKYONIGHT_THEME,
            });
            state.term = term;

            const terminalEl = document.getElementById('terminal');
            term.open(terminalEl);
            term.focus();

            terminalEl.addEventListener('contextmenu', function (e) {
                e.stopPropagation();
            }, true);

            terminalEl.addEventListener('mousedown', function (e) {
                if (e.button === 2) {
                    e.stopPropagation();
                } else if (e.button === 0 && typeof cfg.onLeftClick === 'function') {
                    if (cfg.onLeftClick(e) === true) {
                        e.stopPropagation();
                    }
                }
            }, true);

            terminalEl.addEventListener('mouseup', function (e) {
                if (e.button === 2) {
                    e.stopPropagation();
                }
            }, true);

            term.attachCustomKeyEventHandler(function (event) {
                if (event.type !== 'keydown') {
                    return true;
                }
                if (event.key === 'Tab') {
                    event.preventDefault();
                    if (cfg.isTuiActive()) {
                        sendKey(event.shiftKey ? '\x1b[Z' : '\t');
                    }
                    return false;
                }
                if (event.key === 'Escape') {
                    event.preventDefault();
                    if (typeof cfg.onEscape === 'function' && cfg.onEscape() === true) {
                        return false;
                    }
                    if (cfg.isTuiActive()) {
                        sendKey('\x1b');
                    }
                    return false;
                }
                return true;
            });

            term.onData(function (data) {
                if (typeof data === 'string' && data.startsWith('\x1b[<2;')) {
                    return;
                }
                if (cfg.isTuiActive()) {
                    sendKey(data);
                }
            });

            if (typeof cfg.onInitComplete === 'function') {
                cfg.onInitComplete(state);
            }
        }

        return {
            state: state,
            syncStateToUrlAndUI: syncStateToUrlAndUI,
            switchSection: switchSection,
            postInput: postInput,
            sendKey: sendKey,
            connectStream: connectStream,
            closeStream: closeStream,
            setSize: setSize,
            restartSession: restartSession,
            initTerminal: initTerminal,
        };
    };
})(window);
