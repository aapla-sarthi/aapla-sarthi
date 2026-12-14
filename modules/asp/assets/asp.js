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
  var subHintEl = document.getElementById('hint-subcategory_id');
  if (catSelect && subSelect && subDataEl) {
    var subMap = {};
    try {
      subMap = JSON.parse(subDataEl.textContent || '{}');
    } catch (err) {
      subMap = {};
    }

    var updateSubcategoryHint = function (catId, count) {
      if (!subHintEl) {
        return;
      }
      var nextText;
      if (!catId) {
        nextText = 'Select a category first to check if subcategories are available.';
      } else if (count === 0) {
        nextText = 'No subcategories apply to this category. You may leave this blank.';
      } else {
        nextText = 'Optional: choose from ' + count + ' available subcategor' + (count === 1 ? 'y' : 'ies') + '.';
      }
      if (subHintEl.textContent !== nextText) {
        subHintEl.textContent = nextText;
      }
    };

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

      var matched = false;
      items.forEach(function (item) {
        var opt = document.createElement('option');
        opt.value = String(item.id);
        opt.textContent = item.name;
        if (String(item.id) === String(currentVal)) {
          opt.selected = true;
          matched = true;
        }
        subSelect.appendChild(opt);
      });

      if (!matched) {
        subSelect.value = '';
      }
      subSelect.disabled = items.length === 0;
      updateSubcategoryHint(catId, items.length);
    };

    catSelect.addEventListener('change', function () {
      subSelect.removeAttribute('data-selected');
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

  // Scoped client-side validation & UX enhancements for ASP application form
  var applyForm = document.querySelector('form[data-asp-apply-form]');
  if (applyForm) {
    var fieldNames = [
      'business_name',
      'category_id',
      'subcategory_id',
      'contact_person',
      'email',
      'contact_number',
      'alt_contact',
      'address',
      'pincode'
    ];
    var touched = {};
    var summaryActive = false;
    var lastSummaryKey = '';
    var isSubmitting = false;
    var summaryEl = document.getElementById('asp-error-summary');
    var submitStatusEl = document.getElementById('asp-submit-status');
    var submitBtn = applyForm.querySelector('button[type="submit"]');
    var originalBtnText = submitBtn ? submitBtn.textContent : '';

    var getField = function (name) {
      return applyForm.querySelector('[name="' + name + '"]');
    };

    var getFieldLabel = function (name) {
      var el = getField(name);
      if (!el || !el.id) {
        return name;
      }
      var label = applyForm.querySelector('label[for="' + el.id + '"]');
      if (!label) {
        return name;
      }
      var clone = label.cloneNode(true);
      clone.querySelectorAll('.req').forEach(function (reqEl) {
        if (reqEl.parentNode) {
          reqEl.parentNode.removeChild(reqEl);
        }
      });
      return (clone.textContent || '').replace(/\s+/g, ' ').trim() || name;
    };

    var getInvalidFields = function () {
      var invalid = [];
      fieldNames.forEach(function (name) {
        var el = getField(name);
        if (!el) {
          return;
        }
        if (el.classList.contains('is-invalid') || document.getElementById('err-' + name)) {
          invalid.push({ name: name, el: el, label: getFieldLabel(name) });
        }
      });
      return invalid;
    };

    var renderErrorSummary = function () {
      if (!summaryEl) {
        return [];
      }
      var invalid = getInvalidFields();
      if (!invalid.length) {
        lastSummaryKey = '';
        summaryEl.innerHTML = '';
        summaryEl.hidden = true;
        summaryActive = false;
        return invalid;
      }

      var nextKey = invalid.map(function (item) {
        return item.name;
      }).join(',');
      if (nextKey === lastSummaryKey && !summaryEl.hidden) {
        return invalid;
      }
      lastSummaryKey = nextKey;

      summaryEl.innerHTML = '';
      var title = document.createElement('p');
      title.id = 'asp-error-summary-title';
      title.className = 'asp-error-summary-title';
      title.textContent = 'Please review and fix ' + invalid.length + ' highlighted field(s) before submitting.';
      summaryEl.appendChild(title);

      var list = document.createElement('ul');
      list.className = 'asp-error-summary-list';
      invalid.forEach(function (item) {
        var li = document.createElement('li');
        var link = document.createElement('a');
        link.href = '#' + item.el.id;
        link.textContent = item.label;
        link.addEventListener('click', function (ev) {
          ev.preventDefault();
          item.el.focus({ preventScroll: true });
          item.el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
        li.appendChild(link);
        list.appendChild(li);
      });
      summaryEl.appendChild(list);
      summaryEl.hidden = false;
      return invalid;
    };

    var focusErrorTarget = function (invalidList) {
      if (invalidList.length > 1 && summaryEl && !summaryEl.hidden) {
        summaryEl.focus({ preventScroll: true });
        summaryEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
      } else if (invalidList.length) {
        invalidList[0].el.focus({ preventScroll: true });
        invalidList[0].el.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    };

    var digitsOnly = function (val) {
      return String(val || '').replace(/\D+/g, '');
    };

    var effectiveCrlfLength = function (val) {
      return String(val || '').replace(/\r?\n/g, '\r\n').length;
    };

    // Restore submit button, status message, and aria-busy state if user returns via browser back-forward cache
    window.addEventListener('pageshow', function () {
      isSubmitting = false;
      applyForm.removeAttribute('aria-busy');
      if (submitStatusEl) {
        submitStatusEl.textContent = '';
      }
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.textContent = originalBtnText;
      }
    });

    // Address live character counter (0 / 400 characters)
    var addressEl = getField('address');
    var addressMax = addressEl ? parseInt(addressEl.getAttribute('maxlength') || '400', 10) : 400;
    var addressCounter = null;

    var updateAddressCounter = function () {
      if (!addressEl || !addressCounter) {
        return;
      }
      var len = effectiveCrlfLength(addressEl.value);
      addressCounter.textContent = len + ' / ' + addressMax + ' characters';
      if (len >= addressMax) {
        addressCounter.style.color = 'var(--asp-bad, #b3261e)';
        addressCounter.style.fontWeight = '600';
      } else if (len >= Math.floor(addressMax * 0.85)) {
        addressCounter.style.color = 'var(--asp-warn, #a15c00)';
        addressCounter.style.fontWeight = '600';
      } else {
        addressCounter.style.color = '';
        addressCounter.style.fontWeight = '';
      }
    };

    if (addressEl) {
      addressCounter = document.createElement('p');
      addressCounter.className = 'asp-hint asp-char-count';
      addressCounter.id = 'count-address';
      var addrHint = document.getElementById('hint-address');
      if (addrHint && addrHint.parentNode) {
        addrHint.insertAdjacentElement('afterend', addressCounter);
      } else if (addressEl.parentNode) {
        addressEl.insertAdjacentElement('afterend', addressCounter);
      }
      updateAddressCounter();
      addressEl.addEventListener('input', updateAddressCounter);
    }

    var syncAriaDescribedBy = function (el, errId, show) {
      var raw = (el.getAttribute('aria-describedby') || '').trim();
      var tokens = raw ? raw.split(/\s+/) : [];
      var idx = tokens.indexOf(errId);
      if (show && idx === -1) {
        tokens.push(errId);
      } else if (!show && idx !== -1) {
        tokens.splice(idx, 1);
      }
      if (tokens.length) {
        el.setAttribute('aria-describedby', tokens.join(' '));
      } else {
        el.removeAttribute('aria-describedby');
      }
    };

    var setFieldError = function (name, message) {
      var el = getField(name);
      if (!el) {
        return;
      }
      var errId = 'err-' + name;
      var errEl = document.getElementById(errId);

      if (message) {
        el.classList.add('is-invalid');
        el.setAttribute('aria-invalid', 'true');
        if (!errEl) {
          errEl = document.createElement('p');
          errEl.className = 'asp-field-err';
          errEl.id = errId;
          var container = el.parentNode;
          if (container) {
            container.appendChild(errEl);
          }
        }
        errEl.textContent = message;
        syncAriaDescribedBy(el, errId, true);
      } else {
        el.classList.remove('is-invalid');
        el.removeAttribute('aria-invalid');
        if (errEl && errEl.parentNode) {
          errEl.parentNode.removeChild(errEl);
        }
        syncAriaDescribedBy(el, errId, false);
      }

      if (summaryActive) {
        renderErrorSummary();
      }
    };

    var validators = {
      business_name: function (val) {
        var trimmed = val.trim();
        if (!trimmed || trimmed.length > 150) {
          return 'Enter a valid business name (up to 150 characters).';
        }
        return '';
      },
      category_id: function (val) {
        if (!val || parseInt(val, 10) <= 0) {
          return 'Select a business category.';
        }
        return '';
      },
      subcategory_id: function (val, el) {
        if (!val) {
          return '';
        }
        if (el.disabled) {
          return 'Selected subcategory does not match the chosen category.';
        }
        var validOption = Array.prototype.some.call(el.options, function (opt) {
          return opt.value !== '' && opt.value === String(val);
        });
        return validOption ? '' : 'Selected subcategory does not match the chosen category.';
      },
      contact_person: function (val) {
        var trimmed = val.trim();
        if (!trimmed || trimmed.length > 120) {
          return 'Enter the contact person name (up to 120 characters).';
        }
        return '';
      },
      contact_number: function (val) {
        var digits = digitsOnly(val);
        if (!/^[6-9]\d{9}$/.test(digits)) {
          return 'Enter a valid 10-digit primary mobile number.';
        }
        return '';
      },
      alt_contact: function (val) {
        var digits = digitsOnly(val);
        if (!digits) {
          return '';
        }
        if (!/^\d{10}$/.test(digits)) {
          return 'Alternate phone must be a 10-digit number.';
        }
        var primaryEl = getField('contact_number');
        var primaryDigits = primaryEl ? digitsOnly(primaryEl.value) : '';
        if (primaryDigits && digits === primaryDigits) {
          return 'Alternate phone must be different from the primary phone.';
        }
        return '';
      },
      email: function (val) {
        var trimmed = val.trim();
        if (!trimmed || trimmed.length > 150 || !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(trimmed)) {
          return 'Enter a valid business email address.';
        }
        return '';
      },
      address: function (val) {
        var trimmed = val.trim();
        if (!trimmed || effectiveCrlfLength(trimmed) > addressMax) {
          return 'Enter the complete business address (up to 400 characters).';
        }
        return '';
      },
      pincode: function (val) {
        var digits = digitsOnly(val);
        if (!/^[1-9]\d{5}$/.test(digits)) {
          return 'Enter a valid 6-digit pincode.';
        }
        return '';
      }
    };

    var validateField = function (name) {
      var el = getField(name);
      var rule = validators[name];
      if (!el || !rule) {
        return true;
      }
      var errMsg = rule(el.value, el);
      setFieldError(name, errMsg);
      return errMsg === '';
    };

    // Preserve any server-rendered errors as already touched so editing clears them cleanly
    fieldNames.forEach(function (name) {
      var el = getField(name);
      if (!el) {
        return;
      }
      if (el.classList.contains('is-invalid') || document.getElementById('err-' + name)) {
        touched[name] = true;
      }

      el.addEventListener('blur', function () {
        touched[name] = true;
        validateField(name);
        if (name === 'contact_number') {
          var altEl = getField('alt_contact');
          if (altEl && (touched.alt_contact || altEl.value.trim() !== '')) {
            validateField('alt_contact');
          }
        }
      });

      var onEdit = function () {
        if (touched[name]) {
          validateField(name);
        }
        if (name === 'contact_number') {
          var altEl = getField('alt_contact');
          if (altEl && (touched.alt_contact || altEl.classList.contains('is-invalid'))) {
            validateField('alt_contact');
          }
        }
      };

      el.addEventListener('input', onEdit);
      if (el.tagName === 'SELECT') {
        el.addEventListener('change', function () {
          touched[name] = true;
          validateField(name);
          if (name === 'category_id') {
            touched.subcategory_id = false;
            setFieldError('subcategory_id', '');
          }
        });
      }
    });

    applyForm.addEventListener('submit', function (ev) {
      if (isSubmitting) {
        ev.preventDefault();
        return;
      }

      var firstInvalid = null;
      fieldNames.forEach(function (name) {
        touched[name] = true;
        if (!validateField(name) && !firstInvalid) {
          firstInvalid = getField(name);
        }
      });

      if (firstInvalid) {
        ev.preventDefault();
        summaryActive = true;
        focusErrorTarget(renderErrorSummary());
        return;
      }

      isSubmitting = true;
      applyForm.setAttribute('aria-busy', 'true');
      if (submitStatusEl) {
        submitStatusEl.textContent = 'Submitting your application, please wait...';
      }
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Submitting...';
      }
    });

    // Server-side error recovery on page reload
    var generalAlert = document.querySelector('.asp-apply-shell > .asp-alert-error[role="alert"]');
    if (generalAlert) {
      if (!generalAlert.hasAttribute('tabindex')) {
        generalAlert.setAttribute('tabindex', '-1');
      }
      generalAlert.focus({ preventScroll: true });
      generalAlert.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } else {
      var serverInvalid = getInvalidFields();
      if (serverInvalid.length) {
        summaryActive = true;
        focusErrorTarget(renderErrorSummary());
      }
    }
  }
})();
