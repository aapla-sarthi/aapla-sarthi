// Aapla Sarthi Admin — small progressive enhancements (pages work without JS).
(function () {
  // Mobile sidebar toggle
  var toggle = document.querySelector('[data-nav-toggle]');
  var sidebar = document.getElementById('sidebar');
  if (toggle && sidebar) {
    toggle.addEventListener('click', function () {
      toggle.setAttribute('aria-expanded', sidebar.classList.toggle('open') ? 'true' : 'false');
    });
  }

  // Confirm dangerous actions: <form data-confirm="Are you sure?">
  document.addEventListener('submit', function (ev) {
    var msg = ev.target.getAttribute && ev.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) ev.preventDefault();
  });

  // Partner form: only show subcategories belonging to the chosen category
  var cat = document.getElementById('category_id');
  var sub = document.getElementById('subcategory_id');
  if (cat && sub) {
    var filterSubs = function () {
      var c = cat.value;
      Array.prototype.forEach.call(sub.options, function (o) {
        if (!o.value) return;
        var show = o.getAttribute('data-cat') === c;
        o.hidden = !show;
        o.disabled = !show;
        if (!show && o.selected) sub.value = '';
      });
    };
    cat.addEventListener('change', filterSubs);
    filterSubs();
  }

  // Reports: print button, and changing the report reloads its own filters
  document.querySelectorAll('[data-print]').forEach(function (b) {
    b.addEventListener('click', function () { window.print(); });
  });
  document.querySelectorAll('select[data-autosubmit]').forEach(function (sel) {
    sel.addEventListener('change', function () {
      var f = sel.form, other = f.querySelector('[name=filter]');
      if (other) other.value = '';
      f.submit();
    });
  });

  // Image preview before upload: <input type="file" data-preview="imgId">
  document.querySelectorAll('input[type=file][data-preview]').forEach(function (input) {
    input.addEventListener('change', function () {
      var img = document.getElementById(input.getAttribute('data-preview'));
      var f = input.files && input.files[0];
      if (img && f) { img.src = URL.createObjectURL(f); img.hidden = false; }
    });
  });
})();

// Categories page: re-open the subcategory list we were editing.
(function () {
  var m = location.hash.match(/^#cat-(\d+)$/);
  if (!m) return;
  var row = document.getElementById('cat-' + m[1]);
  var d = row && row.querySelector('details');
  if (d) { d.open = true; row.scrollIntoView({ block: 'center' }); }
})();
