(function (window) {
    'use strict';

    /**
     * TUI Component Tree Inspector, click hit-testing, stacktrace viewer, and CSS matcher.
     */
    window.createConsoleInspector = function createConsoleInspector(ctx) {
        let inspectModeActive = false;
        let activeComponentTree = null;
        let selectedWidgetId = null;

        function hideInspectOverlay() {
            const overlay = document.getElementById('inspect-overlay');
            if (overlay) {
                overlay.style.display = 'none';
            }
        }

        function highlightWidgetRect(rect, name) {
            if (!rect) {
                hideInspectOverlay();
                return;
            }
            const overlay = document.getElementById('inspect-overlay');
            const badge = document.getElementById('inspect-badge');
            const viewport = document.getElementById('terminal');
            const vpRect = viewport.getBoundingClientRect();
            const state = ctx.studio.state;

            const cellW = vpRect.width / state.cols;
            const cellH = vpRect.height / state.rows;

            overlay.style.display = 'block';
            overlay.style.left = `${rect.col * cellW}px`;
            overlay.style.top = `${rect.row * cellH}px`;
            overlay.style.width = `${rect.columns * cellW}px`;
            overlay.style.height = `${rect.rows * cellH}px`;

            badge.textContent = `${name} (${rect.columns}×${rect.rows})`;
        }

        function refreshComponentTree() {
            ctx.studio.postInput({ get_tree: true });
        }

        function switchDrawerTab(tabId) {
            document.querySelectorAll('.sidebar-tab-btn').forEach(function (b) {
                b.classList.remove('active');
            });
            document.querySelectorAll('.tab-panel').forEach(function (p) {
                p.classList.remove('active');
            });

            const targetBtn = Array.from(document.querySelectorAll('.sidebar-tab-btn')).find(function (b) {
                const onclick = b.getAttribute('onclick') || '';
                return onclick.includes(tabId);
            });
            if (targetBtn) targetBtn.classList.add('active');

            const targetPanel = document.getElementById(tabId);
            if (targetPanel) targetPanel.classList.add('active');

            if (tabId === 'tab-ansi') {
                ctx.extractPaletteFromBuffer();
            } else if (tabId === 'tab-tree') {
                refreshComponentTree();
            }
        }

        function toggleInspectMode() {
            inspectModeActive = !inspectModeActive;
            const btn = document.getElementById('btn-inspect-toggle');
            btn.classList.toggle('active', inspectModeActive);
            document.getElementById('inspect-btn-text').textContent = inspectModeActive ? 'Inspecting...' : 'Inspect';

            const termEl = document.getElementById('terminal');
            termEl.style.cursor = inspectModeActive ? 'crosshair' : 'default';

            if (!inspectModeActive) {
                hideInspectOverlay();
            } else {
                switchDrawerTab('tab-tree');
            }
        }

        function handleInspectClick(e) {
            const viewport = document.getElementById('terminal');
            const rect = viewport.getBoundingClientRect();
            const state = ctx.studio.state;
            const clickX = e.clientX - rect.left;
            const clickY = e.clientY - rect.top;

            const cellW = rect.width / state.cols;
            const cellH = rect.height / state.rows;

            const col = Math.max(1, Math.min(state.cols, Math.floor(clickX / cellW) + 1));
            const row = Math.max(1, Math.min(state.rows, Math.floor(clickY / cellH) + 1));

            ctx.studio.postInput({ inspect: { col: col, row: row } });
        }

        function displaySelectedComponent(comp) {
            if (!comp) {
                document.getElementById('selected-component-summary').innerHTML = '<div style="color: var(--muted);">No component resolved at this position.</div>';
                document.getElementById('props-inspector').textContent = '{}';
                document.getElementById('component-stacktrace-wrap').innerHTML = '<div style="color: var(--muted);">No component selected.</div>';
                document.getElementById('matched-css-inspector').textContent = 'No CSS rules loaded yet.';
                hideInspectOverlay();
                return;
            }

            selectedWidgetId = comp.id;
            highlightWidgetRect(comp.rect, comp.short_name);

            const fileRelative = comp.file ? comp.file.split('/gickers.sh/')[1] || comp.file : 'unknown';
            document.getElementById('selected-component-summary').innerHTML = `
                <div><strong>Class:</strong> <span style="color: var(--blue);">${comp.short_name}</span></div>
                <div><strong>FQCN:</strong> <span style="color: var(--muted); font-size: 11px;">${comp.fqcn}</span></div>
                <div><strong>Source:</strong> <span style="color: var(--cyan);">${fileRelative}:${comp.line}</span></div>
                <div><strong>Bounding Box:</strong> col=${comp.rect ? comp.rect.col : '-'}, row=${comp.rect ? comp.rect.row : '-'}, width=${comp.rect ? comp.rect.columns : '-'}, height=${comp.rect ? comp.rect.rows : '-'}</div>
                <div><strong>Clickable:</strong> ${comp.clickable ? '<span style="color: var(--green);">Yes</span>' : 'No'} | <strong>Hidden:</strong> ${comp.hidden ? 'Yes' : 'No'}</div>
            `;

            document.getElementById('props-inspector').textContent = JSON.stringify(comp.props || {}, null, 2);

            if (comp.hierarchy && comp.hierarchy.length > 0) {
                let stackHtml = '<div style="display: flex; flex-direction: column; gap: 4px;">';
                comp.hierarchy.forEach(function (h, idx) {
                    const indent = '&nbsp;'.repeat(idx * 3);
                    const arrow = idx > 0 ? '└── ' : '';
                    const isCurrent = idx === comp.hierarchy.length - 1;
                    const color = isCurrent ? 'var(--blue)' : 'var(--fg-dim)';
                    const weight = isCurrent ? 'bold' : 'normal';
                    const fileRel = h.file ? (h.file.split('/gickers.sh/')[1] || h.file) : '';
                    stackHtml += `
                        <div style="font-family: monospace; font-size: 11px;">
                            <span style="color: var(--muted);">${indent}${arrow}</span>
                            <strong style="color: ${color}; font-weight: ${weight};">${h.short_name}</strong>
                            <span style="color: var(--muted); font-size: 10px;">(${fileRel}:${h.line})</span>
                        </div>
                    `;
                });
                stackHtml += '</div>';
                document.getElementById('component-stacktrace-wrap').innerHTML = stackHtml;
            } else {
                document.getElementById('component-stacktrace-wrap').innerHTML = '<div style="color: var(--muted); font-size: 11px;">No hierarchy trace available.</div>';
            }

            if (comp.css) {
                let cssText = '';
                if (comp.css.templates && comp.css.templates.length > 0) {
                    cssText += '/* Twig Templates */\n' + comp.css.templates.map(function (t) { return '• ' + t; }).join('\n') + '\n\n';
                }
                if (comp.css.theme_css && comp.css.theme_css.length > 0) {
                    cssText += '/* ==========================================\n   Matched in assets/tui/theme.css\n   ========================================== */\n';
                    comp.css.theme_css.forEach(function (r) {
                        cssText += `${r.selector} {\n    ${r.css.split('\n').map(function (l) { return l.trim(); }).join('\n    ')}\n}\n\n`;
                    });
                }
                if (comp.css.bootstrap_css && comp.css.bootstrap_css.length > 0) {
                    cssText += '/* ==========================================\n   Termstrap Base Framework (bootstrap.css)\n   ========================================== */\n';
                    comp.css.bootstrap_css.forEach(function (r) {
                        cssText += `/* ${r.source} */\n${r.selector} {\n    ${r.css.split('\n').map(function (l) { return l.trim(); }).join('\n    ')}\n}\n\n`;
                    });
                }
                document.getElementById('matched-css-inspector').textContent = cssText || '/* No specific CSS rules matched. */';
            } else {
                document.getElementById('matched-css-inspector').textContent = '/* No CSS rules loaded. */';
            }
        }

        function renderComponentTree(tree) {
            activeComponentTree = tree;
            const container = document.getElementById('component-tree-wrap');
            container.innerHTML = '';

            function buildNode(node, depth) {
                const el = document.createElement('div');
                el.className = 'tree-node' + (selectedWidgetId === node.id ? ' selected' : '');
                el.style.paddingLeft = `${depth * 12 + 6}px`;

                const name = document.createElement('span');
                name.textContent = node.short_name;
                name.style.fontWeight = '600';
                name.style.color = node.clickable ? 'var(--cyan)' : 'var(--fg)';

                const badge = document.createElement('span');
                badge.className = 'tree-node-badge';
                badge.textContent = node.rect ? `${node.rect.columns}×${node.rect.rows}` : 'inline';

                el.appendChild(name);
                el.appendChild(badge);
                el.onclick = function () {
                    selectedWidgetId = node.id;
                    displaySelectedComponent(node);
                    highlightWidgetRect(node.rect, node.short_name);
                    renderComponentTree(activeComponentTree);
                };

                container.appendChild(el);

                if (node.children && node.children.length > 0) {
                    node.children.forEach(function (child) { buildNode(child, depth + 1); });
                }
            }

            buildNode(tree, 0);
        }

        return {
            isInspectModeActive: function () { return inspectModeActive; },
            switchDrawerTab: switchDrawerTab,
            toggleInspectMode: toggleInspectMode,
            handleInspectClick: handleInspectClick,
            renderComponentTree: renderComponentTree,
            refreshComponentTree: refreshComponentTree,
            displaySelectedComponent: displaySelectedComponent,
            hideInspectOverlay: hideInspectOverlay,
        };
    };
})(window);
