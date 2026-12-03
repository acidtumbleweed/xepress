// xepress admin: the media library as a file manager (Admin → Media). Plain JavaScript, no build step.
//
// Folders and files load as JSON from MediaController and change without reloading the page. Folders only organise the
// library: a file's address never changes when it's moved, so nothing here can break a link.
//
// Deleting puts things in the recycle bin (state.bin: the same view, read-only, with Restore and Delete forever).
(function () {
    'use strict';

    var root = document.querySelector('[data-explorer]');
    if (!root) return;

    var cfg = JSON.parse(root.dataset.config);
    // What this person's role allows (the server checks again): upload = upload and make folders; all = change
    // anything, folders and the recycle bin; otherwise only the files they uploaded (file.owner === me).
    var can = cfg.can || { upload: true, all: true, me: 0 };
    var may = function (keys) {
        if (can.all) return true;
        if (!can.upload) return false;
        return keys.every(function (key) {
            if (key.charAt(0) === 'd') return false;
            var item = itemByKey(key);
            return !item || (item.file && item.file.owner === can.me);
        });
    };
    var refuse = function () { toast(can.upload ? 'You can only change files you uploaded.' : 'Your role can\'t change the media library.', true); };
    var $ = function (selector) { return root.querySelector(selector); };
    var el = {
        address: $('[data-address]'), tree: $('[data-tree]'), main: $('[data-main]'), items: $('[data-items]'),
        details: $('[data-details]'), status: $('[data-status]'), menu: $('[data-menu]'), toast: $('[data-toast]'),
        search: $('[data-search]'), upload: $('[data-upload-input]'), marquee: $('[data-marquee]'), overlay: $('[data-drop-overlay]')
    };

    var store = {
        get: function (key, fallback) { try { var v = localStorage.getItem('xp-media-' + key); return v === null ? fallback : JSON.parse(v); } catch (e) { return fallback; } },
        set: function (key, value) { try { localStorage.setItem('xp-media-' + key, JSON.stringify(value)); } catch (e) { /* private mode */ } }
    };

    var state = {
        folder: cfg.folder,            // the open folder's id, null = the top of the library (or of the bin)
        bin: !!cfg.listing.bin,        // looking in the recycle bin
        listing: cfg.listing,          // { folders, files, path, tree, topCount, search }
        selected: new Set(),           // keys: 'd12' (folder 12), 'f7' (file 7)
        anchor: null,                  // where a Shift+click range starts
        view: store.get('view', 'grid'),
        sort: store.get('sort', { key: 'name', dir: 1 }),
        expanded: new Set(store.get('expanded', [])),
        details: store.get('details', true),
        clipboard: null,               // { keys: [...] } after Ctrl+X
        drag: null,                    // keys being dragged inside the page
        search: ''
    };

    // region Helpers

    var esc = function (text) {
        return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    };
    var bytes = function (n) {
        if (n < 1024) return n + ' B';
        var units = ['KB', 'MB', 'GB'], i = -1;
        do { n /= 1024; i++; } while (n >= 1024 && i < units.length - 1);
        return (n >= 10 ? Math.round(n) : n.toFixed(1)) + ' ' + units[i];
    };
    var toast = function (text, error) {
        if (!text) return;
        el.toast.textContent = text;
        el.toast.classList.toggle('is-error', !!error);
        el.toast.hidden = false;
        clearTimeout(toast.timer);
        toast.timer = setTimeout(function () { el.toast.hidden = true; }, error ? 6000 : 3500);
    };
    var post = function (url, fields, files) {
        var data = new FormData();
        data.append('_token', cfg.token);
        Object.keys(fields || {}).forEach(function (name) { data.append(name, fields[name] == null ? '' : fields[name]); });
        (files || []).forEach(function (file) { data.append('files[]', file); });
        return fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'format=json', { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json().catch(function () { return { ok: false, error: 'The server didn\'t answer properly (' + response.status + ').' }; }); })
            .then(function (result) {
                if (result.error) toast(result.error, true);
                else if (result.message) toast(result.message);
                return result;
            })
            .catch(function () { toast('The server can\'t be reached: check your connection.', true); return { ok: false }; });
    };
    var folderParam = function (id) { return id == null ? '' : String(id); };
    var keyFolder = function (key) { return key[0] === 'd' ? Number(key.slice(1)) : null; };
    var keyFile = function (key) { return key[0] === 'f' ? Number(key.slice(1)) : null; };
    var when = function (utc) {
        if (!utc) return '';
        var d = new Date(utc.replace(' ', 'T') + 'Z');
        return isNaN(d) ? utc : d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    };
    var pageUrl = function () {
        var q = [];
        if (state.bin) q.push('bin=1');
        if (state.folder != null) q.push('folder=' + state.folder);
        return cfg.urls.base + (q.length ? '?' + q.join('&') : '');
    };

    var treeIndex = function () {
        var byId = {}, children = {};
        state.listing.tree.forEach(function (f) {
            byId[f.id] = f;
            (children[f.parent == null ? 'top' : f.parent] = children[f.parent == null ? 'top' : f.parent] || []).push(f);
        });
        Object.keys(children).forEach(function (k) { children[k].sort(function (a, b) { return a.name.localeCompare(b.name, undefined, { sensitivity: 'base', numeric: true }); }); });
        return { byId: byId, children: children };
    };
    /** True when folder `id` is `ancestor` or inside it. */
    var inside = function (id, ancestor) {
        var byId = treeIndex().byId;
        for (var f = byId[id], n = 0; f && n < 100; f = byId[f.parent], n++) if (f.id === ancestor) return true;
        return false;
    };
    var pathOf = function (folderId) {
        var byId = treeIndex().byId, names = [];
        for (var f = byId[folderId], n = 0; f && n < 100; f = byId[f.parent], n++) names.unshift(f.name);
        return names.length ? names.join(' / ') : 'Library';
    };

    /** The current folder's items in display order: folders first, then files, sorted. */
    var ordered = function () {
        var dir = state.sort.dir, key = state.sort.key;
        var compare = function (a, b, value) {
            var x = value(a), y = value(b);
            var c = typeof x === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { sensitivity: 'base', numeric: true });
            return c * dir || a.name.localeCompare(b.name, undefined, { numeric: true });
        };
        var folders = state.listing.folders.slice().sort(function (a, b) {
            return compare(a, b, key === 'size' ? function (f) { return f.count + f.folders; } : function (f) { return f.name; });
        });
        var files = state.listing.files.slice().sort(function (a, b) {
            return compare(a, b, { name: function (f) { return f.name; }, type: function (f) { return f.type; }, size: function (f) { return f.bytes; }, date: function (f) { return state.bin ? f.deleted : f.created; } }[key]);
        });
        return folders.map(function (f) { return { key: 'd' + f.id, folder: f, name: f.name }; })
            .concat(files.map(function (f) { return { key: 'f' + f.id, file: f, name: f.name }; }));
    };
    var itemByKey = function (key) {
        var id = Number(key.slice(1));
        if (key[0] === 'd') { var f = state.listing.folders.find(function (x) { return x.id === id; }); return f ? { key: key, folder: f, name: f.name } : null; }
        var file = state.listing.files.find(function (x) { return x.id === id; });
        return file ? { key: key, file: file, name: file.name } : null;
    };

    // endregion

    // region Loading and navigating

    var load = function (folder, options) {
        options = options || {};
        var bin = options.bin === undefined ? state.bin : options.bin;
        var url = cfg.urls.base + '?format=json&folder=' + folderParam(folder) + (bin ? '&bin=1' : (state.search ? '&q=' + encodeURIComponent(state.search) : ''));
        return fetch(url, { credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (listing) {
                if (listing.error) { toast(listing.error, true); return; }
                var changedFolder = folder !== state.folder || !!listing.bin !== state.bin;
                state.folder = listing.folder;
                state.bin = !!listing.bin;
                if (state.bin) state.clipboard = null;
                state.listing = listing;
                if (changedFolder || !options.keepSelection) { state.selected.clear(); state.anchor = null; }
                else state.selected.forEach(function (key) { if (!itemByKey(key)) state.selected.delete(key); });
                (options.select || []).forEach(function (key) { state.selected.add(key); });
                listing.path.forEach(function (f) { state.expanded.add(f.id); });
                if (options.push) history.pushState({ folder: state.folder, bin: state.bin }, '', pageUrl());
                render();
            });
    };
    var go = function (folder) {
        if (state.search) { state.search = ''; el.search.value = ''; }
        return load(folder, { push: folder !== state.folder || state.bin, bin: false });
    };
    var goBin = function (folder) {
        if (state.search) { state.search = ''; el.search.value = ''; }
        folder = folder === undefined ? null : folder;
        return load(folder, { push: folder !== state.folder || !state.bin, bin: true });
    };
    var refresh = function (select) { return load(state.folder, { keepSelection: true, select: select }); };
    var up = function () {
        if (state.search) { state.search = ''; el.search.value = ''; return load(state.folder); }
        var path = state.listing.path;
        if (path.length) (state.bin ? goBin : go)(path.length > 1 ? path[path.length - 2].id : null);
    };
    window.addEventListener('popstate', function (event) {
        var params = new URLSearchParams(location.search);
        var folder = event.state && 'folder' in event.state ? event.state.folder : (params.get('folder') || null);
        var bin = event.state && 'bin' in event.state ? event.state.bin : params.get('bin') === '1';
        load(folder === null ? null : Number(folder), { bin: !!bin });
    });
    history.replaceState({ folder: state.folder, bin: state.bin }, '', location.href);

    // endregion

    // region Drawing

    var render = function () {
        renderAddress();
        renderTree();
        renderItems();
        renderDetails();
        renderStatus();
        root.querySelectorAll('[data-view]').forEach(function (b) { b.classList.toggle('is-selected', b.dataset.view === state.view); b.classList.toggle('is-link', b.dataset.view === state.view); });
        $('[data-act=up]').disabled = !state.listing.path.length && !state.search;
        $('[data-act=details]').classList.toggle('is-selected', state.details);
        root.classList.toggle('is-bin', state.bin);
        $('[data-act=new-folder]').disabled = state.bin;
        root.classList.toggle('can-upload', !!can.upload);
        root.classList.toggle('can-all', !!can.all);
        el.search.disabled = state.bin;
        root.classList.toggle('has-details', state.details);
        // Redrawing removes the element that had focus: keep the keyboard in the file manager.
        if (!document.activeElement || document.activeElement === document.body) root.focus({ preventScroll: true });
    };

    var renderAddress = function () {
        if (state.bin) {
            el.address.innerHTML = [{ id: null, name: 'Recycle bin' }].concat(state.listing.path).map(function (p, i) {
                return (i ? '<span class="explorer-sep">›</span>' : '') + '<button type="button" class="explorer-crumb" data-bin-go="' + folderParam(p.id) + '">' + (i ? '' : '🗑 ') + esc(p.name) + '</button>';
            }).join('');
            return;
        }
        if (state.search) {
            el.address.innerHTML = '<span class="explorer-crumb is-search">Search results for “' + esc(state.search) + '” in every folder</span>';
            return;
        }
        var parts = [{ id: null, name: 'Library' }].concat(state.listing.path);
        el.address.innerHTML = parts.map(function (p, i) {
            return (i ? '<span class="explorer-sep">›</span>' : '') + '<button type="button" class="explorer-crumb" data-go="' + folderParam(p.id) + '" data-drop="' + folderParam(p.id) + '">'
                + (i ? '' : '🗂 ') + esc(p.name) + '</button>';
        }).join('');
    };

    var renderTree = function () {
        var index = treeIndex();
        var branch = function (parent, depth) {
            var list = index.children[parent == null ? 'top' : parent] || [];
            return list.map(function (f) {
                var kids = (index.children[f.id] || []).length > 0;
                var open = state.expanded.has(f.id);
                return '<li><div class="tree-row' + (f.id === state.folder && !state.search && !state.bin ? ' is-current' : '') + (state.clipboard && state.clipboard.keys.indexOf('d' + f.id) >= 0 ? ' is-cut' : '') + '" style="--depth:' + depth + '" data-go="' + f.id + '" data-drop="' + f.id + '" title="' + esc(pathOf(f.id)) + '">'
                    + (kids ? '<button type="button" class="tree-toggle" data-toggle="' + f.id + '" aria-label="' + (open ? 'Collapse' : 'Expand') + '">' + (open ? '▾' : '▸') + '</button>' : '<span class="tree-toggle"></span>')
                    + '<span class="tree-icon">' + (open && kids ? '📂' : '📁') + '</span><span class="tree-name">' + esc(f.name) + '</span><span class="tree-count">' + (f.count || '') + '</span></div>'
                    + (kids && open ? '<ul>' + branch(f.id, depth + 1) + '</ul>' : '') + '</li>';
            }).join('');
        };
        el.tree.innerHTML = '<ul><li><div class="tree-row' + (state.folder == null && !state.search && !state.bin ? ' is-current' : '') + '" style="--depth:0" data-go="" data-drop="">'
            + '<span class="tree-toggle"></span><span class="tree-icon">🗂</span><span class="tree-name">Library</span><span class="tree-count">' + (state.listing.topCount || '') + '</span></div>'
            + '<ul>' + branch(null, 1) + '</ul></li></ul>'
            + (!can.all ? '' : '<ul class="tree-bin"><li><div class="tree-row' + (state.bin ? ' is-current' : '') + '" style="--depth:0" data-bin-go="" data-drop-bin title="Deleted files and folders: restore them, or delete them for good">'
            + '<span class="tree-toggle"></span><span class="tree-icon">🗑</span><span class="tree-name">Recycle bin</span><span class="tree-count">' + (state.listing.binCount || '') + '</span></div></li></ul>');
    };

    var thumb = function (item, big) {
        if (item.folder) return '<span class="x-icon x-folder">📁</span>';
        if (item.file.isImage) return '<img src="' + esc(big ? (item.file.medium || item.file.url) : (item.file.thumb || item.file.url)) + '" alt="" loading="lazy" draggable="false">';
        return '<span class="x-icon x-file"><span>' + esc(item.file.type || 'FILE') + '</span></span>';
    };
    var cut = function (key) { return state.clipboard && state.clipboard.keys.indexOf(key) >= 0; };

    var renderItems = function () {
        var items = ordered();
        el.main.classList.toggle('is-list', state.view === 'list');
        if (!items.length) {
            el.items.innerHTML = '<div class="explorer-empty">' + (state.bin ? (state.folder == null ? 'The recycle bin is empty.<br><span class="help">Files and folders you delete wait here until you restore them or delete them for good.</span>' : 'Nothing else from this folder is in the bin.') : state.search ? 'No files match “' + esc(state.search) + '”.' : 'This folder is empty.<br><span class="help">Drop files here to upload them, or drag files and folders in from elsewhere.</span>') + '</div>';
            return;
        }
        var classes = function (item) { return 'x-item' + (state.selected.has(item.key) ? ' is-selected' : '') + (cut(item.key) ? ' is-cut' : '') + (item.folder ? ' is-folder' : ''); };
        var attrs = function (item) {
            return ' data-key="' + item.key + '" draggable="' + (state.bin ? 'false' : 'true') + '" tabindex="-1"' + (item.folder ? ' data-drop="' + item.folder.id + '"' : '') + ' title="' + esc(item.name) + '"';
        };
        if (state.view === 'list') {
            var arrow = function (key) { return state.sort.key === key ? (state.sort.dir > 0 ? ' ▲' : ' ▼') : ''; };
            el.items.innerHTML = '<table class="x-table"><thead><tr>'
                + '<th><button type="button" data-sort="name">Name' + arrow('name') + '</button></th>'
                + (state.search ? '<th>Folder</th>' : '')
                + '<th><button type="button" data-sort="type">Type' + arrow('type') + '</button></th>'
                + '<th class="x-num"><button type="button" data-sort="size">Size' + arrow('size') + '</button></th>'
                + '<th><button type="button" data-sort="date">' + (state.bin ? 'Deleted' : 'Added') + arrow('date') + '</button></th></tr></thead><tbody>'
                + items.map(function (item) {
                    var f = item.file;
                    return '<tr class="' + classes(item) + '"' + attrs(item) + '>'
                        + '<td class="x-name"><span class="x-mini">' + thumb(item) + '</span><span class="x-label">' + esc(item.name) + '</span></td>'
                        + (state.search ? '<td class="x-dim">' + esc(f ? pathOf(f.folder) : '') + '</td>' : '')
                        + '<td class="x-dim">' + (item.folder ? 'Folder' : esc(f.type) + (f.isImage ? ' image' : ' file')) + '</td>'
                        + '<td class="x-num x-dim">' + (item.folder ? (function (n) { return n + (n === 1 ? ' item' : ' items'); })(item.folder.count + item.folder.folders) : esc(f.size)) + '</td>'
                        + '<td class="x-dim">' + (state.bin ? esc(when((item.folder || f).deleted)) : item.folder ? '' : esc(f.date)) + '</td></tr>';
                }).join('') + '</tbody></table>';
        } else {
            el.items.innerHTML = '<div class="x-grid">' + items.map(function (item) {
                return '<div class="' + classes(item) + '"' + attrs(item) + '><div class="x-thumb">' + thumb(item) + '</div><div class="x-label">' + esc(item.name) + '</div>'
                    + (state.search && item.file ? '<div class="x-where">' + esc(pathOf(item.file.folder)) + '</div>' : '') + '</div>';
            }).join('') + '</div>';
        }
    };

    // Optimise: re-save images smaller (as JPEG, WebP or PNG, at a quality, no wider than…). cfg.optimise = { formats }
    var optimisable = function (f) { return f.isImage && /^image\/(jpeg|png|webp|gif)$/.test(f.mime); };
    var optimiseForm = function (f) {
        var o = cfg.optimise || { formats: [] }, saved = store.get('optimise') || {};
        var option = function (value, label, chosen) { return '<option value="' + value + '"' + (String(chosen) === String(value) ? ' selected' : '') + '>' + label + '</option>'; };
        var formats = [['keep', f ? 'Same format (' + esc(f.type) + ')' : 'Same format'], ['jpeg', 'JPEG: photos'], ['webp', 'WebP: smallest, every modern browser'], ['png', 'PNG: sharp graphics, transparency']]
            .filter(function (pair) { return pair[0] === 'keep' || o.formats.indexOf(pair[0]) >= 0; });
        var quality = saved.quality || 82;
        return '<details class="x-optimise mt-3"' + (saved.open ? ' open' : '') + '><summary>Optimise ' + (f ? 'this image' : 'the selected images') + '…</summary>'
            + '<div class="field mt-2"><label class="label is-small" for="opt-format">Save as</label><div class="select is-small is-fullwidth"><select id="opt-format" data-opt="format">'
            + formats.map(function (pair) { return option(pair[0], pair[1], saved.format || 'keep'); }).join('') + '</select></div></div>'
            + '<div class="field"><label class="label is-small" for="opt-quality">Quality <span class="x-dim" data-opt-q>' + quality + '</span></label>'
            + '<input id="opt-quality" class="x-range" type="range" min="40" max="95" step="1" value="' + quality + '" data-opt="quality"><p class="help mt-0">For JPEG and WebP: 75–85 looks the same as the original for photos.</p></div>'
            + '<div class="field"><label class="label is-small" for="opt-max">No wider than</label><div class="select is-small is-fullwidth"><select id="opt-max" data-opt="max">'
            + [[0, 'As it is' + (f && f.width ? ' (' + f.width + ' px)' : '')], [3840, '3840 px (4K screens)'], [2560, '2560 px'], [1920, '1920 px (full HD)'], [1600, '1600 px'], [1280, '1280 px'], [800, '800 px']]
                .map(function (pair) { return option(pair[0], pair[1], saved.max || 0); }).join('') + '</select></div></div>'
            + '<p class="help">It replaces the file (a different format gets a new address; links in articles and pages follow). It also drops the photo\'s hidden details (camera, place).</p>'
            + '<button type="button" class="button is-small is-primary mt-2" data-do="optimise">Optimise</button></details>';
    };
    var optimise = function (keys) {
        var form = el.details.querySelector('.x-optimise');
        if (!form) return;
        var values = {};
        form.querySelectorAll('[data-opt]').forEach(function (input) { values[input.dataset.opt] = input.value; });
        store.set('optimise', { format: values.format, quality: Number(values.quality), max: Number(values.max), open: true });
        var ids = keys.map(itemByKey).filter(function (it) { return it && it.file && optimisable(it.file); }).map(function (it) { return it.file.id; });
        var button = form.querySelector('[data-do="optimise"]');
        button.classList.add('is-loading');
        post(cfg.urls.optimise, { ids: ids.join(','), format: values.format, quality: values.quality, max: values.max })
            .then(function () { button.classList.remove('is-loading'); refresh(keys); });
    };

    var renderDetails = function () {
        if (!state.details) { el.details.innerHTML = ''; return; }
        if (state.bin) { el.details.innerHTML = binDetails(); return; }
        var keys = Array.from(state.selected);
        var html;
        if (keys.length === 0) {
            var files = state.listing.files, total = files.reduce(function (n, f) { return n + f.bytes; }, 0);
            html = '<div class="x-detail-icon">' + (state.search ? '⌕' : (state.folder == null ? '🗂' : '📂')) + '</div>'
                + '<p class="x-detail-name">' + esc(state.search ? 'Search results' : (state.listing.path.length ? state.listing.path[state.listing.path.length - 1].name : 'Library')) + '</p>'
                + '<p class="x-dim">' + state.listing.folders.length + ' folders · ' + files.length + ' files · ' + bytes(total) + '</p>'
                + '<p class="help mt-4">Select a file to see it here, change its description or copy its link.</p>';
        } else if (keys.length === 1 && itemByKey(keys[0])) {
            var item = itemByKey(keys[0]);
            if (item.folder) {
                html = '<div class="x-detail-icon">📁</div><p class="x-detail-name">' + esc(item.name) + '</p>'
                    + '<p class="x-dim">' + item.folder.count + ' files · ' + item.folder.folders + ' folders</p>'
                    + '<div class="buttons mt-3"><button type="button" class="button is-small is-primary" data-do="open">Open</button>'
                    + (may([keys[0]]) ? '<button type="button" class="button is-small" data-do="rename">Rename</button>'
                    + '<button type="button" class="button is-small is-danger is-outlined" data-do="delete">Delete</button>' : '') + '</div>'
                    + (optimisable(f) && may([keys[0]]) ? optimiseForm(f) : '');
            } else {
                var f = item.file;
                html = '<div class="x-detail-preview">' + (f.isImage ? '<img src="' + esc(f.medium || f.url) + '" alt="">' : '<span class="x-icon x-file"><span>' + esc(f.type) + '</span></span>') + '</div>'
                    + '<p class="x-detail-name">' + esc(f.name) + '</p>'
                    + '<p class="x-dim">' + esc(f.type) + (f.isImage ? ' image' : ' file') + ' · ' + esc(f.size) + (f.dimensions ? ' · ' + esc(f.dimensions) : '') + '</p>'
                    + '<p class="x-dim">Added ' + esc(f.date) + (state.search ? ' · in ' + esc(pathOf(f.folder)) : '') + '</p>'
                    + '<label class="label is-small mt-3">Address</label><div class="field has-addons"><div class="control is-expanded"><input class="input is-small" readonly value="' + esc(new URL(f.url, location.href).href) + '"></div>'
                    + '<div class="control"><button type="button" class="button is-small" data-do="copy">Copy</button></div></div>'
                    + (f.isImage && may([keys[0]]) ? '<label class="label is-small">Description</label><textarea class="textarea is-small" rows="2" data-alt placeholder="What the image shows, for people who can\'t see it">' + esc(f.alt) + '</textarea>'
                        + '<button type="button" class="button is-small mt-2" data-do="alt">Save description</button>' : '')
                    + '<div class="buttons mt-3"><a class="button is-small" href="' + esc(f.url) + '" target="_blank" rel="noopener">Open ↗</a>'
                    + '<a class="button is-small" href="' + esc(f.url) + '" download="' + esc(f.name) + '">Download</a>'
                    + (may([keys[0]]) ? '<button type="button" class="button is-small" data-do="rename">Rename</button>'
                    + '<button type="button" class="button is-small is-danger is-outlined" data-do="delete">Delete</button>' : '') + '</div>'
                    + (optimisable(f) && may([keys[0]]) ? optimiseForm(f) : '');
            }
        } else {
            var size = keys.reduce(function (n, key) { var it = itemByKey(key); return n + (it && it.file ? it.file.bytes : 0); }, 0);
            html = '<div class="x-detail-icon">🗃</div><p class="x-detail-name">' + keys.length + ' items selected</p><p class="x-dim">' + bytes(size) + ' in files</p>'
                + (may(keys) ? '<div class="buttons mt-3"><button type="button" class="button is-small" data-do="cut">Cut (to move)</button>'
                + '<button type="button" class="button is-small is-danger is-outlined" data-do="delete">Delete</button></div>'
                + '<p class="help">Or drag them onto a folder.</p>' : '')
                + (may(keys) && keys.some(function (key) { var it = itemByKey(key); return it && it.file && optimisable(it.file); }) ? optimiseForm(null) : '');
        }
        el.details.innerHTML = html;
    };

    var binButtons = '<div class="buttons mt-3"><button type="button" class="button is-small is-primary" data-do="restore">Restore</button>'
        + '<button type="button" class="button is-small is-danger is-outlined" data-do="purge">Delete forever</button></div>';
    var binDetails = function () {
        var keys = Array.from(state.selected);
        if (keys.length === 0) {
            var l = state.listing;
            return '<div class="x-detail-icon">🗑</div><p class="x-detail-name">' + esc(state.folder == null ? 'Recycle bin' : l.path[l.path.length - 1].name) + '</p>'
                + (state.folder == null
                    ? '<p class="x-dim">' + (l.binFiles === 1 ? '1 file' : (l.binFiles || 0) + ' files') + ' · ' + esc(l.binSize || '0 B') + '</p>'
                        + '<p class="help mt-3">Deleted files still work where they\'re used until they\'re deleted for good. Restore puts things back where they were.</p>'
                        + (l.binCount ? '<button type="button" class="button is-small is-danger is-outlined mt-3" data-do="empty">Empty the recycle bin</button>' : '')
                    : '<p class="help mt-3">What was in this folder when it was deleted. Restoring something from inside puts it back where it was if that folder is in the library, else at the top.</p>');
        }
        if (keys.length === 1 && itemByKey(keys[0])) {
            var item = itemByKey(keys[0]);
            if (item.folder)
                return '<div class="x-detail-icon">📁</div><p class="x-detail-name">' + esc(item.name) + '</p>'
                    + '<p class="x-dim">' + item.folder.count + ' files · ' + item.folder.folders + ' folders</p>'
                    + '<p class="x-dim">Deleted ' + esc(when(item.folder.deleted)) + '</p>'
                    + '<div class="buttons mt-3"><button type="button" class="button is-small" data-do="open">Open</button></div>' + binButtons;
            var f = item.file;
            return '<div class="x-detail-preview">' + (f.isImage ? '<img src="' + esc(f.medium || f.url) + '" alt="">' : '<span class="x-icon x-file"><span>' + esc(f.type) + '</span></span>') + '</div>'
                + '<p class="x-detail-name">' + esc(f.name) + '</p>'
                + '<p class="x-dim">' + esc(f.type) + (f.isImage ? ' image' : ' file') + ' · ' + esc(f.size) + (f.dimensions ? ' · ' + esc(f.dimensions) : '') + '</p>'
                + '<p class="x-dim">Deleted ' + esc(when(f.deleted)) + (f.folder != null && state.folder == null ? ' from “' + esc(pathOf(f.folder)) + '”' : '') + '</p>'
                + '<div class="buttons mt-3"><a class="button is-small" href="' + esc(f.url) + '" target="_blank" rel="noopener">Open ↗</a></div>' + binButtons;
        }
        return '<div class="x-detail-icon">🗃</div><p class="x-detail-name">' + keys.length + ' items selected</p>' + binButtons;
    };

    var renderStatus = function () {
        var items = ordered().length, chosen = state.selected.size;
        var text = items + (items === 1 ? ' item' : ' items');
        if (chosen) {
            var size = Array.from(state.selected).reduce(function (n, key) { var it = itemByKey(key); return n + (it && it.file ? it.file.bytes : 0); }, 0);
            text += ' · ' + chosen + ' selected' + (size ? ' (' + bytes(size) + ')' : '');
        }
        if (state.bin) text += ' in the recycle bin';
        if (state.clipboard) text += ' · ' + state.clipboard.keys.length + ' cut: open a folder and press Ctrl+V to move ' + (state.clipboard.keys.length === 1 ? 'it' : 'them') + ' there';
        el.status.textContent = text;
    };

    // endregion

    // region Selecting

    var select = function (keys, keepOthers) {
        if (!keepOthers) state.selected.clear();
        keys.forEach(function (k) { state.selected.add(k); });
        syncSelection();
    };
    var syncSelection = function () {
        el.items.querySelectorAll('[data-key]').forEach(function (node) { node.classList.toggle('is-selected', state.selected.has(node.dataset.key)); });
        renderDetails();
        renderStatus();
    };

    el.items.addEventListener('click', function (event) {
        if (marqueeJustEnded) { marqueeJustEnded = false; return; }
        var node = event.target.closest('[data-key]');
        var sortButton = event.target.closest('[data-sort]');
        if (sortButton) {
            var key = sortButton.dataset.sort;
            state.sort = { key: key, dir: state.sort.key === key ? -state.sort.dir : 1 };
            store.set('sort', state.sort);
            renderItems();
            return;
        }
        if (!node) { if (!event.ctrlKey && !event.metaKey) select([]); return; }
        var key = node.dataset.key;
        if (event.shiftKey && state.anchor) {
            var keys = ordered().map(function (i) { return i.key; });
            var a = keys.indexOf(state.anchor), b = keys.indexOf(key);
            if (a < 0) a = b;
            select(keys.slice(Math.min(a, b), Math.max(a, b) + 1), event.ctrlKey || event.metaKey);
        } else if (event.ctrlKey || event.metaKey) {
            state.selected.has(key) ? state.selected.delete(key) : state.selected.add(key);
            state.anchor = key;
            syncSelection();
        } else {
            state.anchor = key;
            select([key]);
        }
        node.focus({ preventScroll: true });
    });
    el.items.addEventListener('dblclick', function (event) {
        var node = event.target.closest('[data-key]');
        if (node) open(node.dataset.key);
    });

    // Drag a box on empty space to select what it touches.
    var marqueeJustEnded = false;
    el.main.addEventListener('mousedown', function (event) {
        if (event.button !== 0 || event.target.closest('[data-key], button, input, a, th')) return;
        var box = el.main.getBoundingClientRect();
        var start = { x: event.clientX - box.left + el.main.scrollLeft, y: event.clientY - box.top + el.main.scrollTop };
        var before = event.ctrlKey || event.metaKey ? new Set(state.selected) : new Set();
        var moved = false;
        var move = function (e) {
            var now = { x: e.clientX - box.left + el.main.scrollLeft, y: e.clientY - box.top + el.main.scrollTop };
            if (!moved && Math.abs(now.x - start.x) + Math.abs(now.y - start.y) < 5) return;
            moved = true;
            var r = { left: Math.min(start.x, now.x), top: Math.min(start.y, now.y), right: Math.max(start.x, now.x), bottom: Math.max(start.y, now.y) };
            Object.assign(el.marquee.style, { left: r.left + 'px', top: r.top + 'px', width: (r.right - r.left) + 'px', height: (r.bottom - r.top) + 'px' });
            el.marquee.hidden = false;
            state.selected = new Set(before);
            el.items.querySelectorAll('[data-key]').forEach(function (node) {
                var b = node.getBoundingClientRect();
                var n = { left: b.left - box.left + el.main.scrollLeft, top: b.top - box.top + el.main.scrollTop };
                n.right = n.left + b.width; n.bottom = n.top + b.height;
                if (n.left < r.right && n.right > r.left && n.top < r.bottom && n.bottom > r.top) state.selected.add(node.dataset.key);
            });
            syncSelection();
        };
        var stop = function () {
            document.removeEventListener('mousemove', move);
            document.removeEventListener('mouseup', stop);
            el.marquee.hidden = true;
            if (moved) { marqueeJustEnded = true; setTimeout(function () { marqueeJustEnded = false; }, 0); }
        };
        document.addEventListener('mousemove', move);
        document.addEventListener('mouseup', stop);
        event.preventDefault();
        root.focus({ preventScroll: true });
    });

    // endregion

    // region Doing things

    var open = function (key) {
        var item = itemByKey(key);
        if (!item) return;
        if (item.folder) (state.bin ? goBin : go)(item.folder.id);
        else window.open(item.file.url, '_blank', 'noopener');
    };

    var foldersAndFiles = function (keys) {
        return { folders: keys.map(keyFolder).filter(function (x) { return x !== null; }), ids: keys.map(keyFile).filter(function (x) { return x !== null; }) };
    };

    /** Moves keys into folder `target` (null = the top). Folders can't go into themselves. */
    var moveTo = function (keys, target) {
        if (!may(keys)) { refuse(); return Promise.resolve(); }
        var parts = foldersAndFiles(keys);
        if (target !== null && parts.folders.some(function (id) { return inside(target, id); })) { toast('A folder can\'t go inside itself.', true); return Promise.resolve(); }
        // Already there (dragged onto the folder they're in): nothing to do. Cut items come from elsewhere, so they move.
        if (target === state.folder && !state.search && keys.every(function (k) { return itemByKey(k); })) return Promise.resolve();
        return post(cfg.urls.move, { ids: parts.ids.join(','), folders: parts.folders.join(','), folder: folderParam(target), from: folderParam(state.folder) })
            .then(function () { state.clipboard = null; return refresh(); });
    };

    /** In the library: to the recycle bin (no question: it can be undone). In the bin: for good. */
    var remove = function (keys) {
        if (!keys.length) return;
        if (state.bin) { purge(keys); return; }
        if (!may(keys)) { refuse(); return; }
        var parts = foldersAndFiles(keys);
        post(cfg.urls.delete, { ids: parts.ids.join(','), folders: parts.folders.join(','), from: folderParam(state.folder) }).then(function () { refresh(); });
    };
    var restore = function (keys) {
        if (!keys.length) return;
        var parts = foldersAndFiles(keys);
        post(cfg.urls.restore, { ids: parts.ids.join(','), folders: parts.folders.join(',') }).then(function () { refresh(); });
    };
    var purge = function (keys) {
        if (!keys.length) return;
        var parts = foldersAndFiles(keys);
        var what = [];
        if (parts.ids.length) what.push(parts.ids.length === 1 ? 'this file' : parts.ids.length + ' files');
        if (parts.folders.length) what.push(parts.folders.length === 1 ? 'this folder and everything in it' : parts.folders.length + ' folders and everything in them');
        if (!confirm('Delete ' + what.join(' and ') + ' for good?\n\nThe files are removed from the server: articles and pages that use them will show a broken image or link. This can\'t be undone.')) return;
        post(cfg.urls.purge, { ids: parts.ids.join(','), folders: parts.folders.join(',') }).then(function () { refresh(); });
    };
    var emptyBin = function () {
        var l = state.listing;
        if (!l.binCount) return;
        if (!confirm('Empty the recycle bin?\n\n' + (l.binFiles === 1 ? '1 file' : l.binFiles + ' files') + ' (' + l.binSize + ') and every deleted folder will be removed for good. Articles and pages that use them will show a broken image or link. This can\'t be undone.')) return;
        post(cfg.urls.purge, { all: '1' }).then(function () { goBin(null); });
    };

    var rename = function (key) {
        var node = el.items.querySelector('[data-key="' + key + '"] .x-label');
        var item = itemByKey(key);
        if (!node || !item) return;
        if (!may([key])) { refuse(); return; }
        var input = document.createElement('input');
        input.className = 'input is-small x-rename';
        input.value = item.name;
        node.replaceWith(input);
        input.focus();
        var dot = item.file ? item.name.lastIndexOf('.') : -1;
        input.setSelectionRange(0, dot > 0 ? dot : item.name.length);
        var done = false;
        var finish = function (save) {
            if (done) return;
            done = true;
            var name = input.value.trim();
            if (!save || !name || name === item.name) { renderItems(); return; }
            var request = item.folder ? post(cfg.urls.folders + '/' + item.folder.id, { name: name }) : post(cfg.urls.file + item.file.id, { name: name });
            request.then(function () { refresh(); });
        };
        input.addEventListener('keydown', function (event) {
            event.stopPropagation();
            if (event.key === 'Enter') { event.preventDefault(); finish(true); }
            if (event.key === 'Escape') { event.preventDefault(); finish(false); }
        });
        input.addEventListener('blur', function () { finish(true); });
        input.addEventListener('click', function (event) { event.stopPropagation(); });
        input.addEventListener('mousedown', function (event) { event.stopPropagation(); });
    };

    var newFolder = function () {
        if (state.search || state.bin) return;
        if (!can.upload) { refuse(); return; }
        var names = state.listing.folders.map(function (f) { return f.name.toLowerCase(); });
        var name = 'New folder';
        for (var n = 2; names.indexOf(name.toLowerCase()) >= 0; n++) name = 'New folder (' + n + ')';
        post(cfg.urls.folders, { name: name, parent: folderParam(state.folder) }).then(function (result) {
            if (!result.ok) return;
            refresh(['d' + result.id]).then(function () { rename('d' + result.id); });
        });
    };

    var upload = function (files, target) {
        files = Array.prototype.slice.call(files || []);
        if (!files.length) return;
        if (!can.upload) { refuse(); return; }
        if (state.bin && target === undefined) { toast('Open a folder in the library to upload into it.', true); return; }
        var big = files.filter(function (f) { return f.size > cfg.maxBytes; });
        if (big.length) toast(big.map(function (f) { return f.name; }).join(', ') + ' ' + (big.length === 1 ? 'is' : 'are') + ' larger than ' + cfg.maxSize + ' and can\'t be uploaded.', true);
        files = files.filter(function (f) { return f.size <= cfg.maxBytes; });
        if (!files.length) return;
        toast('Uploading ' + (files.length === 1 ? files[0].name : files.length + ' files') + '…');
        var into = target === undefined ? state.folder : target;
        post(cfg.urls.upload, { folder: folderParam(into) }, files).then(function (result) {
            var keys = (result.files || []).map(function (f) { return 'f' + f.id; });
            if (keys.length && !result.error) toast('Uploaded ' + (keys.length === 1 ? '“' + result.files[0].name + '”' : keys.length + ' files') + (into === state.folder ? '.' : ' into “' + pathOf(into) + '”.'));
            refresh(into === state.folder ? keys : []);
        });
    };

    var copyLink = function (key) {
        var item = itemByKey(key);
        if (!item || !item.file) return;
        var url = new URL(item.file.url, location.href).href;
        (navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject()).then(function () { toast('Link copied: ' + url); }, function () { prompt('Copy this link:', url); });
    };

    var cutKeys = function (keys) {
        if (!keys.length || state.bin) return;
        if (!may(keys)) { refuse(); return; }
        state.clipboard = { keys: keys.slice() };
        renderItems(); renderTree(); renderStatus();
        toast('Cut ' + (keys.length === 1 ? '1 item' : keys.length + ' items') + ': open a folder and press Ctrl+V (or right-click → Paste).');
    };
    var paste = function (target) {
        if (!state.clipboard || (state.bin && target === undefined)) return;
        moveTo(state.clipboard.keys, target === undefined ? state.folder : target);
    };

    // Buttons in the toolbar and the details pane
    root.addEventListener('click', function (event) {
        var button = event.target.closest('[data-act], [data-view], [data-do], [data-go], [data-bin-go], [data-toggle]');
        if (!button || event.target.closest('[data-menu]')) return;
        if (button.dataset.binGo !== undefined) { goBin(button.dataset.binGo === '' ? null : Number(button.dataset.binGo)); return; }
        if (button.dataset.toggle) {
            event.stopPropagation();
            var id = Number(button.dataset.toggle);
            state.expanded.has(id) ? state.expanded.delete(id) : state.expanded.add(id);
            store.set('expanded', Array.from(state.expanded));
            renderTree();
            return;
        }
        if (button.dataset.go !== undefined && !button.closest('[data-items]')) { go(button.dataset.go === '' ? null : Number(button.dataset.go)); return; }
        if (button.dataset.view) { state.view = button.dataset.view; store.set('view', state.view); render(); return; }
        var keys = Array.from(state.selected);
        switch (button.dataset.act || button.dataset.do) {
            case 'back': history.back(); break;
            case 'forward': history.forward(); break;
            case 'up': up(); break;
            case 'new-folder': newFolder(); break;
            case 'details': state.details = !state.details; store.set('details', state.details); render(); break;
            case 'open': if (keys.length === 1) open(keys[0]); break;
            case 'rename': if (keys.length === 1 && !state.bin) rename(keys[0]); break;
            case 'delete': remove(keys); break;
            case 'restore': restore(keys); break;
            case 'purge': purge(keys); break;
            case 'empty': emptyBin(); break;
            case 'cut': cutKeys(keys); break;
            case 'copy': if (keys.length === 1) copyLink(keys[0]); break;
            case 'optimise': optimise(keys); break;
            case 'alt':
                var item = itemByKey(keys[0]);
                post(cfg.urls.file + item.file.id, { alt: el.details.querySelector('[data-alt]').value }).then(function () { refresh(); });
                break;
        }
    });
    el.upload.addEventListener('change', function () { upload(el.upload.files); el.upload.value = ''; });
    el.details.addEventListener('input', function (event) {
        if (event.target.dataset.opt === 'quality') el.details.querySelector('[data-opt-q]').textContent = event.target.value;
    });

    var searchTimer = null;
    el.search.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { state.search = el.search.value.trim(); load(state.folder); }, 250);
    });
    el.search.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') { el.search.value = ''; state.search = ''; load(state.folder); }
    });

    // endregion

    // region Drag and drop: moving inside the library, and uploading from the computer

    var dropTarget = function (event) {
        var bin = event.target.closest('[data-drop-bin]');
        if (bin) return { node: bin, bin: true };
        if (state.bin) return null;
        var node = event.target.closest('[data-drop]');
        if (!node && event.target.closest('[data-drop-up]')) {
            var path = state.listing.path;
            return path.length ? { node: event.target.closest('[data-drop-up]'), folder: path.length > 1 ? path[path.length - 2].id : null } : null;
        }
        return node ? { node: node, folder: node.dataset.drop === '' ? null : Number(node.dataset.drop) } : null;
    };
    var hasFiles = function (event) { return Array.prototype.indexOf.call(event.dataTransfer.types || [], 'Files') >= 0; };
    var clearDrop = function () { root.querySelectorAll('.is-drop-target').forEach(function (n) { n.classList.remove('is-drop-target'); }); el.overlay.hidden = true; };

    root.addEventListener('dragstart', function (event) {
        var node = event.target.closest && event.target.closest('[data-key]');
        if (!node || state.bin) return;
        if (!state.selected.has(node.dataset.key)) { state.anchor = node.dataset.key; select([node.dataset.key]); }
        state.drag = Array.from(state.selected);
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', state.drag.join(','));
        root.classList.add('is-dragging');
    });
    root.addEventListener('dragend', function () { state.drag = null; root.classList.remove('is-dragging'); clearDrop(); });

    root.addEventListener('dragover', function (event) {
        var external = !state.drag && hasFiles(event);
        if (!state.drag && !external) return;
        var target = dropTarget(event);
        clearDrop();
        if (state.drag) {
            if (!target) return;
            var keys = state.drag;
            if (target.bin) { event.preventDefault(); event.dataTransfer.dropEffect = 'move'; target.node.classList.add('is-drop-target'); return; }
            var bad = target.folder !== null && keys.some(function (k) { var id = keyFolder(k); return id !== null && inside(target.folder, id); });
            if (bad) { event.dataTransfer.dropEffect = 'none'; return; }
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            target.node.classList.add('is-drop-target');
        } else {
            if (state.bin || (target && target.bin)) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = 'copy';
            if (target && !target.node.closest('[data-address]')) target.node.classList.add('is-drop-target');
            else if (event.target.closest('[data-main]')) el.overlay.hidden = false;
        }
    });
    root.addEventListener('dragleave', function (event) {
        if (!root.contains(event.relatedTarget)) clearDrop();
    });
    root.addEventListener('drop', function (event) {
        var target = dropTarget(event);
        var dragged = state.drag;
        clearDrop();
        if (dragged) {
            event.preventDefault();
            state.drag = null;
            if (target && target.bin) remove(dragged);
            else if (target) moveTo(dragged, target.folder);
            return;
        }
        if (hasFiles(event) && !state.bin && !(target && target.bin)) {
            event.preventDefault();
            upload(event.dataTransfer.files, target ? target.folder : state.folder);
        }
    });
    // Files dropped anywhere else on the page shouldn't open in the browser.
    window.addEventListener('dragover', function (event) { if (hasFiles(event)) event.preventDefault(); });
    window.addEventListener('drop', function (event) { if (hasFiles(event) && !root.contains(event.target)) event.preventDefault(); });

    // endregion

    // region Right-click menu

    var closeMenu = function () { el.menu.hidden = true; };
    var showMenu = function (x, y, entries) {
        el.menu.innerHTML = entries.map(function (e) {
            return e === '-' ? '<hr>' : '<button type="button" role="menuitem" data-menu-do="' + e[0] + '"' + (e[3] ? ' disabled' : '') + '><span>' + esc(e[1]) + '</span><kbd>' + esc(e[2] || '') + '</kbd></button>';
        }).join('');
        el.menu.hidden = false;
        var box = el.menu.getBoundingClientRect();
        el.menu.style.left = Math.min(x, window.innerWidth - box.width - 8) + 'px';
        el.menu.style.top = Math.min(y, window.innerHeight - box.height - 8) + 'px';
        var first = el.menu.querySelector('button:not([disabled])');
        if (first) first.focus();
    };
    var menuTarget = null;
    root.addEventListener('contextmenu', function (event) {
        if (event.target.closest('input, textarea, [data-details], [data-menu]')) return;
        var node = event.target.closest('[data-key]');
        var treeNode = event.target.closest('.tree-row, .explorer-crumb');
        event.preventDefault();
        if (state.bin) {
            if (node) {
                if (!state.selected.has(node.dataset.key)) { state.anchor = node.dataset.key; select([node.dataset.key]); }
                var picked = Array.from(state.selected), single = picked.length === 1 ? itemByKey(picked[0]) : null;
                menuTarget = { keys: picked };
                showMenu(event.clientX, event.clientY, [
                    ['open', single && single.folder ? 'Open' : 'Open in a new tab', 'Enter', !single],
                    '-',
                    ['restore', 'Restore', ''],
                    ['purge', 'Delete forever', 'Del']
                ]);
            } else {
                menuTarget = { keys: [] };
                showMenu(event.clientX, event.clientY, [
                    ['select-all', 'Select all', 'Ctrl+A'],
                    ['empty', 'Empty the recycle bin', '', !state.listing.binCount],
                    '-',
                    ['view-grid', 'View: large icons', ''],
                    ['view-list', 'View: details', ''],
                    ['refresh', 'Refresh', '']
                ]);
            }
            return;
        }
        if (treeNode && treeNode.hasAttribute('data-drop-bin')) {
            menuTarget = { keys: [] };
            showMenu(event.clientX, event.clientY, [['bin', 'Open', ''], ['empty', 'Empty the recycle bin', '', !state.listing.binCount]]);
            return;
        }
        if (node) {
            if (!state.selected.has(node.dataset.key)) { state.anchor = node.dataset.key; select([node.dataset.key]); }
            var keys = Array.from(state.selected), one = keys.length === 1 ? itemByKey(keys[0]) : null;
            menuTarget = { keys: keys, folder: one && one.folder ? one.folder.id : undefined };
            showMenu(event.clientX, event.clientY, [
                ['open', one && one.folder ? 'Open' : 'Open in a new tab', 'Enter', !one],
                ['rename', 'Rename', 'F2', !one || !may(keys)],
                '-',
                ['cut', 'Cut', 'Ctrl+X', !may(keys)],
                ['paste-into', 'Paste into this folder', 'Ctrl+V', !(one && one.folder && state.clipboard)],
                '-',
                ['copy', 'Copy link', '', !(one && one.file)],
                ['download', 'Download', '', !(one && one.file)],
                '-',
                ['delete', 'Move to the recycle bin', 'Del', !may(keys)]
            ]);
        } else if (treeNode) {
            var folder = treeNode.dataset.drop === '' ? null : Number(treeNode.dataset.drop);
            menuTarget = { keys: folder === null ? [] : ['d' + folder], folder: folder, tree: true };
            showMenu(event.clientX, event.clientY, [
                ['go', 'Open', ''],
                ['paste-into', 'Paste into this folder', 'Ctrl+V', !state.clipboard],
                ['new-in', 'New folder inside', '', !can.upload]
            ]);
        } else {
            menuTarget = { keys: [], folder: state.folder };
            showMenu(event.clientX, event.clientY, [
                ['new-folder', 'New folder', 'Ctrl+Shift+N', !!state.search || !can.upload],
                ['upload', 'Upload files…', '', !can.upload],
                ['paste', 'Paste', 'Ctrl+V', !state.clipboard || !!state.search],
                '-',
                ['select-all', 'Select all', 'Ctrl+A'],
                ['view-grid', 'View: large icons', ''],
                ['view-list', 'View: details', ''],
                ['refresh', 'Refresh', '']
            ]);
        }
    });
    el.menu.addEventListener('click', function (event) {
        var button = event.target.closest('[data-menu-do]');
        if (!button || button.disabled) return;
        closeMenu();
        var t = menuTarget || { keys: [] };
        switch (button.dataset.menuDo) {
            case 'open': open(t.keys[0]); break;
            case 'go': go(t.folder); break;
            case 'rename': rename(t.keys[0]); break;
            case 'cut': cutKeys(t.keys); break;
            case 'paste-into': paste(t.folder); break;
            case 'paste': paste(); break;
            case 'copy': copyLink(t.keys[0]); break;
            case 'download':
                var item = itemByKey(t.keys[0]);
                var a = document.createElement('a'); a.href = item.file.url; a.download = item.file.name; document.body.appendChild(a); a.click(); a.remove();
                break;
            case 'delete': remove(t.keys); break;
            case 'restore': restore(t.keys); break;
            case 'purge': purge(t.keys); break;
            case 'empty': emptyBin(); break;
            case 'bin': goBin(null); break;
            case 'new-folder': newFolder(); break;
            case 'new-in': go(t.folder).then(newFolder); break;
            case 'upload': el.upload.click(); break;
            case 'select-all': select(ordered().map(function (i) { return i.key; })); break;
            case 'view-grid': state.view = 'grid'; store.set('view', 'grid'); render(); break;
            case 'view-list': state.view = 'list'; store.set('view', 'list'); render(); break;
            case 'refresh': refresh(); break;
        }
    });
    document.addEventListener('mousedown', function (event) { if (!el.menu.hidden && !el.menu.contains(event.target)) closeMenu(); });
    window.addEventListener('blur', closeMenu);
    el.main.addEventListener('scroll', closeMenu);

    // endregion

    // region Keyboard

    // Keys count while focus is in the file manager, or on nothing in particular (a redraw can take focus away).
    document.addEventListener('keydown', function (event) {
        if (!(root.contains(event.target) || event.target === document.body)) return;
        if (event.target.closest('input, textarea, select')) return;
        var ctrl = event.ctrlKey || event.metaKey, keys = Array.from(state.selected), k = event.key;
        if (!el.menu.hidden) {
            if (k === 'Escape') { closeMenu(); event.preventDefault(); }
            if (k === 'ArrowDown' || k === 'ArrowUp') {
                var buttons = Array.prototype.slice.call(el.menu.querySelectorAll('button:not([disabled])'));
                var i = buttons.indexOf(document.activeElement);
                buttons[(i + (k === 'ArrowDown' ? 1 : -1) + buttons.length) % buttons.length].focus();
                event.preventDefault();
            }
            return;
        }
        if (ctrl && k.toLowerCase() === 'a') { select(ordered().map(function (i) { return i.key; })); event.preventDefault(); }
        else if (ctrl && event.shiftKey && k.toLowerCase() === 'n') { newFolder(); event.preventDefault(); }
        else if (ctrl && k.toLowerCase() === 'x') { cutKeys(keys); event.preventDefault(); }
        else if (ctrl && k.toLowerCase() === 'v') { paste(); event.preventDefault(); }
        else if (k === 'Delete') { remove(keys); event.preventDefault(); }
        else if (k === 'F2') { if (keys.length === 1 && !state.bin) rename(keys[0]); event.preventDefault(); }
        else if (k === 'Enter') { if (keys.length === 1) open(keys[0]); event.preventDefault(); }
        else if (k === 'Backspace' || (event.altKey && k === 'ArrowUp')) { up(); event.preventDefault(); }
        else if (event.altKey && k === 'ArrowLeft') { history.back(); event.preventDefault(); }
        else if (event.altKey && k === 'ArrowRight') { history.forward(); event.preventDefault(); }
        else if (k === 'Escape') { if (state.clipboard) { state.clipboard = null; render(); } else select([]); }
        else if (['ArrowRight', 'ArrowLeft', 'ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(k) >= 0) {
            var order = ordered().map(function (i) { return i.key; });
            if (!order.length) return;
            var step = 1;
            if (state.view === 'grid' && (k === 'ArrowDown' || k === 'ArrowUp')) {
                var tiles = el.items.querySelectorAll('[data-key]');
                var top = tiles[0].getBoundingClientRect().top, perRow = 0;
                for (var t = 0; t < tiles.length && Math.abs(tiles[t].getBoundingClientRect().top - top) < 4; t++) perRow++;
                step = Math.max(1, perRow);
            }
            var current = order.indexOf(state.anchor);
            var next = k === 'Home' ? 0 : k === 'End' ? order.length - 1
                : current < 0 ? 0 : Math.max(0, Math.min(order.length - 1, current + ((k === 'ArrowRight' || k === 'ArrowDown') ? step : -step)));
            if (event.shiftKey) {
                var start = order.indexOf(state.selected.size ? Array.from(state.selected)[0] : order[next]);
                state.anchor = order[next];
                select(order.slice(Math.min(start, next), Math.max(start, next) + 1));
            } else { state.anchor = order[next]; select([order[next]]); }
            var node = el.items.querySelector('[data-key="' + order[next] + '"]');
            if (node) { node.focus({ preventScroll: true }); node.scrollIntoView({ block: 'nearest' }); }
            event.preventDefault();
        }
    });
    el.main.addEventListener('mousedown', function () { root.focus({ preventScroll: true }); }, true);

    // endregion

    render();
    root.focus({ preventScroll: true });
})();
