// xepress admin. No build step: plain JavaScript plus the vendored Jodit editor on the editor page.
(function () {
    'use strict';

    var escape = function (text) {
        return String(text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    };

    // region File inputs: show the chosen file's name

    document.querySelectorAll('[data-file-field]').forEach(function (field) {
        var input = field.querySelector('[data-file-input]');
        var name = field.querySelector('[data-file-name]');
        input.addEventListener('change', function () { name.textContent = input.files.length ? input.files[0].name : 'No file chosen'; });
    });

    // endregion

    // region Confirmations

    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.confirm && !confirm(form.dataset.confirm)) { event.preventDefault(); return; }
            var busy = form.querySelector('[data-busy]');
            if (busy) { busy.classList.add('is-loading'); }
        });
    });

    // endregion

    // region Password hints (installer and settings): say what's needed while typing, so nothing is a surprise

    document.querySelectorAll('[data-password-form]').forEach(function (form) {
        var password = form.querySelector('[data-password]');
        var confirmation = form.querySelector('[data-password-confirm]');
        if (!password) return;

        var hint = function (input, text, ok) {
            var help = input.closest('.field').querySelector('.help');
            if (!help) return;
            help.dataset.original = help.dataset.original || help.textContent;
            help.textContent = text || help.dataset.original;
            help.classList.toggle('is-success', ok === true);
            help.classList.toggle('is-danger', ok === false);
            input.classList.toggle('is-success', ok === true);
            input.classList.toggle('is-danger', ok === false);
        };

        var update = function () {
            var length = password.value.length;
            if (length === 0) hint(password, '', null);
            else if (length < 10) hint(password, (10 - length) + ' more character' + (length === 9 ? '' : 's') + ' needed (at least 10).', false);
            else hint(password, 'Long enough.', true);

            if (!confirmation || confirmation.value === '') { if (confirmation) hint(confirmation, '', null); return; }
            if (confirmation.value === password.value) hint(confirmation, 'Passwords match.', true);
            else hint(confirmation, 'Doesn\'t match yet.', false);
        };
        password.addEventListener('input', update);
        if (confirmation) confirmation.addEventListener('input', update);

        form.addEventListener('submit', function () {
            var button = form.querySelector('button[type=submit]');
            if (button) button.classList.add('is-loading');
        });
    });

    // Errors from the server: bring them into view.
    var errors = document.querySelector('.notification.is-danger');
    if (errors) errors.scrollIntoView({ block: 'center' });

    // endregion

    // region Media picker (editor): browse, upload and choose files from the library

    var picker = document.getElementById('media-picker');
    var editorForm = document.getElementById('editor');
    // Any page with a media library declares where it is: data-library, data-upload and data-token on one element.
    var pickerHost = document.querySelector('[data-library][data-upload]');
    var token = pickerHost ? pickerHost.dataset.token : '';

    var upload = function (files, folder) {
        var data = new FormData();
        data.append('_token', token);
        if (folder) data.append('folder', folder);
        Array.prototype.forEach.call(files, function (file) { data.append('files[]', file); });
        return fetch(pickerHost.dataset.upload, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); });
    };

    var pickerFolder = '';   // the folder the picker shows (remembered while the page is open)
    var openPicker = function (imagesOnly, choose) {
        var grid = picker.querySelector('[data-picker-grid]');
        var status = picker.querySelector('[data-picker-status]');
        var crumbs = picker.querySelector('[data-picker-crumbs]');

        var load = function (folder) {
            pickerFolder = folder;
            grid.innerHTML = '<p class="has-text-grey">Loading…</p>';
            var url = pickerHost.dataset.library + (imagesOnly && pickerHost.dataset.library.indexOf('type=images') < 0 ? '&type=images' : '') + '&folder=' + encodeURIComponent(folder);
            fetch(url, { credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (crumbs) {
                        crumbs.innerHTML = '<a href="#" data-folder="">Library</a>' + (data.path || []).map(function (f) {
                            return ' <span>/</span> <a href="#" data-folder="' + f.id + '">' + escape(f.name) + '</a>';
                        }).join('');
                    }
                    grid.innerHTML = '';
                    (data.folders || []).forEach(function (folderItem) {
                        var tile = document.createElement('button');
                        tile.type = 'button';
                        tile.className = 'picker-item picker-folder';
                        tile.innerHTML = '<span class="file-thumb"><span>📁</span></span><span class="picker-name">' + escape(folderItem.name) + '</span>';
                        tile.addEventListener('click', function () { load(String(folderItem.id)); });
                        grid.appendChild(tile);
                    });
                    data.files.forEach(function (item) {
                        var button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'picker-item';
                        button.title = item.name;
                        button.innerHTML = (item.isImage
                            ? '<img src="' + escape(item.url) + '" alt="" loading="lazy">'
                            : '<span class="file-thumb"><span>' + escape(item.type) + '</span></span>')
                            + '<span class="picker-name">' + escape(item.name) + '</span>';
                        button.addEventListener('click', function () { close(); choose(item); });
                        grid.appendChild(button);
                    });
                    if (!data.files.length && !(data.folders || []).length) {
                        grid.innerHTML = '<p class="has-text-grey">Nothing here yet. Upload ' + (imagesOnly ? 'an image' : 'a file') + ' to get started.</p>';
                    }
                });
        };
        if (crumbs) crumbs.onclick = function (event) {
            var link = event.target.closest('[data-folder]');
            if (!link) return;
            event.preventDefault();
            load(link.dataset.folder);
        };

        var close = function () {
            picker.classList.remove('is-active');
            picker.setAttribute('aria-hidden', 'true');
        };
        picker.querySelectorAll('[data-picker-close]').forEach(function (el) { el.onclick = close; });

        var input = picker.querySelector('[data-picker-upload]');
        input.accept = imagesOnly ? 'image/*' : '';
        input.onchange = function () {
            if (!input.files.length) return;
            status.textContent = 'Uploading…';
            upload(input.files, pickerFolder).then(function (result) {
                status.textContent = result.error || 'Uploaded.';
                input.value = '';
                load(pickerFolder);
            });
        };

        status.textContent = '';
        picker.classList.add('is-active');
        picker.setAttribute('aria-hidden', 'false');
        load(pickerFolder);
    };

    // Other admin scripts (appearance.js) use the same picker.
    window.xepress = { openPicker: function (imagesOnly, choose) { if (picker && pickerHost) openPicker(imagesOnly, choose); }, escape: escape };

    // endregion

    // region Editor settings panel: hide it for more writing room (remembered in this browser)

    var panelToggle = document.querySelector('[data-panel-toggle]');
    var columns = document.querySelector('[data-editor-columns]');
    var togglePanel = null;
    if (columns) {
        var setPanel = function (hidden) {
            columns.classList.toggle('is-panel-hidden', hidden);
            if (panelToggle) {
                panelToggle.textContent = hidden ? 'Show settings' : 'Hide settings';
                panelToggle.setAttribute('aria-expanded', hidden ? 'false' : 'true');
            }
            try { localStorage.setItem('xepress.editor.panelHidden', hidden ? '1' : '0'); } catch (e) { /* private mode */ }
        };
        togglePanel = function () { setPanel(!columns.classList.contains('is-panel-hidden')); };
        var startHidden = false;
        try { startHidden = localStorage.getItem('xepress.editor.panelHidden') === '1'; } catch (e) { /* private mode */ }
        // Errors are shown in the panel's fields too, so keep it open when the server sent some back.
        if (startHidden && !document.querySelector('.notification.is-danger')) setPanel(true);
        if (panelToggle) panelToggle.addEventListener('click', togglePanel);
    }

    // endregion

    // region Editor

    // Plugins' editor scripts (loaded with defer, so after this file) add toolbar buttons here before the editor starts:
    //   window.xepressEditor.addButton({ name: 'mtg-card', icon: '<svg…>' or text: 'Card', tooltip: '…', exec: function (editor) { … } })
    // and window.xepressEditor.onReady(function (editor) { … }) runs once it exists. editor is the Jodit instance.
    var pluginButtons = [], readyCallbacks = [];
    window.xepressEditor = {
        addButton: function (button) { pluginButtons.push(button); },
        onReady: function (callback) { if (window.xepressEditor.editor) callback(window.xepressEditor.editor); else readyCallbacks.push(callback); },
        editor: null
    };

    var startEditor = function () {
    var textarea = document.querySelector('textarea[data-editor]');
    if (textarea && window.Jodit) {
        var dirty = false;

        var insertItem = function (editor, item) {
            if (item.isImage) {
                var size = item.width ? ' width="' + Math.min(item.width, 800) + '"' : '';
                editor.s.insertHTML('<img src="' + escape(item.url) + '" alt="' + escape(item.alt || '') + '"' + size + '>');
            } else {
                editor.s.insertHTML('<a href="' + escape(item.url) + '" download>' + escape(item.name) + '</a>&nbsp;');
            }
        };

        // The panel's submit buttons (Publish / Save draft, or Update / Unpublish) are repeated at the end of the toolbar,
        // so saving works in fullscreen and with the panel hidden. Ctrl+S saves without changing the article's status.
        var actionButtons = Array.prototype.slice.call(editorForm.querySelectorAll('[data-editor-action]'));
        var submitWith = function (button) {
            if (typeof editorForm.requestSubmit === 'function') editorForm.requestSubmit(button);
            else button.click();
        };
        // As icons at the end of the toolbar: publish/update green, unpublish red, save draft plain. Their names are in
        // the tooltips.
        var ICONS = {
            publish: '<svg viewBox="0 0 24 24"><path d="M12 3 5 10h4v6h6v-6h4zM5 19h14v2H5z"/></svg>',
            save: '<svg viewBox="0 0 24 24"><path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z"/></svg>',
            draft: '<svg viewBox="0 0 24 24"><path d="M17 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V7zm-5 16a3 3 0 1 1 0-6 3 3 0 0 1 0 6zm3-10H5V5h10z"/></svg>',
            unpublish: '<svg viewBox="0 0 24 24"><path d="M12 21l7-7h-4V8H9v6H5zM5 3h14v2H5z"/></svg>'
        };
        Object.keys(ICONS).forEach(function (name) { window.Jodit.modules.Icon.set('xp-' + name, ICONS[name]); });
        var saveButtons = actionButtons.map(function (button) {
            var action = button.dataset.editorAction;
            return {
                name: 'xp-' + action,
                icon: 'xp-' + action,
                tooltip: button.textContent.trim() + (action === 'save' || action === 'draft' ? ' (Ctrl+S)' : ''),
                exec: function () { submitWith(button); }
            };
        });

        // Plugin components (Content\Embeds): a placeholder in the text, swapped for the component on the site.
        var componentsData = document.getElementById('xp-components');
        var components = componentsData ? JSON.parse(componentsData.textContent || '[]') : [];
        window.Jodit.modules.Icon.set('xp-component', '<svg viewBox="0 0 24 24"><path d="M20.5 11H19V7a2 2 0 0 0-2-2h-4V3.5a2.5 2.5 0 0 0-5 0V5H4a2 2 0 0 0-2 2v3.8h1.5a2.7 2.7 0 0 1 0 5.4H2V20a2 2 0 0 0 2 2h3.8v-1.5a2.7 2.7 0 0 1 5.4 0V22H17a2 2 0 0 0 2-2v-4h1.5a2.5 2.5 0 0 0 0-5z"/></svg>');
        var componentButton = function () {
            return components.length ? [{ name: 'xp-component', icon: 'xp-component', tooltip: 'Insert a component from a plugin (a clock, a card…)', exec: function (ed) { openComponent(ed, null); } }] : [];
        };
        var pluginToolbar = function () {
            return pluginButtons.map(function (button) {
                if (button.icon && button.icon.indexOf('<svg') === 0) { window.Jodit.modules.Icon.set('xp-plugin-' + button.name, button.icon); button = Object.assign({}, button, { icon: 'xp-plugin-' + button.name }); }
                return button;
            });
        };
        var componentLabel = function (component, values) {
            var text = (values.label || values.title || values.zone || values.name || '').toString();
            return '<span class="xp-embed-icon">' + escape(component.icon) + '</span><strong>' + escape(component.label) + '</strong>'
                + (text ? ' <span class="xp-embed-summary">' + escape(text) + '</span>' : '') + '<span class="xp-embed-hint">double-click to change</span>';
        };
        var openComponent = function (ed, figure) {
            var current = figure ? components.find(function (c) { return c.key === figure.dataset.embed; }) : null;
            var values = {};
            try { values = figure ? JSON.parse(figure.dataset.config || '{}') : {}; } catch (e) { values = {}; }
            var modal = document.createElement('div');
            modal.className = 'modal is-active xp-component-modal';
            modal.innerHTML = '<div class="modal-background" data-close></div><div class="modal-card"><header class="modal-card-head"><p class="modal-card-title"></p><button type="button" class="delete" data-close aria-label="Close"></button></header>'
                + '<section class="modal-card-body"></section><footer class="modal-card-foot buttons"></footer></div>';
            document.body.appendChild(modal);
            var title = modal.querySelector('.modal-card-title'), body = modal.querySelector('.modal-card-body'), foot = modal.querySelector('.modal-card-foot');
            var close = function () { modal.remove(); };
            modal.querySelectorAll('[data-close]').forEach(function (el) { el.addEventListener('click', close); });
            modal.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });

            var showList = function () {
                title.textContent = 'Insert a component';
                body.innerHTML = '<div class="xp-component-list">' + components.map(function (c, i) {
                    return '<button type="button" class="box xp-component-choice" data-i="' + i + '"><span class="xp-component-icon">' + escape(c.icon) + '</span><span><strong>' + escape(c.label)
                        + '</strong><br><span class="help mt-0">' + escape(c.description || '') + ' · ' + escape(c.plugin) + '</span></span></button>';
                }).join('') + '</div>';
                foot.innerHTML = '';
                body.querySelectorAll('[data-i]').forEach(function (b) { b.addEventListener('click', function () { showForm(components[Number(b.dataset.i)], {}); }); });
            };
            var showForm = function (component, values) {
                title.textContent = component.icon + ' ' + component.label;
                body.innerHTML = component.fields.map(function (f) {
                    var v = values[f.key] !== undefined ? values[f.key] : f['default'];
                    var name = 'xpf-' + f.key, help = f.help ? '<p class="help">' + escape(f.help) + '</p>' : '', control;
                    if (f.type === 'toggle') return '<div class="field"><label class="checkbox"><input type="checkbox" data-key="' + f.key + '"' + (v ? ' checked' : '') + '> ' + escape(f.label) + '</label>' + help + '</div>';
                    if (f.type === 'select' || f.type === 'font') control = '<div class="select is-fullwidth"><select data-key="' + f.key + '">' + f.options.map(function (o) { return '<option value="' + escape(o.value) + '"' + (String(o.value) === String(v) ? ' selected' : '') + '>' + escape(o.label) + '</option>'; }).join('') + '</select></div>';
                    else if (f.type === 'textarea' || f.type === 'html' || f.type === 'links') control = '<textarea class="textarea" rows="3" data-key="' + f.key + '">' + escape(v || '') + '</textarea>';
                    else if (f.type === 'number') control = '<input class="input" type="number" data-key="' + f.key + '" value="' + escape(v) + '" min="' + f.min + '" max="' + f.max + '" step="' + f.step + '">';
                    else if (f.type === 'color') control = '<input type="color" data-key="' + f.key + '" value="' + escape(v || '#000000') + '">';
                    else if (f.type === 'image') control = '<input type="hidden" data-key="' + f.key + '" value="' + escape(v || '') + '"><button type="button" class="button is-small" data-pick="' + f.key + '">' + (v ? 'Change image' : 'Choose image') + '</button>';
                    else control = '<input class="input" type="text" data-key="' + f.key + '" value="' + escape(v || '') + '" placeholder="' + escape(f.placeholder || '') + '">';
                    return '<div class="field"><label class="label" for="' + name + '">' + escape(f.label) + '</label><div class="control">' + control + '</div>' + help + '</div>';
                }).join('') || '<p class="has-text-grey">This component has nothing to set.</p>';
                body.querySelectorAll('[data-pick]').forEach(function (b) {
                    b.addEventListener('click', function () {
                        window.xepress.openPicker(true, function (item) { body.querySelector('[data-key="' + b.dataset.pick + '"]').value = item.id; b.textContent = 'Change image'; });
                    });
                });
                foot.innerHTML = (figure ? '<button type="button" class="button is-danger is-outlined" data-remove>Remove</button>' : '<button type="button" class="button" data-back>← Back</button>')
                    + '<button type="button" class="button is-primary" data-insert>' + (figure ? 'Save' : 'Insert') + '</button>';
                var back = foot.querySelector('[data-back]');
                if (back) back.addEventListener('click', showList);
                var remove = foot.querySelector('[data-remove]');
                if (remove) remove.addEventListener('click', function () { figure.remove(); ed.synchronizeValues(); close(); });
                foot.querySelector('[data-insert]').addEventListener('click', function () {
                    var chosen = {};
                    body.querySelectorAll('[data-key]').forEach(function (input) {
                        chosen[input.dataset.key] = input.type === 'checkbox' ? input.checked : (input.type === 'number' ? Number(input.value) : input.value);
                    });
                    var html = componentLabel(component, chosen);
                    if (figure) {
                        figure.dataset.config = JSON.stringify(chosen);
                        figure.innerHTML = html;
                        ed.synchronizeValues();
                    } else {
                        ed.s.insertHTML('<figure class="xp-embed" contenteditable="false" data-embed="' + escape(component.key) + '" data-config="' + escape(JSON.stringify(chosen)) + '">' + html + '</figure><p><br></p>');
                    }
                    close();
                });
                var first = body.querySelector('input, select, textarea');
                if (first) first.focus();
            };
            current ? showForm(current, values) : (components.length === 1 ? showForm(components[0], {}) : showList());
        };

        var editor = window.Jodit.make(textarea, {
            height: 620,
            minHeight: 360,
            placeholder: 'Start writing…',
            toolbarSticky: true,
            toolbarAdaptive: false,   // every tool visible; the toolbar wraps onto more rows when narrow
            showCharsCounter: true,
            showWordsCounter: true,
            showXPathInStatusbar: false,
            askBeforePasteHTML: false,
            askBeforePasteFromWord: false,
            defaultActionOnPaste: 'insert_as_html',
            buttons: [
                'undo', 'redo', '|',
                'paragraph', 'font', 'fontsize', 'brush', '|',
                'bold', 'italic', 'underline', 'strikethrough', 'superscript', 'subscript', 'eraser', '|',
                'ul', 'ol', 'outdent', 'indent', 'align', 'lineHeight', '|',
                'link', 'image',
                { name: 'media', text: 'Media', tooltip: 'Insert images or files from the media library',
                  exec: function (editor) { openPicker(false, function (item) { insertItem(editor, item); }); } },
                'video', 'table', 'hr', 'symbols', '|',
                'find', 'source', 'fullsize', 'preview'
            ].concat(componentButton(), pluginToolbar())
             .concat(saveButtons.length ? ['|'].concat(saveButtons) : []),
            table: {
                // Cells marked by dragging across them: clearly highlighted, in the admin's colours.
                selectionCellStyle: 'background-color: color-mix(in srgb, var(--bulma-link) 22%, transparent) !important; outline: 2px solid var(--bulma-link) !important; outline-offset: -2px;'
            },
            uploader: {
                url: editorForm.dataset.upload,
                format: 'json',
                insertImageAsBase64URI: false,
                filesVariableName: function (i) { return 'files[' + i + ']'; },
                prepareData: function (data) { data.append('_token', token); return data; },
                isSuccess: function (response) { return response.files && response.files.length > 0; },
                getMessage: function (response) { return response.error || ''; },
                // Jodit's own dialogs read { file, isImage, name } items; our handler keeps the full library items.
                process: function (response) {
                    var files = response.files || [];
                    return {
                        files: files.map(function (f) { return f.url; }),
                        isImages: files.map(function (f) { return f.isImage; }),
                        fileNames: files.map(function (f) { return f.name; }),
                        items: files.map(function (f) { return { file: f.url, isImage: f.isImage, name: f.name }; }),
                        library: files,
                        path: '', baseurl: '', error: files.length ? 0 : 1, msg: response.error || ''
                    };
                },
                // Pasted or dropped files: insert each one where the cursor is.
                defaultHandlerSuccess: function (data) {
                    var target = this.j || this.jodit || editor;
                    (data.library || []).forEach(function (item) { insertItem(target, item); });
                },
                defaultHandlerError: function (error) {
                    alert(error && error.message ? error.message : 'The upload failed.');
                }
            }
        });

        // Formatting several table cells. Drag across cells to mark them, then use the toolbar: Jodit only handles colours
        // and alignment for marked cells itself; everything else would land wherever the caret last was (often the top
        // of the article). Run those commands once inside each marked cell instead.
        var perCell = /^(bold|italic|underline|strikethrough|subscript|superscript|removeformat|fontsize|fontname|formatblock|applylineheight|insertunorderedlist|insertorderedlist)$/;
        var inCells = false;
        editor.events.on('beforeCommand', function (command, showUI, value) {
            if (inCells) return;
            var table = editor.getInstance('Table', editor.o);
            // Only cells still in the article (marks can outlive their table, e.g. after undo).
            var cells = table.getAllSelectedCells().filter(function (cell) { return editor.editor.contains(cell); });
            if (!cells.length) return;
            // Text selected by hand wins (as long as it isn't just the caret): format that, as usual. Clicking a single
            // cell marks it too, so a real selection inside it must still work on the selected words only.
            if (!editor.s.isCollapsed()) return;
            // One marked cell with the caret inside it: ordinary typing in a cell, so leave the command alone.
            if (cells.length === 1 && editor.s.range && cells[0].contains(editor.s.range.startContainer)) return;
            if (/^justify/.test(command)) return false;   // Jodit aligns the marked cells after the command
            if (!perCell.test(command)) return;
            inCells = true;
            try {
                cells.forEach(function (cell) {
                    editor.s.select(cell, true);
                    editor.execCommand(command, showUI, value);
                });
            } finally {
                inCells = false;
            }
            if (editor.s.sel) editor.s.sel.removeAllRanges();
            cells.forEach(function (cell) { if (cell.isConnected) table.addSelection(cell); });
            editor.synchronizeValues();
            return false;
        });

        document.addEventListener('keydown', function (event) {
            if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 's') {
                // Save keeps the status as it is: "Update" for a published article, "Save draft" for a draft.
                var keep = editorForm.querySelector('[data-editor-action="save"], [data-editor-action="draft"]');
                if (!keep) return;
                event.preventDefault();
                submitWith(keep);
            }
        });
        // Placeholders of components: not editable as text; double-click to change.
        var lockEmbeds = function () { editor.editor.querySelectorAll('figure.xp-embed').forEach(function (f) { f.setAttribute('contenteditable', 'false'); }); };
        lockEmbeds();
        editor.events.on('afterSetMode change', lockEmbeds);
        editor.editor.addEventListener('dblclick', function (event) {
            var figure = event.target.closest && event.target.closest('figure.xp-embed');
            if (figure) { event.preventDefault(); openComponent(editor, figure); }
        });
        window.xepressEditor.editor = editor;
        readyCallbacks.forEach(function (callback) { try { callback(editor); } catch (e) { console.error(e); } });

        editor.events.on('change', function () { dirty = true; });
        editorForm.addEventListener('input', function () { dirty = true; });
        editorForm.addEventListener('submit', function () {
            textarea.value = editor.value;   // the latest edits, even straight after typing
            dirty = false;
        });
        window.addEventListener('beforeunload', function (event) {
            if (dirty) { event.preventDefault(); event.returnValue = ''; }
        });

        // Cover image
        var coverInput = editorForm.querySelector('[data-cover-input]');
        var coverPreview = editorForm.querySelector('[data-cover-preview]');
        if (coverInput) editorForm.querySelector('[data-cover-choose]').addEventListener('click', function () {
            openPicker(true, function (item) {
                coverInput.value = item.id;
                coverPreview.innerHTML = '<img src="' + escape(item.url) + '" alt="">';
                dirty = true;
            });
        });
        if (coverInput) editorForm.querySelector('[data-cover-remove]').addEventListener('click', function () {
            coverInput.value = '';
            coverPreview.innerHTML = '';
            dirty = true;
        });
    }
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startEditor); else startEditor();

    // endregion

    // region Page editor: options that belong to one kind of page

    document.querySelectorAll('[data-kind-choice]').forEach(function (choice) {
        var show = function () {
            var kind = (document.querySelector('[data-kind-choice]:checked') || {}).value;
            document.querySelectorAll('[data-for-kind]').forEach(function (el) { el.hidden = el.dataset.forKind !== kind; });
        };
        choice.addEventListener('change', show);
        show();
    });

    // endregion

    // region Media page: drag and drop, copy links

    var dropzone = document.querySelector('[data-dropzone]');
    if (dropzone) {
        var fileInput = dropzone.querySelector('[data-dropzone-input]');
        fileInput.addEventListener('change', function () { if (fileInput.files.length) dropzone.submit(); });
        ['dragenter', 'dragover'].forEach(function (name) {
            dropzone.addEventListener(name, function (event) { event.preventDefault(); dropzone.classList.add('is-dragging'); });
        });
        ['dragleave', 'drop'].forEach(function (name) {
            dropzone.addEventListener(name, function () { dropzone.classList.remove('is-dragging'); });
        });
        dropzone.addEventListener('drop', function (event) {
            event.preventDefault();
            if (!event.dataTransfer.files.length) return;
            fileInput.files = event.dataTransfer.files;
            dropzone.submit();
        });
    }

    // Selecting files to move, and dragging files onto a folder (the tree, the breadcrumb or a folder tile).
    var moveBar = document.querySelector('[data-move-bar]');
    if (moveBar) {
        var selected = function () { return Array.prototype.map.call(document.querySelectorAll('[data-select]:checked'), function (box) { return box.value; }); };
        var refresh = function () {
            var ids = selected();
            moveBar.hidden = ids.length === 0;
            moveBar.querySelector('[data-move-ids]').value = ids.join(',');
            moveBar.querySelector('[data-move-count]').textContent = ids.length + ' selected';
            document.querySelectorAll('.media-card').forEach(function (card) { card.classList.toggle('is-selected', card.querySelector('[data-select]').checked); });
        };
        document.querySelectorAll('[data-select]').forEach(function (box) { box.addEventListener('change', refresh); });
        moveBar.querySelector('[data-move-clear]').addEventListener('click', function () {
            document.querySelectorAll('[data-select]:checked').forEach(function (box) { box.checked = false; });
            refresh();
        });

        var dragging = null;
        document.querySelectorAll('[data-media-id]').forEach(function (card) {
            card.addEventListener('dragstart', function (event) {
                // Dragging a selected file takes the whole selection along.
                var ids = card.querySelector('[data-select]').checked ? selected() : [card.dataset.mediaId];
                dragging = ids;
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', ids.join(','));
                document.body.classList.add('is-dragging-files');
            });
            card.addEventListener('dragend', function () { dragging = null; document.body.classList.remove('is-dragging-files'); });
        });
        document.querySelectorAll('[data-drop-folder]').forEach(function (target) {
            target.addEventListener('dragover', function (event) { if (dragging) { event.preventDefault(); target.classList.add('is-drop-target'); } });
            target.addEventListener('dragleave', function () { target.classList.remove('is-drop-target'); });
            target.addEventListener('drop', function (event) {
                if (!dragging) return;
                event.preventDefault();
                var data = new FormData();
                data.append('_token', moveBar.querySelector('[name=_token]').value);
                data.append('ids', dragging.join(','));
                data.append('folder', target.dataset.dropFolder);
                fetch(moveBar.action + '?format=json', { method: 'POST', body: data, credentials: 'same-origin' })
                    .then(function (response) { return response.json(); })
                    .then(function () { window.location.reload(); });
            });
        });
    }

    document.querySelectorAll('[data-copy]').forEach(function (link) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            var url = new URL(link.dataset.copy, window.location.href).href;
            (navigator.clipboard ? navigator.clipboard.writeText(url) : Promise.reject()).then(function () {
                link.textContent = 'Copied!';
                setTimeout(function () { link.textContent = 'Copy link'; }, 1500);
            }, function () { prompt('Copy this link:', url); });
        });
    });

    // endregion
})();
