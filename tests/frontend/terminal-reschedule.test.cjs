const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {parse, compileTemplate} = require('@vue/compiler-sfc');
const page = 'resources/js/pages/booking/TerminalRescheduleRequestsPage.vue';
for (const file of [page, 'resources/js/pages/terminal/Terminal.vue', 'resources/js/pages/booking/BookingPage.vue', 'resources/js/pages/company/Company.vue', 'resources/js/layouts/company/SideBar.vue']) {
    const {descriptor, errors} = parse(fs.readFileSync(file, 'utf8'));
    assert.deepEqual(errors, []);
    assert.deepEqual(compileTemplate({source:descriptor.template.content, filename:file, id:'reschedule-test'}).errors, []);
}
const {descriptor} = parse(fs.readFileSync(page, 'utf8'));
const component = vm.runInNewContext(descriptor.script.content.trim().replace(/;$/, '').replace('export default', '(') + ')', {window:{confirm:()=>true}, Date, Number, Object});
function view() {
    const v = component.data();
    for (const [key, fn] of Object.entries(component.methods)) v[key] = fn.bind(v);
    return v;
}
(async () => {
    const v = view(); let calls = 0;
    v.callApi = async () => { calls++; return {status:200, data:{message:'Approved'}}; };
    v.load = async () => {};
    await v.decide({id:1}, 'reject'); assert.equal(calls, 0); assert.match(v.error, /reason/);
    v.notes[1] = 'Not agreed'; await v.decide({id:1}, 'reject'); assert.equal(calls, 1); assert.equal(v.busy, null);
    v.busy = 2; await v.decide({id:1}, 'approve'); assert.equal(calls, 1, 'Cannot double-submit'); v.busy = null;
    v.callApi = async () => ({status:422, data:{errors:{seats:['Seat occupied']}}});
    await v.decide({id:1}, 'approve'); assert.equal(v.error, 'Seat occupied'); assert.equal(v.busy, null);
    v.callApi = async () => { throw Error('Network interrupted'); };
    await v.decide({id:1}, 'approve'); assert.equal(v.busy, null); assert.match(v.error, /Network/);
    const source = fs.readFileSync('resources/js/pages/booking/BookingPage.vue', 'utf8');
    assert.ok(source.includes('resReschedule.data.pending ? "Request Submitted"'));
    assert.ok(source.includes('resReschedule.data.pending ? resReschedule.data.message'));
    console.log('PASS terminal reschedule: Vue templates, pending message, decision validation, busy guard and failure recovery');
})().catch(e => { console.error(e); process.exitCode = 1; });
