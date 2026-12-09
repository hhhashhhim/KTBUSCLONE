<?php

namespace App\Services;

use App\Models\Account\AccountHead;
use App\Models\Account\AccountTransaction;
use App\Models\Inventory\{Product, Supplier, MaterialRequest, MaterialRequestDetail, PurchaseRequisitionNote, PurchaseRequisitionNoteDetail, BidSummary, BidDetail, PurchaseOrder, PurchaseOrderDetail, GoodReceiveNote, GoodReceiveNoteDetail, StoreIssuanceNote, StoreIssuanceNoteDetail};
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Combined workflows using existing documents; no schema changes or historical rewrites. */
class DirectStockService
{
    private function meta(): array
    {
        return ['company_id' => auth()->user()->company_id, 'added_by' => auth()->id()];
    }

    private function lockCompany(): void
    {
        // Serializes retries and journal numbering for these workflows; products also get row locks.
        DB::table('companies')->where('id', auth()->user()->company_id)->lockForUpdate()->first();
    }

    public function receive(array $data): GoodReceiveNote
    {
        return DB::transaction(function () use ($data) {
            $this->lockCompany();
            $meta = $this->meta();
            $reference = 'DIRECT-' . $data['request_id'];
            $existing = BidSummary::where('company_id', $meta['company_id'])->where('added_by', auth()->id())->where('quotation_ref', $reference)->first();
            if ($existing) {
                $po = PurchaseOrder::where('bid_id', $existing->id)->where('company_id', $meta['company_id'])->firstOrFail();
                return GoodReceiveNote::where('po_id', $po->id)->where('company_id', $meta['company_id'])->firstOrFail();
            }
            $products = Product::where('company_id', $meta['company_id'])->whereIn('id', array_column($data['items'], 'product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $supplier = Supplier::where('company_id', $meta['company_id'])->lockForUpdate()->findOrFail($data['supplier_id']);
            $lines = $this->costs($data);
            $total = round(array_sum(array_column($lines, 'net_amount')), 2);
            // The legacy Bid/PO schema requires an MR link. Keep this supporting record invisible in the new UI.
            $mr = MaterialRequest::create($meta + ['requested_by' => auth()->id(), 'status' => 6]);
            $prn = PurchaseRequisitionNote::create($meta + ['mr_id' => $mr->id, 'status' => 2]);
            $bid = BidSummary::create($meta + [
                'mr_id' => $mr->id, 'prn_id' => $prn->id, 'supplier_id' => $supplier->id, 'status' => 2,
                'total_amount' => array_sum(array_column($lines, 'total')), 'total' => $total,
                'tax' => $data['tax'], 'tax_amount' => array_sum(array_column($lines, 'tax_amount')),
                'delivery_charges' => $data['delivery_charges'], 'discount' => $data['discount'],
                'advance' => 0, 'advance_amount' => 0, 'after_delivery' => 100, 'after_delivery_amount' => $total,
                'terms_condition' => $data['remarks'] ?? '', 'quotation_date' => now()->toDateString(), 'quotation_ref' => $reference,
            ]);
            $po = PurchaseOrder::create($meta + ['mr_id' => $mr->id, 'prn_id' => $prn->id, 'bid_id' => $bid->id, 'supplier_id' => $supplier->id, 'total' => $total, 'remaining' => $total, 'status' => 2]);
            $grn = GoodReceiveNote::create($meta + ['po_id' => $po->id, 'supplier_id' => $supplier->id, 'received_by' => auth()->user()->name]);
            $supplierHead = $this->headFor($supplier, 'supplier_head_id', $supplier->name . '-' . $supplier->cnic . ' | LIABILITIES LEDGER', [2, 8, 40, 41]);
            $document = $this->document();
            $journalValue = 0;
            $stockValue = 0;
            foreach ($lines as $line) {
                $product = $products->get($line['product_id']);
                if (!$product) throw ValidationException::withMessages(['items' => 'A selected product is no longer available.']);
                MaterialRequestDetail::create(['mr_id' => $mr->id, 'product_id' => $product->id, 'qty' => $line['qty'], 'store_Issued_qty' => 0, 'reason' => 'Direct purchase: ' . ($data['remarks'] ?? ''), 'company_id' => $meta['company_id']]);
                PurchaseRequisitionNoteDetail::create(['prn_id' => $prn->id, 'product_id' => $product->id, 'qty' => $line['qty'], 'company_id' => $meta['company_id']]);
                BidDetail::create($line + ['bid_id' => $bid->id, 'company_id' => $meta['company_id']]);
                PurchaseOrderDetail::create([
                    'po_id' => $po->id, 'company_id' => $meta['company_id'], 'product_id' => $product->id,
                    'qty' => $line['qty'], 'rate' => $line['rate'], 'sub_total' => $line['total'], 'tax' => $line['tax'],
                    'tax_amount' => $line['tax_amount'], 'delivery' => $line['delivery_charges'], 'discount' => $line['discount'], 'net_amount' => $line['net_amount'],
                    // This legacy column is TINYINT/boolean. Quantities are authoritatively stored in GRN details.
                    'gate_receive_note' => 1, 'store_received' => 1,
                ]);
                GoodReceiveNoteDetail::create([
                    'good_receive_note_id' => $grn->id, 'company_id' => $meta['company_id'], 'product_id' => $product->id,
                    'qty' => $line['qty'], 'rate' => $line['rate'], 'total' => $line['total'], 'tax' => $line['tax_amount'],
                    'delivery_charges' => $line['delivery_charges'], 'discount' => $line['discount'], 'net_amount' => $line['net_amount'],
                ]);
                $qty = (int) $product->qty + $line['qty'];
                $product->avg_price = round(((float) $product->qty * (float) $product->avg_price + $line['net_amount']) / $qty, 2);
                $product->qty = $qty;
                $product->save();
                $head = $this->headFor($product, 'product_head_id', $product->name . '-|PRODUCT LEDGER', [1, 6, 15, 18]);
                // Existing journals store whole rupees. Cumulative rounding keeps the journal balanced.
                $stockValue += $line['net_amount'];
                $lineJournal = round($stockValue) - $journalValue;
                $journalValue += $lineJournal;
                $this->post($head, $supplierHead, $document, 'GRN', $grn->id, $lineJournal, 0, 'Direct PO ' . $po->id . ': ' . $product->name . ' x ' . $line['qty']);
            }
            $this->post($supplierHead, $head, $document, 'GRN', $grn->id, 0, $journalValue, 'Supplier payable for direct PO ' . $po->id);
            ActivityLogger::log('Inventory Stock In', 'create', 'Direct PO and GRN created', $grn->id, [], ['po_id' => $po->id, 'prn_id' => $prn->id, 'bid_id' => $bid->id, 'total' => $total]);
            return $grn;
        }, 3);
    }

    /** Allocate order-level costs in cents, retaining the remainder on the final line. */
    public function costs(array $data): array
    {
        $bases = array_map(fn ($item) => (int) round($item['qty'] * $item['rate'] * 100), $data['items']);
        $subtotal = array_sum($bases);
        $charges = ['tax_amount' => (int) round($subtotal * $data['tax'] / 100), 'delivery_charges' => (int) round($data['delivery_charges'] * 100), 'discount' => (int) round($data['discount'] * 100)];
        if ($subtotal + $charges['tax_amount'] + $charges['delivery_charges'] > 9999999999) {
            throw ValidationException::withMessages(['items' => 'Purchase value exceeds the supported limit. Please split it into smaller purchases.']);
        }
        if ($charges['discount'] > $subtotal + $charges['tax_amount'] + $charges['delivery_charges']) {
            throw ValidationException::withMessages(['discount' => 'Discount cannot exceed the purchase total.']);
        }
        $allocated = array_fill_keys(array_keys($charges), 0);
        $lines = [];
        foreach ($data['items'] as $i => $item) {
            $line = ['product_id' => $item['product_id'], 'qty' => (int) $item['qty'], 'rate' => round($item['rate'], 2), 'total' => $bases[$i] / 100, 'tax' => $data['tax']];
            foreach ($charges as $key => $cents) {
                // Cumulative rounding avoids negative final remainders on many small lines.
                $through = array_sum(array_slice($bases, 0, $i + 1));
                $target = (int) round($cents * ($subtotal ? $through / $subtotal : ($i + 1) / count($bases)));
                $line[$key] = ($target - $allocated[$key]) / 100;
                $allocated[$key] = $target;
            }
            $line['net_amount'] = round($line['total'] + $line['tax_amount'] + $line['delivery_charges'] - $line['discount'], 2);
            if ($line['net_amount'] < 0) throw ValidationException::withMessages(['discount' => 'Please reduce the discount; a product has a negative net cost.']);
            $lines[] = $line;
        }
        return $lines;
    }

    public function issue(array $data): StoreIssuanceNote
    {
        return DB::transaction(function () use ($data) {
            $this->lockCompany();
            $meta = $this->meta();
            $reference = '[Request:' . $data['request_id'] . ']';
            $existing = MaterialRequestDetail::where('company_id', $meta['company_id'])->where('reason', 'like', '%' . $reference)->first();
            if ($existing) return StoreIssuanceNote::where('company_id', $meta['company_id'])->where('added_by', auth()->id())->where('mr_id', $existing->mr_id)->firstOrFail();
            $products = Product::where('company_id', $meta['company_id'])->whereIn('id', array_column($data['items'], 'product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($data['items'] as $line) {
                $product = $products->get($line['product_id']);
                if (!$product || $product->qty < $line['qty']) {
                    throw ValidationException::withMessages(['items' => 'Insufficient stock for ' . ($product->name ?? 'the selected product') . '. Available: ' . ($product->qty ?? 0) . '.']);
                }
            }
            $mr = MaterialRequest::create($meta + ['requested_by' => auth()->id(), 'status' => 2]);
            $sin = StoreIssuanceNote::create($meta + ['requested_by' => auth()->user()->name, 'mr_id' => $mr->id, 'status' => 2]);
            $store = $this->head('STORE EXPENSE | EXPENSE LEDGER', [5, 15, 48, 60]);
            $document = $this->document();
            $total = 0;
            $journalValue = 0;
            foreach ($data['items'] as $line) {
                $product = $products[$line['product_id']];
                $value = round($line['qty'] * $product->avg_price, 2);
                $busId = $data['target'] === 'bus' ? $data['bus_id'] : null;
                MaterialRequestDetail::create(['mr_id' => $mr->id, 'product_id' => $product->id, 'bus_id' => $busId, 'qty' => $line['qty'], 'store_Issued_qty' => $line['qty'], 'reason' => ($data['remarks'] ?? '') . ' ' . $reference, 'company_id' => $meta['company_id']]);
                StoreIssuanceNoteDetail::create(['store_issuance_note_id' => $sin->id, 'product_id' => $product->id, 'bus_id' => $busId, 'qty' => $line['qty'], 'rate' => $product->avg_price, 'total' => $value, 'company_id' => $meta['company_id']]);
                $product->qty -= $line['qty'];
                $product->save();
                $head = $this->headFor($product, 'product_head_id', $product->name . '-|PRODUCT LEDGER', [1, 6, 15, 18]);
                $total += $value;
                $lineJournal = round($total) - $journalValue;
                $journalValue += $lineJournal;
                $this->post($head, $store, $document, 'SIN', $sin->id, 0, $lineJournal, 'Direct stock issue: ' . $product->name . ' x ' . $line['qty'] . ($busId ? ' bus #' . $busId : ' direct store'));
            }
            $this->post($store, $head, $document, 'SIN', $sin->id, $journalValue, 0, 'Direct stock issuance SIN ' . $sin->id);
            ActivityLogger::log('Inventory Stock Out', 'create', 'Direct MR and SIN created', $sin->id, [], ['mr_id' => $mr->id, 'total' => $total, 'target' => $data['target']]);
            return $sin;
        }, 3);
    }

    private function document(): int
    {
        return 1 + (int) AccountTransaction::where('company_id', auth()->user()->company_id)->where('type', 'JV')->max('document_id');
    }

    private function headFor($model, string $column, string $name, array $levels): AccountHead
    {
        if ($model->$column) return AccountHead::where('company_id', auth()->user()->company_id)->findOrFail($model->$column);
        $head = $this->head($name, $levels);
        $model->$column = $head->id;
        $model->save();
        return $head;
    }

    private function head(string $name, array $levels): AccountHead
    {
        $keys = array_combine(['parent_account_id', 'account_id', 'parent_group_id', 'group_id'], $levels);
        $query = $keys + ['company_id' => auth()->user()->company_id, 'name' => strtoupper($name)];
        return AccountHead::where($query)->first() ?: AccountHead::create($query + ['added_by' => auth()->id(), 'code' => str_pad(1 + (int) AccountHead::where('company_id', auth()->user()->company_id)->where('group_id', $levels[3])->max('code'), 4, '0', STR_PAD_LEFT)]);
    }

    private function post(AccountHead $head, AccountHead $other, int $document, string $type, int $id, float $debit, float $credit, string $text): void
    {
        AccountTransaction::create($this->meta() + [
            'terminal_id' => auth()->user()->terminal_id ?: 0, 'account_head_id' => $head->id, 'other_account_head_id' => $other->id,
            'document_id' => $document, 'type' => 'JV', 'posting_type' => $type, 'posting_id' => $id, 'debit' => round($debit, 2), 'credit' => round($credit, 2),
            'narration' => $text, 'time' => now(), 'approved' => 1, 'approved_by' => 0,
            'parent_account_id' => $head->parent_account_id, 'account_id' => $head->account_id, 'parent_group_id' => $head->parent_group_id, 'group_id' => $head->group_id,
        ]);
    }
}
