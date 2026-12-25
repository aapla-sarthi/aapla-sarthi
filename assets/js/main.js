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

/* Help & Tutorials (Team A, 22 Dec): play YouTube videos inside an on-page modal, instant search. */
(function () {
    var modal = null, modalTitle = null, modalFrame = null;

    function ensureModal() {
        if (modal) { return modal; }
        modal = document.createElement('div');
        modal.id = 'tutVideoModal';
        modal.className = 'tut-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'tutVideoModalTitle');
        modal.hidden = true;
        modal.innerHTML = ''
            + '<div class="tut-modal-backdrop" data-tut-close></div>'
            + '<div class="tut-modal-dialog">'
            +   '<div class="tut-modal-head">'
            +     '<h3 id="tutVideoModalTitle" class="tut-modal-title"></h3>'
            +     '<button type="button" class="tut-modal-close" data-tut-close aria-label="Close video">&times;</button>'
            +   '</div>'
            +   '<div class="tut-modal-body">'
            +     '<iframe class="tut-modal-frame" src="" title="Tutorial video" '
            +       'allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>'
            +   '</div>'
            + '</div>';
        document.body.appendChild(modal);
        modalTitle = modal.querySelector('#tutVideoModalTitle');
        modalFrame = modal.querySelector('.tut-modal-frame');
        modal.addEventListener('click', function (ev) {
            if (ev.target && ev.target.hasAttribute && ev.target.hasAttribute('data-tut-close')) {
                closeModal();
            }
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && modal && !modal.hidden) { closeModal(); }
        });
        return modal;
    }

    function openModal(id, title) {
        ensureModal();
        modalTitle.textContent = title || 'Tutorial Video';
        modalFrame.src = 'https://www.youtube-nocookie.com/embed/' + id + '?rel=0&modestbranding=1&autoplay=1';
        modalFrame.title = title || 'Tutorial Video';
        modal.hidden = false;
        document.body.classList.add('tut-modal-open');
    }

    function closeModal() {
        if (!modal) { return; }
        modalFrame.src = '';
        modal.hidden = true;
        document.body.classList.remove('tut-modal-open');
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-yt]') : null;
        if (!btn) { return; }
        var id = (btn.getAttribute('data-yt') || '').trim();
        if (!/^[A-Za-z0-9_-]{11}$/.test(id)) { return; }
        e.preventDefault();
        openModal(id, btn.getAttribute('data-yt-title') || btn.getAttribute('aria-label') || 'Tutorial Video');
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
