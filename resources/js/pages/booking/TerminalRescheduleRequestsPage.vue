<template>
    <section class="reschedule-requests">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div><h3>Terminal Reschedule</h3><p class="text-muted mb-0">Review requested ticket changes before moving passengers.</p></div>
            <button class="btn btn-outline-primary" :disabled="loading || busy" @click="load(page)">{{ loading ? 'Loading…' : 'Refresh' }}</button>
        </div>
        <div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div>
        <div v-if="success" class="alert alert-success" role="status">{{ success }}</div>
        <div v-if="!enabled && loaded" class="alert alert-warning">Approval workflow is disabled. New reschedules use the direct process. Pending requests are retained; enable the workflow to approve them, or reject them here.</div>
        <div class="card p-3 mb-3">
            <div class="row">
                <div class="col-md-3 form-group"><label>Status</label><select v-model="filters.status" class="form-control"><option value="pending">Pending ({{ counts.pending || 0 }})</option><option value="completed">Completed</option><option value="approved">Approved</option><option value="rejected">Rejected</option></select></div>
                <div class="col-md-3 form-group"><label>Request reference</label><input v-model.trim="filters.reference" class="form-control" placeholder="RS-…" /></div>
                <div class="col-md-3 form-group"><label>Requesting terminal</label><select v-model="filters.terminal_id" class="form-control"><option value="">All terminals</option><option v-for="terminal in terminals" :key="terminal.id" :value="terminal.id">{{ terminal.name }}</option></select></div>
                <div class="col-md-3 form-group"><label>Requested from</label><input type="date" v-model="filters.from" class="form-control" /></div>
                <div class="col-md-3 form-group"><label>Requested to</label><input type="date" v-model="filters.to" class="form-control" /></div>
                <div class="col-md-9 d-flex align-items-center"><button class="btn btn-primary mr-2" :disabled="loading || busy" @click="load(1)">Apply filters</button><button class="btn btn-outline-secondary" :disabled="loading || busy" @click="reset">Reset</button></div>
            </div>
        </div>
        <p class="text-muted">Pending requests do not hold new seats. Approval rechecks availability and quota; rejection leaves the original tickets unchanged. Dates and times are Pakistan time.</p>
        <div v-if="loading" class="text-center p-4" role="status">Loading requests…</div>
        <div v-else-if="loaded && !rows.length" class="card p-4 text-center">No requests match these filters.</div>
        <article v-for="row in rows" :key="row.id" class="card p-3 mb-3">
            <div class="d-flex justify-content-between flex-wrap mb-3">
                <div><strong>{{ row.reference }}</strong><div class="text-muted">{{ row.terminal?.name || 'N/A' }} · {{ row.requester?.name || 'N/A' }} · {{ dateTime(row.created_at) }}</div></div>
                <span class="text-capitalize font-weight-bold">{{ row.status }}</span>
            </div>
            <div class="table-responsive"><table class="table table-bordered">
                <thead><tr><th>Passenger / ticket</th><th>Original booking</th><th>Requested booking</th><th>Fare / refund</th><th>Reason</th></tr></thead>
                <tbody><tr v-for="seat in row.seats" :key="seat.ticket_id">
                    <td>{{ seat.passenger }}<small class="d-block">Ticket {{ seat.ticket_id }} · Invoice {{ seat.invoice_id }}</small></td>
                    <td>{{ seat.old_route }}<div>{{ seat.old_departure }}</div><strong>Seat {{ seat.old_seat }}</strong></td>
                    <td>{{ seat.new_route }}<div>{{ seat.new_departure }}</div><strong>Seat {{ seat.new_seat }}</strong></td>
                    <td>Paid: {{ money(seat.old_paid) }}<div>New fare: {{ money(seat.new_fare) }}</div><div>Refund: {{ money(seat.refund) }}</div></td>
                    <td>{{ seat.reason || '—' }}</td>
                </tr></tbody>
            </table></div>
            <div v-if="row.status === 'pending' && (canApprove || canReject)" class="d-flex flex-wrap align-items-center">
                <input v-model.trim="notes[row.id]" maxlength="1000" class="form-control decision-note mr-2 mb-2" placeholder="Decision note (required for rejection)" :disabled="!!busy" />
                <button v-if="canApprove" class="btn btn-success mr-2 mb-2" :disabled="!!busy || !enabled || loading" @click="decide(row, 'approve')">{{ busy === row.id ? 'Processing…' : 'Approve & reschedule' }}</button>
                <button v-if="canReject" class="btn btn-outline-danger mb-2" :disabled="!!busy || loading" @click="decide(row, 'reject')">Reject</button>
            </div>
            <div v-else-if="row.decided_at" class="text-muted">{{ row.decider?.name || 'N/A' }} · {{ dateTime(row.decided_at) }}<div>{{ row.decision_reason }}</div><div v-if="row.new_ticket_ids?.length">New tickets: {{ row.new_ticket_ids.join(', ') }}</div></div>
        </article>
        <div class="d-flex justify-content-between align-items-center"><span>{{ total }} requests · Page {{ page }} of {{ lastPage }}</span><div><button class="btn btn-outline-secondary mr-2" :disabled="page <= 1 || loading || !!busy" @click="load(page - 1)">Previous</button><button class="btn btn-outline-secondary" :disabled="page >= lastPage || loading || !!busy" @click="load(page + 1)">Next</button></div></div>
    </section>
</template>

<script>
export default {
    data() { return { filters: {status:'pending', reference:'', terminal_id:'', from:'', to:''}, rows:[], terminals:[], counts:{}, notes:{}, page:1, lastPage:1, total:0, loading:false, loaded:false, busy:null, enabled:false, canApprove:false, canReject:false, error:'', success:'' }; },
    mounted() { this.load(); },
    methods: {
        errorText(response) { return Object.values(response?.data?.errors || {}).flat().join(' ') || response?.data?.message || 'Unable to complete the request. Please try again.'; },
        async load(page = 1) {
            this.loading = true; this.error = '';
            try {
                const res = await this.callApi('post', 'booking/reschedule-requests', {...this.filters, page});
                if (res.status !== 200) throw new Error(this.errorText(res));
                const data = res.data;
                this.rows = data.requests.data; this.page = data.requests.current_page; this.lastPage = data.requests.last_page; this.total = data.requests.total;
                this.counts = data.counts; this.terminals = data.terminals; this.enabled = data.enabled; this.canApprove = data.can_approve; this.canReject = data.can_reject; this.loaded = true;
            } catch (e) { this.error = e.message || 'Unable to load requests.'; }
            finally { this.loading = false; }
        },
        reset() { this.filters = {status:'pending', reference:'', terminal_id:'', from:'', to:''}; this.load(); },
        async decide(row, action) {
            if (this.busy) return;
            this.error = ''; this.success = '';
            if (action === 'reject' && !this.notes[row.id]) { this.error = 'Please enter a reason for rejection.'; return; }
            if (!window.confirm(action === 'approve' ? 'Approve this request and move all listed tickets? Destination seats will be checked again.' : 'Reject this request? Original tickets will remain unchanged.')) return;
            this.busy = row.id;
            try {
                const res = await this.callApi('post', 'booking/reschedule-requests/' + action, {id:row.id, remarks:this.notes[row.id] || ''});
                if (res.status !== 200) throw new Error(this.errorText(res));
                this.success = res.data.message; await this.load(this.page);
            } catch (e) { this.error = e.message || 'Request failed. Refresh to check its status before retrying.'; }
            finally { this.busy = null; }
        },
        money(value) { return 'PKR ' + Number(value || 0).toLocaleString('en-PK'); },
        dateTime(value) { return value ? new Date(value).toLocaleString('en-GB', {timeZone:'Asia/Karachi'}) : '—'; },
    },
};
</script>

<style scoped>
.reschedule-requests{padding:24px}.reschedule-requests .card{border:1px solid #e0e6eb;border-radius:12px;box-shadow:0 3px 12px #142b4510}.decision-note{max-width:440px}.reschedule-requests td{min-width:150px;vertical-align:top}@media(max-width:767px){.reschedule-requests{padding:12px}.decision-note{max-width:100%}}
</style>
