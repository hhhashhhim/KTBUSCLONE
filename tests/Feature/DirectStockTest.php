<?php

namespace Tests\Feature;

use App\Http\Controllers\Inventory\DirectStockController;
use App\Models\Inventory\{Product, PurchaseOrder, GoodReceiveNote, StoreIssuanceNote};
use App\Models\User;
use App\Services\DirectStockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DirectStockTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('companies', fn (Blueprint $t) => $t->id());
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->text('permissions')->nullable(); $t->softDeletes(); });
        Schema::create('buses', function (Blueprint $t) { $t->id(); $t->integer('company_id'); $t->string('bus_number'); $t->softDeletes(); });
        // Run the actual existing inventory schemas only on a fresh in-memory database.
        $paths = array_merge(glob(database_path('migrations/2025_04_24_*.php')), glob(database_path('migrations/2025_10_04_*add_bus_id_to*.php')), [
            database_path('migrations/2024_06_27_164333_create_account_heads_table.php'),
            database_path('migrations/2024_08_20_111645_create_account_transaction_table.php'),
            database_path('migrations/2022_09_12_095623_create_activity_logs_table.php'),
        ]);
        foreach ($paths as $path) {
            $class = Str::studly(implode('_', array_slice(explode('_', basename($path, '.php')), 4)));
            if (class_exists($class, false)) $migration = new $class;
            else { $migration = require $path; if (!is_object($migration)) $migration = new $class; }
            $migration->up();
        }
        DB::table('companies')->insert(['id' => 1]);
        DB::table('roles')->insert(['id' => 1, 'name' => 'Admin', 'permissions' => '[]']);
        DB::table('buses')->insert([['id' => 1, 'company_id' => 1, 'bus_number' => 'TEST-1'], ['id' => 2, 'company_id' => 2, 'bus_number' => 'OTHER']]);
        Auth::setUser((new User)->forceFill(['id' => 9, 'name' => 'Stock operator', 'company_id' => 1, 'role_id' => 1, 'terminal_id' => 1]));
        foreach ([1, 2, 3] as $id) {
            Product::create(['name' => 'Product '.$id, 'unit_id' => 1, 'category_id' => 1, 'qty' => 10, 'avg_price' => 100, 'added_by' => 9, 'company_id' => $id === 3 ? 2 : 1]);
            DB::table('suppliers')->insert(['id' => $id, 'name' => 'Supplier '.$id, 'contact' => '', 'address' => '', 'cnic' => '', 'added_by' => 9, 'company_id' => $id === 3 ? 2 : 1]);
        }
    }

    protected function tearDown(): void { DB::purge('sqlite'); parent::tearDown(); }

    private function purchase(array $overrides = []): array
    {
        return array_replace(['request_id' => (string) Str::uuid(), 'supplier_id' => 1, 'tax' => 10, 'delivery_charges' => 100, 'discount' => 50, 'remarks' => 'Test purchase', 'items' => [['product_id' => 1, 'qty' => 10, 'rate' => 200]]], $overrides);
    }

    private function issue(array $overrides = []): array
    {
        return array_replace(['request_id' => (string) Str::uuid(), 'target' => 'bus', 'bus_id' => 1, 'remarks' => 'Maintenance', 'items' => [['product_id' => 1, 'qty' => 3]]], $overrides);
    }

    private function save(string $direction, array $data)
    {
        return app(DirectStockController::class)->store(Request::create('/', 'POST', $data), $direction, app(DirectStockService::class));
    }

    private function balanced(string $type, float $expected): void
    {
        $query = DB::table('account_transactions')->where('posting_type', $type);
        $this->assertEquals($expected, $query->sum('debit'));
        $this->assertEquals($expected, $query->sum('credit'));
    }

    public function test_purchase_creates_linked_documents_receives_stock_and_uses_weighted_current_value(): void
    {
        $response = $this->save('inward', $this->purchase());
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        foreach (['material_requests', 'material_request_details', 'purchase_requisition_notes', 'purchase_requisition_note_details', 'bid_summaries', 'bid_details', 'purchase_orders', 'purchase_order_details', 'good_receive_notes', 'good_receive_note_details', 'activity_logs'] as $table) $this->assertSame(1, DB::table($table)->count(), $table);
        $po = PurchaseOrder::first();
        $this->assertEquals(2250, $po->total);
        $this->assertEquals(2250, $po->remaining);
        $this->assertEquals(0, DB::table('bid_summaries')->value('advance_amount'));
        $this->assertEquals($po->id, GoodReceiveNote::first()->po_id);
        $this->assertEquals(20, Product::find(1)->qty);
        $this->assertEquals(162.50, Product::find(1)->avg_price);
        $this->balanced('GRN', 2250);
    }

    public function test_purchase_retry_is_idempotent_and_quantities_over_tinyint_limit_are_supported(): void
    {
        $data = $this->purchase(['items' => [['product_id' => 1, 'qty' => 250, 'rate' => 2]]]);
        $first = $this->save('inward', $data); $second = $this->save('inward', $data);
        $this->assertSame($first->getData()->id, $second->getData()->id);
        $this->assertEquals(260, Product::find(1)->qty);
        $this->assertEquals(250, DB::table('good_receive_note_details')->value('qty'));
        $this->assertEquals(1, DB::table('purchase_order_details')->value('store_received'));
        $this->assertSame(1, PurchaseOrder::count());
    }

    public function test_issue_to_bus_and_store_creates_completed_mr_sin_and_uses_server_cost(): void
    {
        $data = $this->issue(['items' => [['product_id' => 1, 'qty' => 3, 'rate' => 1]]]);
        $first = $this->save('outward', $data);
        $this->assertSame(201, $first->getStatusCode(), $first->getContent());
        $this->save('outward', $data);
        $this->assertEquals(7, Product::find(1)->qty);
        $this->assertEquals(100, Product::find(1)->avg_price);
        $this->assertEquals(100, DB::table('store_issuance_note_details')->value('rate'));
        $this->assertEquals(3, DB::table('material_request_details')->value('store_Issued_qty'));
        $this->save('outward', $this->issue(['target' => 'store', 'bus_id' => null]));
        $this->assertEquals(4, Product::find(1)->qty);
        $this->assertNull(DB::table('store_issuance_note_details')->latest('id')->value('bus_id'));
        $this->assertSame(2, StoreIssuanceNote::count());
        $this->balanced('SIN', 600);
    }

    public function test_insufficient_stock_rolls_back_all_lines(): void
    {
        try { $this->save('outward', $this->issue(['items' => [['product_id' => 1, 'qty' => 2], ['product_id' => 2, 'qty' => 11]]])); $this->fail('Expected stock rejection'); }
        catch (ValidationException $e) { $this->assertStringContainsString('Insufficient stock', $e->errors()['items'][0]); }
        $this->assertEquals(10, Product::find(1)->qty);
        $this->assertSame(0, StoreIssuanceNote::count());
        $this->assertSame(0, DB::table('material_requests')->count());
    }

    public function test_accounting_failure_rolls_back_documents_and_stock(): void
    {
        Schema::drop('account_transactions');
        $response = $this->save('inward', $this->purchase());
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('No changes were committed', $response->getData()->message);
        $this->assertSame(0, PurchaseOrder::count());
        $this->assertSame(0, DB::table('account_heads')->count());
        $this->assertEquals(10, Product::find(1)->qty);
        $this->assertNull(Product::find(1)->product_head_id);
    }

    public function test_cross_company_inputs_duplicates_and_invalid_quantities_are_rejected(): void
    {
        $invalid = [
            ['inward', $this->purchase(['supplier_id' => 3])],
            ['inward', $this->purchase(['items' => [['product_id' => 3, 'qty' => 1, 'rate' => 20]]])],
            ['inward', $this->purchase(['items' => [['product_id' => 1, 'qty' => 1, 'rate' => 20], ['product_id' => 1, 'qty' => 1, 'rate' => 20]]])],
            ['outward', $this->issue(['bus_id' => 2])],
            ['outward', $this->issue(['items' => [['product_id' => 1, 'qty' => -1]]])],
        ];
        foreach ($invalid as [$direction, $data]) {
            try { $this->save($direction, $data); $this->fail('Invalid input accepted'); } catch (ValidationException $e) { $this->assertNotEmpty($e->errors()); }
        }
        $this->assertSame(0, PurchaseOrder::count());
        $this->assertSame(0, StoreIssuanceNote::count());
    }

    public function test_rounding_keeps_fractional_multiline_purchase_and_journal_totals_balanced(): void
    {
        $data = $this->purchase(['tax' => 0, 'delivery_charges' => 0.01, 'discount' => 0, 'items' => [['product_id' => 1, 'qty' => 1, 'rate' => 2.49], ['product_id' => 2, 'qty' => 1, 'rate' => 2.49]]]);
        $this->assertSame(201, $this->save('inward', $data)->getStatusCode());
        $this->assertEquals(4.99, PurchaseOrder::first()->total);
        $this->assertEquals(4.99, DB::table('good_receive_note_details')->sum('net_amount'));
        $this->balanced('GRN', 5);
    }

    public function test_filters_include_to_date_only_and_scope_company_and_destination(): void
    {
        $this->save('inward', $this->purchase());
        $controller = app(DirectStockController::class);
        $data = $controller->index(Request::create('/', 'POST', ['to' => now()->toDateString(), 'supplier_id' => 1, 'product_id' => 1]), 'inward')->getData();
        $this->assertSame(1, $data->total);
        $this->assertSame(0, $controller->index(Request::create('/', 'POST', ['product_id' => 2]), 'inward')->getData()->total);
        $this->save('outward', $this->issue());
        $this->save('outward', $this->issue(['target' => 'store', 'bus_id' => null]));
        $this->assertSame(1, $controller->index(Request::create('/', 'POST', ['target' => 'store']), 'outward')->getData()->total);
        $this->assertSame(1, $controller->index(Request::create('/', 'POST', ['bus_id' => 1]), 'outward')->getData()->total);
        Auth::user()->company_id = 2;
        $this->assertSame(0, $controller->index(Request::create('/'), 'inward')->getData()->total);
        $this->assertSame(0, $controller->index(Request::create('/'), 'outward')->getData()->total);
    }

    public function test_inventory_permission_is_required_except_admin(): void
    {
        DB::table('roles')->where('id', 1)->update(['name' => 'Operator']);
        try { app(DirectStockController::class)->options(); $this->fail('Missing permission accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        DB::table('roles')->where('id', 1)->update(['permissions' => json_encode([['name' => 'fleet-maintenance', 'allow' => true]])]);
        $this->assertCount(2, app(DirectStockController::class)->options()->getData()->products);
    }

    public function test_completed_purchase_cannot_be_received_again_via_legacy_endpoint(): void
    {
        $this->save('inward', $this->purchase(['items' => [['product_id' => 1, 'qty' => 250, 'rate' => 2]]]));
        $po = PurchaseOrder::first();
        $details = app(\App\Http\Controllers\Inventory\PurchaseOrderController::class)->getSingle(Request::create('/', 'POST', ['po_id' => $po->id]));
        $this->assertEquals(250, $details->getData()->po->products[0]->already_received_qty);
        $response = app(\App\Http\Controllers\Inventory\StockInwardController::class)->store(Request::create('/', 'POST', ['po_id' => $po->id, 'products' => [['product_id' => 1, 'received_qty' => 250]]]));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(1, GoodReceiveNote::count());
        $this->assertEquals(260, Product::find(1)->qty);
    }

    public function test_history_paginates_and_date_range_includes_the_entire_last_day(): void
    {
        for ($i = 0; $i < 26; $i++) {
            DB::table('good_receive_notes')->insert(['po_id' => 100, 'supplier_id' => 1, 'received_by' => 'Test', 'added_by' => 9, 'company_id' => 1, 'created_at' => '2026-11-24 23:59:59']);
        }
        $controller = app(DirectStockController::class);
        $request = Request::create('/', 'POST', ['from' => '2026-11-24', 'to' => '2026-11-24']);
        $page = $controller->index($request, 'inward')->getData();
        $this->assertSame(26, $page->total);
        $this->assertCount(25, $page->data);
        $this->assertSame(2, $page->last_page);
        $this->assertSame(0, $controller->index(Request::create('/', 'POST', ['to' => '2026-11-23']), 'inward')->getData()->total);
    }

    public function test_excessive_discount_never_creates_negative_stock_value(): void
    {
        try { $this->save('inward', $this->purchase(['discount' => 10000])); $this->fail('Expected discount rejection'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('discount', $e->errors()); }
        $this->assertSame(0, PurchaseOrder::count());
        $this->assertEquals(100, Product::find(1)->avg_price);
    }

    public function test_grn_and_sin_prints_return_branded_pdf_documents(): void
    {
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->softDeletes(); });
        DB::table('users')->insert(['id' => 9, 'name' => 'Stock operator']);
        $this->save('inward', $this->purchase());
        $this->save('outward', $this->issue());
        $grn = app(\App\Http\Controllers\Inventory\StockInwardController::class)->grnPDF(Request::create('/', 'POST', ['inward_id' => GoodReceiveNote::first()->id]));
        $sin = app(\App\Http\Controllers\Inventory\StockOutwardController::class)->sinPDF(Request::create('/', 'POST', ['outward_id' => StoreIssuanceNote::first()->id]));
        foreach (['grn' => $grn, 'sin' => $sin] as $name => $response) {
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
            $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertStringContainsString('/Subtype /Image', $response->getContent(), 'The logo is embedded');
            if ($directory = getenv('INVENTORY_PDF_PREVIEW_DIR')) file_put_contents($directory . '/' . $name . '.pdf', $response->getContent());
        }
    }
}
