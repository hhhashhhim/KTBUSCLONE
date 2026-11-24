// Requires jsdom 22 (Node 16 compatible); NODE_PATH may point to an isolated test installation.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { JSDOM } = require('jsdom');
const { parse, compileTemplate } = require('@vue/compiler-sfc');
const wait = () => new Promise(resolve => setTimeout(resolve, 35));
const dom = new JSDOM('<!doctype html><html><body style="padding-right:7px"><main id="page"></main></body></html>', {
    url: 'http://localhost/', runScripts: 'outside-only', pretendToBeVisual: true,
});
const win = dom.window;
win.eval(fs.readFileSync('public/assets/js/app.min.js', 'utf8'));
assert.equal(win.jQuery.fn.modal.Constructor.VERSION, '4.3.1');
win.eval(fs.readFileSync('resources/js/helpers/modalLifecycle.js', 'utf8').replace('export function', 'function') + '\nwindow.installModalLifecycle = installModalLifecycle;');
let beforeUnmount, afterEach;
const lifecycle = win.installModalLifecycle({ mixin(hooks) { beforeUnmount = hooks.beforeUnmount; } }, { afterEach(fn) { afterEach = fn; } }, win);
const $ = win.jQuery;
const doc = win.document;
function modal(id = 'test-modal', owner = doc.querySelector('#page'), fade = false) {
    const node = doc.createElement('div');
    node.className = 'modal' + (fade ? ' fade' : '');
    node.id = id; node.tabIndex = -1;
    node.innerHTML = '<div class="modal-dialog"><div class="modal-content"><button class="close" data-dismiss="modal">X</button><input value="Unsaved text"><button class="footer-close" data-dismiss="modal">Close</button></div></div>';
    owner.appendChild(node);
    return node;
}
function assertClosed(node) {
    assert.equal(node.classList.contains('show'), false);
    assert.equal(doc.querySelectorAll('.modal-backdrop').length, 0);
    assert.equal(doc.body.classList.contains('modal-open'), false);
    assert.equal(doc.body.style.paddingRight, '7px');
}
(async () => {
    const node = modal();
    const page = node.parentNode;
    for (const selector of ['.close', '.footer-close']) {
        $(node).modal('show'); await wait();
        assert.equal(node.parentNode, doc.body, 'Dialog escapes page stacking contexts');
        node.querySelector(selector).click(); await wait();
        assertClosed(node); assert.equal(node.parentNode, page, 'Vue retains ownership after close');
        assert.equal(node.querySelector('input').value, 'Unsaved text');
    }
    $(node).modal('show'); await wait(); node.click(); await wait(); assertClosed(node);
    $(node).modal('show'); await wait(); $(node).trigger($.Event('keydown', { which: 27 })); await wait(); assertClosed(node);

    $(node).modal('show'); await wait();
    node.dataset.modalBusy = 'true';
    node.click(); await wait(); assert.equal(node.classList.contains('show'), true, 'Save guard blocks outside click');
    node.querySelector('.close').disabled = true; node.querySelector('.close').click(); await wait();
    assert.equal(node.classList.contains('show'), true);
    node.dataset.modalBusy = ''; node.querySelector('.close').disabled = false;
    $(node).modal('hide'); await wait(); assertClosed(node);

    const fast = modal('fast', page, true);
    $(fast).modal('show'); fast.querySelector('.close').click(); await wait(); await wait(); assertClosed(fast);

    $(node).modal('show'); await wait();
    const nested = modal('nested', node.querySelector('.modal-content'));
    $(nested).modal('show'); await wait();
    assert.equal(doc.querySelectorAll('.modal-backdrop').length, 2);
    assert.ok(Number(nested.style.zIndex) > Number(node.style.zIndex));
    nested.querySelector('.close').click(); await wait();
    assert.equal(node.classList.contains('show'), true);
    assert.equal(doc.body.classList.contains('modal-open'), true, 'Parent remains usable');
    assert.equal(doc.querySelectorAll('.modal-backdrop').length, 1);
    node.querySelector('.close').click(); await wait(); assertClosed(node);

    $(node).modal('show'); await wait();
    afterEach({ fullPath: '/other' }, { fullPath: '/current' }, new Error('Navigation canceled'));
    assert.equal(node.classList.contains('show'), true);
    afterEach({ fullPath: '/other' }, { fullPath: '/current' }); await wait(); assertClosed(node);
    assert.equal(node.parentNode, page);
    assert.equal($(node).data('bs.modal'), undefined, 'Old Bootstrap instance disposed');

    $(node).modal('show'); await wait();
    beforeUnmount.call({ $el: doc.createElement('div') });
    assert.equal(node.classList.contains('show'), true, 'Unrelated Vue component does not close the dialog');
    beforeUnmount.call({ $el: page }); await wait(); assertClosed(node);
    page.remove();
    const newPage = doc.createElement('main'); newPage.id = 'page'; doc.body.appendChild(newPage);
    const fresh = modal(); $(fresh).modal('show'); await wait();
    assert.equal(doc.querySelectorAll('#test-modal').length, 1, 'No duplicate IDs when revisiting a route');
    newPage.remove(); await wait(); assertClosed(fresh);
    assert.equal(fresh.isConnected, false, 'Detached Vue owner cannot leave an orphan modal');

    const transitionPage = doc.createElement('main'); doc.body.appendChild(transitionPage);
    const transitionModal = modal('leaving-during-open', transitionPage, true);
    $(transitionModal).modal('show'); lifecycle.cleanup(); await wait(); await wait(); assertClosed(transitionModal);

    $(transitionModal).modal('show'); await wait(); await wait();
    $(transitionModal).modal('hide'); lifecycle.cleanup(); await wait(); await wait(); assertClosed(transitionModal);

    assert.doesNotMatch(fs.readFileSync('resources/js/bootstrap.js', 'utf8'), /require\(['"]bootstrap['"]\)/);
    assert.doesNotMatch(fs.readFileSync('resources/views/admin/index.blade.php', 'utf8'), /appendTo\(['"]body['"]\)/);
    for (const filename of ['resources/js/components/Add.vue', 'resources/js/components/Edit.vue', 'resources/js/components/closing/ClosingComponent.vue', 'resources/js/pages/booking/JazzCashRefund.vue', 'resources/js/pages/inventory/products/PurchaseRequisitionNote.vue', 'resources/js/pages/inventory/products/StockMovementPage.vue', 'resources/js/pages/schedule/QuotaDiscountModal.vue']) {
        const source = fs.readFileSync(filename, 'utf8');
        assert.doesNotMatch(source, /data-bs-dismiss|new bootstrap\.Modal/);
        const { descriptor } = parse(source);
        assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: 'modal-test' }).errors, []);
    }
    console.log('PASS real Bootstrap: X, Close, backdrop, Escape, busy/disabled protection, quick close, nested dialogs, canceled/successful navigation, Vue unmount, orphan cleanup and reopening.');
})().catch(error => { console.error(error); process.exitCode = 1; }).finally(() => win.close());
