// Windows of their own (site and admin). A link or button with data-window="<name>" opens its page in another window:
// in the desktop app (phpxe-desktop) an app window, where the same name brings that window forward instead of a
// second copy; in a browser, a tab of that name. data-window-size="900x700" sizes an app window.
// Saves are announced to the other windows (phpxe.emit 'xepress.saved', from the [data-xp-saved] the editor draws
// after a save): a page showing that thing reloads, an editor of it says it changed (admin.js).
(function () {
    'use strict';
    var app = window.phpxe || null;

    function open(url, name, size) {
        if (!app) {
            window.open(url, name ? 'xp-' + name : '_blank');
            return;
        }
        var wh = String(size || '').split('x').map(Number);
        var options = {width: wh[0] || 1040, height: wh[1] || 780};
        if (name)
            options.label = name;
        app.window.open(url, options).catch(function () {
            if (name)
                app.window.focus({label: name}).catch(function () {});
        });
    }
    window.xpOpenWindow = open;

    document.addEventListener('click', function (event) {
        var link = event.target.closest && event.target.closest('[data-window]');
        if (!link || event.defaultPrevented || event.button > 0 || event.ctrlKey || event.metaKey || event.shiftKey)
            return;
        var url = link.getAttribute('href') || link.getAttribute('data-href');
        if (!url)
            return;
        event.preventDefault();
        open(url, (link.getAttribute('data-window') || '').replace(/[^A-Za-z0-9_-]/g, '-'), link.getAttribute('data-window-size'));
    });

    if (!app)
        return;
    var mark = document.querySelector('[data-xp-saved]');
    if (mark) {
        try {
            var saved = JSON.parse(mark.getAttribute('data-xp-saved'));
            saved.from = app.label;
            app.emit('xepress.saved', saved);
        } catch (e) {}
    }
    app.on('xepress.saved', function (saved) {
        if (!saved || saved.from === app.label || !Array.isArray(saved.urls))
            return;
        if (document.querySelector('[data-xp-item]'))
            return;   // an editor: admin.js answers
        if (saved.urls.indexOf(location.pathname) !== -1)
            location.reload();
    });
})();
