/**
 * Aapla Sarthi – Cards Module UI Interactions (Team B – Member 1)
 * Progressive enhancement for forms, photo preview, password toggles, and
 * live fee/age helpers. Never alters form actions, input names, or CSRF tokens.
 */
(function () {
    'use strict';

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
            btn.textContent = isHidden ? 'Hide' : 'Show';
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

    // 3. Paid Card Tier Selector + Live Fee Summary Box (register.php)
    var tierCards = document.querySelectorAll('[data-tier]');
    var feeBox = document.getElementById('feeSummaryBox');
    var feePlanName = document.getElementById('feePlanName');
    var feeSeries = document.getElementById('feeSeries');
    var feeTotal = document.getElementById('feeTotal');
    var submitBtnLabel = document.getElementById('registerSubmitBtn');

    var tierSelector = document.querySelector('.as-tier-selector');
    var tierFees = {
        health: (tierSelector && tierSelector.getAttribute('data-fee-health')) || '120',
        gold: (tierSelector && tierSelector.getAttribute('data-fee-gold')) || '200'
    };

    function syncTierUi(selectedValue) {
        var isGold = selectedValue === 'gold';
        var feeLabel = '₹' + (isGold ? tierFees.gold : tierFees.health);
        tierCards.forEach(function (card) {
            var radio = card.querySelector('input[type="radio"]');
            var active = radio && radio.checked;
            card.classList.toggle('is-selected', Boolean(active));
        });
        if (feeBox) {
            feeBox.classList.toggle('is-gold', isGold);
        }
        if (feePlanName) {
            feePlanName.textContent = isGold ? 'Aapla Suvidha Gold Card' : 'Aapla Suvidha Health Card';
        }
        if (feeSeries) {
            feeSeries.textContent = isGold ? 'G-Series (Healthcare + General)' : 'H-Series (Healthcare Only)';
        }
        if (feeTotal) {
            feeTotal.textContent = feeLabel;
        }
        if (submitBtnLabel) {
            submitBtnLabel.textContent = 'Proceed to Payment (' + feeLabel + ')';
        }
    }

    if (tierCards.length) {
        var initialChecked = document.querySelector('input[name="card_type"]:checked');
        syncTierUi(initialChecked ? initialChecked.value : 'health');

        tierCards.forEach(function (card) {
            var radio = card.querySelector('input[type="radio"]');
            if (!radio) {
                return;
            }
            radio.addEventListener('change', function () {
                if (radio.checked) {
                    syncTierUi(radio.value);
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
                photoPreviewBox.innerHTML = '<span>No Photo</span>';
                if (photoFileInfo) { photoFileInfo.textContent = 'Accepted: JPEG, PNG, or WebP up to 2 MB.'; }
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
                copySurveyBtn.textContent = 'Copied!';
                setTimeout(function () {
                    copySurveyBtn.textContent = 'Copy Code';
                }, 2000);
            }).catch(function () {});
        });
    }
})();
