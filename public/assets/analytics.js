// Counts clicks on links to other sites (Admin → Analytics): the link's address only, sent as a beacon, no cookies.
// Browsers asking not to be tracked send nothing.
(function () {
    var script = document.currentScript;
    var endpoint = script && script.getAttribute('data-endpoint');
    if (!endpoint || !navigator.sendBeacon || navigator.doNotTrack === '1' || navigator.globalPrivacyControl === true)
        return;
    function counted(event) {
        if (event.type === 'auxclick' && event.button !== 1)
            return;
        var link = event.target.closest && event.target.closest('a[href]');
        if (!link || (link.protocol !== 'http:' && link.protocol !== 'https:') || link.host === location.host)
            return;
        navigator.sendBeacon(endpoint, new URLSearchParams({ url: link.href }));
    }
    document.addEventListener('click', counted, true);
    document.addEventListener('auxclick', counted, true);
})();
