<template>
    <section class="section stock-workspace">
        <div class="stock-heading">
            <div><div class="stock-eyebrow">INVENTORY / {{ inward ? 'PURCHASING' : 'ISSUANCE' }}</div><h1>{{ inward ? 'Stock Inward' : 'Stock Outward' }}</h1>
                <p>{{ inward ? 'Create a purchase order and receive stock in one step.' : 'Issue available stock to a bus or directly to the store in one step.' }}</p></div>
            <button class="btn btn-primary" :disabled="optionsLoading || saving || !optionsReady" @click="openCreate"><i class="fas fa-plus mr-2"></i>{{ inward ? 'Create PO' : 'Direct Issue' }}</button>
        </div>
        <div v-if="success" class="alert alert-success" role="status"><i class="fas fa-check-circle mr-2"></i>{{ success }}</div>
        <div v-if="error" class="alert alert-danger" role="alert">{{ error }}</div>
        <div v-if="optionsError" class="alert alert-warning" role="alert">{{ optionsError }} <button class="btn btn-sm btn-outline-dark ml-2" :disabled="optionsLoading" @click="loadOptions">Retry options</button></div>
        <div class="card stock-card"><div class="card-body">
            <form class="stock-filters" @submit.prevent="load(1)">
                <div><label :for="'document-'+direction">{{ inward ? 'PO number' : 'SIN number' }}</label><input :id="'document-'+direction" v-model="filters[inward ? 'po_id' : 'document_id']" type="number" min="1" class="form-control" :placeholder="inward ? 'All POs' : 'All issues'" /></div>
                <div v-if="inward"><label for="filter-supplier">Supplier</label><select id="filter-supplier" v-search-select v-model="filters.supplier_id" class="form-control"><option value="">All suppliers</option><option v-for="supplier in options.suppliers" :key="supplier.id" :value="supplier.id">{{ supplier.name }}</option></select></div>
                <div v-else><label for="filter-target">Issue to</label><select id="filter-target" v-search-select v-model="filters.target" class="form-control"><option value="">All destinations</option><option value="bus">Bus</option><option value="store">Direct store</option></select></div>
                <div><label for="filter-product">Product</label><select id="filter-product" v-search-select v-model="filters.product_id" class="form-control"><option value="">All products</option><option v-for="product in options.products" :key="product.id" :value="product.id">{{ product.name }}</option></select></div>
                <div v-if="!inward"><label for="filter-bus">Bus</label><select id="filter-bus" v-search-select v-model="filters.bus_id" class="form-control"><option value="">All buses</option><option v-for="bus in options.buses" :key="bus.id" :value="bus.id">{{ bus.bus_number }}</option></select></div>
                <div><label for="filter-from">From date</label><input id="filter-from" v-model="filters.from" type="date" class="form-control" /></div>
                <div><label for="filter-to">To date</label><input id="filter-to" v-model="filters.to" type="date" class="form-control" :min="filters.from || undefined" /></div>
                <div class="stock-filter-actions"><button class="btn btn-primary" :disabled="loading"><span v-if="loading" class="spinner-border spinner-border-sm mr-2"></span>{{ loading ? 'Loading…' : 'Apply filters' }}</button><button type="button" class="btn btn-outline-secondary" :disabled="loading" @click="resetFilters">Reset</button></div>
            </form>
        </div></div>
        <div class="card stock-card">
            <div class="stock-list-heading"><div><h2>{{ inward ? 'Purchase & receipt history' : 'Issue history' }}</h2><span class="text-muted">{{ pagination.total }} records · Includes existing history</span></div><button class="btn btn-outline-primary btn-sm" :disabled="loading" @click="load(pagination.current_page)"><i class="fas fa-sync-alt mr-1"></i>Refresh</button></div>
            <div class="table-responsive" :aria-busy="loading">
                <table class="table table-hover stock-table"><thead><tr><th>{{ inward ? 'GRN / PO' : 'SIN / MR' }}</th><th>Date & time</th><th>{{ inward ? 'Supplier' : 'Issued by' }}</th><th>{{ inward ? 'Received by' : 'Destination' }}</th><th class="text-right">Quantity</th><th class="text-right">Value (PKR)</th><th>Actions</th></tr></thead>
                    <tbody><tr v-if="loading"><td colspan="7" class="stock-empty"><span class="spinner-border spinner-border-sm mr-2"></span>Loading records…</td></tr>
                        <tr v-else-if="!records.length"><td colspan="7" class="stock-empty"><i class="fas fa-box-open d-block mb-2"></i>No records match these filters.</td></tr>
                        <template v-else v-for="record in records" :key="record.id">
                            <tr><td><strong>{{ inward ? 'GRN' : 'SIN' }}-{{ record.id }}</strong><small class="d-block text-muted">{{ inward ? 'PO' : 'MR' }}-{{ inward ? (record.po_id || '—') : record.mr_id }}</small></td><td>{{ dateTime(record.created_at) }}</td><td>{{ inward ? (record.supplier?.name || '—') : record.requested_by }}</td><td>{{ inward ? record.received_by : destinations(record) }}</td><td class="text-right">{{ quantity(record) }}</td><td class="text-right font-weight-bold">{{ money(value(record)) }}</td><td><div class="stock-row-actions"><button class="btn btn-sm btn-outline-primary" @click="expanded = expanded === record.id ? null : record.id">{{ expanded === record.id ? 'Hide' : 'Details' }}</button><button class="btn btn-sm btn-outline-dark" @click="printRecord(record)"><i class="fas fa-print mr-1"></i>{{ inward ? 'GRN' : 'SIN' }}</button><button v-if="inward && record.po_id" class="btn btn-sm btn-outline-dark" @click="printRecord(record, true)">PO</button></div></td></tr>
                            <tr v-if="expanded === record.id" class="stock-detail"><td colspan="7"><div v-if="inward" class="mb-2 text-muted">PRN-{{ record.purchase_order?.prn_id || '—' }} · BID-{{ record.purchase_order?.bid_id || '—' }}<span v-if="record.purchase_order?.bid?.terms_condition"> · {{ record.purchase_order.bid.terms_condition }}</span></div><table class="table table-sm mb-0"><thead><tr><th>Product</th><th v-if="!inward">Destination</th><th>Qty</th><th>Rate</th><th v-if="inward">Tax / delivery / discount</th><th>Net value</th></tr></thead><tbody><tr v-for="line in record.details" :key="line.id"><td>{{ line.product?.name || 'Product #'+line.product_id }}</td><td v-if="!inward">{{ line.bus_id ? (line.bus?.bus_number || 'Bus #'+line.bus_id) : 'Direct store' }}</td><td>{{ line.qty }}</td><td>{{ money(line.rate) }}</td><td v-if="inward">{{ money(line.tax) }} / {{ money(line.delivery_charges) }} / {{ money(line.discount) }}</td><td>{{ money(inward ? line.net_amount : line.total) }}</td></tr></tbody></table></td></tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div class="stock-pagination"><span class="text-muted">{{ pagination.from || 0 }}–{{ pagination.to || 0 }} of {{ pagination.total }}</span><div><button class="btn btn-sm btn-outline-secondary" :disabled="loading || pagination.current_page <= 1" @click="load(pagination.current_page - 1)">Previous</button><span class="mx-3">Page {{ pagination.current_page }} of {{ pagination.last_page }}</span><button class="btn btn-sm btn-outline-secondary" :disabled="loading || pagination.current_page >= pagination.last_page" @click="load(pagination.current_page + 1)">Next</button></div></div>
        </div>

        <div :id="modalId" class="modal fade" tabindex="-1" role="dialog" :aria-labelledby="modalId+'-title'" aria-modal="true" :data-modal-busy="saving ? 'true' : null">
            <div class="modal-dialog modal-xl modal-dialog-centered" role="document"><div class="modal-content stock-modal">
                <div class="modal-header"><div><h2 :id="modalId+'-title'">{{ inward ? 'Create PO & Receive Stock' : 'Direct Stock Issue' }}</h2><p class="text-muted mb-0">{{ inward ? 'PRN, bid, PO and GRN are created together. No separate approval screens.' : 'A supporting MR and completed SIN are created automatically.' }}</p></div><button type="button" class="close" aria-label="Close" :disabled="saving" @click="closeCreate"><span aria-hidden="true">×</span></button></div>
                <form @submit.prevent="save">
                    <div class="modal-body"><div v-if="formError" class="alert alert-danger" role="alert" style="white-space:pre-line">{{ formError }}</div>
                        <fieldset :disabled="saving">
                            <div class="row"><div v-if="inward" class="form-group col-md-6"><label for="create-supplier">Supplier <span class="text-danger">*</span></label><select id="create-supplier" v-search-select v-model="form.supplier_id" class="form-control" :disabled="saving"><option value="">Select supplier</option><option v-for="supplier in options.suppliers" :key="supplier.id" :value="supplier.id">{{ supplier.name }}</option></select></div>
                                <template v-else><div class="form-group col-md-3"><label for="create-target">Issue to</label><select id="create-target" v-search-select v-model="form.target" class="form-control" :disabled="saving" @change="form.bus_id = ''"><option value="bus">Bus</option><option value="store">Direct store</option></select></div><div v-if="form.target === 'bus'" class="form-group col-md-3"><label for="create-bus">Bus <span class="text-danger">*</span></label><select id="create-bus" v-search-select v-model="form.bus_id" class="form-control" :disabled="saving"><option value="">Select bus</option><option v-for="bus in options.buses" :key="bus.id" :value="bus.id">{{ bus.bus_number }}</option></select></div></template>
                                <div class="form-group col-md-6"><label for="create-remarks">Remarks</label><input id="create-remarks" v-model="form.remarks" class="form-control" maxlength="180" placeholder="Optional reference or purpose" /></div>
                            </div>
                            <div v-if="inward" class="row"><div class="form-group col-md-4"><label for="create-tax">Tax (%)</label><input id="create-tax" v-model.number="form.tax" type="number" min="0" max="100" step="0.01" class="form-control" required /></div><div class="form-group col-md-4"><label for="create-delivery">Delivery charges (PKR)</label><input id="create-delivery" v-model.number="form.delivery_charges" type="number" min="0" step="0.01" class="form-control" required /></div><div class="form-group col-md-4"><label for="create-discount">Discount (PKR)</label><input id="create-discount" v-model.number="form.discount" type="number" min="0" step="0.01" class="form-control" required /></div></div>
                            <div class="table-responsive stock-lines"><table class="table"><thead><tr><th>Product <span class="text-danger">*</span></th><th>Available</th><th>{{ inward ? 'PO / receive qty' : 'Issue qty' }}</th><th>{{ inward ? 'Rate (PKR)' : 'Average rate' }}</th><th class="text-right">Subtotal</th><th></th></tr></thead><tbody><tr v-for="(line, index) in form.items" :key="line.key"><td class="stock-product"><label class="sr-only" :for="'product-'+line.key">Product {{ index + 1 }}</label><select :id="'product-'+line.key" v-search-select v-model="line.product_id" class="form-control" :disabled="saving"><option value="">Select product</option><option v-for="product in options.products" :key="product.id" :value="product.id">{{ product.name }}</option></select></td><td>{{ product(line.product_id)?.qty ?? '—' }}</td><td><input v-model.number="line.qty" type="number" min="1" max="1000000" step="1" class="form-control" :aria-label="'Quantity for product '+(index+1)" required /></td><td><input v-if="inward" v-model.number="line.rate" type="number" min="0" step="0.01" class="form-control" :aria-label="'Rate for product '+(index+1)" required /><span v-else>{{ money(product(line.product_id)?.avg_price) }}</span></td><td class="text-right">{{ money(lineTotal(line)) }}</td><td><button type="button" class="btn btn-outline-danger btn-sm" :disabled="form.items.length === 1" aria-label="Remove product" @click="form.items.splice(index, 1)"><i class="fas fa-trash"></i></button></td></tr></tbody></table></div>
                            <button type="button" class="btn btn-outline-primary btn-sm" :disabled="form.items.length >= 100" @click="addLine"><i class="fas fa-plus mr-1"></i>Add product</button>
                            <div class="stock-summary"><div><span>Subtotal</span><strong>{{ money(subtotal) }}</strong></div><template v-if="inward"><div><span>Tax</span><strong>{{ money(taxAmount) }}</strong></div><div><span>Delivery</span><strong>{{ money(form.delivery_charges) }}</strong></div><div><span>Discount</span><strong>− {{ money(form.discount) }}</strong></div></template><div class="stock-grand"><span>Total (PKR)</span><strong>{{ money(total) }}</strong></div></div>
                            <div class="alert alert-light border mb-0 mt-3">{{ inward ? 'Saving immediately receives the full quantity, updates weighted average cost and posts the supplier payable. No payment is recorded here.' : 'Only available stock can be issued. The final issue value uses the current average cost at the time of saving.' }}</div>
                        </fieldset>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" :disabled="saving" @click="closeCreate">Cancel</button><button type="submit" class="btn btn-primary" :disabled="saving"><span v-if="saving" class="spinner-border spinner-border-sm mr-2"></span>{{ saving ? 'Saving…' : (inward ? 'Create PO & GRN' : 'Issue stock') }}</button></div>
                </form>
            </div></div>
        </div>
        <form ref="printForm" :action="$store.state.api_url + 'api/web/v1/' + printEndpoint" method="POST" target="_blank"><input type="hidden" name="token" :value="$store.state.token" /><input type="hidden" :name="printField" :value="printId" /></form>
    </section>
</template>

<script>
import stockSelect2 from './stockSelect2';
const emptyFilters = () => ({ po_id: '', document_id: '', supplier_id: '', product_id: '', bus_id: '', target: '', from: '', to: '' });
export default {
    name: 'StockMovementPage',
    props: { direction: { type: String, required: true } },
    directives: { searchSelect: stockSelect2 },
    data() { return { records: [], options: { products: [], suppliers: [], buses: [] }, filters: emptyFilters(), pagination: { current_page: 1, last_page: 1, total: 0 }, loading: false, saving: false, optionsLoading: false, optionsReady: false, optionsError: '', error: '', formError: '', success: '', expanded: null, requestVersion: 0, lineKey: 0, form: { items: [] }, printEndpoint: '', printField: '', printId: null }; },
    computed: {
        inward() { return this.direction === 'inward'; },
        modalId() { return 'stock-create-' + this.direction; },
        subtotal() { return this.form.items.reduce((sum, item) => sum + this.lineTotal(item), 0); },
        taxAmount() { return Math.round(this.subtotal * Number(this.form.tax || 0)) / 100; },
        total() { return this.inward ? this.subtotal + this.taxAmount + Number(this.form.delivery_charges || 0) - Number(this.form.discount || 0) : this.subtotal; },
    },
    mounted() { this.loadOptions(); this.load(1); },
    beforeUnmount() { ++this.requestVersion; $('#' + this.modalId).modal('hide'); },
    methods: {
        message(response) { const data = response?.data || response?.response?.data; return data?.errors ? Object.values(data.errors).flat().join('\n') : data?.message || 'Unable to complete the request. Please try again.'; },
        async loadOptions() {
            this.optionsLoading = true; this.optionsError = '';
            try { const response = await this.callApi('get', 'inventory/stock/options'); if (response.status !== 200) throw response; this.options = response.data; this.optionsReady = true; }
            catch (error) { this.optionsError = this.message(error); }
            finally { this.optionsLoading = false; }
        },
        async load(page = 1) {
            const version = ++this.requestVersion;
            this.loading = true; this.error = ''; this.expanded = null;
            try { const response = await this.callApi('post', `inventory/stock/${this.direction}/list`, { ...this.filters, page }); if (version !== this.requestVersion) return; if (response.status !== 200) throw response; this.records = response.data.data; this.pagination = response.data; }
            catch (error) { if (version === this.requestVersion) { this.error = this.message(error); this.records = []; } }
            finally { if (version === this.requestVersion) this.loading = false; }
        },
        resetFilters() { this.filters = emptyFilters(); return this.load(1); },
        product(id) { return this.options.products.find(product => Number(product.id) === Number(id)); },
        lineTotal(line) { return Math.round(Number(line.qty || 0) * Number(this.inward ? line.rate || 0 : this.product(line.product_id)?.avg_price || 0) * 100) / 100; },
        money(value) { return Number(value || 0).toLocaleString('en-PK', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
        dateTime(value) { return value ? new Date(value).toLocaleString('en-PK', { timeZone: 'Asia/Karachi' }) : '—'; },
        quantity(record) { return record.details.reduce((sum, line) => sum + Number(line.qty), 0); },
        value(record) { return record.details.reduce((sum, line) => sum + Number(this.inward ? line.net_amount : line.total), 0); },
        destinations(record) { return [...new Set(record.details.map(line => line.bus_id ? (line.bus?.bus_number || 'Bus #'+line.bus_id) : 'Direct store'))].join(', '); },
        addLine() { this.form.items.push({ key: ++this.lineKey, product_id: '', qty: 1, rate: 0 }); },
        async openCreate() {
            if (this.saving || !this.optionsReady) return;
            this.formError = ''; this.form = { request_id: crypto.randomUUID(), supplier_id: '', target: 'bus', bus_id: '', remarks: '', tax: 0, delivery_charges: 0, discount: 0, items: [] }; this.addLine();
            await this.$nextTick(); $('#' + this.modalId).modal({ backdrop: true, keyboard: true }); $('#' + this.modalId).modal('show');
        },
        closeCreate() { if (!this.saving) $('#' + this.modalId).modal('hide'); },
        validate() {
            if (this.inward && !this.form.supplier_id) return 'Please select a supplier.';
            if (!this.inward && this.form.target === 'bus' && !this.form.bus_id) return 'Please select the bus receiving this stock.';
            const seen = new Set();
            for (const line of this.form.items) {
                const product = this.product(line.product_id);
                if (!product) return 'Please select a product for every row.';
                if (seen.has(String(line.product_id))) return 'Each product should appear once. Combine its quantity into one row.';
                seen.add(String(line.product_id));
                if (!Number.isInteger(Number(line.qty)) || Number(line.qty) < 1) return 'Enter a positive whole-number quantity for every product.';
                if (!this.inward && Number(line.qty) > Number(product.qty)) return `Insufficient stock for ${product.name}. Available: ${product.qty}.`;
                if (this.inward && (line.rate === '' || !Number.isFinite(Number(line.rate)) || Number(line.rate) < 0)) return 'Enter a valid rate for every product.';
            }
            if (!this.form.items.length) return 'Add at least one product.';
            if (this.total < 0) return 'Discount cannot exceed the purchase total.';
            return '';
        },
        async save() {
            if (this.saving) return;
            this.formError = this.validate(); if (this.formError) return;
            this.saving = true;
            try {
                const payload = { ...this.form, bus_id: this.form.target === 'store' ? null : this.form.bus_id, items: this.form.items.map(({ product_id, qty, rate }) => ({ product_id, qty, rate })) };
                const response = await this.callApi('post', `inventory/stock/${this.direction}/create`, payload);
                if (response.status !== 201) throw response;
                this.success = response.data.message;
                this.saving = false;
                await this.$nextTick();
                $('#' + this.modalId).modal('hide');
                this.filters = emptyFilters();
                await Promise.all([this.load(1), this.loadOptions()]);
            } catch (error) { this.formError = this.message(error); }
            finally { this.saving = false; }
        },
        async printRecord(record, po = false) {
            this.printEndpoint = po ? 'po/pdf' : (this.inward ? 'grn/pdf' : 'sin/pdf');
            this.printField = po ? 'po_id' : (this.inward ? 'inward_id' : 'outward_id');
            this.printId = po ? record.po_id : record.id;
            await this.$nextTick(); this.$refs.printForm.submit();
        },
    },
};
</script>

<style scoped>
.stock-workspace{padding:24px 20px;color:#263449}.stock-heading{display:flex;justify-content:space-between;align-items:center;gap:20px;margin-bottom:24px}.stock-heading h1{font-size:28px;margin:6px 0 10px;font-weight:700}.stock-heading p{color:#718096;margin:0}.stock-eyebrow{font-size:11px;font-weight:700;letter-spacing:1.6px;color:#6567df}.stock-card{border:1px solid #e6eaf0;border-radius:12px;box-shadow:0 3px 12px #22334406;overflow:visible}.stock-filters{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px}.stock-filters label,.stock-modal label{font-size:13px;font-weight:600;color:#526078;margin-bottom:7px}.stock-filter-actions{display:flex;align-items:end;gap:8px}.stock-list-heading{padding:22px 24px;display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #edf0f5}.stock-list-heading h2{font-size:17px;margin:0 0 4px}.stock-list-heading span{font-size:12px}.stock-table{margin:0}.stock-table th{background:#f7f9fc;color:#65738a;font-size:12px;white-space:nowrap}.stock-table td{vertical-align:middle}.stock-row-actions{display:flex;gap:6px;white-space:nowrap}.stock-empty{text-align:center;padding:55px!important;color:#7a8799}.stock-detail{background:#f9fbff}.stock-detail>td{padding:20px!important}.stock-pagination{display:flex;justify-content:space-between;align-items:center;padding:18px 24px;gap:15px;border-top:1px solid #edf0f5}.stock-modal{border-radius:14px}.stock-modal .modal-header,.stock-modal .modal-body,.stock-modal .modal-footer{padding:22px 26px}.stock-modal h2{font-size:21px;font-weight:700;margin:0 0 6px}.stock-modal .modal-header p{font-size:12px}.stock-modal .modal-footer{background:#f8faff;border-radius:0 0 14px 14px}.stock-lines th{font-size:12px;white-space:nowrap;background:#f5f7fb}.stock-lines td{vertical-align:middle;padding:12px 8px}.stock-lines .form-control{min-width:100px}.stock-product{min-width:260px;width:38%}.stock-summary{margin:20px 0 0 auto;max-width:350px;border:1px solid #e7ebf3;border-radius:8px;overflow:hidden}.stock-summary>div{display:flex;justify-content:space-between;padding:9px 14px}.stock-grand{background:#eef0ff;font-size:17px;color:#4649bc}.stock-workspace :deep(.select2-container .select2-selection--single){height:42px;border:1px solid #dfe3ee;border-radius:5px}.stock-workspace :deep(.select2-selection__rendered){line-height:40px!important}.stock-workspace :deep(.select2-selection__arrow){height:40px!important}.stock-workspace .form-control{height:42px}.stock-modal fieldset{min-width:0}.stock-modal .table-responsive{overflow:visible}@media(max-width:991px){.stock-modal .table-responsive{overflow-x:auto}.stock-heading{align-items:flex-start}.stock-filters{grid-template-columns:repeat(2,minmax(0,1fr))}.stock-workspace{padding:18px 8px}}@media(max-width:575px){.stock-heading,.stock-pagination{flex-direction:column;align-items:stretch}.stock-filters{grid-template-columns:1fr}.stock-summary{max-width:none}.stock-modal .modal-body{padding:16px}}
</style>
