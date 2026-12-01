// Uses the same isolated jsdom 22 installation as modal-lifecycle.test.cjs (NODE_PATH).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { JSDOM } = require('jsdom');
const { parse, compileTemplate } = require('@vue/compiler-sfc');
const filename = 'resources/js/pages/maintenance/DuePage.vue';
const { descriptor, errors } = parse(fs.readFileSync(filename, 'utf8'));
assert.deepEqual(errors, []);
assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: 'due-maintenance' }).errors, []);
const openers = descriptor.template.content.match(/<(?:button|a)\b[^>]*dueMaintenanceFrom[^>]*>/g);
assert.equal(openers.length, 2, 'Regular plus and irregular entry points are covered');
for (const opener of openers) {
    assert.match(opener, /type="button"/);
    assert.match(opener, /@click.stop=/);
    assert.doesNotMatch(opener, /data-toggle|data-target|href=/, 'Never combine a Vue opener with Bootstrap toggle');
}
assert.match(descriptor.template.content, /:data-modal-busy="maintenanceSaving/);
assert.match(descriptor.template.content, /@click="dueMaintenanceAdd" :disabled="maintenanceSaving"/);

const dom = new JSDOM('<!doctype html><body><main id="page"><table id="maintenance_table"></table></main></body>', {
    url: 'http://localhost/', runScripts: 'outside-only', pretendToBeVisual: true,
});
const win = dom.window;
const wait = () => new Promise(resolve => setTimeout(resolve, 50));
win.eval(fs.readFileSync('public/assets/js/app.min.js', 'utf8'));
win.eval(fs.readFileSync('resources/js/helpers/modalLifecycle.js', 'utf8').replace('export function', 'function') + '\nwindow.installModalLifecycle = installModalLifecycle;');
win.installModalLifecycle({ mixin() {} }, { afterEach() {} }, win);
const $ = win.jQuery;
$.fn.DataTable = () => ({ destroy() {} });
$.fn.dataTable = { isDataTable: () => false };
const alerts = [];
const options = vm.runInNewContext(descriptor.script.content.replace(/^import .*;\r?$/gm, '').replace('export default', 'options ='), {
    Add: {}, Edit: {}, mapGetters: () => ({}), $, FormData: win.FormData,
    Swal: { fire: alert => alerts.push(alert) }, setTimeout: fn => win.setTimeout(fn, 0), console,
});
const state = options.data();
for (const [name, method] of Object.entries(options.methods)) state[name] = method.bind(state);
state.$nextTick = async () => {};
function modal(id, content) {
    const node = win.document.createElement('div');
    node.id = id; node.className = 'modal fade'; node.tabIndex = -1;
    node.innerHTML = '<div class="modal-dialog"><div class="modal-content"><button type="button" data-dismiss="modal">Close</button>' + content + '</div></div>';
    win.document.querySelector('#page').appendChild(node);
    return node;
}
const details = modal('showDetails', '<button type="button" id="plus">+</button>');
const form = modal('maintenance_add', '<input id="imageField" type="file"><textarea></textarea>');
const plus = details.querySelector('#plus');
plus.addEventListener('click', event => { event.stopPropagation(); state.dueMaintenanceFrom({ bus_id: 4, part_id: 8 }, 0); });
const loaded = { status: 200, data: { mainData: [], busDrop: [], partDrop: [], busChart: null, partChart: null } };
function fill() {
    Object.assign(state.postData, { currentReading: 8000, amount: 300, companyPaid: 300,
        evidence: new win.File(['test'], 'receipt.txt'), detail: 'Service completed' });
    form.querySelector('textarea').value = state.postData.detail;
}
function staysOpen() { assert.equal(form.classList.contains('show'), true); }
(async () => {
    let finishRefresh;
    state.callApi = () => new Promise(resolve => { finishRefresh = resolve; });
    const refresh = state.fetchData();
    $(details).modal('show'); await wait(); await wait();
    plus.click(); await wait(); await wait();
    staysOpen();
    assert.equal(state.postData.fleetId, 4); assert.equal(state.postData.partId, 8);
    assert.equal(state.checkDisable, true);
    fill();
    finishRefresh(loaded); await refresh; await wait();
    staysOpen();
    assert.equal(state.postData.detail, 'Service completed', 'Background refresh preserves the form');
    assert.equal(form.querySelector('textarea').value, 'Service completed');

    state.postData.detail = '';
    await state.dueMaintenanceAdd(); staysOpen();
    assert.equal(alerts.pop().title, 'Required fields');
    fill();
    state.callApi = async () => ({ status: 422, data: { errors: { evidence: ['Upload a valid receipt.'] } } });
    await state.dueMaintenanceAdd(); staysOpen();
    assert.equal(state.maintenanceSaving, false);
    assert.equal(state.postData.detail, 'Service completed');
    assert.match(alerts.pop().text, /valid receipt/);
    state.callApi = async () => { throw new Error('Network unavailable'); };
    await state.dueMaintenanceAdd(); staysOpen();
    assert.equal(state.maintenanceSaving, false);
    assert.equal(alerts.pop().text, 'Network unavailable');

    let finishSave, calls = 0;
    state.callApi = (method, path, payload) => {
        if (path.endsWith('/add')) {
            calls++;
            assert.equal(payload.get('fleetId'), '4'); assert.equal(payload.get('partId'), '8');
            assert.equal(payload.get('maintenanceType'), '0');
            return new Promise(resolve => { finishSave = resolve; });
        }
        return Promise.resolve(loaded);
    };
    const save = state.dueMaintenanceAdd();
    assert.equal(state.maintenanceSaving, true);
    await state.dueMaintenanceAdd();
    assert.equal(calls, 1, 'Double clicks must not create duplicate maintenance');
    state.$nextTick = async () => { form.dataset.modalBusy = state.maintenanceSaving ? 'true' : ''; };
    await state.$nextTick(); form.click(); await wait(); staysOpen();
    finishSave({ status: 201 }); await save; await wait(); await wait();
    assert.equal(state.maintenanceSaving, false);
    assert.equal(form.classList.contains('show'), false);
    assert.equal(details.classList.contains('show'), false);
    assert.equal(win.document.querySelectorAll('.modal-backdrop').length, 0);
    assert.equal(state.postData.detail, '');
    assert.equal(alerts.pop().icon, 'success');

    await state.dueMaintenanceFrom(null, 1); await wait(); await wait(); staysOpen();
    assert.equal(state.checkDisable, false); assert.equal(state.postData.maintenanceType, 1);
    form.querySelector('[data-dismiss]').click(); await wait(); await wait();
    assert.equal(form.classList.contains('show'), false);
    console.log('PASS Due Maintenance: regular plus, irregular entry, delayed refresh, editable fields, validation/network failure, duplicate-save guard, successful save/reset/close and reopening.');
})().catch(error => { console.error(error); process.exitCode = 1; }).finally(() => win.close());
