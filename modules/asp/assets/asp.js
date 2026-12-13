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

  // ASP directory: category/subcategory and category group filters.
  var searchForm = document.querySelector('[data-asp-live-search]');
  var searchCategory = document.querySelector('[data-search-category]');
  var searchSubcategory = document.querySelector('[data-search-subcategory]');
  var groupSelect = searchForm && searchForm.querySelector('[name="group"]');
  var liveSubMap = {};
  if (subDataEl) { try { liveSubMap = JSON.parse(subDataEl.textContent || '{}'); } catch (err) {} }
  function updateSearchOptions(resetSub) {
    if (!searchForm) return;
    var group = groupSelect ? groupSelect.value : '';
    if (searchCategory) {
      Array.prototype.forEach.call(searchCategory.options, function (option) {
        if (!option.value) return;
        option.hidden = !!group && option.getAttribute('data-group') !== group;
        if (option.hidden && option.selected) searchCategory.value = '';
      });
    }
    if (searchSubcategory && searchCategory) {
      var selected = resetSub ? '' : (searchSubcategory.getAttribute('data-selected') || searchSubcategory.value);
      var items = liveSubMap[searchCategory.value] || [];
      searchSubcategory.innerHTML = '';
      var placeholder = document.createElement('option');
      placeholder.value = '';
      placeholder.textContent = 'All active subcategories';
      searchSubcategory.appendChild(placeholder);
      items.forEach(function (item) {
        var opt = document.createElement('option'); opt.value = String(item.id); opt.textContent = item.name;
        if (String(item.id) === String(selected)) opt.selected = true;
        searchSubcategory.appendChild(opt);
      });
    }
  }
  if (searchForm) {
    updateSearchOptions(false);
    if (groupSelect) groupSelect.addEventListener('change', function () { updateSearchOptions(true); });
    if (searchCategory) searchCategory.addEventListener('change', function () { updateSearchOptions(true); });
    var latInput = searchForm.querySelector('[name="lat"]');
    var lngInput = searchForm.querySelector('[name="lng"]');
    function updateLocationOptions() {
      var valid = latInput && lngInput && latInput.value !== '' && lngInput.value !== '' && Number.isFinite(Number(latInput.value)) && Number(latInput.value) >= -90 && Number(latInput.value) <= 90 && Number(lngInput.value) >= -180 && Number(lngInput.value) <= 180;
      var canCalculate = valid && searchForm.getAttribute('data-provider-coordinates') === '1';
      var distance = searchForm.querySelector('[name="distance"]');
      var sort = searchForm.querySelector('[name="sort"]');
      if (distance) distance.disabled = !canCalculate;
      if (sort) Array.prototype.forEach.call(sort.options, function (o) { if (o.value === 'nearest' || o.value === 'farthest') o.disabled = !canCalculate; });
      var note = searchForm.querySelector('[data-origin-note]');
      if (note) note.textContent = !valid ? 'Enter a valid latitude and longitude to enable distance filtering and nearest/farthest sorting. No location is inferred.' : (!canCalculate ? 'Your search coordinates are valid, but no provider coordinates have been recorded, so distance filtering and sorting are unavailable.' : 'Distances use recorded provider coordinates and your entered search coordinates.');
    }
    if (latInput) latInput.addEventListener('input', updateLocationOptions);
    if (lngInput) lngInput.addEventListener('input', updateLocationOptions);
    searchForm.addEventListener('submit', function (event) {
      if (!window.fetch || !window.DOMParser) return;
      event.preventDefault();
      var submit = searchForm.querySelector('[type="submit"]');
      if (submit) submit.disabled = true;
      var url = new URL(searchForm.action, window.location.href);
      new FormData(searchForm).forEach(function (value, key) { if (value !== '') url.searchParams.set(key, value); });
      url.searchParams.delete('page');
      fetch(url.toString(), { headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(function (r) { if (!r.ok) throw new Error('Search failed'); return r.text(); }).then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var next = doc.getElementById('asp-results');
        var current = document.getElementById('asp-results');
        if (!next || !current) { window.location.href = url.toString(); return; }
        current.innerHTML = next.innerHTML;
        window.history.pushState({}, '', url.toString());
      }).catch(function () { searchForm.submit(); }).finally(function () { if (submit) submit.disabled = false; });
    });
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
