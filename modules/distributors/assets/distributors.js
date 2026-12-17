if ('serviceWorker' in navigator) {
  window.addEventListener('load', function () {
    navigator.serviceWorker.register('../../sw.js').catch(function () {});
  });
}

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

    setInterval(function () { show(idx + 1); }, 6000);
  });
})();
