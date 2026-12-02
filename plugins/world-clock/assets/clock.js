// World Clock: keeps every clock on the page ticking, in its own time zone (the server drew the first second).
(function () {
    'use strict';
    var tick = function () {
        document.querySelectorAll('.wc-clock[data-zone]').forEach(function (clock) {
            var on = function (v) { return v === 'true' || v === '1'; };
            var zone = clock.dataset.zone, hour12 = on(clock.dataset.hour12), seconds = on(clock.dataset.seconds);
            var parts = {};
            try {
                new Intl.DateTimeFormat('en-GB', { timeZone: zone, hour: 'numeric', minute: '2-digit', second: '2-digit', hourCycle: 'h23' })
                    .formatToParts(new Date()).forEach(function (p) { parts[p.type] = p.value; });
            } catch (e) { return; }
            var h = Number(parts.hour), m = Number(parts.minute), s = Number(parts.second);
            var text = (hour12 ? ((h % 12) || 12) : String(h).padStart(2, '0')) + ':' + String(m).padStart(2, '0')
                + (seconds ? ':' + String(s).padStart(2, '0') : '') + (hour12 ? (h < 12 ? ' AM' : ' PM') : '');
            var time = clock.querySelector('.wc-time');
            if (time && time.textContent !== text) time.textContent = text;
            var set = function (selector, deg) { var hand = clock.querySelector(selector); if (hand) hand.style.transform = 'rotate(' + deg + 'deg)'; };
            set('.wc-hour', (h % 12) * 30 + m * 0.5);
            set('.wc-minute', m * 6 + s * 0.1);
            set('.wc-second', s * 6);
        });
    };
    tick();
    setInterval(tick, 1000);
})();
