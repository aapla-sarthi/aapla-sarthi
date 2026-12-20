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
  // Shown in the admin's own confirm box instead of the browser popup. Caught before the
  // form's own listeners, so a page with its own confirm script does not ask twice.
  var box = null;
  function confirmBox() {
    if (box) return box;
    box = document.createElement('dialog');
    box.className = 'confirm-box';
    box.setAttribute('aria-labelledby', 'confirmBoxTitle');
    box.innerHTML = '<h2 id="confirmBoxTitle">Please confirm</h2><p class="confirm-text"></p>'
      + '<div class="confirm-actions"><button type="button" class="btn btn-light" data-no>Cancel</button>'
      + '<button type="button" class="btn" data-yes></button></div>';
    (document.querySelector('.admin-area') || document.body).appendChild(box);
    box.addEventListener('click', function (e) { if (e.target === box) box.close(); });   // click outside = cancel
    box.querySelector('[data-no]').addEventListener('click', function () { box.close(); });
    return box;
  }
  document.addEventListener('submit', function (ev) {
    var form = ev.target, msg = form.getAttribute && form.getAttribute('data-confirm');
    if (!msg) return;
    ev.preventDefault();
    ev.stopImmediatePropagation();
    var by = ev.submitter;
    var label = (by && by.textContent.trim()) || 'Yes, continue';
    var d = confirmBox();
    if (typeof d.showModal !== 'function') {           // very old browser: plain popup
      if (window.confirm(msg)) HTMLFormElement.prototype.submit.call(form);
      return;
    }
    d.querySelector('.confirm-text').textContent = msg;
    var yes = d.querySelector('[data-yes]');
    yes.textContent = label;
    yes.className = 'btn ' + (/delete|remove|reject|suspend|block|cancel|deactivate/i.test(label) ? 'btn-danger' : 'btn-blue');
    yes.onclick = function () {
      d.close();
      if (by && by.name) {                              // keep the clicked button's value
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = by.name; h.value = by.value;
        form.appendChild(h);
      }
      HTMLFormElement.prototype.submit.call(form);
    };
    d.showModal();
    d.querySelector('[data-no]').focus();               // Enter on its own does not confirm
  }, true);

  // Card plan form: the new-series fields only show when "New series" is chosen
  var seriesSel = document.querySelector('[data-new-series-toggle]');
  var seriesNew = document.querySelector('[data-new-series]');
  if (seriesSel && seriesNew) {
    seriesSel.addEventListener('change', function () {
      seriesNew.hidden = seriesSel.value !== '__new';
      if (!seriesNew.hidden) document.getElementById('new_series').focus();
    });
  }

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
