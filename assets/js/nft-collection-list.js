/**
 * NFT Discovery: work through a pasted list, one form post per line.
 *
 * The page works without this file: "Continue" sends the next line, and every
 * picture is a link. This only presses that same button, one second after the
 * last line came back, and only when a person started or continued the list in
 * this tab. Opening the page never sends anything.
 */
(function () {
    'use strict';

    const root = document.getElementById('bcc-nftd-list');
    if (!root) return;

    // ── Going on by itself ──────────────────────────────────────────────
    const KEY = 'bccNftdListRunning';
    const FRESH_MS = 10 * 60 * 1000;
    const PAUSE_MS = 1000;

    function remember(on) {
        try {
            if (on) {
                sessionStorage.setItem(KEY, String(Date.now()));
            } else {
                sessionStorage.removeItem(KEY);
            }
        } catch (e) {
            // Without storage the list goes on by hand.
        }
    }

    function isRunning() {
        try {
            return Date.now() - Number(sessionStorage.getItem(KEY) || 0) < FRESH_MS;
        } catch (e) {
            return false;
        }
    }

    root.addEventListener('submit', function (event) {
        if (event.target.matches('[data-bcc-run]')) remember(true);
    });

    const step = document.getElementById('bcc-nftd-step');
    const stop = document.getElementById('bcc-nftd-stop');

    if (step && stop && step.hasAttribute('data-bcc-next') && isRunning()) {
        const running = document.getElementById('bcc-nftd-running');
        const paused = document.getElementById('bcc-nftd-paused');
        const go = document.getElementById('bcc-nftd-continue');

        const show = function (on) {
            running.hidden = !on;
            stop.hidden = !on;
            paused.hidden = on;
            go.hidden = on;
        };

        show(true);
        const timer = setTimeout(function () {
            step.requestSubmit();
        }, PAUSE_MS);

        stop.addEventListener('click', function () {
            // If the line is already on its way it finishes; nothing follows it.
            clearTimeout(timer);
            remember(false);
            show(false);
            go.focus();
        });
    } else {
        remember(false);
    }

    // ── Ticks and names ─────────────────────────────────────────────────
    // Kept in this tab, because "Try again" on one line reloads the page. Each
    // entry belongs to one line as it was shown (the box's value).
    const confirm = document.getElementById('bcc-nftd-confirm');
    if (confirm) {
        const CHOICES = 'bccNftdListChoices';
        const button = confirm.querySelector('button');
        const boxes = Array.from(root.querySelectorAll('input[type="checkbox"][form="bcc-nftd-confirm"]'));
        const list = confirm.elements.list.value;
        let kept = {};
        try {
            const stored = JSON.parse(sessionStorage.getItem(CHOICES));
            if (stored && stored.list === list) kept = stored.lines;
        } catch (e) {
            // Without storage the page starts with its own ticks.
        }

        const keep = function (box, changes) {
            const key = box.name + box.value;
            kept[key] = Object.assign({}, kept[key], changes);
            try {
                sessionStorage.setItem(CHOICES, JSON.stringify({ list: list, lines: kept }));
            } catch (e) {
                // As above.
            }
        };

        boxes.forEach(function (box) {
            const mine = kept[box.name + box.value];
            const name = box.closest('tr').querySelector('input[type="text"]');
            if (!mine) return;
            if (name && mine.name) name.value = mine.name;
            // A tick only returns to a line that still starts the way it did
            // when the person ticked it: a new warning unticks it again.
            if (mine.ticked === false || mine.from === box.defaultChecked) box.checked = mine.ticked;
        });

        const count = function () {
            const n = boxes.filter(function (box) { return box.checked; }).length;
            button.textContent = n === 1 ? button.dataset.one : button.dataset.many.replace('%d', String(n));
            button.disabled = n === 0;
        };

        root.querySelectorAll('input[type="text"][form="bcc-nftd-confirm"]').forEach(function (input) {
            const box = input.closest('tr').querySelector('input[type="checkbox"]');
            const sync = function () {
                box.disabled = input.value.trim() === '';
                if (box.disabled) box.checked = false;
                count();
            };
            input.addEventListener('input', function () {
                sync();
                keep(box, { name: input.value, ticked: box.checked, from: box.defaultChecked });
            });
            sync();
        });

        boxes.forEach(function (box) {
            box.addEventListener('change', function () {
                keep(box, { ticked: box.checked, from: box.defaultChecked });
                count();
            });
        });
        count();
    }

    // ── Pictures ────────────────────────────────────────────────────────
    // Until a picture has arrived, and if it never does, its link stays.
    const load = function (img) {
        const link = img.nextElementSibling;
        img.addEventListener('load', function () {
            img.hidden = false;
            if (link) link.hidden = true;
        });
        img.src = img.dataset.bccSrc;
    };

    const seen = 'IntersectionObserver' in window
        ? new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                seen.unobserve(entry.target);
                load(entry.target.querySelector('img[data-bcc-src]'));
            });
        })
        : null;

    const watch = function (when) {
        if (!seen) return;
        root.querySelectorAll('img[data-when="' + when + '"]').forEach(function (img) {
            // The picture itself is hidden until it has loaded, so its cell is watched.
            seen.observe(img.parentElement);
        });
    };

    watch('visible');

    const others = document.getElementById('bcc-nftd-pictures');
    if (others && seen) {
        others.hidden = false;
        others.querySelector('button').addEventListener('click', function () {
            others.hidden = true;
            watch('press');
        });
    }
})();
