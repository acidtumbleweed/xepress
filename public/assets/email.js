// Email designs: a live preview of the email being edited (POST /admin/email/preview → a sandboxed frame).
(function () {
    var frame = document.querySelector('[data-email-preview]');
    if (!frame) return;
    var form = document.querySelector('[data-email-template], [data-email-design]');
    var subject = document.querySelector('[data-email-subject]');
    var timer = null, busy = false, again = false;

    function refresh() {
        if (busy) { again = true; return; }
        busy = true;
        var data = new FormData(form);
        if (!data.has('key')) data.set('key', frame.dataset.emailKey);
        fetch(frame.dataset.emailPreview, { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (r) {
                if (subject) subject.textContent = r.headers.get('X-Subject') ? 'Subject: ' + decodeURIComponent(r.headers.get('X-Subject')) : '';
                return r.text();
            })
            .then(function (html) { frame.srcdoc = html; })
            .catch(function () {})
            .finally(function () { busy = false; if (again) { again = false; refresh(); } });
    }

    form.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(refresh, 300); });
    form.addEventListener('change', function () { clearTimeout(timer); timer = setTimeout(refresh, 100); });
    refresh();
})();
