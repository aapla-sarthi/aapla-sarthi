/**
 * Aapla Sarthi – Cards Module UI Interactions (Team B – Member 1)
 * Progressive enhancement for forms, photo preview, password toggles, and
 * live fee/age helpers. Never alters form actions, input names, or CSRF tokens.
 */
(function () {
    'use strict';

    var labels = JSON.parse(document.currentScript.dataset.labels || '{}');

    // 1. Show / Hide Password Toggles (login.php, register.php)
    document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
        var targetId = btn.getAttribute('data-toggle-password');
        var input = targetId ? document.getElementById(targetId) : null;
        if (!input) {
            return;
        }
        btn.addEventListener('click', function () {
            var isHidden = input.type === 'password';
            input.type = isHidden ? 'text' : 'password';
            btn.textContent = isHidden ? (labels.hide || 'Hide') : (labels.show || 'Show');
            btn.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
        });
    });

    // 2. Numeric-only cleanup on mobile & pincode inputs
    document.querySelectorAll('[data-digits-only]').forEach(function (input) {
        input.addEventListener('input', function () {
            var cleaned = input.value.replace(/\D+/g, '');
            if (input.value !== cleaned) {
                input.value = cleaned;
            }
        });
    });

    // 3. Paid Membership Plan Selector + Live Fee Summary Box (register.php)
    var tierCards = document.querySelectorAll('[data-tier]');
    var feeBox = document.getElementById('feeSummaryBox');
    var feePlanName = document.getElementById('feePlanName');
    var feeSeries = document.getElementById('feeSeries');
    var feeCategories = document.getElementById('feeCategories');
    var feeTotal = document.getElementById('feeTotal');
    var submitBtnLabel = document.getElementById('registerSubmitBtn');
    var cardTypeHidden = document.getElementById('selectedCardTypeInput');

    function syncTierUi() {
        var activeCard = null;
        tierCards.forEach(function (card) {
            var radio = card.querySelector('input[type="radio"]');
            var active = Boolean(radio && radio.checked);
            card.classList.toggle('is-selected', active);
            if (active) {
                activeCard = card;
            }
        });

        if (!activeCard) {
            return;
        }

        var cardType = activeCard.getAttribute('data-card-type') || 'health';
        var isGold = cardType === 'gold';
        var planName = activeCard.getAttribute('data-plan-name') || 'Aapla Suvidha Plan';
        var planPrice = activeCard.getAttribute('data-plan-price') || '50';
        var planSeries = activeCard.getAttribute('data-plan-series') || 'H-Series';
        var planCategories = activeCard.getAttribute('data-plan-categories') || '';

        if (cardTypeHidden) {
            cardTypeHidden.value = cardType;
        }
        if (feeBox) {
            feeBox.classList.toggle('is-gold', isGold);
        }
        if (feePlanName) {
            feePlanName.textContent = planName;
        }
        if (feeSeries) {
            feeSeries.textContent = planSeries;
        }
        if (feeCategories && planCategories) {
            feeCategories.textContent = planCategories;
        }
        if (feeTotal) {
            feeTotal.textContent = '₹' + planPrice;
        }
        if (submitBtnLabel) {
            submitBtnLabel.textContent = (labels.review || 'Review & Confirm Registration (₹') + planPrice + ')';
        }
    }

    document.querySelectorAll('input[name="payment_method"]').forEach(function (pm) {
        pm.addEventListener('change', function () {
            document.querySelectorAll('input[name="payment_method"]').forEach(function (other) {
                var box = other.closest('.as-tier-option');
                if (box) {
                    box.classList.toggle('is-selected', other.checked);
                }
            });
        });
    });

    if (tierCards.length) {
        syncTierUi();

        tierCards.forEach(function (card) {
            var radio = card.querySelector('input[type="radio"]');
            if (!radio) {
                return;
            }
            radio.addEventListener('change', function () {
                if (radio.checked) {
                    syncTierUi();
                }
            });
        });
    }

    // 4. Photograph Upload Live Thumbnail Preview + 2 MB Limit Note (register.php)
    var photoInput = document.getElementById('photograph');
    var photoPreviewBox = document.getElementById('photoPreviewBox');
    var photoFileInfo = document.getElementById('photoFileInfo');
    var photoSizeWarn = document.getElementById('photoSizeWarn');

    if (photoInput && photoPreviewBox) {
        photoInput.addEventListener('change', function () {
            var file = photoInput.files && photoInput.files[0] ? photoInput.files[0] : null;
            if (!file) {
                var emptyPhoto = document.createElement('span');
                emptyPhoto.textContent = labels.noPhoto || 'No Photo';
                photoPreviewBox.replaceChildren(emptyPhoto);
                if (photoFileInfo) { photoFileInfo.textContent = (labels.accepted || 'Accepted: JPEG, PNG, or WebP up to 2 MB.'); }
                if (photoSizeWarn) { photoSizeWarn.classList.add('as-hidden'); }
                return;
            }

            var sizeMb = (file.size / (1024 * 1024)).toFixed(2);
            if (photoFileInfo) {
                photoFileInfo.textContent = file.name + ' (' + sizeMb + ' MB)';
            }
            if (photoSizeWarn) {
                photoSizeWarn.classList.toggle('as-hidden', file.size <= 2 * 1024 * 1024);
            }

            if (file.type && file.type.indexOf('image/') === 0) {
                var reader = new FileReader();
                reader.onload = function (ev) {
                    var img = document.createElement('img');
                    img.src = String(ev.target && ev.target.result ? ev.target.result : '');
                    img.alt = 'Selected photograph preview';
                    photoPreviewBox.innerHTML = '';
                    photoPreviewBox.appendChild(img);
                };
                reader.readAsDataURL(file);
            }
        });
    }

    // 5. Copy Survey Code button on free_registration.php receipt
    var copySurveyBtn = document.getElementById('copySurveyCodeBtn');
    if (copySurveyBtn) {
        copySurveyBtn.addEventListener('click', function () {
            var code = copySurveyBtn.getAttribute('data-copy-code') || '';
            if (!code || !navigator.clipboard) {
                return;
            }
            navigator.clipboard.writeText(code).then(function () {
                copySurveyBtn.textContent = (labels.copied || 'Copied!');
                setTimeout(function () {
                    copySurveyBtn.textContent = (labels.copy || 'Copy Code');
                }, 2000);
            }).catch(function () {});
        });
    }

    // 6. Request New Tie-up Modal (index.php)
    document.querySelectorAll('[data-open-modal]').forEach(function (trigger) {
        trigger.addEventListener('click', function () {
            var modalId = trigger.getAttribute('data-open-modal');
            var modal = modalId ? document.getElementById(modalId) : null;
            if (!modal) {
                return;
            }
            modal.classList.remove('as-hidden');
            var firstInput = modal.querySelector('input, select');
            if (firstInput) {
                firstInput.focus();
            }
        });
    });

    document.querySelectorAll('[data-close-modal]').forEach(function (closer) {
        closer.addEventListener('click', function () {
            var modalId = closer.getAttribute('data-close-modal');
            var modal = modalId ? document.getElementById(modalId) : null;
            if (modal) {
                modal.classList.add('as-hidden');
            }
        });
    });

    var tieupForm = document.getElementById('tieupRequestForm');
    var tieupSuccess = document.getElementById('tieupSuccessMsg');
    if (tieupForm) {
        tieupForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (tieupSuccess) {
                tieupSuccess.classList.remove('as-hidden');
            }
            tieupForm.reset();
        });
    }

    // 7. Discount Visit Auto-Calculation (dashboard.php)
    var discBill = document.getElementById('discBillAmount');
    var discPct = document.getElementById('discPercent');
    var discPrevAmt = document.getElementById('discPreviewAmount');
    var discPrevPay = document.getElementById('discPreviewPayable');

    function updateDiscountPreview() {
        if (!discBill || !discPct || !discPrevAmt || !discPrevPay) {
            return;
        }
        var bill = parseFloat(discBill.value);
        var pct = parseFloat(discPct.value);
        if (isNaN(bill) || bill < 0) { bill = 0; }
        if (isNaN(pct) || pct < 0) { pct = 0; }
        if (pct > 100) { pct = 100; }

        var discAmt = Math.round(bill * (pct / 100) * 100) / 100;
        var payable = Math.max(0, Math.round((bill - discAmt) * 100) / 100);

        discPrevAmt.textContent = '₹' + discAmt.toFixed(2);
        discPrevPay.textContent = '₹' + payable.toFixed(2);
    }

    if (discBill && discPct) {
        discBill.addEventListener('input', updateDiscountPreview);
        discPct.addEventListener('input', updateDiscountPreview);
        updateDiscountPreview();
    }
})();
