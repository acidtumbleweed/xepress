// xepress admin: confirmations, editor tabs and live Markdown preview. No dependencies.
document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
        if (!confirm(form.dataset.confirm)) event.preventDefault();
    });
});

var editor = document.getElementById('editor');
if (editor) {
    var body = editor.querySelector('textarea[name=body]');
    var preview = editor.querySelector('[data-pane=preview]');

    editor.querySelectorAll('[data-tab]').forEach(function (tab) {
        tab.addEventListener('click', function () {
            editor.querySelectorAll('[data-tab]').forEach(function (t) { t.classList.toggle('is-active', t === tab); });
            editor.querySelectorAll('[data-pane]').forEach(function (pane) { pane.hidden = pane.dataset.pane !== tab.dataset.tab; });
            if (tab.dataset.tab === 'preview') render();
        });
    });

    function render() {
        var data = new FormData();
        data.append('_token', editor.dataset.token);
        data.append('body', body.value);
        fetch(editor.dataset.preview, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.ok ? response.text() : Promise.reject(response.status); })
            .then(function (html) { preview.innerHTML = html.replace(/<!--[\s\S]*?-->\s*$/, '') || '<p class="has-text-grey">Nothing to preview yet.</p>'; })
            .catch(function () { preview.innerHTML = '<p class="has-text-danger">The preview could not be loaded.</p>'; });
    }

    // Warn before leaving with unsaved changes.
    var dirty = false;
    editor.addEventListener('input', function () { dirty = true; });
    editor.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (event) { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
}
