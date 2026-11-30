(function (window) {
    'use strict';

    window.addEventListener('DOMContentLoaded', function () {
        const config = window.__DEV_STUDIO_CONFIG__ || {};
        let currentMode = 'cli';

        const ctx = {
            execUrl: config.execUrl || '',
            getMode: function () { return currentMode; },
            setModeValue: function (mode) { currentMode = mode; },
            studio: null,
            logEvent: function () {},
            extractPaletteFromBuffer: function () {},
        };

        const timeline = window.createConsoleTimelineAndAnsi(ctx);
        ctx.logEvent = timeline.logEvent;
        ctx.extractPaletteFromBuffer = timeline.extractPaletteFromBuffer;

        const inspector = window.createConsoleInspector(ctx);
        const cliRunner = window.createConsoleCliRunner(ctx);

        const studio = window.createXtermStudio({
            sessionId: config.sessionId || '',
            sessionPrefix: 'console_',
            streamUrl: config.streamUrl || '',
            inputUrl: config.inputUrl || '',
            includeModeInUrl: true,
            reconnectOnError: true,
            isTuiActive: function () { return currentMode === 'tui'; },
            getMode: function () { return currentMode; },
            getUserValue: cliRunner.getSelectedUser,
            onLeftClick: function (e) {
                if (!inspector.isInspectModeActive()) return false;
                inspector.handleInspectClick(e);
                return true;
            },
            onEscape: function () {
                if (!inspector.isInspectModeActive()) return false;
                inspector.toggleInspectMode();
                return true;
            },
            onCliSendKey: function (data) {
                if (data === '\r') {
                    cliRunner.submitCliCommand();
                } else if (data === 'q' || data === '\x1b') {
                    const input = document.getElementById('cli-input');
                    if (input) input.value = '';
                }
            },
            onOutputFrame: function (payload, term) {
                timeline.recordFrame(payload);
                if (timeline.isTimelinePlaying()) {
                    term.write(payload.data);
                }
            },
            onCustomMessage: function (payload) {
                if (payload.type === 'component_tree' && payload.tree) {
                    inspector.renderComponentTree(payload.tree);
                } else if (payload.type === 'component_selected') {
                    inspector.displaySelectedComponent(payload.component);
                } else if (payload.type === 'subprocesses' && payload.jobs) {
                    timeline.renderWorkers(payload.jobs);
                } else if (payload.type === 'event_log') {
                    timeline.logEvent(payload.event, payload.detail, payload.origin);
                }
            },
            onSectionBeforeNavigate: function () {},
            onResizeTitle: function (cols, rows) {
                const user = cliRunner.getSelectedUser();
                return currentMode === 'cli'
                    ? `${user}@gickers.sh — (${cols}×${rows})`
                    : `ssh gickers.sh — (${cols}×${rows}) [TUI]`;
            },
            onRestart: function () {
                timeline.resetFrames();
                if (currentMode === 'tui') {
                    studio.connectStream();
                } else {
                    cliRunner.printCliWelcome();
                }
            },
        });

        ctx.studio = studio;

        // Wire switchSection so switching TUI sections enters TUI mode when currently in CLI mode
        window.switchSection = function (val) {
            const parts = val.split(':');
            if (parts[0] === 'selection') {
                studio.state.repo = '';
                studio.state.tab = parts[1] || '0';
                studio.state.view = 'selection';
            } else if (parts[0] === 'repo') {
                studio.state.repo = parts[1] || '';
                studio.state.tab = parts[2] || '0';
                studio.state.view = 'repo';
            }
            if (currentMode !== 'tui') {
                cliRunner.setMode('tui');
            } else {
                studio.syncStateToUrlAndUI();
                studio.restartSession();
            }
        };

        window.setMode = cliRunner.setMode;
        window.onUserChanged = cliRunner.onUserChanged;
        window.submitCliCommand = cliRunner.submitCliCommand;
        window.runQuick = cliRunner.runQuick;

        window.sendKey = studio.sendKey;
        window.setSize = studio.setSize;
        window.restartSession = studio.restartSession;

        window.switchDrawerTab = inspector.switchDrawerTab;
        window.toggleInspectMode = inspector.toggleInspectMode;
        window.refreshComponentTree = inspector.refreshComponentTree;

        window.clearEventLog = timeline.clearEventLog;
        window.onFrameSliderChange = timeline.onFrameSliderChange;
        window.toggleTimelinePlay = timeline.toggleTimelinePlay;
        window.timelineStepStart = timeline.timelineStepStart;
        window.timelineStepEnd = timeline.timelineStepEnd;
        window.timelineStepPrev = timeline.timelineStepPrev;
        window.timelineStepNext = timeline.timelineStepNext;
        window.toggleDiffMode = timeline.toggleDiffMode;
        window.extractPaletteFromBuffer = timeline.extractPaletteFromBuffer;
        window.refreshWorkers = timeline.refreshWorkers;

        cliRunner.bindEvents();
        studio.syncStateToUrlAndUI();
        studio.initTerminal();
        cliRunner.setMode(currentMode);
    });
})(window);
