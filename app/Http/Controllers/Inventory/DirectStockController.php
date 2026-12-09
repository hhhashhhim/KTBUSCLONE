<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\admin\Role;
use App\Models\Bus\Bus;
use App\Models\Inventory\{Product, Supplier, GoodReceiveNote, StoreIssuanceNote};
use App\Services\DirectStockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DirectStockController extends Controller
{
    private function authorizeInventory(): void
    {
        $role = Role::find(auth()->user()->role_id);
        $allowed = strtolower(trim($role->name ?? '')) === 'admin';
        foreach ($role->permissions ?? [] as $menu) {
            // Same parent permission as the existing Inventory sidebar; no role migration.
            if (in_array($menu['name'] ?? '', ['inventory', 'fleet-maintenance'], true) && !empty($menu['allow'])) $allowed = true;
        }
        abort_unless($allowed, 403, 'You do not have access to Inventory.');
    }

    public function options()
    {
        $this->authorizeInventory();
        $company = auth()->user()->company_id;
        return response()->json([
            'products' => Product::where('company_id', $company)->orderBy('name')->get(['id', 'name', 'qty', 'avg_price']),
            'suppliers' => Supplier::where('company_id', $company)->orderBy('name')->get(['id', 'name']),
            'buses' => Bus::where('company_id', $company)->orderBy('bus_number')->get(['id', 'bus_number']),
        ]);
    }

    public function index(Request $request, string $direction)
    {
        $this->authorizeInventory();
        abort_unless(in_array($direction, ['inward', 'outward'], true), 404);
        $request->validate([
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d' . ($request->filled('from') ? '|after_or_equal:from' : ''),
            'po_id' => 'nullable|integer|min:1', 'supplier_id' => 'nullable|integer|min:1',
            'product_id' => 'nullable|integer|min:1', 'bus_id' => 'nullable|integer|min:1',
            'document_id' => 'nullable|integer|min:1', 'mr_id' => 'nullable|integer|min:1',
            'target' => 'nullable|in:bus,store', 'page' => 'nullable|integer|min:1',
        ]);
        $inward = $direction === 'inward';
        $query = $inward ? GoodReceiveNote::with('supplier:id,name', 'purchaseOrder.bid', 'details.product:id,name')
            : StoreIssuanceNote::with('details.product:id,name', 'details.bus:id,bus_number');
        $query->where('company_id', auth()->user()->company_id);
        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if ($request->filled($key)) $query->where('created_at', $operator, $request->$key . ($key === 'from' ? ' 00:00:00' : ' 23:59:59'));
        }
        if ($request->filled('document_id')) $query->whereKey($request->document_id);
        foreach ($inward ? ['po_id', 'supplier_id'] : ['mr_id'] as $key) {
            if ($request->filled($key)) $query->where($key, $request->$key);
        }
        if ($request->filled('product_id') || (!$inward && ($request->filled('bus_id') || $request->filled('target')))) {
            $query->whereHas('details', function ($details) use ($request, $inward) {
                if ($request->filled('product_id')) $details->where('product_id', $request->product_id);
                if (!$inward) {
                    if ($request->filled('bus_id')) $details->where('bus_id', $request->bus_id);
                    if ($request->target === 'bus') $details->whereNotNull('bus_id');
                    if ($request->target === 'store') $details->whereNull('bus_id');
                }
            });
        }
        return response()->json($query->latest('id')->paginate(25));
    }

    public function store(Request $request, string $direction, DirectStockService $service)
    {
        $this->authorizeInventory();
        abort_unless(in_array($direction, ['inward', 'outward'], true), 404);
        $company = auth()->user()->company_id;
        $rules = [
            'request_id' => 'required|uuid', 'remarks' => 'nullable|string|max:180',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('company_id', $company)],
            'items.*.qty' => 'required|integer|min:1|max:1000000',
        ];
        if ($direction === 'inward') {
            $rules += [
                'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('company_id', $company)],
                'tax' => 'required|numeric|min:0|max:100', 'delivery_charges' => 'required|numeric|min:0|max:99999999',
                'discount' => 'required|numeric|min:0|max:99999999', 'items.*.rate' => 'required|numeric|min:0|max:99999999|regex:/^\d+(\.\d{1,2})?$/',
            ];
        } else {
            $rules += ['target' => 'required|in:bus,store', 'bus_id' => ['nullable', 'required_if:target,bus', 'integer', Rule::exists('buses', 'id')->where('company_id', $company)->whereNull('deleted_at')]];
        }
        $data = $request->validate($rules);
        try {
            $record = $direction === 'inward' ? $service->receive($data) : $service->issue($data);
            return response()->json(['id' => $record->id, 'po_id' => $record->po_id, 'mr_id' => $record->mr_id,
                'message' => $direction === 'inward' ? 'PO #' . $record->po_id . ' and GRN #' . $record->id . ' created. Stock and average prices updated.' : 'MR #' . $record->mr_id . ' and SIN #' . $record->id . ' created. Stock issued successfully.'], 201);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $reference = (string) Str::uuid();
            Log::error('direct_stock_failed', ['reference' => $reference, 'direction' => $direction, 'company_id' => $company, 'user_id' => auth()->id(), 'exception' => $e]);
            return response()->json(['message' => 'Unable to save stock. No changes were committed. Please retry or contact support. Reference: ' . $reference], 500);
        }
    }
}
