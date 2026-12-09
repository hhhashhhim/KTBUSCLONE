const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {parse, compileTemplate} = require('@vue/compiler-sfc');
const file = 'resources/js/pages/booking/BookingQrPayment.vue';
const {descriptor, errors} = parse(fs.readFileSync(file, 'utf8'));
assert.deepEqual(errors, []);
assert.deepEqual(compileTemplate({source: descriptor.template.content, filename:file, id:'qr-test'}).errors, []);
const opened = [], events = [];
const context = {console, setInterval, clearInterval, clearTimeout, Date, iziToast:{success(){}}, window:{
    isSecureContext:true, crypto:{randomUUID:()=> 'fixed-request-key'},
    open(url) {const w={url,closed:false,location:{replace(value){w.url=value;}},close(){w.closed=true;}};opened.push(w);return w;},
}};
const component = vm.runInNewContext(descriptor.script.content.trim().replace(/;$/, '').replace('export default','(') + ')', context);
function view() {
    const v={...component.data(), $emit:(...args)=>events.push(args)};
    for(const [name,fn] of Object.entries(component.methods)) v[name]=fn.bind(v);
    return v;
}
(async()=>{
    const v=view();
    let resolve;
    v.callApi=()=>new Promise(r=>resolve=r);
    const start=v.start({selectedSeats:['25']});
    assert.equal(opened.length,1,'Customer popup opens synchronously before API resolves');
    resolve({status:200,data:{id:1,status:'pending',display_url:'https://api.example/qr/token'}});
    assert.equal(await start,true);
    assert.equal(opened[0].url,'https://api.example/qr/token');
    assert.equal(events.length,0,'QR generation never emits booking confirmation');
    v.callApi=async()=>({status:200,data:{id:1,status:'paid',ids:'123',display_url:'https://api.example/qr/token'}});
    await v.check(v.payments[0]);
    assert.equal(events.length,1); assert.equal(events[0][0],'confirmed');
    await v.check(v.payments[0]); assert.equal(events.length,1,'Duplicate polling must not print again');
    const failed=view();
    failed.load=async()=>{}; failed.callApi=async()=>{throw new Error('network timeout');};
    assert.equal(await failed.start({}),false);
    assert.equal(failed.requestKey,'fixed-request-key','Uncertain requests reuse the same idempotency key');
    assert.ok(failed.error.includes('Do not') || failed.error.includes('do not'));
    const review=view(); review.callApi=async()=>({status:200,data:{id:2,status:'paid_needs_review'}});
    await review.check({id:2,status:'pending'}); assert.equal(events.length,1,'Review never prints a paid ticket');
    context.window.open=()=>null;
    assert.equal(review.openWindow(),null); assert.ok(review.error.includes('blocked'));
    console.log('QR frontend: popup timing, status, idempotency, review, duplicate and blocked-popup tests passed');
})().catch(error=>{console.error(error);process.exitCode=1;});
