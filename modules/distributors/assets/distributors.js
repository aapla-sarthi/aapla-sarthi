(function () {
  'use strict';

  var navToggle = document.querySelector('[data-nav-toggle]');
  var navMenu = document.getElementById('distNav');
  if (navToggle && navMenu) {
    navToggle.addEventListener('click', function () {
      navMenu.classList.toggle('is-open');
    });
  }

  var presetSelect = document.getElementById('rangePreset');
  var customBox = document.getElementById('customDateFields');
  if (presetSelect && customBox) {
    var syncCustomDates = function () {
      var isCustom = presetSelect.value === 'custom';
      customBox.classList.toggle('is-hidden', !isCustom);
      var inputs = customBox.querySelectorAll('input[type="date"]');
      inputs.forEach(function (inp) {
        inp.required = isCustom;
      });
    };
    presetSelect.addEventListener('change', syncCustomDates);
    syncCustomDates();
  }

  // Optional central advertisement slider rotation
  document.querySelectorAll('[data-ad-slider]').forEach(function (slider) {
    var slides = slider.querySelectorAll('[data-ad-slide]');
    if (slides.length <= 1) return;

    var idx = 0;
    var show = function (next) {
      slides[idx].classList.remove('is-active');
      idx = (next + slides.length) % slides.length;
      slides[idx].classList.add('is-active');
    };

    var prevBtn = slider.querySelector('[data-ad-prev]');
    var nextBtn = slider.querySelector('[data-ad-next]');
    if (prevBtn) prevBtn.addEventListener('click', function () { show(idx - 1); });
    if (nextBtn) nextBtn.addEventListener('click', function () { show(idx + 1); });

    var rawInterval = parseInt(slider.getAttribute('data-ad-interval') || '6000', 10);
    var intervalMs = (!isNaN(rawInterval) && rawInterval >= 2000) ? rawInterval : 6000;
    setInterval(function () { show(idx + 1); }, intervalMs);
  });

  // Multilingual (EN / HI / MR) tutorial video switcher
  var langNames = { en: 'English', hi: 'हिन्दी', mr: 'मराठी' };
  var isDirectVideo = function (url) {
    return /\.(?:mp4|webm|ogg|m4v)(?:[?#].*)?$/i.test(url);
  };
  document.querySelectorAll('[data-tutorial-widget]').forEach(function (widget) {
    var buttons = widget.querySelectorAll('[data-tut-lang]');
    var playerWrap = widget.querySelector('[data-tut-player]');
    var cardTitle = widget.querySelector('[data-tut-card-title]');
    var cardDesc = widget.querySelector('[data-tut-card-desc]');

    buttons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var lang = btn.getAttribute('data-tut-lang') || 'en';
        var title = btn.getAttribute('data-tut-title') || '';
        var desc = btn.getAttribute('data-tut-desc') || '';
        var videoUrl = btn.getAttribute('data-tut-video') || '';
        var duration = btn.getAttribute('data-tut-duration') || '';

        buttons.forEach(function (b) {
          var isMe = b === btn;
          b.classList.toggle('btn-primary', isMe);
          b.classList.toggle('btn-light', !isMe);
          b.setAttribute('aria-pressed', isMe ? 'true' : 'false');
        });

        if (cardTitle) cardTitle.textContent = title;
        if (cardDesc) cardDesc.textContent = desc;

        if (!playerWrap) return;
        if (videoUrl && isDirectVideo(videoUrl)) {
          var existingVideo = playerWrap.querySelector('video');
          if (existingVideo) {
            existingVideo.src = videoUrl;
            existingVideo.play().catch(function () {});
          } else {
            playerWrap.innerHTML = '';
            var v = document.createElement('video');
            v.controls = true;
            v.playsInline = true;
            v.preload = 'metadata';
            v.src = videoUrl;
            playerWrap.appendChild(v);
          }
        } else {
          playerWrap.innerHTML = '';
          var ph = document.createElement('div');
          ph.className = 'tutorial-placeholder';
          var bEl = document.createElement('span');
          bEl.className = 'badge ' + (videoUrl ? 'badge-approved' : 'badge-pending');
          bEl.setAttribute('data-tut-lang-badge', '');
          bEl.textContent = (langNames[lang] || 'English') + ' Video';
          var tEl = document.createElement('strong');
          tEl.setAttribute('data-tut-player-title', '');
          tEl.textContent = title;
          var dEl = document.createElement('small');
          dEl.setAttribute('data-tut-player-desc', '');
          dEl.textContent = desc;
          ph.appendChild(bEl);
          ph.appendChild(tEl);
          ph.appendChild(dEl);
          if (videoUrl && /^https?:\/\//i.test(videoUrl)) {
            var watchLink = document.createElement('a');
            watchLink.className = 'btn btn-primary btn-sm';
            watchLink.href = videoUrl;
            watchLink.target = '_blank';
            watchLink.rel = 'noopener noreferrer';
            watchLink.textContent = 'Watch Video ↗';
            ph.appendChild(watchLink);
          } else if (duration) {
            var mEl = document.createElement('small');
            mEl.textContent = 'Duration: ' + duration + ' · Mobile-friendly 16:9 player';
            ph.appendChild(mEl);
          }
          playerWrap.appendChild(ph);
        }
      });
    });
  });
})();
