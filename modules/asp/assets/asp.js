(function () {
  'use strict';

  // Admin mobile sidebar toggle
  var navToggle = document.querySelector('[data-asp-nav-toggle]');
  var sidebar = document.getElementById('asp-sidebar');
  if (navToggle && sidebar) {
    navToggle.addEventListener('click', function () {
      sidebar.classList.toggle('open');
    });
  }

  // Dynamic subcategory filtering when a category select changes
  var catSelect = document.querySelector('[data-asp-category]');
  var subSelect = document.querySelector('[data-asp-subcategory]');
  var subDataEl = document.getElementById('asp-subcategories-json');
  if (catSelect && subSelect && subDataEl) {
    var subMap = {};
    try {
      subMap = JSON.parse(subDataEl.textContent || '{}');
    } catch (err) {
      subMap = {};
    }

    var renderSubcategories = function (keepSelected) {
      var catId = catSelect.value;
      var currentVal = keepSelected ? (subSelect.getAttribute('data-selected') || subSelect.value) : '';
      var items = subMap[catId] || [];
      var placeholder = subSelect.getAttribute('data-placeholder') || 'Optional / Select subcategory';

      subSelect.innerHTML = '';
      var defaultOpt = document.createElement('option');
      defaultOpt.value = '';
      defaultOpt.textContent = items.length ? placeholder : 'No subcategories for this category';
      subSelect.appendChild(defaultOpt);

      items.forEach(function (item) {
        var opt = document.createElement('option');
        opt.value = String(item.id);
        opt.textContent = item.name;
        if (String(item.id) === String(currentVal)) {
          opt.selected = true;
        }
        subSelect.appendChild(opt);
      });
      subSelect.disabled = items.length === 0;
    };

    catSelect.addEventListener('change', function () {
      renderSubcategories(false);
    });
    renderSubcategories(true);
  }

  // Numeric-only helper for phone and pincode inputs
  document.querySelectorAll('[data-digits-only]').forEach(function (el) {
    el.addEventListener('input', function () {
      el.value = el.value.replace(/\D+/g, '');
    });
  });

  // Confirmation prompt for sensitive admin actions
  document.querySelectorAll('[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (ev) {
      var msg = form.getAttribute('data-confirm') || 'Are you sure?';
      if (!window.confirm(msg)) {
        ev.preventDefault();
      }
    });
  });
})();
