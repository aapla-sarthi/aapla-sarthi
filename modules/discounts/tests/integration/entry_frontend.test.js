// Run with node --test. The page script runs with controlled DOM and fetch substitutes.
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const script = fs.readFileSync(path.join(__dirname, '../../assets/discount.js'), 'utf8');

function element(value = '') {
    return {
        value,
        events: {},
        addEventListener(name, listener) { this.events[name] = listener; },
        focus() { this.focused = true; }
    };
}

function launch({ready = true, respond} = {}) {
    const elements = Object.fromEntries(
        ['action','bill_amount','discount_amount','member_code','asp_code','purchase_reference',
            'card_number','service_delivered','invoice_number','csrf_token','form_token'].map(name => [name, element()])
    );
    Object.assign(elements.csrf_token, {value: 'csrf-value'});
    const ids = Object.fromEntries(
        ['discount-details','grant-status','out-percent','out-payable'].map(name => [name, element()])
    );
    const submit = element();
    const firstChoice = element();
    const calls = [];
    const posts = [];
    const errors = {};
    const form = Object.assign(element(), {
        elements, dataset: {ready: ready ? '1' : '0'},
        action: elements.action, // The radio group can shadow the native form.action property.
        getAttribute(name) { return name === 'action' ? 'entry_process.php' : null; },
        querySelectorAll() { return [firstChoice]; },
        querySelector(selector) {
            if (selector === '.disc-submit') return submit;
            if (selector === 'input[name="action"]') return firstChoice;
            const field = /^\.disc-error\[data-for="([^"]+)"\]$/.exec(selector)[1];
            return (errors[field] ??= element());
        },
        submit() {
            const keys = ['action','form_token','csrf_token'];
            if (!elements.purchase_reference.disabled) keys.push('purchase_reference');
            if (!ids['discount-details'].disabled) {
                keys.push('member_code','asp_code','bill_amount','discount_amount','invoice_number','card_number','service_delivered');
            }
            posts.push(Object.fromEntries(keys.map(key => [key, elements[key].value])));
        }
    });
    const fetch = async (url, init) => {
        calls.push({url, method:init.method, credentials:init.credentials, body:Object.fromEntries(init.body)});
        return respond ? respond() : {
            ok:true, json:async () => ({code:'FORM_READY', form_token:'a'.repeat(64)})
        };
    };
    const win = element();
    vm.runInNewContext(script, {
        document:{getElementById:name => name === 'discount-form' ? form : ids[name]},
        window:win, fetch, URLSearchParams
    });
    function choose(action) {
        elements.action.value = action;
        firstChoice.events.change();
        form.events.input();
    }
    function fill() {
        for (const [key,value] of Object.entries({bill_amount:'100.00', discount_amount:'5.10', member_code:'M-11',
            asp_code:'ASP-22', card_number:'H-123', service_delivered:'Exam'})) elements[key].value = value;
    }
    return {
        elements, ids, submit, calls, posts, errors, choose, fill, form, win,
        click: () => form.events.submit({preventDefault(){}})
    };
}

test('closed production state shows pending choices but cannot request a grant', async () => {
    const page = launch({ready:false});
    page.choose('join');
    assert.equal(page.elements.purchase_reference.disabled,false);
    assert.equal(page.submit.disabled,true);
    await page.click();
    assert.deepEqual(page.calls,[]);
    assert.deepEqual(page.posts,[]);
});

test('missing card is reported before the form requests a grant', async () => {
    const page = launch();
    page.choose('initiate');
    page.fill();
    page.elements.card_number.value = '';
    await page.click();
    assert.equal(page.elements.card_number.focused, true);
    assert.match(page.errors.card_number.textContent, /card used/);
    assert.deepEqual(page.calls, []);
});

test('initiate includes both codes and context fields and omits the selected reference', async () => {
    const page = launch();
    page.choose('initiate');
    page.fill();
    await page.click();
    assert.equal(page.calls.length,1);
    assert.deepEqual(page.calls[0].body,{action:'issue_form_token',csrf_token:'csrf-value'});
    assert.equal(page.calls[0].credentials,'same-origin');
    assert.equal(page.calls[0].url,'entry_process.php');
    assert.deepEqual(page.posts[0],{
        action:'initiate',form_token:'a'.repeat(64),csrf_token:'csrf-value',member_code:'M-11',
        asp_code:'ASP-22',bill_amount:'100.00',discount_amount:'5.10',invoice_number:'',
        card_number:'H-123',service_delivered:'Exam'
    });
});

test('join requires a selected pending reference', async () => {
    const page = launch();
    page.choose('join');
    page.fill();
    await page.click();
    assert.equal(page.calls.length,0);
    assert.equal(page.elements.purchase_reference.focused,true);
    page.elements.purchase_reference.value = 'PUR-'+'b'.repeat(32);
    await page.click();
    assert.equal(page.posts[0].action,'join');
    assert.equal(page.posts[0].purchase_reference,page.elements.purchase_reference.value);
});

test('clarify submits only action and the two tokens', async () => {
    const page = launch();
    page.fill();
    page.choose('clarify');
    await page.click();
    assert.deepEqual(page.posts[0],{action:'clarify',form_token:'a'.repeat(64),csrf_token:'csrf-value'});
});

test('no purchase action is preselected for a fresh form', async () => {
    const page = launch();
    await page.click();
    assert.equal(page.calls.length,0);
    assert.equal(page.errors.action.textContent,'Choose how to identify the purchase.');
});

test('friendly grant limit leaves the form usable and preserves entered data', async () => {
    const page = launch({respond:() => ({
        ok:false,status:429,json:async () => ({code:'FORM_LIMIT',message:'Use an existing form.'})
    })});
    page.choose('initiate');
    page.fill();
    await page.click();
    assert.equal(page.ids['grant-status'].textContent,'Use an existing form.');
    assert.equal(page.elements.bill_amount.value,'100.00');
    assert.equal(page.submit.disabled,false);
    assert.equal(page.posts.length,0);
});

test('a changed draft during token issuance requires a fresh submit with the same grant', async () => {
    let release;
    const page = launch({respond:() => new Promise(resolve => { release = resolve; })});
    page.choose('initiate');
    page.fill();
    const waiting = page.click();
    await page.click();
    assert.equal(page.calls.length,1);
    page.elements.bill_amount.value = '101.00';
    page.form.events.input();
    release({ok:true,json:async () => ({code:'FORM_READY',form_token:'a'.repeat(64)})});
    await waiting;
    assert.equal(page.posts.length,0);
    await page.click();
    assert.equal(page.calls.length,1);
    assert.equal(page.posts[0].bill_amount,'101.00');
});

test('money preview supports full database range and exact paise', () => {
    const page = launch();
    page.choose('initiate');
    page.elements.bill_amount.value = '9999999999.99';
    page.elements.discount_amount.value = '9999999999.98';
    page.elements.discount_amount.events.input();
    assert.equal(page.ids['out-payable'].textContent,'₹ 0.01');
    assert.equal(page.ids['out-percent'].textContent,'100.00 %');
});
