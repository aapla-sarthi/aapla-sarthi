// Aapla Sarthi Admin — small progressive enhancements (pages work without JS).
if ('serviceWorker' in navigator) {
  window.addEventListener('load', function () {
    navigator.serviceWorker.register('../../sw.js').catch(function () {});
  });
}

(function () {
  // Mobile sidebar toggle
  var toggle = document.querySelector('[data-nav-toggle]');
  var sidebar = document.getElementById('sidebar');
  if (toggle && sidebar) {
    toggle.addEventListener('click', function () { sidebar.classList.toggle('open'); });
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

  // Logo preview
  var logo = document.getElementById('logo');
  var preview = document.getElementById('logo-preview');
  if (logo && preview) {
    logo.addEventListener('change', function () {
      var f = logo.files && logo.files[0];
      if (f) { preview.src = URL.createObjectURL(f); preview.hidden = false; }
    });
  }
})();

// Categories page: re-open the subcategory list we were editing.
(function () {
  var m = location.hash.match(/^#cat-(\d+)$/);
  if (!m) return;
  var row = document.getElementById('cat-' + m[1]);
  var d = row && row.querySelector('details');
  if (d) { d.open = true; row.scrollIntoView({ block: 'center' }); }
})();
