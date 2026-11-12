<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\BookingApiController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WebsitePaymentTerminalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'website_payment_test', 'database.connections.website_payment_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::purge('website_payment_test');
        Schema::clearResolvedInstance('db.schema');
        $this->table('users', ['company_id', 'terminal_id']);
        $this->table('terminals', ['company_id', 'is_online_terminal'], ['name']);
        $this->table('invoices', ['company_id', 'terminal_id', 'added_by']);
        $this->table('tickets', ['company_id', 'terminal_id', 'invoice_id', 'added_by', 'updated_by',
            'online_terminal', 'departure_city_id', 'destination_city_id'], ['terminal_name', 'type', 'date']);
        DB::table('users')->insert([
            ['id' => 36, 'company_id' => 1, 'terminal_id' => 14],
            ['id' => 88, 'company_id' => 1, 'terminal_id' => 25],
        ]);
        DB::table('terminals')->insert([
            ['id' => 14, 'company_id' => 1, 'is_online_terminal' => 1, 'name' => 'JazzCash'],
            ['id' => 25, 'company_id' => 1, 'is_online_terminal' => 1, 'name' => '1Link'],
        ]);
        DB::table('invoices')->insert(['id' => 123, 'company_id' => 1, 'terminal_id' => 14, 'added_by' => 36]);
        DB::table('tickets')->insert(['id' => 1, 'company_id' => 1, 'terminal_id' => 14, 'invoice_id' => 123,
            'added_by' => 36, 'updated_by' => 36, 'terminal_name' => 'JazzCash', 'online_terminal' => 1,
            'type' => 'advance booking', 'departure_city_id' => 9, 'destination_city_id' => 1, 'date' => '2026-11-13']);
        Auth::setUser(User::findOrFail(36));
    }

    protected function tearDown(): void
    {
        DB::purge('website_payment_test');
        parent::tearDown();
    }

    private function table(string $name, array $integers, array $strings = []): void
    {
        Schema::create($name, function (Blueprint $table) use ($integers, $strings) {
            $table->id();
            foreach ($integers as $column) $table->integer($column)->nullable();
            foreach ($strings as $column) $table->string($column)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    private function assign(int $flag, int $invoice = 123)
    {
        return app(BookingApiController::class)->updateSeatTerminalData(Request::create('/', 'POST', [
            'invoice_id' => $invoice, 'secure_flag' => $flag,
        ]));
    }

    private function status(int $invoice = 123): array
    {
        $request = Request::create('/', 'POST', ['invoice_id' => $invoice]);
        return json_decode(app(BookingApiController::class)->checkTicketsStatus($request)->toResponse($request)->getContent(), true);
    }

    public function test_card_and_jazzcash_update_ticket_and_invoice_without_losing_resume_access(): void
    {
        foreach ([1 => [25, 88, '1Link'], 2 => [14, 36, 'JazzCash']] as $flag => [$terminal, $user, $name]) {
            $this->assertSame(200, $this->assign($flag)->getStatusCode());
            $ticket = DB::table('tickets')->first();
            $this->assertEquals($terminal, $ticket->terminal_id);
            $this->assertEquals($user, $ticket->added_by);
            $this->assertSame($name, $ticket->terminal_name);
            $this->assertSame('advance booking', $ticket->type);
            $this->assertEquals($terminal, DB::table('invoices')->value('terminal_id'));
            $this->assertEquals(36, DB::table('invoices')->value('added_by'));
            $this->assertCount(1, $this->status()['data']);
            $this->assertSame(200, $this->assign($flag)->getStatusCode()); // Safe retry.
        }
    }

    public function test_paid_or_expired_reservations_cannot_be_reassigned(): void
    {
        DB::table('tickets')->update(['type' => 'booked']);
        $this->assertSame(409, $this->assign(1)->getStatusCode());
        $this->assertEquals(14, DB::table('invoices')->value('terminal_id'));
        DB::table('tickets')->update(['deleted_at' => now()]);
        $this->assertSame(409, $this->assign(1)->getStatusCode());
    }

    public function test_other_accounts_and_other_company_invoices_cannot_be_reassigned_or_read(): void
    {
        DB::table('invoices')->insert(['id' => 456, 'company_id' => 2, 'terminal_id' => 25, 'added_by' => 36]);
        DB::table('tickets')->insert(['company_id' => 2, 'terminal_id' => 25, 'invoice_id' => 456, 'type' => 'advance booking']);
        $this->assertSame(404, $this->assign(1, 456)->getStatusCode());
        $this->assertEmpty($this->status(456)['data']);
        DB::table('invoices')->where('id', 123)->update(['added_by' => 88]);
        DB::table('tickets')->where('id', 1)->update(['terminal_id' => 25]);
        $this->assertSame(404, $this->assign(1)->getStatusCode());
        $this->assertEmpty($this->status()['data']);
        Auth::setUser(User::findOrFail(88));
        $this->assertSame(403, $this->assign(2)->getStatusCode());
    }

    public function test_missing_provider_does_not_partially_update_the_invoice(): void
    {
        DB::table('users')->where('id', 88)->delete();
        $this->assertSame(503, $this->assign(1)->getStatusCode());
        $this->assertEquals(14, DB::table('tickets')->value('terminal_id'));
        $this->assertEquals(14, DB::table('invoices')->value('terminal_id'));
    }
}
