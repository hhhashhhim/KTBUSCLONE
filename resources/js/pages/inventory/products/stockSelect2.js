const controls = new WeakMap();
const signature = el => JSON.stringify(Array.from(el.options, option => [option.value, option.text, option.disabled]));
function destroy(el) {
    const state = controls.get(el);
    if (!state) return;
    state.control.off('.stockSelect');
    if (state.control.hasClass('select2-hidden-accessible')) state.control.select2('destroy');
    controls.delete(el);
}
function mount(el) {
    const $ = window.jQuery || window.$;
    if (!$?.fn?.select2) return;
    const control = $(el);
    control.select2({ width: '100%', minimumResultsForSearch: 0, dropdownParent: $(el.closest('.modal') || el.closest('.stock-workspace') || el.parentElement) });
    const state = { control, signature: signature(el), dispatching: false };
    controls.set(el, state);
    control.on('change.stockSelect', event => {
        if (state.dispatching || event.originalEvent || el.disabled || el.closest('fieldset:disabled')) return;
        state.dispatching = true;
        try { el.dispatchEvent(new window.Event('change', { bubbles: true })); }
        finally { state.dispatching = false; }
    });
    control.on('select2:open.stockSelect', () => control.data('select2')?.$dropdown.find('.select2-search__field').trigger('focus'));
    control.trigger('change.select2');
}
export default {
    mounted: mount,
    updated(el) {
        const state = controls.get(el);
        if (!state || state.signature !== signature(el)) { destroy(el); mount(el); }
        else state.control.trigger('change.select2');
    },
    beforeUnmount: destroy,
};
