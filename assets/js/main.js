/**
 * Shared Frontend Scripts (Team A)
 * 1. Mobile navigation toggle
 * 2. Sliders: hero banner + central advertisement slider ([data-ad-slider])
 * 3. Footer link groups collapse on mobile
 *
 * Language switching is done on the server (?lang=en|mr|hi), so no JS is needed for it.
 */
document.addEventListener('DOMContentLoaded', function () {
    // 1. Mobile navigation
    var navToggle = document.getElementById('navToggle');
    var mainNav = document.getElementById('mainNav');
    if (navToggle && mainNav) {
        var setOpen = function (open) {
            mainNav.classList.toggle('is-open', open);
            navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        };
        navToggle.addEventListener('click', function () {
            setOpen(!mainNav.classList.contains('is-open'));
        });
        mainNav.addEventListener('click', function (e) {
            if (e.target.closest('a')) { setOpen(false); }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { setOpen(false); }
        });
    }

    // 2. Sliders
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    document.querySelectorAll('[data-ad-slider]').forEach(function (slider) {
        var slides = slider.querySelectorAll('.ad-slide');
        if (!slides.length) { return; }

        var prevBtn = slider.querySelector('[data-slider-prev]');
        var nextBtn = slider.querySelector('[data-slider-next]');
        var dotsBox = slider.querySelector('[data-slider-dots]');
        var interval = parseInt(slider.getAttribute('data-interval'), 10) || 5000;
        var current = 0;
        var timer = null;
        var dots = [];

        function show(index) {
            current = (index + slides.length) % slides.length;
            slides.forEach(function (s, i) {
                var on = i === current;
                s.classList.toggle('is-active', on);
                s.setAttribute('aria-hidden', on ? 'false' : 'true');
                if (s.tagName === 'A') { s.tabIndex = on ? 0 : -1; }
            });
            dots.forEach(function (d, i) {
                d.classList.toggle('is-active', i === current);
                d.setAttribute('aria-current', i === current ? 'true' : 'false');
            });
        }
        function stop() { if (timer) { clearInterval(timer); timer = null; } }
        function start() {
            stop();
            if (!reduceMotion && slides.length > 1) {
                timer = setInterval(function () { show(current + 1); }, interval);
            }
        }

        if (dotsBox) {
            slides.forEach(function (_, i) {
                var dot = document.createElement('button');
                dot.type = 'button';
                dot.className = 'slider-dot';
                dot.setAttribute('aria-label', 'Slide ' + (i + 1));
                dot.addEventListener('click', function () { show(i); start(); });
                dotsBox.appendChild(dot);
                dots.push(dot);
            });
        }
        if (prevBtn) { prevBtn.addEventListener('click', function () { show(current - 1); start(); }); }
        if (nextBtn) { nextBtn.addEventListener('click', function () { show(current + 1); start(); }); }

        // Swipe on touch screens
        var startX = null;
        slider.addEventListener('touchstart', function (e) { startX = e.touches[0].clientX; }, { passive: true });
        slider.addEventListener('touchend', function (e) {
            if (startX === null) { return; }
            var dx = e.changedTouches[0].clientX - startX;
            if (Math.abs(dx) > 40) { show(current + (dx < 0 ? 1 : -1)); start(); }
            startX = null;
        });

        // Pause while hovered / focused, and when the tab is hidden
        slider.addEventListener('mouseenter', stop);
        slider.addEventListener('mouseleave', start);
        slider.addEventListener('focusin', stop);
        slider.addEventListener('focusout', start);
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) { stop(); } else { start(); }
        });

        show(0);
        start();
    });

    // 3. Footer groups: open on desktop, collapsed on phones
    var groups = document.querySelectorAll('.footer-group');
    if (groups.length && window.matchMedia) {
        var mq = window.matchMedia('(max-width: 640px)');
        var apply = function () { groups.forEach(function (g) { g.open = !mq.matches; }); };
        apply();
        if (mq.addEventListener) { mq.addEventListener('change', apply); }
    }

    // 4. PWA Service Worker registration (relative root derived from main.js URL)
    if ('serviceWorker' in navigator) {
        var mainScript = document.querySelector('script[src*="assets/js/main.js"]');
        if (mainScript && mainScript.src) {
            var baseUrl = mainScript.src.replace(/assets\/js\/main\.js(?:\?.*)?$/, '');
            navigator.serviceWorker.register(baseUrl + 'sw.js', { scope: baseUrl }).catch(function () {
                // Silent fallback if unsupported or served on non-HTTPS origin
            });
        }
    }
});

/* Header dropdowns (Login, Support): only one open at a time, close on outside click or Esc */
(function () {
    var drops = document.querySelectorAll('.site-header details.login-dropdown');
    if (!drops.length) { return; }
    drops.forEach(function (d) {
        d.addEventListener('toggle', function () {
            if (!d.open) { return; }
            drops.forEach(function (other) { if (other !== d) { other.open = false; } });
        });
    });
    document.addEventListener('click', function (e) {
        drops.forEach(function (d) { if (d.open && !d.contains(e.target)) { d.open = false; } });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { drops.forEach(function (d) { d.open = false; }); }
    });
})();

/* Help & Tutorials (Team A, 22 Dec): play YouTube videos on the page, instant search. */
(function () {
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.tut-video[data-yt]') : null;
        if (!btn) { return; }
        var id = btn.getAttribute('data-yt');
        if (!/^[A-Za-z0-9_-]{11}$/.test(id)) { return; }
        var frame = document.createElement('iframe');
        frame.className = 'tut-frame';
        frame.src = 'https://www.youtube-nocookie.com/embed/' + id + '?autoplay=1&rel=0';
        frame.title = btn.getAttribute('aria-label') || 'Video';
        frame.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture';
        frame.allowFullscreen = true;
        btn.replaceWith(frame);
    });

    var search = document.querySelector('[data-help-search]');
    var list = document.querySelector('[data-help-list]');
    if (!search || !list) { return; }
    var cards = Array.prototype.slice.call(list.querySelectorAll('.tut-card'));
    var noMatch = document.querySelector('[data-help-nomatch]');
    search.addEventListener('input', function () {
        var q = search.value.trim().toLowerCase();
        var shown = 0;
        cards.forEach(function (card) {
            var hit = q === '' || card.textContent.toLowerCase().indexOf(q) !== -1;
            card.hidden = !hit;
            if (hit) {
                shown++;
                if (q !== '') { var d = card.querySelector('details'); if (d) { d.open = true; } }
            }
        });
        if (noMatch) { noMatch.hidden = shown !== 0; }
    });
})();
