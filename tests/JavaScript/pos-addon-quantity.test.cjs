const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '../..');
const source = fs.readFileSync(path.join(root, 'public/assets/admin/js/view-pages/pos.js'), 'utf8');
const sync = source.slice(source.indexOf('function posAddonModeInput('), source.indexOf('$("#order_place")'));

for (const view of ['_quick-view-data', '_quick-view-cart-item']) {
    const template = fs.readFileSync(path.join(root, `resources/views/vendor-views/pos/${view}.blade.php`), 'utf8');
    test(`${view}: enabled add-on quantities cannot be below food quantity`, () => {
        assert.match(template, /Math\.max\(quantity, Math\.round\(current \* ratio\)\)/);
        assert.match(template, /var foodQuantity = getFoodQuantity\(\);/);
        assert.match(template, /current \+ \(\$\(this\)\.hasClass\('addon-quantity-plus'\) \? foodQuantity : -foodQuantity\)/);
        assert.match(template, /Math\.max\(quantity, parseInt\(\$\(this\)\.val\(\), 10\) \|\| quantity\)/);

        const scale = (current, previousQuantity, quantity) =>
            Math.max(quantity, Math.round(current * (quantity / previousQuantity)));
        assert.equal(scale(3, 1, 2), 6);
        assert.equal(scale(6, 2, 1), 3);

        const quantity = { value: '2' };
        const modes = {};
        const events = {};
        const form = {
            getAttribute: name => name === 'data-addon-quantity-enabled' ? '1' : null,
            querySelector: () => quantity,
            querySelectorAll: () => addons,
            elements: { namedItem: name => modes[name] },
            appendChild: input => { modes[input.name] = input; }
        };
        const addons = [
            { value: '1', readOnly: true, name: 'addon-quantity1', closest: () => form },
            { value: '1', readOnly: true, name: 'variation_addon_quantity[0][2]', closest: () => form }
        ];
        modes['variation_addon_mode[0][2]'] = { value: 'food' };
        const context = {
            document: { getElementById: () => form,
                createElement: () => ({}), addEventListener: (event, listener) => { events[event] = listener; } },
            $: () => ({ val: () => quantity.value }),
        };
        vm.createContext(context);
        vm.runInContext(sync, context);
        vm.runInContext('syncPOSAddonQuantities()', context);

        assert.equal(Number(addons[0].value), 2);
        assert.equal(Number(addons[1].value), 1);
    });
}
