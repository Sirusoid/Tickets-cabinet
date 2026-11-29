'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const vm = require('node:vm');

class Element {
    constructor() {
        this.value = '';
        this.style = {};
        this.attributes = {};
        this.listeners = {};
        this.classList = { add() {}, remove() {}, contains() { return false; } };
        this.hidden = false;
        this.disabled = false;
        this.checked = false;
    }

    addEventListener(type, handler) {
        (this.listeners[type] ||= []).push(handler);
    }

    dispatch(type) {
        for (const handler of this.listeners[type] || []) {
            handler.call(this, { preventDefault() {}, stopPropagation() {} });
        }
    }

    setAttribute(name, value) { this.attributes[name] = value; }
    appendChild() {}
}

async function main() {
    const ids = [
        'bccPaymentModal', 'bccCartList', 'bccGeneralAdmissionQuantity',
        'bccPayBtn', 'bccError', 'bccCustomerName', 'bccCustomerPhone',
        'bccCustomerEmail', 'bccEmailError', 'bccConsentData', 'bccConsentPayment'
    ];
    const elements = Object.fromEntries(ids.map(id => [id, new Element()]));
    const close = new Element();
    const backdrop = new Element();
    const document = {
        getElementById(id) { return elements[id] || null; },
        querySelector(selector) {
            if (selector === '.bcc-modal-close') return close;
            if (selector === '.bcc-modal-backdrop') return backdrop;
            return null;
        },
        querySelectorAll() { return []; },
        createElement() { return new Element(); },
        addEventListener() {}
    };
    const requests = [];
    const window = {
        bccPaymentConfig: { ajaxUrl: '/payment', seatsAjaxUrl: '/seats', currencySymbol: '₸' },
        clearTimeout,
        setTimeout
    };
    const context = {
        window, document, setTimeout, clearTimeout,
        fetch(url, options) {
            requests.push({ url, options });
            if (url.startsWith('/seats')) {
                return Promise.resolve({ json: () => Promise.resolve({
                    success: true,
                    general_admission: true,
                    session: { id: 1, capacity: 2, base_price: 1000 }
                }) });
            }
            return Promise.resolve({ json: () => Promise.resolve({ success: false, message: 'Test' }) });
        }
    };
    const script = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', 'bcc-payment-modal.js'), 'utf8');
    vm.runInNewContext(script, context);

    elements.bccCustomerName.value = 'Покупатель';
    elements.bccCustomerPhone.value = '+77001234567';
    elements.bccConsentData.checked = true;
    elements.bccConsentPayment.checked = true;
    elements.bccCustomerEmail.value = 'user@example.com';
    elements.bccCustomerEmail.dispatch('input');
    assert.equal(elements.bccPayBtn.disabled, true, 'a valid email must not enable payment without seats');
    window.openBccModal(1);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(elements.bccPayBtn.disabled, false);
    elements.bccConsentData.checked = false;
    elements.bccConsentData.dispatch('change');
    assert.equal(elements.bccPayBtn.disabled, true, 'consent remains required');
    elements.bccConsentData.checked = true;
    elements.bccConsentData.dispatch('change');
    assert.equal(elements.bccPayBtn.disabled, false);

    const cases = [
        ['user@example.com', true],
        ['  user+tag@sub.example.kz  ', true],
        ["o'neill@example.com", true],
        ['a'.repeat(64) + '@example.com', true],
        ['a'.repeat(64) + '@' + 'b'.repeat(63) + '.' + 'c'.repeat(63) + '.' + 'd'.repeat(57) + '.com', true],
        ['', false],
        ['user', false],
        ['user@example', false],
        ['user@@example.com', false],
        ['user..name@example.com', false],
        ['.user@example.com', false],
        ['user@example..com', false],
        ['user@-example.com', false],
        ['user@example-.com', false],
        ['user@example.123', false],
        ['user@' + 'a'.repeat(64) + '.com', false],
        ['a'.repeat(65) + '@example.com', false],
        ['a'.repeat(64) + '@' + 'b'.repeat(63) + '.' + 'c'.repeat(63) + '.' + 'd'.repeat(58) + '.com', false],
        ['юзер@example.com', false]
    ];

    const php = spawnSync('php', [
        '-r',
        'require $argv[1]; $cases = json_decode(stream_get_contents(STDIN), true); echo json_encode(array_map(function ($email) { return payment_customer_email_valid(trim($email)); }, $cases));',
        path.join(__dirname, '..', 'includes', 'payment', 'customer_email.php')
    ], { input: JSON.stringify(cases.map(item => item[0])), encoding: 'utf8' });
    assert.equal(php.status, 0, php.stderr);
    const serverResults = JSON.parse(php.stdout);

    for (const [index, [email, valid]] of cases.entries()) {
        elements.bccCustomerEmail.value = email;
        elements.bccCustomerEmail.dispatch('input');
        elements.bccCustomerEmail.dispatch('blur');
        assert.equal(!elements.bccPayBtn.disabled, valid, `button: ${email}`);
        assert.equal(elements.bccEmailError.hidden, valid, `feedback: ${email}`);
        assert.equal(elements.bccCustomerEmail.attributes['aria-invalid'], String(!valid), `accessibility: ${email}`);
        assert.equal(serverResults[index], valid, `server: ${email}`);
    }

    elements.bccCustomerEmail.value = 'bad@example';
    elements.bccPayBtn.dispatch('click');
    assert.equal(requests.length, 1, 'invalid email must not submit payment');
    assert.match(elements.bccError.textContent, /корректный email/);

    elements.bccCustomerEmail.value = '  user+tag@example.com  ';
    elements.bccCustomerEmail.dispatch('input');
    assert.equal(elements.bccPayBtn.disabled, false);
    elements.bccPayBtn.dispatch('click');
    assert.equal(requests.length, 2);
    assert.equal(JSON.parse(requests[1].options.body).customer_email, 'user+tag@example.com');
    console.log('BCC email validation tests passed');
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
