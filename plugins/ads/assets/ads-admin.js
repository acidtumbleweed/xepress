// The ad form: only the fields for the chosen kind of ad.
(function () {
    var radios = document.querySelectorAll('[data-ad-kind]');
    function show() {
        var kind = (document.querySelector('[data-ad-kind]:checked') || {}).value || 'image';
        document.querySelectorAll('[data-ad-for]').forEach(function (part) {
            part.hidden = part.getAttribute('data-ad-for').split(' ').indexOf(kind) < 0;
        });
    }
    radios.forEach(function (r) { r.addEventListener('change', show); });
    show();
})();
