(function (window) {
    'use strict';

    window.addEventListener('DOMContentLoaded', function () {
        const config = window.__DEV_STUDIO_CONFIG__ || {};
        const studio = window.createXtermStudio({
            sessionId: config.sessionId || '',
            sessionPrefix: 'tui_',
            streamUrl: config.streamUrl || '',
            inputUrl: config.inputUrl || '',
        });

        window.switchSection = studio.switchSection;
        window.sendKey = studio.sendKey;
        window.setSize = studio.setSize;
        window.restartSession = studio.restartSession;

        studio.syncStateToUrlAndUI();
        studio.initTerminal();
        studio.connectStream();
    });
})(window);
