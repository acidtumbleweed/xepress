// Magic: The Gathering plugin: the editor's 🃏 button. Select a card's name (or nothing) and press it: type to find
// the card (Scryfall's names as you type), pick it, and it becomes a card link to its page on Scryfall.
(function () {
    'use strict';
    var script = document.currentScript;
    var base = script && script.src.indexOf('/plugin/') > 0 ? script.src.slice(0, script.src.indexOf('/plugin/')) : '';
    var ICON = '<svg viewBox="0 0 24 24"><path d="M7.5 2h9A2.5 2.5 0 0 1 19 4.5v15a2.5 2.5 0 0 1-2.5 2.5h-9A2.5 2.5 0 0 1 5 19.5v-15A2.5 2.5 0 0 1 7.5 2zm0 2a.5.5 0 0 0-.5.5v15c0 .28.22.5.5.5h9a.5.5 0 0 0 .5-.5v-15a.5.5 0 0 0-.5-.5zM12 7l1.6 3.4L17 12l-3.4 1.6L12 17l-1.6-3.4L7 12l3.4-1.6z"/></svg>';

    var escape = function (s) {
        return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    };
    var getJson = function (path) {
        return fetch(base + path, { headers: { Accept: 'application/json' } }).then(function (r) { return r.ok ? r.json() : {}; }).catch(function () { return {}; });
    };

    var open = function (editor) {
        var selected = (editor.s.sel ? String(editor.s.sel.toString()) : '').trim();
        var node = editor.s.current();
        var link = node && (node.nodeType === 1 ? node : node.parentElement);
        link = link && link.closest ? link.closest('a') : null;
        if (link && !editor.editor.contains(link)) link = null;
        if (link) selected = link.textContent.trim();
        editor.s.save();

        var modal = document.createElement('div');
        modal.className = 'modal is-active xp-component-modal';
        modal.innerHTML = '<div class="modal-background" data-close></div><div class="modal-card">'
            + '<header class="modal-card-head"><p class="modal-card-title">🃏 Magic card link</p><button type="button" class="delete" data-close aria-label="Close"></button></header>'
            + '<section class="modal-card-body">'
            + '<div class="field"><label class="label" for="mtg-name">Card name</label><div class="control"><input class="input" id="mtg-name" type="text" autocomplete="off" placeholder="Lightning Bolt"></div>'
            + '<div class="mtg-dialog-list" role="listbox"></div></div>'
            + '<div class="field"><label class="label" for="mtg-text">Text of the link</label><div class="control"><input class="input" id="mtg-text" type="text" placeholder="The card\'s name"></div>'
            + '<p class="help">Leave empty to show the card\'s name.</p></div>'
            + '<div class="mtg-dialog-preview"></div>'
            + '</section><footer class="modal-card-foot buttons"><button type="button" class="button" data-close>Cancel</button><button type="button" class="button is-primary" data-insert disabled>Insert link</button></footer></div>';
        document.body.appendChild(modal);

        var name = modal.querySelector('#mtg-name'), text = modal.querySelector('#mtg-text'), list = modal.querySelector('.mtg-dialog-list');
        var previewBox = modal.querySelector('.mtg-dialog-preview'), insert = modal.querySelector('[data-insert]');
        var chosen = null, active = -1, names = [], asked = 0, timer = null;

        var close = function () { modal.remove(); editor.s.restore(); };
        modal.querySelectorAll('[data-close]').forEach(function (el) { el.addEventListener('click', close); });

        var choose = function (cardName) {
            name.value = cardName;
            list.innerHTML = '';
            names = [];
            insert.disabled = true;
            previewBox.textContent = 'Looking it up…';
            var ask = ++asked;
            getJson('/p/magic-cards/card?name=' + encodeURIComponent(cardName)).then(function (card) {
                if (ask !== asked) return;
                chosen = card.found ? card : null;
                insert.disabled = !chosen;
                previewBox.innerHTML = chosen
                    ? (chosen.images[0] ? '<img src="' + escape(chosen.images[0].src) + '" alt="">' : '')
                        + '<div><strong>' + escape(chosen.name) + '</strong><br><span class="has-text-grey">' + escape(chosen.type) + '<br>' + escape(chosen.set) + (chosen.price ? ' · ' + escape(chosen.price) : '') + '</span></div>'
                    : '<p class="has-text-grey">Scryfall doesn\'t know that card.</p>';
            });
        };
        var draw = function () {
            list.innerHTML = names.map(function (n, i) {
                return '<button type="button" role="option" class="' + (i === active ? 'is-active' : '') + '" data-name="' + escape(n) + '">' + escape(n) + '</button>';
            }).join('');
        };
        list.addEventListener('mousedown', function (e) {
            var b = e.target.closest('button[data-name]');
            if (b) { e.preventDefault(); choose(b.dataset.name); }
        });
        name.addEventListener('input', function () {
            chosen = null;
            insert.disabled = true;
            clearTimeout(timer);
            var q = name.value.trim();
            if (q.length < 2) { names = []; draw(); return; }
            timer = setTimeout(function () {
                var ask = ++asked;
                getJson('/p/magic-cards/autocomplete?q=' + encodeURIComponent(q)).then(function (r) {
                    if (ask !== asked) return;
                    names = (r.names || []).slice(0, 12);
                    active = names.length ? 0 : -1;
                    draw();
                });
            }, 150);
        });
        name.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                if (!names.length) return;
                e.preventDefault();
                active = (active + (e.key === 'ArrowDown' ? 1 : names.length - 1)) % names.length;
                draw();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (names[active]) choose(names[active]);
                else if (chosen) insert.click();
                else if (name.value.trim()) choose(name.value.trim());
            }
        });
        text.addEventListener('keydown', function (e) { if (e.key === 'Enter' && chosen) { e.preventDefault(); insert.click(); } });
        modal.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.stopPropagation(); close(); } });

        insert.addEventListener('click', function () {
            if (!chosen) return;
            var label = text.value.trim() || chosen.name;
            modal.remove();
            editor.s.restore();
            var html = '<a class="mtg-card" href="' + escape(chosen.uri) + '" target="_blank" rel="noopener noreferrer">' + escape(label) + '</a>';
            if (link) {
                link.className = 'mtg-card';
                link.setAttribute('href', chosen.uri);
                link.setAttribute('target', '_blank');
                link.textContent = label;
                editor.synchronizeValues ? editor.synchronizeValues() : editor.e.fire('change');
            } else {
                editor.s.insertHTML(html + (selected ? '' : '&nbsp;'));
            }
        });

        if (selected) { text.value = link ? (link.textContent.trim() === selected ? '' : selected) : ''; choose(selected); }
        setTimeout(function () { name.focus(); name.select(); }, 30);
    };

    window.xepressEditor.addButton({ name: 'mtg-card', icon: ICON, tooltip: 'Magic card link (select a card\'s name first, or type it)', exec: open });
})();
