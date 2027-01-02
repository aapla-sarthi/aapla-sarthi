/* Team D, Member 1 entry interface. The server independently validates all fields and amounts. */
(function () {
    'use strict';

    const form = document.getElementById('discount-form');
    if (!form) return;

    const fields = form.elements;
    const details = document.getElementById('discount-details');
    const status = document.getElementById('grant-status');
    const submit = form.querySelector('.disc-submit');
    const maxPaise = 999999999999n;
    const ready = form.dataset.ready === '1';
    let submitting = false;
    let revision = 0;

    function toPaise(text) {
        const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(text.trim());
        if (!match) return null;
        const whole = match[1].replace(/^0+/, '');
        if (whole.length > 10) return maxPaise + 1n;
        return BigInt(whole || '0') * 100n + BigInt((match[2] || '').padEnd(2, '0'));
    }

    function formatPaise(amount) {
        return (amount / 100n) + '.' + String(amount % 100n).padStart(2, '0');
    }

    function setError(field, message) {
        form.querySelector('.disc-error[data-for="' + field + '"]').textContent = message;
    }

    function checkAmounts(showEmpty) {
        const bill = toPaise(fields.bill_amount.value);
        const discount = toPaise(fields.discount_amount.value);
        const billError = bill === null ? 'Enter a valid bill amount with up to two decimal places.'
            : bill === 0n ? 'Bill amount must be greater than zero.'
            : bill > maxPaise ? 'Bill amount is too large.' : '';
        const discountError = discount === null ? 'Enter a valid discount amount, or 0 if none.'
            : bill !== null && discount > bill ? 'Discount cannot be more than the bill amount.' : '';
        setError('bill_amount', showEmpty || fields.bill_amount.value.trim() ? billError : '');
        setError('discount_amount', showEmpty || fields.discount_amount.value.trim() ? discountError : '');
        const valid = !billError && !discountError;
        const percentage = valid ? (discount * 20000n + bill) / (2n * bill) : null;
        document.getElementById('out-percent').textContent = valid ? formatPaise(percentage) + ' %' : '—';
        document.getElementById('out-payable').textContent = valid ? '₹ ' + formatPaise(bill - discount) : '—';
        return billError ? fields.bill_amount : discountError ? fields.discount_amount : null;
    }

    function showAction() {
        const action = fields.action.value;
        const write = action === 'initiate' || action === 'join';
        details.hidden = !write;
        details.disabled = !write || !ready;
        fields.purchase_reference.disabled = action !== 'join';
        submit.textContent = write ? 'Submit Discount' : 'Continue';
        for (const field of ['action', 'purchase_reference', 'member_code', 'asp_code', 'card_number']) {
            setError(field, '');
        }
        for (const field of ['action', 'purchase_reference', 'member_code', 'asp_code', 'service_delivered', 'service_date', 'receipt_file']) {
            if (form.querySelector('.disc-error[data-for="' + field + '"]')) {
                setError(field, '');
            }
        }
    }

    async function requestGrant() {
        const response = await fetch(form.getAttribute('action'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {Accept: 'application/json'},
            body: new URLSearchParams({action: 'issue_form_token', csrf_token: fields.csrf_token.value})
        });
        if (response.status === 401 || response.status === 403 || response.redirected) {
            status.textContent = 'Your session changed. Sign in again and reopen discount entry.';
            return false;
        }
        const result = await response.json();
        if (response.ok && result.code === 'FORM_READY' && /^[a-f0-9]{64}$/.test(result.form_token)) {
            fields.form_token.value = result.form_token;
            return true;
        }
        status.textContent = result.code === 'FORM_LIMIT'
            ? result.message : 'The secure form is unavailable. Please try again later.';
        return false;
    }

    form.addEventListener('input', () => { revision += 1; });

    fields.bill_amount.addEventListener('input', () => checkAmounts(false));
    fields.discount_amount.addEventListener('input', () => checkAmounts(false));
    for (const choice of form.querySelectorAll('input[name="action"]')) {
        choice.addEventListener('change', showAction);
    }
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (!ready || submitting) return;

        const action = fields.action.value;
        if (!action) {
            setError('action', 'Choose how to identify the purchase.');
            form.querySelector('input[name="action"]').focus();
            return;
        }

        showAction();
        if (action !== 'clarify') {
            let firstBad = checkAmounts(true);
            for (const field of ['asp_code', 'member_code']) {
                if (!fields[field].value.trim()) {
                    setError(field, 'Enter the code for this participant.');
                    firstBad = fields[field];
                }
            }
            if (!fields.card_number.value.trim()) {
                setError('card_number', 'Enter the H or G card used for this purchase.');
                firstBad = fields.card_number;
            }

            if (fields.receipt_file && fields.receipt_file.files && fields.receipt_file.files.length > 0) {
                const f = fields.receipt_file.files[0];
                const okTypes = ['image/jpeg', 'image/png', 'application/pdf'];
                if (f.size <= 0 || f.size > 5 * 1024 * 1024) {
                    setError('receipt_file', 'Invoice evidence must be 5 MB or smaller.');
                    firstBad = fields.receipt_file;
                } else if (f.type && !okTypes.includes(f.type)) {
                    setError('receipt_file', 'Upload a JPG, PNG, or PDF invoice file.');
                    firstBad = fields.receipt_file;
                }
            }
            if (action === 'join' && !fields.purchase_reference.value) {
                setError('purchase_reference', 'Select a pending purchase.');
                firstBad = fields.purchase_reference;
            }
            if (firstBad) {
                firstBad.focus();
                return;
            }
        }

        const submittedRevision = revision;
        submitting = true;
        submit.disabled = true;
        status.textContent = '';
        try {
            if (fields.form_token.value || await requestGrant()) {
                // Ask for confirmation again if a field changed while the grant was loading.
                if (fields.action.value === action && revision === submittedRevision) {
                    form.submit();
                    return;
                }
                status.textContent = 'Your entry changed. Review the details and submit again.';
            }
        } catch {
            status.textContent = 'The secure form is unavailable. Please try again later.';
        }

        submitting = false;
        submit.disabled = false;
    });
    window.addEventListener('pageshow', function () {
        submitting = false;
        submit.disabled = !ready;
        showAction();
    });
    showAction();
    submit.disabled = !ready;
})();
