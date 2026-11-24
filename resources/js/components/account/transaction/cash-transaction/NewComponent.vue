<template>
    <div
        class="modal fade"
        id="newTransaction"
        tabindex="-1"
        role="dialog"
        aria-labelledby="myLargeModalLabel"
        aria-hidden="true"
    >
        <div class="modal-dialog modal-lg modal-dialog-centered" style="max-width: 960px;">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="myLargeModalLabel">
                        New Cash Transaction
                    </h5>
                    <button
                        type="button"
                        class="close"
                        data-dismiss="modal"
                        aria-label="Close"
                        @click="closeModal()"
                    >
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <!-- Transaction Type -->
                        <div class="form-group col-md-6">
                            <label class="d-block">Transaction Type <span class="text-danger">*</span></label>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="radio" id="cp" value="CP" v-model="addData.type">
                                <label class="form-check-label" for="cp">Cash Payment</label>
                            </div>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="radio" id="cr" value="CR" v-model="addData.type">
                                <label class="form-check-label" for="cr">Cash Receipt</label>
                            </div>
                        </div>

                        <!-- Terminal -->
                        <div class="form-group col-md-12">
                            <label>Terminal</label>
                            <select2 
                                v-model="addData.terminal" 
                                :options="terminalsMapped" 
                                :settings="{ width: '100%', dropdownParent: '#newTransaction', placeholder: 'Select From Following' }" 
                            />
                        </div>

                        <!-- Cash Ledger -->
                        <div class="form-group col-md-6">
                            <label>Cash Ledger <span class="text-danger">*</span></label>
                            <select2 
                                v-model="addData.cash_ledger" 
                                :options="cashesMapped" 
                                :settings="{ width: '100%', dropdownParent: '#newTransaction', placeholder: 'Select From Following' }" 
                            />
                        </div>

                        <!-- Cash Narration -->
                        <div class="form-group col-md-6">
                            <label>Cash Narration <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" v-model="addData.narration"/>
                        </div>
                    </div>

                    <!-- Transaction Rows -->
                    <div class="border p-2 mb-2">
                        <div class="d-flex justify-content-between">
                            <h5>Transaction <small class="text-danger">(Amount  {{ finalData.total_amount }})</small></h5>
                            <div>
                                <button type="button" class="btn btn-outline-success" @click="addTransactionRow">Add Account</button>
                            </div>
                        </div>

                        <!-- Table Head -->
                        <div class="row" v-if="transactionLoop > 0">
                            <div class="form-group col-md-4"><label>Ledger <span class="text-danger">*</span></label></div>
                            <div class="form-group col-md-3"><label>Amount <span class="text-danger">*</span></label></div>
                            <div class="form-group col-md-3"><label>Narration <span class="text-danger">*</span></label></div>
                            <div class="form-group col-md-2"><label>Remove</label></div>
                        </div>

                        <!-- Transaction Row Items -->
                        <div class="row" v-for="(i, index) in transactionLoop" :key="index">
                            <div class="form-group mb-2 col-md-4">
                                <select2 
                                    v-model="addData.ledgers[index]"
                                    :options="headsMapped"
                                    @select="saveTransactionRow($event, 'first', index)"
                                    :settings="{ width: '100%', dropdownParent: '#newTransaction', placeholder: 'Select From Following' }"
                                />
                            </div>
                            <div class="form-group mb-2 col-md-3">
                                <input class="form-control" type="text" 
                                    :value="addData.amounts[index]" 
                                    @keyup="saveTransactionRow($event, 'second', index)" 
                                    @keypress="$numberValidate($event, {dot:true})"
                                >
                            </div>
                            <div class="form-group mb-2 col-md-3">
                                <input class="form-control" type="text" 
                                    :value="addData.narrations[index]" 
                                    @change="saveTransactionRow($event, 'third', index)" 
                                    @keyup.enter="addTransactionRow"
                                />
                            </div>
                            <div class="form-group mb-2 col-md-2">
                                <button type="button" class="mt-1 btn-sm btn btn-outline-danger" @click="removeTransactionRow($event, index)">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer bg-whitesmoke br">
                    <button type="button" class="btn btn-primary" :class="{ 'disabled btn-progress': btnLoading }" @click="add()">Save</button>
                    <button type="button" class="btn btn-secondary" data-dismiss="modal" @click="closeModal()">Close</button>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
export default {
  props: ['btnLoading', 'addData', 'terminals', 'cashes', 'heads'],
  data() {
    return {
        finalData: { total_amount : 0 },
        transactionLoop: 0,
    }
  },
  computed: {
      terminalsMapped() {
          return this.terminals.map(t => ({ id: t.id, text: t.name }));
      },
      cashesMapped() {
          return this.cashes.map(c => ({ id: c.id, text: c.name }));
      },
      headsMapped() {
          return this.heads.map(h => ({ id: h.id, text: h.name }));
      }
  },
  methods: {
        add() {
            this.$emit('add');
        },
        saveTransactionRow(event, fieldName, index) {
            if (fieldName === "first") this.addData.ledgers[index] = event.id;
            if (fieldName === "second") this.addData.amounts[index] = event.target.value ? event.target.value : 0;
            if (fieldName === "third") this.addData.narrations[index] = event.target.value;
            this.totalAmount();
        },
        addTransactionRow() {
            this.addData.ledgers.push(null);
            this.addData.amounts.push(0);
            this.addData.narrations.push('');
            this.transactionLoop++;
            this.totalAmount();
        },
        removeTransactionRow(event, index) {
            this.addData.ledgers.splice(index, 1);
            this.addData.amounts.splice(index, 1);
            this.addData.narrations.splice(index, 1);
            this.transactionLoop--;
            this.totalAmount();
        },
        totalAmount() {
            this.finalData.total_amount = this.addData.amounts.reduce((acc, val) => acc + parseFloat(val || 0), 0);
        },
        closeModal() {
            $(".modal").modal('hide');
        }
    }
}
</script>
