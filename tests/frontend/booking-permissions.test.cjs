const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { parse, compileTemplate } = require('@vue/compiler-sfc');
const helper = fs.readFileSync('resources/js/helpers/bookingPermissions.js', 'utf8');
const canBook = vm.runInNewContext(helper.replace('export function', 'function') + '\ncanBookTickets;');
const permissions = (allow, page = true, parent = true) => [{ allow: parent, childs: [{ name: 'bookings', allow: page,
    buttons: allow === undefined ? [] : [{ name: 'can-book-ticket', allow }] }] }];
const user = { role: { name: 'Cashier' } };
assert.equal(canBook(user, permissions()), true, 'Existing booking roles keep access');
assert.equal(canBook(user, permissions(true)), true);
assert.equal(canBook(user, permissions(false)), false);
assert.equal(canBook(user, permissions(true, false)), false);
assert.equal(canBook(user, permissions(true, true, false)), false);
assert.equal(canBook(user, []), false);
assert.equal(canBook({ role: { name: ' Admin ' } }, permissions(false)), true);
assert.equal(canBook({ is_super_admin: 1 }, []), true);
assert.equal(canBook({ ...user, terminal_id: 99 }, permissions(false)), false);

const filename = 'resources/js/pages/booking/BookingPage.vue';
const { descriptor } = parse(fs.readFileSync(filename, 'utf8'));
const alerts = [];
function method(name, args) {
    const match = descriptor.script.content.match(new RegExp('async ' + name + '\\([^\\n]*\\) \\{([\\s\\S]*?)\\n        \\},'));
    assert.ok(match, name);
    return vm.runInNewContext('(async function (' + args + ') {' + match[1] + '})', { swal: value => alerts.push(value) });
}
const add = method('add', '');
const selectReserved = method('updateBookedSeat', 'data');
(async () => {
    const state = { canBookTickets: false, addForm: { type: 'booked', departureCity: 0, flag: 0 } };
    await add.call(state);
    assert.equal(state.addForm.type, 'advance booking', 'Restricted submit is always reservation, including keyboard submission');
    assert.equal(alerts.pop().title, 'Required!', 'Reservation proceeds to ordinary validation');
    for (const fields of [{ flag: 1 }, { alreadyBookedId: [18] }]) {
        state.addForm = { ...fields, type: 'advance booking' };
        await add.call(state);
        assert.equal(alerts.pop().title, 'Reservation only', 'Cannot confirm by manipulating the reservation type');
    }
    await selectReserved.call(state, { type: 'advance booking', id: 18 });
    assert.equal(alerts.pop().title, 'Reservation only', 'Cannot select reserved seats for confirmation');
    const allowed = { canBookTickets: true, addForm: { type: 'booked', departureCity: 0 } };
    await add.call(allowed);
    assert.equal(allowed.addForm.type, 'booked');
    assert.equal(alerts.pop().title, 'Required!');
    assert.match(descriptor.template.content, /:disabled="!canBookTickets"/);
    assert.match(descriptor.template.content, /Reservation-only access/);
    assert.match(descriptor.script.content, /canBookTickets:\s*\{\s*immediate: true/);
    for (const file of [filename, 'resources/js/pages/roles/Permissions.vue']) {
        const { descriptor, errors } = parse(fs.readFileSync(file, 'utf8'));
        assert.deepEqual(errors, []);
        assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: file, id: 'booking-permission' }).errors, []);
    }
    console.log('PASS booking permissions: legacy defaults, explicit deny, admin, parent/page scope, terminal switch, reservation-only submit, confirmation guard and Vue templates.');
})().catch(error => { console.error(error); process.exitCode = 1; });
