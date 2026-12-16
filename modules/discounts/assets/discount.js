/* modules/discounts/assets/discount.js (Team D)
   Live percentage and payable amount, plus basic checks before submit.
   Display only: the SERVER recalculates and validates everything again.
   All maths is in whole paise (integers), the same as the PHP side. */
(function () {
    'use strict';

    var form = document.getElementById('discount-form');
    if (!form) { return; }

    var billInput = form.elements['bill_amount'];
    var discInput = form.elements['discount_amount'];
    var outPercent = document.getElementById('out-percent');
    var outPayable = document.getElementById('out-payable');
    var submitBtn = form.querySelector('.disc-submit');
    var DASH = '\u2014';
    var MAX_PAISE = 9999999999; // 99999999.99, the size of the database column

    // "1234.50" -> 123450. Returns null if the text is not a valid amount.
    function toPaise(text) {
        text = String(text).trim();
        if (!/^\d+(\.\d{1,2})?$/.test(text)) { return null; }
        var parts = text.split('.');
        var paise = parts[1] ? parseInt((parts[1] + '0').slice(0, 2), 10) : 0;
        return parseInt(parts[0], 10) * 100 + paise;
    }

    // 123450 -> "1234.50"
    function fromPaise(p) {
        return Math.floor(p / 100) + '.' + ('0' + (p % 100)).slice(-2);
    }

    function setError(name, message) {
        var el = form.querySelector('.disc-error[data-for="' + name + '"]');
        if (el) { el.textContent = message || ''; }
    }

    // Checks the two amounts. Returns {ok, bill, disc} (paise).
    // showEmpty = true on submit, so empty fields are reported too.
    function checkAmounts(showEmpty) {
        var ok = true;
        var billText = billInput.value.trim();
        var discText = discInput.value.trim();
        var bill = toPaise(billText);
        var disc = toPaise(discText);
        var msgBill = '';
        var msgDisc = '';

        if (billText === '') {
            if (showEmpty) { msgBill = 'Enter the bill amount.'; }
            ok = false;
        } else if (bill === null) {
            msgBill = 'Enter a valid amount: digits only, up to 2 decimals.';
            ok = false;
        } else if (bill <= 0) {
            msgBill = 'Bill amount must be greater than 0.';
            ok = false;
        } else if (bill > MAX_PAISE) {
            msgBill = 'Bill amount is too large.';
            ok = false;
        }

        if (discText === '') {
            if (showEmpty) { msgDisc = 'Enter the discount amount (0 if none).'; }
            ok = false;
        } else if (disc === null) {
            msgDisc = 'Enter a valid amount: digits only, up to 2 decimals.';
            ok = false;
        } else if (bill !== null && bill > 0 && disc > bill) {
            msgDisc = 'Discount cannot be more than the bill amount.';
            ok = false;
        }

        setError('bill_amount', msgBill);
        setError('discount_amount', msgDisc);
        return { ok: ok, bill: bill, disc: disc };
    }

    // Updates the two live lines.
    function updateLive() {
        var r = checkAmounts(false);
        if (!r.ok) {
            outPercent.textContent = DASH;
            outPayable.textContent = DASH;
            return;
        }
        // percent = disc / bill * 100, rounded half up to 2 decimals, integers only
        var hundredths = Math.floor((r.disc * 20000 + r.bill) / (2 * r.bill));
        outPercent.textContent = fromPaise(hundredths) + ' %';
        outPayable.textContent = '\u20B9 ' + fromPaise(r.bill - r.disc);
    }

    billInput.addEventListener('input', updateLive);
    discInput.addEventListener('input', updateLive);

    // Clear errors when the purchase choice changes (initiate / join)
    var modes = form.querySelectorAll('input[name="action"]');
    for (var i = 0; i < modes.length; i++) {
        modes[i].addEventListener('change', function () {
            setError('asp_code', '');
            setError('member_code', '');
            setError('purchase_reference', '');
        });
    }

    form.addEventListener('submit', function (e) {
        var r = checkAmounts(true);
        var firstBad = r.ok ? null : (billInput.value.trim() === '' || toPaise(billInput.value) === null ? billInput : discInput);

        var mode = form.elements['action'].value;           // "initiate" or "join"
        var other = form.elements['asp_code'] || form.elements['member_code'];
        setError('asp_code', '');
        setError('member_code', '');
        setError('purchase_reference', '');

        if (mode === 'join') {
            var sel = form.elements['purchase_reference'];
            if (!sel.value) {
                setError('purchase_reference', 'Select a pending purchase.');
                firstBad = sel;
            }
        } else if (other && other.value.trim() === '') {
            setError(other.name, 'This field is required.');
            firstBad = other;
        }

        if (firstBad) {
            e.preventDefault();
            firstBad.focus();
            return;
        }
        // Stop double clicks (the server also blocks duplicates with form_token)
        setTimeout(function () { submitBtn.disabled = true; }, 0);
    });

    // If the user comes back with the Back button, enable the button again
    window.addEventListener('pageshow', function () { submitBtn.disabled = false; });
})();
