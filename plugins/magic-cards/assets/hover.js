// Magic: The Gathering plugin: hovering (or focusing) a card link shows the whole card beside it.
// Card links are <a class="mtg-card"> and any link to a card's page on scryfall.com. The card's pictures come from
// /p/magic-cards/card (cached on the server), then straight from Scryfall's picture server.
(function () {
    'use strict';
    var script = document.currentScript;
    var base = script && script.src.indexOf('/plugin/') > 0 ? script.src.slice(0, script.src.indexOf('/plugin/')) : '';
    var SELECTOR = 'a.mtg-card, a[href^="https://scryfall.com/card/"]';
    var cache = {}, preview = null, current = null, timer = null;

    var lookup = function (link) {
        var key = link.getAttribute('href') + '|' + link.textContent.trim();
        if (!cache[key]) {
            cache[key] = fetch(base + '/p/magic-cards/card?href=' + encodeURIComponent(link.getAttribute('href') || '')
                + '&name=' + encodeURIComponent(link.textContent.trim().slice(0, 150)), { headers: { Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : { found: false }; })
                .catch(function () { delete cache[key]; return { found: false }; });
        }
        return cache[key];
    };

    var element = function () {
        if (!preview) {
            preview = document.createElement('div');
            preview.className = 'mtg-preview';
            preview.setAttribute('aria-hidden', 'true');
            document.body.appendChild(preview);
        }
        return preview;
    };

    // Below the line of the link that's pointed at (above it when there's no room), never over the link itself.
    var place = function (link, x, y) {
        var box = element(), w = box.offsetWidth, h = box.offsetHeight, gap = 10;
        var vw = document.documentElement.clientWidth, vh = document.documentElement.clientHeight;
        var rects = Array.prototype.slice.call(link.getClientRects()), line = rects[0] || link.getBoundingClientRect();
        if (y !== undefined) rects.forEach(function (r) { if (y >= r.top - 2 && y <= r.bottom + 2) line = r; });
        if (x === undefined) x = line.left;
        var left = Math.max(8, Math.min(x - 24, vw - w - 8));
        var top = line.bottom + gap + h <= vh - 8 ? line.bottom + gap
            : line.top - gap - h >= 8 ? line.top - gap - h
            : Math.max(8, vh - h - 8);
        box.style.left = left + 'px';
        box.style.top = top + 'px';
    };

    var show = function (link, x, y) {
        current = link;
        var box = element();
        box.innerHTML = '<div class="mtg-preview-loading">…</div>';
        box.classList.add('is-shown');
        place(link, x, y);
        lookup(link).then(function (card) {
            if (current !== link) return;
            if (!card.found || !card.images || !card.images.length) { hide(); return; }
            box.innerHTML = '';
            var images = document.createElement('div');
            images.className = 'mtg-preview-images';
            card.images.forEach(function (image) {
                var img = document.createElement('img');
                img.src = image.src;
                img.alt = image.alt;
                img.width = 488; img.height = 680;
                img.addEventListener('load', function () { if (current === link) place(link, x, y); });
                images.appendChild(img);
            });
            box.appendChild(images);
            var caption = [card.set, card.price].filter(Boolean).join(' · ');
            if (caption) {
                var p = document.createElement('div');
                p.className = 'mtg-preview-caption';
                p.textContent = caption;
                box.appendChild(p);
            }
            place(link, x, y);
        });
    };

    var hide = function () {
        current = null;
        clearTimeout(timer);
        if (preview) preview.classList.remove('is-shown');
    };

    var linkOf = function (target) {
        var link = target && target.closest ? target.closest(SELECTOR) : null;
        return link && !link.querySelector('img') ? link : null;   // card pictures are already the card
    };

    var lastPointer = 'mouse';
    document.addEventListener('pointerdown', function (e) { lastPointer = e.pointerType; }, true);
    document.addEventListener('pointerover', function (e) {
        if (e.pointerType === 'touch') return;
        var link = linkOf(e.target);
        if (!link || link === current) return;
        clearTimeout(timer);
        timer = setTimeout(function () { show(link, e.clientX, e.clientY); }, 90);
    });
    document.addEventListener('pointermove', function (e) {
        if (current && linkOf(e.target) === current && preview && preview.classList.contains('is-shown')) place(current, e.clientX, e.clientY);
    });
    document.addEventListener('pointerout', function (e) {
        var link = linkOf(e.target);
        if (link && !link.contains(e.relatedTarget)) hide();
    });
    document.addEventListener('focusin', function (e) {
        var link = linkOf(e.target);
        if (link && lastPointer !== 'touch') show(link);
    });
    document.addEventListener('focusout', function (e) { if (linkOf(e.target)) hide(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hide(); });
    window.addEventListener('scroll', hide, { passive: true, capture: true });
})();
