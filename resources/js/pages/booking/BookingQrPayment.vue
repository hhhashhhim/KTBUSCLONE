<template>
    <div v-if="enabled || payments.length" class="qr-payments my-3">
        <div v-if="enabled && canBook" class="d-flex align-items-center flex-wrap mb-2">
            <label for="booking-payment-method" class="mr-3 mb-0">Payment method</label>
            <select id="booking-payment-method" class="form-control qr-method" :value="modelValue" @change="$emit('update:modelValue', $event.target.value)">
                <option value="cash">Cash</option><option value="qr">Pay with QR — Bank Alfalah</option>
            </select>
            <small class="text-muted ml-2">Tickets are confirmed only after bank verification.</small>
        </div>
        <p v-if="error" class="alert alert-warning mb-2" role="alert">{{ error }}</p>
        <div v-for="payment in payments" :key="payment.id" class="qr-order" :class="'qr-' + payment.status">
            <div>
                <strong>{{ payment.sandbox ? 'TEST · ' : '' }}QR · PKR {{ payment.amount }}</strong>
                <div>{{ payment.message }}</div>
                <small class="text-muted">{{ payment.order_id }}</small>
                <small v-if="payment.review_reason" class="d-block">{{ payment.review_reason }}</small>
            </div>
            <div class="qr-actions">
                <button type="button" class="btn btn-sm btn-outline-primary" @click="show(payment)">Show QR / status</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="checking" @click="check(payment)">{{ checking ? 'Checking…' : 'Check payment' }}</button>
                <button v-if="payment.status === 'paid'" type="button" class="btn btn-sm btn-success" @click="$emit('confirmed', payment)">Print tickets</button>
            </div>
        </div>
    </div>
</template>

<script>
export default {
    props: { modelValue: { type: String, default: 'cash' }, canBook: Boolean },
    emits: ['update:modelValue', 'confirmed'],
    data() { return { enabled: false, payments: [], error: '', checking: false, requestKey: null, pollTimer: null, recoveryTimer: null, stopped: false }; },
    async mounted() {
        await this.load();
        if (!this.stopped) this.pollTimer = setInterval(() => this.poll(), 10000);
    },
    beforeUnmount() { this.stopped = true; clearInterval(this.pollTimer); clearTimeout(this.recoveryTimer); },
    methods: {
        async load() {
            try {
                const response = await this.callApi('post', 'booking/qr/options');
                if (response.status === 200) {
                    this.enabled = response.data.enabled;
                    (response.data.pending || []).forEach(payment => this.merge(payment));
                }
            } catch (_) { /* Cash booking remains available if QR options are unavailable. */ }
        },
        merge(payment) {
            const i = this.payments.findIndex(item => item.id === payment.id);
            if (i < 0) this.payments.unshift(payment); else this.payments.splice(i, 1, payment);
        },
        openWindow(url = 'about:blank') {
            const popup = window.open(url, 'ktQrCustomer', 'popup,width=760,height=900');
            if (!popup) { this.error = 'The customer window was blocked. Allow pop-ups, then click Show QR / status.'; return null; }
            // A separate window is required for monitor placement. Unsupported/denied: normal popup fallback.
            if (window.isSecureContext && typeof window.getScreenDetails === 'function') {
                window.getScreenDetails().then(details => {
                    const second = details.screens.find(screen => screen !== details.currentScreen);
                    if (second && !popup.closed) {
                        popup.moveTo(second.availLeft, second.availTop);
                        popup.resizeTo(second.availWidth, second.availHeight);
                    }
                }).catch(() => { /* The user can move the window manually. */ });
            }
            return popup;
        },
        show(payment) { this.openWindow(payment.display_url); },
        async start(payload) {
            this.error = '';
            // Open synchronously from the button click, before awaiting the booking/API request.
            const popup = this.openWindow();
            try {
                if (!this.requestKey) this.requestKey = typeof window.crypto.randomUUID === 'function'
                    ? window.crypto.randomUUID()
                    : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, c =>
                        (c ^ window.crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16));
                const response = await this.callApi('post', 'booking/qr/start', { ...payload, idempotency_key: this.requestKey });
                if (response.status !== 200) {
                    if (popup && !popup.closed) popup.close();
                    this.error = Object.values(response.data?.errors || {}).flat().join(' ') || 'QR could not be started. Check pending payments before retrying.';
                    // Keep the key on uncertain HTTP outcomes to avoid charging twice.
                    if (response.status === 422 || response.status === 403) this.requestKey = null;
                    await this.load();
                    return false;
                }
                this.merge(response.data);
                if (popup && !popup.closed) popup.location.replace(response.data.display_url);
                this.requestKey = null;
                return true;
            } catch (_) {
                if (popup && !popup.closed) popup.close();
                this.error = 'Connection interrupted. Seats may already be held. Check the QR payment below; do not collect payment again.';
                await this.load();
                return false;
            }
        },
        async poll() {
            if (this.checking || this.stopped) return;
            // One payment per tick avoids a burst from terminals with several open orders.
            const pending = this.payments.filter(p => !['paid', 'paid_needs_review', 'expired'].includes(p.status));
            if (pending.length) {
                const payment = pending.sort((a, b) => (a.lastPoll || 0) - (b.lastPoll || 0))[0];
                await this.check(payment);
            }
        },
        async check(payment) {
            if (this.checking) return;
            this.checking = true;
            try {
                const response = await this.callApi('post', 'booking/qr/status', { id: payment.id });
                if (response.status !== 200) throw new Error('Status unavailable');
                const updated = { ...response.data, lastPoll: Date.now() };
                this.merge(updated);
                this.error = '';
                if (payment.status !== 'paid' && updated.status === 'paid') {
                    this.$emit('confirmed', updated);
                    iziToast.success({title: 'QR payment confirmed', message: 'Bank Alfalah confirmed the payment. Tickets are booked.', position: 'topRight'});
                }
            } catch (_) { this.error = 'Payment verification is unavailable. Do not collect payment again; retry using the same reference.'; }
            finally { this.checking = false; }
        },
    },
};
</script>

<style scoped>
.qr-payments{background:#f6faf9;border:1px solid #dbe9e4;border-radius:12px;padding:16px;text-align:left}.qr-method{width:auto;max-width:100%}.qr-order{display:flex;justify-content:space-between;gap:16px;padding:14px 0;border-top:1px solid #dbe9e4}.qr-actions{display:flex;flex-wrap:wrap;align-content:center;gap:6px}.qr-paid{color:#146b45}.qr-paid_needs_review{color:#8a5400}@media(max-width:767px){.qr-order{flex-direction:column}.qr-method{width:100%;margin-top:8px}}
</style>
