/* Reference theme: the outline ("In this article"), the contents filter and drawer, notes and warnings, copy buttons.
   Everything here only adds to the page: without scripts, the contents, articles and links all still work. */
(function () {
    'use strict';
    var body = document.body;
    var prose = document.querySelector('[data-prose]');

    // region Headings: ids, # anchors, and the outline

    var slugify = function (text) {
        return text.toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'section';
    };
    var depth = body.classList.contains('outline-h3') ? 'h2, h3' : 'h2';
    if (prose) {
        var used = {};
        document.querySelectorAll('[id]').forEach(function (el) { used[el.id] = true; });
        var headings = Array.prototype.slice.call(prose.querySelectorAll('h2, h3'));
        headings.forEach(function (h) {
            if (!h.id) {
                var id = slugify(h.textContent), n = 2, base = id;
                while (used[id]) id = base + '-' + n++;
                h.id = id;
                used[id] = true;
            }
            var anchor = document.createElement('a');
            anchor.className = 'anchor';
            anchor.href = '#' + h.id;
            anchor.setAttribute('aria-label', 'Link to this section');
            anchor.textContent = '#';
            h.appendChild(anchor);
        });

        var outline = document.querySelector('[data-outline]');
        var list = document.querySelector('[data-outline-list]');
        var items = headings.filter(function (h) { return h.matches(depth); });
        if (outline && list && !body.classList.contains('outline-off') && items.length > 1) {
            var links = items.map(function (h) {
                var li = document.createElement('li');
                if (h.tagName === 'H3') li.className = 'is-sub';
                var a = document.createElement('a');
                a.href = '#' + h.id;
                a.textContent = h.textContent.replace(/#$/, '').trim();
                li.appendChild(a);
                list.appendChild(li);
                return a;
            });
            outline.hidden = false;

            // The current section: the last heading above a line a little below the header.
            var mark = function () {
                var top = 120, current = 0;
                items.forEach(function (h, i) { if (h.getBoundingClientRect().top <= top) current = i; });
                links.forEach(function (a, i) { a.classList.toggle('is-current', i === current); });
            };
            var ticking = false;
            window.addEventListener('scroll', function () {
                if (!ticking) { ticking = true; requestAnimationFrame(function () { mark(); ticking = false; }); }
            }, { passive: true });
            mark();
        }
    }

    // endregion

    // region Notes, tips and warnings: a quote whose text starts with "Note:", "Tip:" ...

    if (prose && body.classList.contains('callouts')) {
        var kinds = { note: 'Note', tip: 'Tip', important: 'Important', warning: 'Warning', caution: 'Caution' };
        prose.querySelectorAll('blockquote').forEach(function (quote) {
            var first = quote.firstElementChild || quote;
            var match = /^\s*(note|tip|important|warning|caution)\s*:\s*/i.exec(first.textContent);
            if (!match) return;
            var kind = match[1].toLowerCase();
            // Remove the "Note:" words (and a <strong> around them) from the start of the text.
            var walker = document.createTreeWalker(first, NodeFilter.SHOW_TEXT);
            var left = match[0].length, node;
            while (left > 0 && (node = walker.nextNode())) {
                var take = Math.min(left, node.nodeValue.length);
                node.nodeValue = node.nodeValue.slice(take);
                left -= take;
            }
            first.querySelectorAll('strong, b').forEach(function (s) { if (!s.textContent.trim()) s.remove(); });
            var label = document.createElement('span');
            label.className = 'callout-label';
            label.textContent = kinds[kind];
            quote.classList.add('callout', 'callout-' + kind);
            quote.insertBefore(label, quote.firstChild);
        });
    }

    // endregion

    // region Copy buttons on code

    if (prose && body.classList.contains('copy-code') && navigator.clipboard) {
        prose.querySelectorAll('pre').forEach(function (pre) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'copy';
            button.textContent = 'Copy';
            button.addEventListener('click', function () {
                var code = pre.querySelector('code') || pre;
                var text = Array.prototype.filter.call(code.childNodes, function (n) { return n !== button; }).map(function (n) { return n.textContent; }).join('');
                navigator.clipboard.writeText(text).then(function () {
                    button.textContent = 'Copied';
                    setTimeout(function () { button.textContent = 'Copy'; }, 1500);
                });
            });
            pre.appendChild(button);
        });
    }

    // endregion

    // region The contents: filter, drawer on small screens, the current page in view

    var contents = document.getElementById('contents');
    if (contents) {
        var active = contents.querySelector('a.active');
        if (active) {
            var inner = contents.querySelector('.contents-inner');
            var box = inner.getBoundingClientRect(), at = active.getBoundingClientRect();
            if (at.bottom > box.bottom || at.top < box.top) inner.scrollTop += at.top - box.top - box.height / 3;
        }

        var toggle = document.querySelector('[data-contents-toggle]');
        if (toggle) {
            var setOpen = function (open) { contents.classList.toggle('is-open', open); toggle.setAttribute('aria-expanded', open ? 'true' : 'false'); };
            toggle.addEventListener('click', function () { setOpen(!contents.classList.contains('is-open')); });
            document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
            document.addEventListener('click', function (e) {
                if (contents.classList.contains('is-open') && !contents.contains(e.target) && !toggle.contains(e.target)) setOpen(false);
            });
        }

        var filter = contents.querySelector('[data-contents-filter]');
        var nothing = contents.querySelector('[data-contents-nothing]');
        if (filter) {
            var branches = Array.prototype.slice.call(contents.querySelectorAll('details'));
            var wasOpen = branches.map(function (d) { return d.open; });
            filter.addEventListener('input', function () {
                var words = filter.value.toLowerCase().split(/\s+/).filter(Boolean);
                var any = false;
                // Leaves first: a link shows when it has every word; a branch shows when it or anything inside does.
                contents.querySelectorAll('.block li').forEach(function (li) { li.classList.remove('is-filtered-out'); });
                if (words.length) {
                    var lis = Array.prototype.slice.call(contents.querySelectorAll('.block li')).reverse();
                    lis.forEach(function (li) {
                        var own = li.querySelector('a');
                        var text = own ? own.textContent.toLowerCase() : '';
                        var hit = words.every(function (w) { return text.indexOf(w) >= 0; });
                        var childHit = li.querySelector('li:not(.is-filtered-out)') !== null;
                        if (hit || childHit) any = true; else li.classList.add('is-filtered-out');
                    });
                    branches.forEach(function (d) { d.open = true; });
                } else {
                    any = true;
                    branches.forEach(function (d, i) { d.open = wasOpen[i]; });
                }
                if (nothing) nothing.hidden = any;
            });
        }
    }

    // endregion
})();
