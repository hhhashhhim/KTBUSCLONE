<template>
  <section class="section booking-discount-reports">
    <div class="section-body">
      <div class="card card-primary report-directory">
        <div class="card-header report-heading">
          <div><h4 class="mb-1">Booking Discounts &amp; Loyalty Reports</h4><p class="text-muted mb-0">Explore savings and loyalty-card use across confirmed ticket sales</p></div>
          <span class="report-count">{{ reports.length }} reports</span>
        </div>
        <div class="card-body">
          <div class="row">
            <div v-for="(report, index) in reports" :key="report.key" class="col-xl-4 col-md-6 mb-3">
              <button type="button" class="report-link" :class="{ active: selected === report.key }" @click="selectReport(report)">
                <span class="report-number">{{ index + 1 }}</span><span class="report-icon"><i :class="report.icon"></i></span>
                <span class="report-description"><strong>{{ report.name }}</strong><small>{{ report.description }}</small></span>
                <i class="fas fa-chevron-right report-arrow"></i>
              </button>
            </div>
          </div>
        </div>
      </div>

      <div v-if="currentReport" class="card report-panel">
        <div class="card-header report-heading">
          <div><h4 class="mb-1">{{ currentReport.name }}</h4><p class="text-muted mb-0">{{ currentReport.description }}</p></div>
          <button class="btn btn-outline-secondary btn-sm" type="button" @click="closeReport"><i class="fas fa-times mr-1"></i> Close</button>
        </div>
        <div class="card-body">
          <form @submit.prevent="runReport(1)">
            <div class="row align-items-end">
              <div class="col-lg-2 col-md-3 form-group"><label>{{ isExpiry ? 'Expiry from' : isCardDirectory ? 'Issued from' : 'Confirmed from' }}</label><input v-model="filters.from" type="date" class="form-control" :disabled="allTime"></div>
              <div class="col-lg-2 col-md-3 form-group"><label>{{ isExpiry ? 'Expiry to' : isCardDirectory ? 'Issued to' : 'Confirmed to' }} <span class="text-danger">*</span></label><input v-model="filters.to" type="date" class="form-control" required></div>
              <div class="col-lg-2 col-md-3 form-group"><label>Date scope</label><select2 v-model="dateScope" :options="dateScopeOptions" :settings="selectSettings('Date scope')" /></div>
              <div v-if="!isCardDirectory && !isCardReport" class="col-lg-2 col-md-3 form-group"><label>Discount type</label><select2 v-model="filters.source" :options="sourceOptions" :settings="selectSettings('All discounts')" /></div>
              <div class="col-lg-2 col-md-3 form-group"><label>Customer CNIC</label><input v-model.trim="filters.cnic" class="form-control" placeholder="13-digit CNIC" inputmode="numeric"></div>
              <div v-if="isCardReport || filters.source === 'discount_card'" class="col-lg-3 col-md-6 form-group"><label>Card categories</label><select2 v-model="filters.card_category_ids" :options="cardCategoryOptions" :settings="{ multiple: true, width: '100%', placeholder: 'All categories', allowClear: true }" /></div>
              <div v-if="!isCardDirectory" class="col-lg-2 col-md-3 form-group"><label>Route</label><select2 v-model="filters.route_id" :options="routeOptions" :settings="selectSettings('All routes')" /></div>
              <div v-if="!isCardDirectory" class="col-lg-2 col-md-3 form-group"><label>Terminal</label><select2 v-model="filters.terminal_id" :options="terminalOptions" :settings="selectSettings('All terminals')" /></div>
              <div v-if="!isCardDirectory" class="col-lg-2 col-md-3 form-group"><label>Booked by</label><select2 v-model="filters.user_id" :options="userOptions" :settings="selectSettings('All users')" /></div>
              <div v-if="!isCardDirectory" class="col-lg-2 col-md-3 form-group"><label>Bus class</label><select2 v-model="filters.bus_class_id" :options="classOptions" :settings="selectSettings('All classes')" /></div>
              <div v-if="!isCardDirectory" class="col-lg-3 col-md-6 form-group"><label class="d-block">History</label><label class="history-toggle"><input v-model="filters.include_removed" type="checkbox"> Include removed / cancelled tickets</label></div>
              <div class="col-12 d-flex justify-content-end report-actions">
                <button class="btn btn-light mr-2" type="button" :disabled="loading" @click="resetFilters">Reset</button>
                <button class="btn btn-primary" type="submit" :disabled="loading"><span v-if="loading" class="spinner-border spinner-border-sm mr-1"></span><i v-else class="fas fa-search mr-1"></i>{{ loading ? 'Loading...' : 'View Report' }}</button>
              </div>
            </div>
          </form>

          <p class="report-note mb-0 mt-3"><i class="fas fa-info-circle mr-1"></i>{{ isExpiry ? 'Expiry dates are used. Removed cards remain visible and are labelled.' : isCardDirectory ? 'Card issue dates are used. Cards without an expiry date remain in this register.' : 'Confirmation dates include both ends of the range. Active booked tickets appear by default; include removed tickets to audit cancellations or moves. Quota savings are included in ticket discount. New card bookings record the exact category and amount; older tickets may show an inferred current category or an unattributed legacy card.' }}</p>
          <p v-if="filters.card_category_ids.length && (isCardReport || filters.source === 'discount_card')" class="text-warning small mt-2 mb-0">A category selection cannot include older card tickets whose category is unknown. Clear the category filter to see every card ticket.</p>
          <div v-if="error" class="alert alert-danger mt-3 mb-0" role="alert">{{ error }}</div>

          <div v-if="hasRun" class="report-results mt-4">
            <div class="results-toolbar"><div><h5 class="mb-1">{{ currentReport.name }}</h5><small class="text-muted">{{ results.from || 'First record' }} to {{ results.to }} · Page {{ results.page }}</small></div><span class="badge badge-light">50 rows per page</span></div>
            <div v-if="isCardDirectory" class="report-summary">
              <div><small>Cards</small><strong>{{ number(results.summary.cards) }}</strong></div><div><small>Expired</small><strong>{{ number(results.summary.expired) }}</strong></div><div><small>Active</small><strong>{{ number(results.summary.active) }}</strong></div><div><small>No expiry</small><strong>{{ number(results.summary.no_expiry) }}</strong></div><div><small>Removed</small><strong>{{ number(results.summary.removed) }}</strong></div>
            </div>
            <div v-else class="report-summary">
              <div><small>Tickets</small><strong>{{ number(results.summary.seats) }}</strong></div>
              <div v-if="filters.include_removed"><small>Removed tickets</small><strong>{{ number(results.summary.removed_tickets) }}</strong></div>
              <div><small>Gross fare</small><strong>Rs {{ money(results.summary.gross_fare) }}</strong></div>
              <div><small>Total savings</small><strong>Rs {{ money(totalSavings(results.summary)) }}</strong></div>
              <div><small>Net sales</small><strong>Rs {{ money(results.summary.net_sales) }}</strong></div>
              <div><small>Loyalty points used</small><strong>{{ number(results.summary.loyalty_points) }}</strong></div>
              <div v-if="isCardReport || filters.source === 'discount_card'"><small>Recorded card savings</small><strong>Rs {{ money(results.summary.recorded_card_savings) }}</strong></div>
            </div>
            <div v-if="!isCardDirectory && results.unattributed_card_tickets" class="alert alert-warning rounded-0 mb-0">{{ number(results.unattributed_card_tickets) }} older card ticket(s) have no reliable category match. They remain in all-card totals, but cannot be assigned to Gold or another category with certainty.</div>
            <div class="table-responsive">
              <table class="table table-bordered table-hover table-sm mb-0">
                <thead><tr>
                  <th v-for="column in columns" :key="column.key" :class="column.numeric ? 'text-right' : ''">{{ column.label }}</th>
                </tr></thead>
                <tbody>
                  <tr v-for="(row, index) in results.rows" :key="isDetail || isCardDirectory ? row.id : index">
                    <td v-for="column in columns" :key="column.key" :class="column.numeric ? 'text-right' : ''">{{ displayCell(row, column) }}</td>
                  </tr>
                  <tr v-if="!results.rows.length"><td :colspan="columns.length" class="text-center text-muted py-5">No matching {{ isCardDirectory ? 'cards' : 'confirmed tickets' }} for these filters.</td></tr>
                </tbody>
              </table>
            </div>
            <div class="pagination-controls"><button type="button" class="btn btn-outline-primary btn-sm" :disabled="loading || results.page <= 1" @click="runReport(results.page - 1)">Previous</button><span>Page {{ results.page }}</span><button type="button" class="btn btn-outline-primary btn-sm" :disabled="loading || !results.has_more" @click="runReport(results.page + 1)">Next</button></div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>

<script>
const localDate = (date) => {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

const emptyFilters = () => {
  const today = new Date()
  return { from: localDate(new Date(today.getFullYear(), today.getMonth(), 1)), to: localDate(today), source: 'all', cnic: '', card_category_ids: [], route_id: '', terminal_id: '', user_id: '', bus_class_id: '', include_removed: false }
}

const moneyFields = ['gross_fare', 'ticket_discount', 'quota_discount', 'terminal_discount', 'schedule_discount', 'net_sales', 'recorded_card_savings']
const breakdown = [
  { key: 'seats', label: 'Seats', numeric: true }, { key: 'invoices', label: 'Invoices', numeric: true },
  { key: 'gross_fare', label: 'Gross fare', numeric: true }, { key: 'ticket_discount', label: 'Ticket discount', numeric: true },
  { key: 'quota_discount', label: 'Quota (included)', numeric: true }, { key: 'terminal_discount', label: 'Terminal discount', numeric: true },
  { key: 'schedule_discount', label: 'Schedule discount', numeric: true }, { key: 'loyalty_points', label: 'Points used', numeric: true },
  { key: 'net_sales', label: 'Net sales', numeric: true },
]

export default {
  data() {
    return {
      selected: '', loading: false, hasRun: false, error: '', filters: emptyFilters(), dateScope: 'range',
      options: { routes: [], terminals: [], users: [], bus_classes: [], card_categories: [] },
      results: { rows: [], summary: {}, page: 1, has_more: false, from: '', to: '' },
      reports: [
        { key: 'loyalty-customers', name: 'Monthly loyalty usage by customer', description: 'Loyalty points used and ticket savings for each customer and month', icon: 'fas fa-id-card' },
        { key: 'customer-discounts', name: 'Customer discount ranking', description: 'Customers receiving the most ticket savings', icon: 'fas fa-users' },
        { key: 'routes', name: 'Route-wise discounts', description: 'Compare discounted ticket sales across routes', icon: 'fas fa-route' },
        { key: 'terminals', name: 'Terminal-wise discounts', description: 'See where discounts were issued', icon: 'fas fa-map-marker-alt' },
        { key: 'staff', name: 'User-wise discounts', description: 'Discount activity by booking staff member', icon: 'fas fa-user-tie' },
        { key: 'bus-classes', name: 'Bus-class discounts', description: 'Compare savings across bus classes', icon: 'fas fa-bus' },
        { key: 'daily', name: 'Daily discount trend', description: 'Discount totals by booking day', icon: 'fas fa-calendar-day' },
        { key: 'monthly', name: 'Monthly discount trend', description: 'Month-by-month savings and loyalty points', icon: 'fas fa-calendar-alt' },
        { key: 'methods', name: 'Discount method summary', description: 'Ticket discount categories and other fare reductions', icon: 'fas fa-tags' },
        { key: 'tickets', name: 'Discounted ticket details', description: 'Individual invoice, customer, seat and discount amounts', icon: 'fas fa-ticket-alt' },
        { key: 'card-categories', name: 'Card category usage', description: 'Gold and other categories, with recorded and inferred history separated', icon: 'fas fa-layer-group' },
        { key: 'card-usage', name: 'Discount card ticket history', description: 'Every discounted card ticket, searchable by CNIC and multiple categories', icon: 'fas fa-history' },
        { key: 'card-register', name: 'Cards issued by category', description: 'Issued cards, holders and expiry dates, including cards without expiry', icon: 'fas fa-address-card' },
        { key: 'card-expiry', name: 'Discount card expiry', description: 'Cards expiring in a period, including expired and removed cards', icon: 'fas fa-hourglass-end' },
      ],
    }
  },
  computed: {
    currentReport() { return this.reports.find(item => item.key === this.selected) || null },
    isCardReport() { return ['card-categories', 'card-usage', 'card-register', 'card-expiry'].includes(this.selected) },
    isCardDirectory() { return ['card-register', 'card-expiry'].includes(this.selected) },
    isExpiry() { return this.selected === 'card-expiry' },
    isDetail() { return ['tickets', 'card-usage'].includes(this.selected) },
    allTime() { return this.dateScope === 'all_time' },
    dateScopeOptions() { return [{ id: 'range', text: 'Selected dates' }, { id: 'all_time', text: 'From first record through end date' }] },
    sourceOptions() { return [{ id: 'all', text: 'All discount types' }, { id: 'discount_card', text: 'Discount card only' }, { id: 'other', text: 'Other discounts (including loyalty)' }] },
    cardCategoryOptions() { return (this.options.card_categories || []).map(item => ({ id: item.id, text: item.name })) },
    routeOptions() { return this.asOptions(this.options.routes) },
    terminalOptions() { return this.asOptions(this.options.terminals) },
    userOptions() { return this.asOptions(this.options.users) },
    classOptions() { return this.asOptions(this.options.bus_classes) },
    columns() {
      if (this.isCardDirectory) return [
        { key: 'customer', label: 'Customer' }, { key: 'cnic', label: 'CNIC' }, { key: 'card_number', label: 'Card #' },
        { key: 'card_category', label: 'Category' }, { key: 'assigned_at', label: 'Assigned at' },
        { key: 'expiry_date', label: 'Expiry date' }, { key: 'card_status', label: 'Status' },
      ]
      if (this.isDetail) return [
        { key: 'created_at', label: 'Booked at' }, { key: 'invoice_id', label: 'Invoice #'}, { key: 'customer', label: 'Customer' },
        { key: 'cnic', label: 'CNIC' }, { key: 'card_category', label: 'Card category' }, { key: 'attribution', label: 'Category source' },
        { key: 'route', label: 'Route' }, { key: 'terminal', label: 'Terminal' }, { key: 'user_name', label: 'Booked by' },
        { key: 'seat_no', label: 'Seat' }, { key: 'discount_type', label: 'Method' },
        { key: 'ticket_status', label: 'Ticket status' },
        ...breakdown.filter(item => !['seats', 'invoices'].includes(item.key)),
        { key: 'recorded_card_savings', label: 'Recorded card savings', numeric: true },
      ]
      const first = [{ key: 'group_label', label: this.groupLabel() }]
      if (this.selected === 'card-categories') first.push({ key: 'attribution', label: 'Category source' })
      if (this.selected === 'loyalty-customers') first.push({ key: 'reference', label: 'CNIC' }, { key: 'period', label: 'Month' })
      if (this.selected === 'customer-discounts') first.push({ key: 'reference', label: 'CNIC' })
      if (this.selected === 'loyalty-customers') return [...first, ...breakdown.filter(item => !['quota_discount', 'terminal_discount', 'schedule_discount'].includes(item.key))]
      return [...first, ...breakdown]
    },
  },
  created() { this.loadOptions() },
  methods: {
    selectSettings(placeholder) { return { width: '100%', placeholder, allowClear: true } },
    asOptions(items) { return [{ id: '', text: '' }, ...items.map(item => ({ id: item.id, text: item.name }))] },
    groupLabel() { return ({ routes: 'Route', terminals: 'Terminal', staff: 'User', 'bus-classes': 'Bus class', daily: 'Booking date', monthly: 'Booking month', methods: 'Method', 'card-categories': 'Card category' })[this.selected] || 'Customer' },
    selectReport(report) {
      this.selected = report.key; this.hasRun = false; this.error = ''; this.dateScope = 'range'; this.filters = emptyFilters()
      if (this.isCardReport) this.filters.source = 'discount_card'
      if (this.isExpiry) {
        const today = new Date()
        this.filters.from = localDate(today)
        this.filters.to = localDate(new Date(today.getFullYear(), today.getMonth(), today.getDate() + 30))
      }
    },
    closeReport() { this.selected = ''; this.hasRun = false; this.error = '' },
    resetFilters() { this.selectReport(this.currentReport) },
    async loadOptions() {
      try {
        const response = await this.callApi('get', 'reports/booking-discounts/options')
        if (response.status === 200) this.options = response.data
        else this.error = response.data?.message || 'Unable to load report filters.'
      } catch (error) { this.error = 'Unable to load report filters.' }
    },
    async runReport(page) {
      if (!this.selected || this.loading) return
      if (!this.filters.to || (!this.allTime && (!this.filters.from || this.filters.from > this.filters.to))) { this.error = 'Choose a valid date range, or select From first record.'; return }
      this.loading = true; this.error = ''
      try {
        const response = await this.callApi('post', 'reports/booking-discounts/run', { report: this.selected, ...this.filters, from: this.allTime ? null : this.filters.from, card_category_ids: (this.isCardReport || this.filters.source === 'discount_card') ? this.filters.card_category_ids : [], page })
        if (response.status === 200) { this.results = response.data; this.hasRun = true }
        else this.error = response.data?.message || Object.values(response.data?.errors || {}).flat().join(' ') || 'Unable to load this report.'
      } catch (error) { this.error = 'Unable to load this report. Please try again.' }
      finally { this.loading = false }
    },
    number(value) { return Number(value || 0).toLocaleString('en-PK', { maximumFractionDigits: 2 }) },
    money(value) { return Number(value || 0).toLocaleString('en-PK', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) },
    totalSavings(summary) { return Number(summary.ticket_discount || 0) + Number(summary.terminal_discount || 0) + Number(summary.schedule_discount || 0) },
    displayCell(row, column) {
      const value = row[column.key]
      if (column.key === 'discount_type') return ({ card: 'Loyalty card', discount: 'Discount card' })[value] || value || 'Fare/other discount'
      if (moneyFields.includes(column.key)) return this.money(value)
      if (column.numeric) return this.number(value)
      return value === null || value === undefined || value === '' ? '—' : value
    },
  },
}
</script>

<style scoped>
.booking-discount-reports { --ink: #263b70; --accent: #6777ef; }
.report-directory, .report-panel { border: 0; border-radius: 12px; box-shadow: 0 5px 22px rgba(31,45,61,.08); overflow: hidden; }
.report-heading { min-height: 84px; padding: 18px 24px; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
.report-heading h4 { color: var(--ink); }
.report-count { color: var(--accent); background: #eef0ff; border-radius: 20px; padding: 7px 13px; white-space: nowrap; font-size: 12px; font-weight: 700; }
.report-link { display: flex; align-items: center; width: 100%; min-height: 82px; padding: 14px; color: #3d4655; text-align: left; border: 1px solid #edf0f5; border-radius: 10px; background: #fff; cursor: pointer; transition: .2s ease; }
.report-link:hover, .report-link.active { color: var(--accent); border-color: #cbd1ff; background: #f8f9ff; transform: translateY(-2px); box-shadow: 0 6px 16px rgba(103,119,239,.13); }
.report-number { align-self: flex-start; color: #a3a9b5; font-size: 11px; margin-right: 8px; }
.report-icon { display: grid; place-items: center; flex: 0 0 42px; height: 42px; margin-right: 12px; border-radius: 10px; color: var(--accent); background: #eef0ff; font-size: 17px; }
.report-description { flex: 1; }
.report-description strong, .report-description small { display: block; }
.report-description strong { font-size: 14px; margin-bottom: 3px; }
.report-description small { color: #8b93a1; line-height: 1.35; }
.report-arrow { margin-left: 8px; color: #c3c8d1; font-size: 11px; }
.report-actions .btn { min-height: 40px; }
.history-toggle { display: flex; align-items: center; gap: 8px; min-height: 42px; margin: 0; padding: 8px 10px; border: 1px solid #e4e6ef; border-radius: 5px; font-weight: 400; font-size: 13px; }
.history-toggle input { margin: 0; }
.report-note { color: #58677d; background: #f5f7fc; border-left: 3px solid var(--accent); border-radius: 4px; padding: 10px 13px; font-size: 13px; }
.report-results { border: 1px solid #e9ebf1; border-radius: 10px; overflow: hidden; }
.results-toolbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 16px 18px; background: #f8f9fc; }
.report-summary { display: flex; flex-wrap: wrap; gap: 18px; padding: 14px 18px; background: #eef1f7; border-top: 1px solid #e2e7ef; border-bottom: 1px solid #e2e7ef; }
.report-summary > div { min-width: 135px; padding-right: 18px; border-right: 1px solid #d4dae5; }
.report-summary small, .report-summary strong { display: block; }
.report-summary small { color: #7d8797; text-transform: uppercase; font-size: 11px; }
.report-summary strong { color: var(--ink); font-size: 15px; }
.report-results thead th { white-space: nowrap; color: #fff; background: var(--ink); border-color: #405482; padding: 10px 8px; font-size: 12px; }
.report-results tbody td { padding: 9px 8px; vertical-align: middle; white-space: nowrap; }
.pagination-controls { display: flex; justify-content: flex-end; align-items: center; gap: 12px; padding: 13px 18px; }
:deep(.select2-container) { width: 100% !important; }
:deep(.select2-selection--single) { min-height: 42px; border-color: #e4e6ef; }
:deep(.select2-selection__rendered) { line-height: 40px; }
:deep(.select2-selection__arrow) { height: 40px; }
@media (max-width: 767px) { .report-heading, .results-toolbar { align-items: flex-start; flex-direction: column; } }
</style>
