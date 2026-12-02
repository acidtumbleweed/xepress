// xepress admin. No build step: plain JavaScript plus the vendored Jodit editor on the editor page.
(function () {
    'use strict';

    var escape = function (text) {
        return String(text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    };

    // region Confirmations

    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!confirm(form.dataset.confirm)) event.preventDefault();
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
    var token = editorForm ? editorForm.dataset.token : '';

    var upload = function (files) {
        var data = new FormData();
        data.append('_token', token);
        Array.prototype.forEach.call(files, function (file) { data.append('files[]', file); });
        return fetch(editorForm.dataset.upload, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); });
    };

    var openPicker = function (imagesOnly, choose) {
        var grid = picker.querySelector('[data-picker-grid]');
        var status = picker.querySelector('[data-picker-status]');

        var load = function () {
            grid.innerHTML = '<p class="has-text-grey">Loading…</p>';
            fetch(editorForm.dataset.library + (imagesOnly ? '&type=images' : ''), { credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (!data.files.length) {
                        grid.innerHTML = '<p class="has-text-grey">Nothing here yet. Upload ' + (imagesOnly ? 'an image' : 'a file') + ' to get started.</p>';
                        return;
                    }
                    grid.innerHTML = '';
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
                });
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
            upload(input.files).then(function (result) {
                status.textContent = result.error || 'Uploaded.';
                input.value = '';
                load();
            });
        };

        status.textContent = '';
        picker.classList.add('is-active');
        picker.setAttribute('aria-hidden', 'false');
        load();
    };

    // endregion

    // region Editor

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
            ],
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

        editor.events.on('change', function () { dirty = true; });
        editorForm.addEventListener('input', function () { dirty = true; });
        editorForm.addEventListener('submit', function () { dirty = false; });
        window.addEventListener('beforeunload', function (event) {
            if (dirty) { event.preventDefault(); event.returnValue = ''; }
        });

        // Cover image
        var coverInput = editorForm.querySelector('[data-cover-input]');
        var coverPreview = editorForm.querySelector('[data-cover-preview]');
        editorForm.querySelector('[data-cover-choose]').addEventListener('click', function () {
            openPicker(true, function (item) {
                coverInput.value = item.id;
                coverPreview.innerHTML = '<img src="' + escape(item.url) + '" alt="">';
                dirty = true;
            });
        });
        editorForm.querySelector('[data-cover-remove]').addEventListener('click', function () {
            coverInput.value = '';
            coverPreview.innerHTML = '';
            dirty = true;
        });
    }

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
