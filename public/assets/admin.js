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

    // region Installer: choosing a content file chooses "Content from a file"

    document.querySelectorAll('[data-install-content]').forEach(function (box) {
        var input = box.querySelector('input[type=file]');
        var choice = box.querySelector('[data-content-file-choice]');
        input.addEventListener('change', function () {
            box.querySelector('.file-name').textContent = input.files.length ? input.files[0].name : '.json or .zip';
            if (input.files.length) choice.checked = true;
        });
    });

    // Installer: the mail server's fields show only when sending email is ticked.
    document.querySelectorAll('[data-mail-toggle]').forEach(function (toggle) {
        var fields = document.querySelector('[data-mail-fields]');
        function show() { fields.hidden = !toggle.checked; }
        toggle.addEventListener('change', show);
        show();
    });

    // endregion

    // region Confirmations

    // A button of its own may ask too (data-confirm on the button that was pressed).
    document.querySelectorAll('button[data-confirm]').forEach(function (button) {
        button.addEventListener('click', function (event) {
            if (!confirm(button.dataset.confirm)) { event.preventDefault(); }
        });
    });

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
                            ? '<img src="' + escape(item.thumb || item.url) + '" alt="" loading="lazy">'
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
        // Preview: the form as it is now (unsaved), drawn by the site's theme with its components, in another tab.
        // A form of its own, so the editor's own submit handling (saving copies, "unsaved" state) isn't touched.
        var previewButton = editorForm.querySelector('[data-editor-preview]');
        var preview = function () {
            if (!previewButton) return;
            var data = new FormData(editorForm);
            data.set('body', editor.value);
            var form = document.createElement('form');
            form.method = 'post';
            form.action = previewButton.dataset.editorPreview;
            form.target = 'xp-preview-' + location.pathname.replace(/[^a-z0-9]+/gi, '-');
            form.hidden = true;
            data.forEach(function (value, name) {
                if (typeof value !== 'string' || name === 'action') return;
                var input = document.createElement('textarea');
                input.name = name;
                input.value = value;
                form.appendChild(input);
            });
            document.body.appendChild(form);
            form.submit();
            form.remove();
        };
        if (previewButton) previewButton.addEventListener('click', preview);
        window.Jodit.modules.Icon.set('xp-preview', '<svg viewBox="0 0 24 24"><path d="M12 5C6.5 5 2.7 9.3 1.5 12c1.2 2.7 5 7 10.5 7s9.3-4.3 10.5-7C21.3 9.3 17.5 5 12 5zm0 11.5a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9zm0-7a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5z"/></svg>');
        var previewTool = previewButton ? [{ name: 'xp-preview', icon: 'xp-preview', tooltip: 'Preview: your changes as the site shows them, in another tab', exec: preview }] : [];

        // As icons at the end of the toolbar: publish/update green, unpublish red, save draft plain. Their names are in
        // the tooltips.
        var ICONS = {
            publish: '<svg viewBox="0 0 24 24"><path d="M12 3 5 10h4v6h6v-6h4zM5 19h14v2H5z"/></svg>',
            save: '<svg viewBox="0 0 24 24"><path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z"/></svg>',
            draft: '<svg viewBox="0 0 24 24"><path d="M17 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V7zm-5 16a3 3 0 1 1 0-6 3 3 0 0 1 0 6zm3-10H5V5h10z"/></svg>',
            submit: '<svg viewBox="0 0 24 24"><path d="M2 21 23 12 2 3v7l15 2-15 2z"/></svg>',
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
                        if (window.xepressEditor.embeds) window.xepressEditor.embeds.draw([figure], figure);
                    } else {
                        ed.s.insertHTML('<figure class="xp-embed xp-place-block xp-width-auto xp-embed-new" contenteditable="false" data-embed="' + escape(component.key) + '" data-config="' + escape(JSON.stringify(chosen)) + '">' + html + '</figure><p><br></p>');
                        var added = ed.editor.querySelector('figure.xp-embed-new');
                        if (added) {
                            added.classList.remove('xp-embed-new');
                            if (window.xepressEditor.embeds) window.xepressEditor.embeds.draw([added], added);
                        }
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
                'find', 'source', 'fullsize'
            ].concat(previewTool, componentButton(), pluginToolbar())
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
        // Components in the text (Content\Embeds). Each is a <figure class="xp-embed xp-place-* xp-width-*"> placeholder:
        // the editor draws the real component inside it (from /admin/components/preview, as the site would) and keeps
        // that drawing out of the saved text. Click one for its toolbar (placement, width, move, copy, change,
        // remove); double-click to change it; Delete/Backspace removes a chosen one.
        var embeds = (function () {
            var previewUrl = componentsData ? componentsData.dataset.preview : '';
            var root = editor.editor, cache = {}, selected = null, bar = null;
            var PLACES = [
                ['block', 'On its own line', '<svg viewBox="0 0 24 24"><path d="M3 4h18v2H3zm2 4h14v8H5zm-2 10h18v2H3z"/></svg>'],
                ['center', 'On its own line, centred', '<svg viewBox="0 0 24 24"><path d="M3 4h18v2H3zm5 4h8v8H8zm-5 10h18v2H3z"/></svg>'],
                ['left', 'Left, with text around it', '<svg viewBox="0 0 24 24"><path d="M3 4h18v2H3zm0 4h8v8H3zm10 0h8v2h-8zm0 4h8v2h-8zm0 4h8v2h-8zM3 18h18v2H3z"/></svg>'],
                ['right', 'Right, with text around it', '<svg viewBox="0 0 24 24"><path d="M3 4h18v2H3zm10 4h8v8h-8zM3 8h8v2H3zm0 4h8v2H3zm0 4h8v2H3zm0 2h18v2H3z"/></svg>'],
                ['inline', 'Side by side with the next one', '<svg viewBox="0 0 24 24"><path d="M2 7h6v10H2zm7 0h6v10H9zm7 0h6v10h-6z"/></svg>']
            ];
            var WIDTHS = [['auto', 'Auto width'], ['25', '¼ wide'], ['33', '⅓ wide'], ['50', '½ wide'], ['66', '⅔ wide'], ['100', 'Full width']];
            var LAYOUT = /^xp-(place|width)-/;

            var figures = function () { return Array.prototype.slice.call(root.querySelectorAll('figure.xp-embed')); };
            var layoutOf = function (figure) {
                var place = 'block', width = 'auto';
                figure.classList.forEach(function (c) {
                    if (c.indexOf('xp-place-') === 0) place = c.slice(9);
                    if (c.indexOf('xp-width-') === 0) width = c.slice(9);
                });
                return { place: place, width: width };
            };
            var setLayout = function (figure, place, width) {
                Array.prototype.slice.call(figure.classList).forEach(function (c) { if (LAYOUT.test(c)) figure.classList.remove(c); });
                figure.classList.add('xp-place-' + place, 'xp-width-' + width);
            };
            var keyOf = function (figure) { return (figure.dataset.embed || '') + '|' + (figure.dataset.config || ''); };
            var isEmptyBlock = function (node) {
                return node && node.nodeType === 1 && /^(P|DIV)$/.test(node.nodeName) && !node.querySelector('img, figure, iframe, video, table')
                    && node.textContent.replace(/ |​/g, '').trim() === '';
            };

            // What is saved: every placeholder empty, with only its own classes.
            var clean = function (html) {
                if (html.indexOf('xp-embed') < 0) return html;
                var box = document.createElement('div');
                box.innerHTML = html;
                box.querySelectorAll('figure.xp-embed').forEach(function (figure) {
                    figure.innerHTML = '';
                    Array.prototype.slice.call(figure.attributes).forEach(function (a) {
                        if (a.name !== 'class' && a.name !== 'data-embed' && a.name !== 'data-config') figure.removeAttribute(a.name);
                    });
                    Array.prototype.slice.call(figure.classList).forEach(function (c) { if (c !== 'xp-embed' && !LAYOUT.test(c)) figure.classList.remove(c); });
                });
                return box.innerHTML;
            };
            editor.events.on('afterGetValueFromEditor', function (data) { if (data && typeof data.value === 'string') data.value = clean(data.value); });

            var show = function (figure, html) {
                var component = components.find(function (c) { return c.key === figure.dataset.embed; });
                figure._xpDrawn = keyOf(figure);
                if (html) {
                    figure.innerHTML = '<div class="xp-embed-preview">' + html + '</div>';
                    figure.title = (component ? component.label : 'Component') + ': click for placement, double-click to change';
                } else {
                    var values = {};
                    try { values = JSON.parse(figure.dataset.config || '{}'); } catch (e) { values = {}; }
                    figure.innerHTML = component ? componentLabel(component, values)
                        : '<span class="xp-embed-icon">🧩</span><strong>' + escape(figure.dataset.embed || '') + '</strong><span class="xp-embed-hint">its plugin is off</span>';
                    figure.removeAttribute('title');
                }
                figure.classList.toggle('xp-embed-drawn', !!html);
                if (figure === selected) place();
            };

            // Draws the given figures (default: any not drawn yet, or changed), several in one request.
            var draw = function (list, select) {
                list = (list || figures()).filter(function (f) { return f._xpDrawn !== keyOf(f) || !f.firstChild; });
                list.forEach(function (f) { f.setAttribute('contenteditable', 'false'); });
                var missing = list.filter(function (f) {
                    if (cache[keyOf(f)] !== undefined) { show(f, cache[keyOf(f)]); return false; }
                    if (!f.firstChild) show(f, '');   // the label until the drawing arrives
                    return true;
                });
                if (select) choose(select);
                if (!missing.length || !previewUrl) return;
                var items = missing.map(function (f) {
                    var config = {};
                    try { config = JSON.parse(f.dataset.config || '{}'); } catch (e) { config = {}; }
                    return { key: f.dataset.embed, config: config };
                });
                var data = new FormData();
                data.append('_token', token || (editorForm.querySelector('[name=_token]') || {}).value || '');
                data.append('items', JSON.stringify(items));
                fetch(previewUrl, { method: 'POST', body: data, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (answer) {
                        (answer.html || []).forEach(function (html, i) {
                            var key = keyOf(missing[i]);
                            cache[key] = html;
                            if (keyOf(missing[i]) === key) show(missing[i], html);
                        });
                    })
                    .catch(function () {});
            };

            // The toolbar of the chosen component, outside the text (so it's never saved).
            var makeBar = function () {
                bar = document.createElement('div');
                bar.className = 'xp-embed-bar';
                bar.setAttribute('role', 'toolbar');
                bar.innerHTML = PLACES.map(function (p) {
                    return '<button type="button" data-place="' + p[0] + '" title="' + p[1] + '" aria-label="' + p[1] + '">' + p[2] + '</button>';
                }).join('')
                    + '<span class="xp-embed-bar-sep"></span><select data-width aria-label="Width">' + WIDTHS.map(function (w) { return '<option value="' + w[0] + '">' + w[1] + '</option>'; }).join('') + '</select>'
                    + '<span class="xp-embed-bar-sep"></span>'
                    + '<button type="button" data-act="up" title="Move up" aria-label="Move up"><svg viewBox="0 0 24 24"><path d="M12 5l-7 7h4v7h6v-7h4z"/></svg></button>'
                    + '<button type="button" data-act="down" title="Move down" aria-label="Move down"><svg viewBox="0 0 24 24"><path d="M12 19l7-7h-4V5H9v7H5z"/></svg></button>'
                    + '<button type="button" data-act="copy" title="Add another one next to it" aria-label="Copy"><svg viewBox="0 0 24 24"><path d="M16 1H4a2 2 0 0 0-2 2v14h2V3h12zm3 4H8a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2zm0 16H8V7h11z"/></svg></button>'
                    + '<button type="button" data-act="edit" title="Change it" aria-label="Change"><svg viewBox="0 0 24 24"><path d="M3 17.25V21h3.75L17.8 9.94l-3.75-3.75zM20.7 7.04a1 1 0 0 0 0-1.41l-2.34-2.34a1 1 0 0 0-1.41 0l-1.83 1.83 3.75 3.75z"/></svg></button>'
                    + '<button type="button" data-act="remove" class="is-danger" title="Remove it" aria-label="Remove"><svg viewBox="0 0 24 24"><path d="M6 19a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7H6zM19 4h-3.5l-1-1h-5l-1 1H5v2h14z"/></svg></button>';
                document.body.appendChild(bar);
                bar.addEventListener('mousedown', function (e) { if (e.target.nodeName !== 'SELECT') e.preventDefault(); });
                bar.addEventListener('click', function (e) {
                    var button = e.target.closest('button');
                    if (!button || !selected) return;
                    var figure = selected, layout = layoutOf(figure);
                    if (button.dataset.place) {
                        setLayout(figure, button.dataset.place, layout.width);
                        if (button.dataset.place === 'inline') joinInline(figure);
                    } else if (button.dataset.act === 'up' || button.dataset.act === 'down') {
                        move(figure, button.dataset.act === 'up');
                    } else if (button.dataset.act === 'copy') {
                        var copy = figure.cloneNode(false);
                        copy._xpDrawn = null;
                        figure.parentNode.insertBefore(copy, figure.nextSibling);
                        if (layout.place === 'block' || layout.place === 'center') {
                            // A copy on its own line would land under it: put both side by side.
                            setLayout(figure, 'inline', layout.width === 'auto' ? '33' : layout.width);
                            setLayout(copy, 'inline', layout.width === 'auto' ? '33' : layout.width);
                        }
                        draw([copy], copy);
                    } else if (button.dataset.act === 'edit') {
                        openComponent(editor, figure);
                    } else if (button.dataset.act === 'remove') {
                        remove(figure);
                        return;
                    }
                    changed();
                });
                bar.querySelector('[data-width]').addEventListener('change', function (e) {
                    if (!selected) return;
                    setLayout(selected, layoutOf(selected).place, e.target.value);
                    changed();
                });
            };
            var place = function () {
                if (!bar || !selected || !selected.isConnected) return;
                var layout = layoutOf(selected);
                bar.querySelectorAll('[data-place]').forEach(function (b) { b.classList.toggle('is-active', b.dataset.place === layout.place); });
                bar.querySelector('[data-width]').value = layout.width;
                var r = selected.getBoundingClientRect(), area = root.getBoundingClientRect();
                var top = r.top - bar.offsetHeight - 6;
                if (top < Math.max(area.top, 0) + 2) top = Math.min(r.bottom + 6, window.innerHeight - bar.offsetHeight - 4);
                bar.style.top = Math.max(4, top) + 'px';
                bar.style.left = Math.max(4, Math.min(r.left, document.documentElement.clientWidth - bar.offsetWidth - 4)) + 'px';
                bar.hidden = r.bottom < area.top || r.top > area.bottom;
            };
            var choose = function (figure) {
                if (selected && selected !== figure) selected.classList.remove('xp-embed-selected');
                selected = figure;
                if (!figure) { if (bar) bar.hidden = true; return; }
                figure.classList.add('xp-embed-selected');
                if (!bar) makeBar();
                bar.hidden = false;
                place();
            };
            var changed = function () {
                editor.synchronizeValues();
                editor.events.fire('change');
                place();
            };
            var remove = function (figure) {
                choose(null);
                figure.remove();
                changed();
            };
            // Side by side: empty lines between it and the components side by side next to it would push them apart.
            var joinInline = function (figure) {
                ['previousElementSibling', 'nextElementSibling'].forEach(function (way) {
                    var node = figure[way];
                    while (isEmptyBlock(node) && node[way] && node[way].matches('figure.xp-embed.xp-place-inline')) {
                        var gone = node; node = node[way]; gone.remove();
                    }
                });
            };
            var move = function (figure, up) {
                var sibling = up ? figure.previousElementSibling : figure.nextElementSibling;
                while (sibling && isEmptyBlock(sibling) && (up ? sibling.previousElementSibling : sibling.nextElementSibling)) sibling = up ? sibling.previousElementSibling : sibling.nextElementSibling;
                if (!sibling) {
                    // At the start or end of a table cell or a list item: move out of it, next to its table or list.
                    var outer = figure.parentNode.closest('table, ul, ol, blockquote');
                    if (!outer || !root.contains(outer)) return;
                    outer.parentNode.insertBefore(figure, up ? outer : outer.nextSibling);
                } else {
                    sibling.parentNode.insertBefore(figure, up ? sibling : sibling.nextSibling);
                }
                figure.scrollIntoView({ block: 'nearest' });
            };

            root.addEventListener('mousedown', function (e) {
                var figure = e.target.closest && e.target.closest('figure.xp-embed');
                if (figure && root.contains(figure)) { e.preventDefault(); choose(figure); }
                else choose(null);
            });
            root.addEventListener('dblclick', function (e) {
                var figure = e.target.closest && e.target.closest('figure.xp-embed');
                if (figure) { e.preventDefault(); openComponent(editor, figure); }
            });
            document.addEventListener('mousedown', function (e) {
                if (selected && !root.contains(e.target) && !(bar && bar.contains(e.target)) && !e.target.closest('.modal')) choose(null);
            });

            // Keys: Delete/Backspace remove a chosen component; next to one, they take the empty line, not the component.
            var blockOf = function (node) {
                while (node && node !== root && !(node.nodeType === 1 && /^(P|DIV|H[1-6]|LI|BLOCKQUOTE|PRE)$/.test(node.nodeName))) node = node.parentNode;
                return node === root ? null : node;
            };
            var atEdge = function (range, block, start) {
                var probe = document.createRange();
                probe.selectNodeContents(block);
                if (start) probe.setEnd(range.startContainer, range.startOffset); else probe.setStart(range.endContainer, range.endOffset);
                return probe.toString().replace(/​/g, '') === '' && !probe.cloneContents().querySelector('img, figure, iframe, video');
            };
            var caretAfter = function (node) {
                var range = document.createRange();
                range.setStartAfter(node); range.collapse(true);
                var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(range);
            };
            // On the document, before the editor's own keys: Jodit would otherwise delete the component too.
            document.addEventListener('keydown', function (e) {
                if (!root.contains(e.target) && !(selected && e.target === document.body)) return;
                var stop = function () { e.preventDefault(); e.stopPropagation(); };
                if (selected) {
                    if (e.key === 'Delete' || e.key === 'Backspace') { stop(); remove(selected); return; }
                    if (e.key === 'Escape') { choose(null); return; }
                    if (e.key === 'Enter') {
                        stop();
                        var p = document.createElement('p');
                        p.innerHTML = '<br>';
                        selected.parentNode.insertBefore(p, selected.nextSibling);
                        choose(null);
                        var range = document.createRange(); range.setStart(p, 0); range.collapse(true);
                        var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(range);
                        changed();
                        return;
                    }
                    if (e.key.indexOf('Arrow') !== 0 && e.key.length === 1) choose(null);
                    else if (e.key.indexOf('Arrow') === 0) choose(null);
                    return;
                }
                if (e.key !== 'Backspace' && e.key !== 'Delete') return;
                var sel = window.getSelection();
                if (!sel.rangeCount || !sel.isCollapsed) return;
                var range = sel.getRangeAt(0), back = e.key === 'Backspace';
                // Right next to a component in the same cell or line (no paragraph around the caret).
                var container = range.startContainer, offset = range.startOffset;
                if (container.nodeType === 1) {
                    var near = back ? container.childNodes[offset - 1] : container.childNodes[offset];
                    if (near && near.nodeName === 'BR') {
                        var beyond = back ? near.previousSibling : near.nextSibling;
                        if (beyond && beyond.nodeType === 1 && beyond.matches('figure.xp-embed')) { stop(); near.remove(); caretAfter(beyond); changed(); return; }
                    }
                    if (near && near.nodeType === 1 && near.matches('figure.xp-embed')) { stop(); choose(near); return; }
                }
                var block = blockOf(container);
                if (!block || !atEdge(range, block, back)) return;
                var neighbour = back ? block.previousElementSibling : block.nextElementSibling;
                if (!neighbour || !neighbour.matches('figure.xp-embed')) return;
                stop();
                if (isEmptyBlock(block)) {
                    // The empty line goes; the caret lands next to the component (or the component is chosen).
                    block.remove();
                    choose(neighbour);
                    changed();
                } else {
                    choose(neighbour);
                }
            }, true);

            window.addEventListener('scroll', place, { passive: true, capture: true });
            window.addEventListener('resize', place);
            editor.events.on('afterSetMode', function () { choose(null); draw(); });
            editor.events.on('change', function () { draw(); if (selected && !selected.isConnected) choose(null); else place(); });
            draw();
            return { draw: draw, choose: choose, clean: clean };
        })();
        window.xepressEditor.embeds = embeds;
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

// The article and page editors: keep the sign-in alive while one is open, say so at once if it's gone, and keep a
// copy of what was being saved in this browser, offered back if the save didn't land (a lost sign-in, a dropped
// connection), so writing is never lost.
(function () {
    var form = document.getElementById('editor');
    var body = form && form.querySelector('textarea[data-editor]');
    if (!form || !body) return;
    var PREFIX = 'xp-editor-copy:';
    var key = PREFIX + new URL(form.action, location.href).pathname;
    var title = form.querySelector('[name="title"]');
    var store = function (fn) { try { return fn(window.localStorage); } catch (e) { return null; } };
    var current = function () {
        var editor = window.xepressEditor && window.xepressEditor.editor;
        return editor ? editor.value : body.value;
    };

    // The words, not the markup: the server tidies HTML when it saves, so a saved copy reads the same but isn't equal.
    var words = function (html) {
        var doc = new DOMParser().parseFromString('<body>' + (html || ''), 'text/html');   // inert: loads nothing
        return (doc.body.textContent || '').replace(/\s+/g, ' ').trim();
    };
    // What's on the page now was saved: drop copies that read like it, and any older than a week.
    var shown = words(body.value);
    store(function (ls) {
        for (var i = ls.length - 1; i >= 0; i--) {
            var k = ls.key(i);
            if (!k || k.indexOf(PREFIX) !== 0) continue;
            var copy = JSON.parse(ls.getItem(k) || '{}');
            if (words(copy.body) === shown || !copy.at || Date.now() - copy.at > 7 * 86400000) ls.removeItem(k);
        }
    });

    var saved = store(function (ls) { return JSON.parse(ls.getItem(key) || 'null'); });
    if (saved && saved.body && words(saved.body) !== shown) {
        var note = document.createElement('div');
        note.className = 'notification is-warning';
        note.setAttribute('role', 'alert');
        note.innerHTML = '<p class="mb-2"><strong>This wasn\'t saved.</strong> You tried to save it <span data-when></span>, but it didn\'t arrive (signed out, or the connection dropped). Your text is still in this browser.</p>'
            + '<div class="buttons"><button type="button" class="button is-small" data-restore>Put it back in the editor</button><button type="button" class="button is-small" data-forget>Forget it</button></div>';
        note.querySelector('[data-when]').textContent = new Date(saved.at).toLocaleString();
        form.insertBefore(note, form.firstElementChild);
        note.querySelector('[data-restore]').addEventListener('click', function () {
            var put = function (editor) { editor.value = saved.body; };
            if (window.xepressEditor) window.xepressEditor.onReady(put); else body.value = saved.body;
            if (title && saved.title) title.value = saved.title;
            note.remove();
        });
        note.querySelector('[data-forget]').addEventListener('click', function () { store(function (ls) { ls.removeItem(key); }); note.remove(); });
    }

    form.addEventListener('submit', function () {
        var copy = { title: title ? title.value : '', body: current(), at: Date.now() };
        store(function (ls) { ls.setItem(key, JSON.stringify(copy)); });
    }, true);

    // Every five minutes (and when the tab comes back): still signed in?
    var ping = new URL(form.action, location.href).pathname.replace(/\/admin\/.*$/, '/admin/ping') + '?format=json';
    var warned = null;
    var check = function () {
        fetch(ping, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return { ok: r.ok }; }); })
            .then(function (answer) {
                if (answer.ok) { if (warned) { warned.remove(); warned = null; } return; }
                if (warned) return;
                warned = document.createElement('div');
                warned.className = 'notification is-danger';
                warned.setAttribute('role', 'alert');
                warned.innerHTML = '<strong>You\'ve been signed out.</strong> Sign in again in another tab (<a target="_blank" rel="noopener">open the sign-in page</a>), then save here: your text stays on this page.';
                warned.querySelector('a').href = ping.replace(/\/admin\/ping.*$/, '/signin');
                form.insertBefore(warned, form.firstElementChild);
            })
            .catch(function () {});
    };
    setInterval(check, 5 * 60 * 1000);
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') check(); });
})();

// A select that submits its form when changed (the article list's category filter).
document.querySelectorAll('select[data-autosubmit]').forEach(select => select.addEventListener('change', () => select.form.submit()));

// In the desktop app: the same article or page saved in another window. Say so here (this editor's text stays; saving
// it replaces that version, and the server asks first: opened_at).
(function () {
    const form = document.querySelector('form[data-xp-item]');
    const item = form && form.getAttribute('data-xp-item');
    if (!item || !window.phpxe)
        return;
    let note = null;
    window.phpxe.on('xepress.saved', function (saved) {
        if (!saved || saved.from === window.phpxe.label || saved.kind + ':' + saved.id !== item || note)
            return;
        note = document.createElement('div');
        note.className = 'notification is-warning';
        note.setAttribute('role', 'status');
        note.textContent = 'This was just saved in another window. Your text here stays as it is; saving it will ask before replacing that version.';
        form.insertBefore(note, form.firstElementChild);
    });
})();
