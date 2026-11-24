const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { parse, compileTemplate } = require('@vue/compiler-sfc');
const filename = 'resources/js/pages/booking/BookingPage.vue';
const source = fs.readFileSync(filename, 'utf8');
const { descriptor, errors } = parse(source);
assert.deepEqual(errors, []);
assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: 'terminal-test' }).errors, []);
const jquery = { select2() { return this; }, val() { return this; }, trigger() { return this; } };
function method(name, args = '') {
    const match = descriptor.script.content.match(new RegExp('(?:async )?' + name + '\\([^\\n]*\\) \\{([\\s\\S]*?)\\n        \\},'));
    assert.ok(match, name);
    return vm.runInNewContext('(async function (' + args + ') {' + match[1] + '})', { $: () => jquery, swal: () => {}, console });
}
const fetchList = method('fetchSpecificSchedules', 'preserveDetailId = null');
const fetchSeats = method('fetchScheduleData');
function state() {
    return {
        addForm: { id: 10, schedule: 1, date: '2026-11-25', terminalId: 2, departureCity: 2, destinationCity: 3, departure_time: '23:30:00' },
        $store: { state: { user: { id: 50, terminal_id: 1 } } },
        scheduleListRequest: 0, seatMapRequest: 0,
        selectedSeats: ['3'], selectedSeatsFare: [1700],
        checkForSubmenuButtons: () => false,
        $nextTick: async () => {},
        resetArrays() { this.selectedSeats = []; this.selectedSeatsFare = []; this.schedule = []; },
        setScheduleValue(event) {
            const item = Object.values(this.allSchedules).find(item => Number(item.id) === Number(event.target.value));
            this.addForm.schedule = item?.schedule_id || 0;
            this.addForm.departure_time = item?.departure_city_time || '';
        },
        fetchScheduleData: async function () { this.refreshed = this.addForm.terminalId; },
    };
}
(async () => {
    const view = state();
    view.callApi = async (method, path, payload) => {
        assert.equal(path, 'booking/fetchSchedule');
        assert.equal(payload.terminal, 2);
        return { status: 200, data: [{ id: 10, schedule_id: 1, departure_city_time: '23:30:00', departure_time: '12:30 AM' }] };
    };
    await fetchList.call(view, 10);
    assert.equal(view.addForm.id, 10);
    assert.equal(view.addForm.departure_time, '23:30:00', 'Booking keeps the real trip time, not terminal-adjusted display time');
    assert.equal(view.allSchedules[0].departure_time, '12:30 AM');
    assert.equal(view.refreshed, 2);
    assert.equal(view.selectedSeats.length, 0);
    assert.equal(view.appliedDiscount, 'N/A');
    assert.equal(view.$store.state.user.terminal_id, 1, 'Do not impersonate the selected terminal in the authentication store');

    view.callApi = async () => ({ status: 200, data: [] });
    await fetchList.call(view, 10);
    assert.equal(view.addForm.id, 0, 'Do not retain a trip hidden from the new terminal');
    assert.equal(view.addForm.schedule, 0);
    assert.equal(view.showBookingDiv, false);

    let resolveOld;
    view.callApi = () => new Promise(resolve => { resolveOld = resolve; });
    const old = fetchList.call(view);
    view.addForm.terminalId = 1;
    view.callApi = async () => ({ status: 200, data: [{ id: 11, schedule_id: 2 }] });
    await fetchList.call(view);
    resolveOld({ status: 200, data: [{ id: 99 }] });
    await old;
    assert.equal(view.allSchedules[0].id, 11, 'Late departure responses cannot restore the old terminal');

    const seats = state();
    const calls = [];
    seats.closeOverIssueDetail = () => {};
    seats.callApi = async (method, path, payload) => {
        calls.push({ path, payload });
        if (path === 'booking/schedule/selected') return { status: 200, data: { bus_class: { seat_map: [] }, auth_terminal: { id: 1 }, selected_departure_time: '23:30:00' } };
        if (path === 'booking/discount/surcharge/fetch') return { status: 200, data: { discount: null, surcharge: null } };
        return { status: 200, data: [] };
    };
    await fetchSeats.call(seats);
    assert.equal(calls.find(c => c.path === 'booking/terminal/seats').payload.terminal_id, 2);
    assert.equal(calls.find(c => c.path === 'booking/discount/surcharge/fetch').payload.dropTerminal, 2);
    assert.equal(calls.find(c => c.path === 'booking/schedule/terminal/discount/fetch').payload.dropTerminal, 2);
    assert.equal(seats.terminalDiscount, 'N/A');
    assert.equal(seats.appliedDiscount, 'N/A');

    const stale = state();
    stale.callApi = () => new Promise(resolve => { resolveOld = resolve; });
    const oldSeats = fetchSeats.call(stale);
    stale.addForm.terminalId = 1;
    resolveOld({ status: 200, data: { old: true } });
    await oldSeats;
    assert.equal(stale.showBookingDiv, false, 'Old-terminal seat response is discarded before showing prices');
    assert.ok(!source.includes('this.addForm.terminalId = resTicket.data.authTerminalId'), 'Booking must not reset selected terminal');
    assert.ok(!source.includes('$store.commit("updateUser"'), 'Changing booking terminal must not modify operator identity');
    assert.ok(source.includes('@change="changeBookingTerminal"'));
    console.log('PASS terminal refresh, time identity, fares, reset, selection persistence and stale response guards');
})().catch(error => { console.error(error); process.exitCode = 1; });
