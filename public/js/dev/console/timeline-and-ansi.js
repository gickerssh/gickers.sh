(function (window) {
    'use strict';

    /**
     * Frame timeline replay, event logging, ANSI palette/contrast analysis, and background worker inspection.
     */
    window.createConsoleTimelineAndAnsi = function createConsoleTimelineAndAnsi(ctx) {
        let framesBuffer = [];
        let currentFrameIndex = -1;
        let isTimelinePlaying = true;
        let diffModeEnabled = false;

        function formatRawAnsi(str) {
            if (!str) return '';
            return str
                .replace(/\x1b/g, '\\e')
                .replace(/\r/g, '\\r\n')
                .replace(/\n/g, '\\n\n');
        }

        function computeAnsiDiff(oldAnsi, newAnsi) {
            return newAnsi;
        }

        function recordFrame(frame) {
            framesBuffer.push(frame);
            if (framesBuffer.length > 50) {
                framesBuffer.shift();
            }
            currentFrameIndex = framesBuffer.length - 1;

            const slider = document.getElementById('frame-slider');
            slider.max = framesBuffer.length;
            slider.value = framesBuffer.length;
            document.getElementById('frame-counter').textContent = `Frame ${framesBuffer.length} / ${framesBuffer.length}`;

            document.getElementById('metrics-frames-count').textContent = framesBuffer.length;
            document.getElementById('metrics-frame-duration').textContent = `${frame.duration_ms} ms`;
            document.getElementById('metrics-frame-bytes').textContent = `${frame.bytes} bytes`;
            document.getElementById('metrics-frame-origin').textContent = frame.origin || '-';

            const rawViewer = document.getElementById('raw-ansi-viewer');
            if (rawViewer) {
                rawViewer.textContent = formatRawAnsi(frame.data);
            }
        }

        function logEvent(type, detail, origin) {
            const container = document.getElementById('event-log-container');
            const item = document.createElement('div');
            item.className = 'event-log-item';

            const badgeClass = type === 'key' ? 'badge-key' : (type === 'resize' ? 'badge-resize' : 'badge-render');
            const timeStr = new Date().toLocaleTimeString();

            item.innerHTML = `
                <div>
                    <span class="event-badge ${badgeClass}">${type.toUpperCase()}</span>
                    <strong style="margin-left: 6px;">${detail}</strong>
                </div>
                <div style="color: var(--muted); font-size: 10px;">${origin || ''} ${timeStr}</div>
            `;

            container.insertBefore(item, container.firstChild);
            if (container.children.length > 30) {
                container.removeChild(container.lastChild);
            }
        }

        function clearEventLog() {
            document.getElementById('event-log-container').innerHTML = '';
        }

        function renderHistoricFrame(idx) {
            const target = framesBuffer[idx];
            if (!target) return;
            const term = ctx.studio.state.term;

            term.clear();
            term.reset();

            if (diffModeEnabled && idx > 0) {
                const prev = framesBuffer[idx - 1];
                term.write(computeAnsiDiff(prev.data, target.data));
            } else {
                term.write(target.data);
            }
        }

        function onFrameSliderChange(val) {
            const idx = parseInt(val, 10) - 1;
            if (idx >= 0 && idx < framesBuffer.length) {
                currentFrameIndex = idx;
                isTimelinePlaying = false;
                document.getElementById('timeline-play-btn').textContent = '▶ Play';
                document.getElementById('frame-counter').textContent = `Frame ${idx + 1} / ${framesBuffer.length}`;
                renderHistoricFrame(idx);
            }
        }

        function toggleTimelinePlay() {
            isTimelinePlaying = !isTimelinePlaying;
            document.getElementById('timeline-play-btn').textContent = isTimelinePlaying ? '⏸ Pause' : '▶ Play';
            if (isTimelinePlaying && framesBuffer.length > 0) {
                renderHistoricFrame(framesBuffer.length - 1);
            }
        }

        function timelineStepStart() {
            if (framesBuffer.length === 0) return;
            onFrameSliderChange(1);
        }

        function timelineStepEnd() {
            if (framesBuffer.length === 0) return;
            onFrameSliderChange(framesBuffer.length);
        }

        function timelineStepPrev() {
            if (currentFrameIndex > 0) {
                onFrameSliderChange(currentFrameIndex);
            }
        }

        function timelineStepNext() {
            if (currentFrameIndex < framesBuffer.length - 1) {
                onFrameSliderChange(currentFrameIndex + 2);
            }
        }

        function toggleDiffMode(enabled) {
            diffModeEnabled = enabled;
            if (currentFrameIndex >= 0) {
                renderHistoricFrame(currentFrameIndex);
            }
        }

        function getLuminance(hex) {
            const rgb = parseInt(hex.slice(1), 16);
            const r = ((rgb >> 16) & 0xff) / 255;
            const g = ((rgb >> 8) & 0xff) / 255;
            const b = (rgb & 0xff) / 255;

            const a = [r, g, b].map(function (v) {
                return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
            });
            return a[0] * 0.2126 + a[1] * 0.7152 + a[2] * 0.0722;
        }

        function getContrastRatio(l1, l2) {
            const lighter = Math.max(l1, l2);
            const darker = Math.min(l1, l2);
            return (lighter + 0.05) / (darker + 0.05);
        }

        function extractPaletteFromBuffer() {
            const grid = document.getElementById('palette-grid');
            grid.innerHTML = '';

            const colors = [
                { hex: '#1a1b26', name: 'TokyoNight Dark (BG)' },
                { hex: '#c0caf5', name: 'Text / Foreground' },
                { hex: '#7aa2f7', name: 'Blue (Accent)' },
                { hex: '#bb9af7', name: 'Purple (Admin)' },
                { hex: '#9ece6a', name: 'Green (Live)' },
                { hex: '#7dcfff', name: 'Cyan (Hyperlinks)' },
                { hex: '#e0af68', name: 'Yellow (Warning)' },
                { hex: '#f7768e', name: 'Red (Error)' },
                { hex: '#565f89', name: 'Muted (Borders)' },
            ];

            const bgLuminance = getLuminance('#1a1b26');
            colors.forEach(function (c) {
                const ratio = getContrastRatio(getLuminance(c.hex), bgLuminance);
                const passAA = ratio >= 4.5;

                const card = document.createElement('div');
                card.className = 'swatch-card';
                card.innerHTML = `
                    <div class="swatch-color" style="background-color: ${c.hex};"></div>
                    <div style="font-weight: 600; font-size: 10px;">${c.hex}</div>
                    <div style="color: var(--muted); font-size: 9px;">${c.name}</div>
                    <div class="contrast-badge ${passAA ? 'contrast-pass' : 'contrast-fail'}">
                        ${ratio.toFixed(1)}:1 ${passAA ? 'AA' : 'LOW'}
                    </div>
                `;
                grid.appendChild(card);
            });
        }

        function renderWorkers(jobs) {
            const container = document.getElementById('workers-list');
            if (!jobs || jobs.length === 0) {
                container.innerHTML = '<div style="color: var(--muted); font-size: 11px;">No active background subprocesses.</div>';
                return;
            }

            container.innerHTML = '';
            jobs.forEach(function (job) {
                const card = document.createElement('div');
                card.className = 'worker-card';

                const statusClass = job.running ? 'worker-status-running' : (job.successful ? 'worker-status-success' : 'worker-status-failed');
                const statusText = job.running ? 'RUNNING' : (job.successful ? 'SUCCESS' : `EXIT ${job.exit_code}`);

                card.innerHTML = `
                    <div class="worker-header">
                        <span style="font-weight: 600; color: var(--blue);">PID: ${job.pid || 'n/a'} (${job.owner})</span>
                        <span class="${statusClass}">● ${statusText}</span>
                    </div>
                    <div style="color: var(--fg-dim); font-size: 10px; word-break: break-all;">${job.command}</div>
                    <div style="display: flex; justify-content: space-between; color: var(--muted); font-size: 10px;">
                        <span>Duration: ${job.duration_ms} ms</span>
                    </div>
                    ${job.error ? `<div style="background: rgba(247,118,142,0.1); border-left: 2px solid var(--red); padding: 4px; color: var(--red); font-size: 10px;">${job.error}</div>` : ''}
                `;
                container.appendChild(card);
            });
        }

        function refreshWorkers() {
            ctx.studio.postInput({ get_subprocesses: true });
        }

        return {
            isTimelinePlaying: function () { return isTimelinePlaying; },
            resetFrames: function () {
                framesBuffer = [];
                currentFrameIndex = -1;
            },
            recordFrame: recordFrame,
            logEvent: logEvent,
            clearEventLog: clearEventLog,
            onFrameSliderChange: onFrameSliderChange,
            toggleTimelinePlay: toggleTimelinePlay,
            timelineStepStart: timelineStepStart,
            timelineStepEnd: timelineStepEnd,
            timelineStepPrev: timelineStepPrev,
            timelineStepNext: timelineStepNext,
            toggleDiffMode: toggleDiffMode,
            extractPaletteFromBuffer: extractPaletteFromBuffer,
            renderWorkers: renderWorkers,
            refreshWorkers: refreshWorkers,
        };
    };
})(window);
