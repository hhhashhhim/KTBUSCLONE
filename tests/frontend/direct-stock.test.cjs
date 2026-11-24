const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { parse, compileTemplate } = require('@vue/compiler-sfc');
const filename = 'resources/js/pages/inventory/products/StockMovementPage.vue';
const source = fs.readFileSync(filename, 'utf8');
const { descriptor, errors } = parse(source);
assert.deepEqual(errors, []);
for (const path of [filename, 'resources/js/pages/inventory/products/StockInward.vue', 'resources/js/pages/inventory/products/StockOutward.vue', 'resources/js/layouts/company/SideBar.vue']) {
    const { descriptor } = parse(fs.readFileSync(path, 'utf8'));
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: path, id: 'stock-test' }).errors, []);
}
assert.doesNotMatch(descriptor.template.content, /imprest|advance.paid|nav-tabs/i);
for (const select of descriptor.template.content.matchAll(/<select\b[^>]*>/g)) assert.match(select[0], /v-search-select/);
const component = vm.runInNewContext(descriptor.script.content.replace("import stockSelect2 from './stockSelect2';", 'const stockSelect2 = {};').replace('export default', 'module.exports ='), {
    module: {}, crypto: require('node:crypto'), $: () => ({ modal() {} }),
});
function state(direction = 'inward') {
    const state = { ...component.data(), direction, $nextTick: async () => {} };
    for (const [key, fn] of Object.entries(component.methods)) state[key] = fn.bind(state);
    for (const [key, fn] of Object.entries(component.computed)) Object.defineProperty(state, key, { get: () => fn.call(state) });
    state.optionsReady = true;
    state.options.products = [{ id: 1, name: 'Filter', qty: 10, avg_price: 100 }];
    return state;
}
(async () => {
    const view = state();
    await view.openCreate();
    assert.match(view.validate(), /supplier/);
    view.form.supplier_id = 1;
    view.form.items[0] = { product_id: 1, qty: 10, rate: 200 };
    view.form.tax = 10; view.form.delivery_charges = 100; view.form.discount = 50;
    assert.equal(view.total, 2250);
    assert.equal(view.validate(), '');
    view.form.items.push({ product_id: 1, qty: 1, rate: 200 });
    assert.match(view.validate(), /once/); view.form.items.pop();
    const requestId = view.form.request_id;
    let count = 0;
    view.callApi = async (method, path, payload) => { count++; assert.equal(payload.request_id, requestId); return { status: 422, data: { errors: { supplier_id: ['Invalid supplier'] } } }; };
    await view.save();
    assert.equal(view.formError, 'Invalid supplier');
    assert.equal(view.saving, false);
    assert.equal(view.form.request_id, requestId);
    view.saving = true; await view.save(); assert.equal(count, 1); view.saving = false;
    view.load = async () => {}; view.loadOptions = async () => {};
    view.callApi = async () => ({ status: 201, data: { message: 'Stock received' } });
    await view.save(); assert.equal(view.success, 'Stock received'); assert.equal(view.saving, false);

    const outward = state('outward'); await outward.openCreate();
    assert.match(outward.validate(), /bus/);
    outward.form.target = 'store'; outward.form.items[0] = { product_id: 1, qty: 11, rate: 1 };
    assert.match(outward.validate(), /Insufficient stock/);
    outward.form.items[0].qty = 3; assert.equal(outward.total, 300); assert.equal(outward.validate(), '');
    outward.callApi = async (method, path, data) => { assert.equal(data.bus_id, null); return { status: 500, data: { message: 'Rolled back' } }; };
    await outward.save(); assert.equal(outward.formError, 'Rolled back'); assert.equal(outward.saving, false);

    const history = state(); let resolveOld;
    history.callApi = () => new Promise(resolve => { resolveOld = resolve; });
    const old = history.load(1);
    history.callApi = async () => ({ status: 200, data: { data: [{ id: 2 }], total: 1, current_page: 2 } });
    await history.load(2);
    resolveOld({ status: 200, data: { data: [{ id: 1 }] } }); await old;
    assert.equal(history.records[0].id, 2); assert.equal(history.loading, false);
    history.callApi = async () => ({ status: 500, data: { message: 'List failed' } });
    await history.load(1); assert.equal(history.error, 'List failed'); assert.equal(history.records.length, 0);
    console.log('Direct stock: templates, searchable controls, calculations, validation, retry, loaders and stale responses passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
