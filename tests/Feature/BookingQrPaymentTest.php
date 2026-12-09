<?php

namespace Tests\Feature;

use App\Models\BookingQrPayment;
use App\Models\Ticket;
use App\Services\AlfalahQrClient;
use App\Services\BookingQrService;
use App\Services\ScheduleQuotaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BookingQrPaymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-09 12:00:00', 'Asia/Karachi'));
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'alfalah_qr.environment' => 'sandbox', 'alfalah_qr.user_id' => 'test-user',
            'alfalah_qr.password' => 'test-password', 'alfalah_qr.hash_key' => 'test-key',
            'alfalah_qr.bank_company_id' => '11', 'alfalah_qr.product_id' => '33', 'alfalah_qr.merchant_id' => '803',
            'alfalah_qr.terminal_id' => '000920', 'alfalah_qr.merchant_pan' => '']);
        DB::purge('sqlite'); Bus::fake();
        Schema::create('tickets', function (Blueprint $t) {
            $t->id(); foreach (['company_id','terminal_id','schedule_id','schedule_details_id','customer_id','invoice_id','departure_city_id','destination_city_id'] as $f) $t->integer($f)->nullable();
            foreach (['schedule_date','schedule_time','schedule_time_exact','seat_no','type','transaction_id','booked_time'] as $f) $t->string($f)->nullable();
            foreach (['seat_fare','discount','quota_discount','surcharge'] as $f) $t->decimal($f, 14, 2)->default(0);
            $t->timestamps(); $t->softDeletes();
            $t->integer('online_terminal')->nullable();
        });
        require_once database_path('migrations/2026_12_09_000001_create_booking_qr_payments.php');
        (new \CreateBookingQrPayments)->up();
        foreach (['schedule_details','ticket_is_partials','drop_schedules','booking_cancels'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id(); foreach (['company_id','ticket_id','schedule_id','departure_id','destination_id','is_drop','added_by','percentage'] as $f) $t->integer($f)->nullable();
                foreach (['schedule_date','type','reason'] as $f) $t->string($f)->nullable();
                $t->timestamps(); $t->softDeletes();
            });
        }
        DB::table('schedule_details')->insert(['id'=>1,'company_id'=>1,'schedule_id'=>10,'schedule_date'=>'2026-12-10','departure_id'=>4,'destination_id'=>9]);
        $this->mock(ScheduleQuotaService::class, function ($mock) {
            $mock->shouldReceive('context')->andReturn(['cities'=>[1,4,9]]);
            $mock->shouldReceive('assertAvailable')->andReturn([]);
        });
    }

    protected function tearDown(): void { \Carbon\Carbon::setTestNow(); DB::purge('sqlite'); parent::tearDown(); }

    private function payment(): BookingQrPayment
    {
        $ticket = $this->newTicket();
        $fields = ['id','company_id','terminal_id','schedule_id','schedule_details_id','schedule_date','schedule_time',
            'schedule_time_exact','departure_city_id','destination_city_id','seat_no','seat_fare','discount','customer_id','invoice_id','quota_discount','surcharge'];
        $payment = BookingQrPayment::create(['company_id'=>1,'user_id'=>1,'terminal_id'=>2,'account_head_id'=>1,
            'idempotency_key'=>(string) \Illuminate\Support\Str::uuid(),'order_id'=>'KTQRTEST','transaction_id'=>'123456789012345',
            'environment'=>'sandbox','merchant_id'=>'803','bank_terminal_id'=>'000920','transaction_date'=>'20261209',
            'amount'=>2400,'status'=>'pending','display_token_hash'=>hash('sha256',str_repeat('a',64)),
            'hold_until'=>now()->addMinutes(15), 'snapshot'=>['tickets'=>[$ticket->fresh()->only($fields)],'display_token'=>str_repeat('a',64)]]);
        $ticket->update(['qr_payment_id'=>$payment->id]);
        return $payment;
    }

    private function newTicket(): Ticket
    {
        return Ticket::create(['company_id'=>1,'terminal_id'=>2,'schedule_id'=>10,'schedule_details_id'=>1,
            'departure_city_id'=>4,'destination_city_id'=>9,'schedule_date'=>'2026-12-10','schedule_time'=>'23:00:00',
            'schedule_time_exact'=>'21:00:00','seat_no'=>'25','seat_fare'=>2800,'discount'=>400,
            'customer_id'=>1,'invoice_id'=>1,'type'=>'advance booking','quota_discount'=>250,'payment_method'=>'qr']);
    }

    private function staffRequest(): \Illuminate\Http\Request
    {
        foreach (['roles'=>['name','company_id','permissions'],'companies'=>['name','modules'],
            'terminals'=>['name','company_id','hide','is_online_terminal'],'account_heads'=>['company_id','name']] as $name=>$columns) {
            Schema::create($name,function (Blueprint $t) use ($columns) {
                $t->id(); foreach($columns as $column) $t->text($column)->nullable(); $t->timestamps(); $t->softDeletes();
            });
        }
        $permissions=[['name'=>'ticketing','allow'=>true,'childs'=>[['name'=>'bookings','allow'=>true,'buttons'=>[['name'=>'can-book-ticket','allow'=>true]]]]]];
        \App\Models\Company::create(['id'=>1,'name'=>'Test','modules'=>$permissions]);
        DB::table('roles')->insert(['id'=>1,'company_id'=>1,'name'=>'Cashier','permissions'=>json_encode($permissions)]);
        \Illuminate\Support\Facades\Auth::setUser((new \App\Models\User)->forceFill(['id'=>1,'name'=>'Agent','role_id'=>1,'company_id'=>1,'terminal_id'=>2]));
        DB::table('terminals')->insert(['id'=>2,'name'=>'Test terminal','company_id'=>1,'hide'=>0,'is_online_terminal'=>0]);
        DB::table('account_heads')->insert(['id'=>1,'company_id'=>1,'name'=>'QR clearing']);
        DB::table('booking_qr_accounts')->insert(['company_id'=>1,'account_head_id'=>1]);
        config(['alfalah_qr.enabled'=>true]);
        return \Illuminate\Http\Request::create('/','POST',['idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),
            'type'=>'booked','selectedSeats'=>['25'],'selectedSeatsClass'=>[1],'selectedSeatsFare'=>[2400],
            'customerName'=>'Test Passenger','customerCNIC'=>'00000-0000000-0','contact'=>'0300-0000000',
            'totalAmount'=>2400,'totalFare'=>2400,'schedule'=>10,'date'=>'2026-12-10','departure_time'=>'23:00:00',
            'departureCity'=>4,'destinationCity'=>9,'terminalId'=>2]);
    }

    public function test_start_saves_hold_before_bank_generation_and_retries_do_not_create_another_order(): void
    {
        $request=$this->staffRequest();
        $this->mock(\App\Http\Controllers\Booking\BookingController::class,function($mock) {
            $mock->shouldReceive('store')->once()->andReturnUsing(function($request) {
                $this->assertTrue($request->attributes->get('qr_pending'));
                return ['ticket'=>collect([$this->newTicket()->fresh()])];
            });
        });
        Http::fake(function($request) {
            $this->assertSame(1,BookingQrPayment::count()); $this->assertSame('advance booking',Ticket::first()->type);
            $this->assertSame('2400.00',$request['Amount']);
            return Http::response(['responseCode'=>'00','qrCode'=>'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII=']);
        });
        $service=app(BookingQrService::class); $first=$service->start($request);
        $this->assertSame('pending',$first->status); $this->assertNull($first->paid_at);
        $this->assertSame($first->id,$service->start($request)->id);
        $this->assertSame(1,Ticket::count()); Http::assertSentCount(1);
    }

    public function test_changed_amount_rolls_back_hold_and_never_sends_a_bank_request(): void
    {
        $request=$this->staffRequest(); $request->merge(['totalAmount'=>2300]); Http::fake();
        $this->mock(\App\Http\Controllers\Booking\BookingController::class,function($mock) {
            $mock->shouldReceive('store')->once()->andReturnUsing(fn()=>['ticket'=>collect([$this->newTicket()->fresh()])]);
        });
        try { app(BookingQrService::class)->start($request); $this->fail('Expected amount rejection'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertStringContainsString('amount',implode(' ', $e->errors()['qr'])); }
        $this->assertSame(0,Ticket::count()); $this->assertSame(0,BookingQrPayment::count()); Http::assertNothingSent();
    }

    public function test_qr_status_cannot_be_read_by_another_operator(): void
    {
        $this->staffRequest(); $payment=$this->payment(); $payment->update(['user_id'=>99]);
        $request=\Illuminate\Http\Request::create('/','POST',['id'=>$payment->id]);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(\App\Http\Controllers\Booking\BookingQrController::class)->status($request,app(BookingQrService::class));
    }

    public function test_closing_posts_only_qr_to_its_bank_head_with_balanced_entries(): void
    {
        $this->staffRequest(); $payment=$this->payment(); $payment->update(['status'=>'paid']);
        Ticket::create(['company_id'=>1,'seat_no'=>'1','seat_fare'=>1000,'type'=>'booked','payment_method'=>'cash']);
        $entries=[];
        $controller=\Mockery::mock(\App\Http\Controllers\Account\AccountClosingController::class)->makePartial();
        $controller->shouldReceive('updateSaleTransaction')->twice()->andReturnUsing(function (...$args) use (&$entries) { $entries[]=$args; });
        $method=new \ReflectionMethod(\App\Http\Controllers\Account\AccountClosingController::class,'postQrSettlement');
        $method->setAccessible(true);
        $amount=$method->invoke($controller,Ticket::get(),(object)['id'=>2],99,5);
        $this->assertEquals(2400,$amount); // The additional cash ticket is not banked.
        $this->assertEquals(2400,array_sum(array_column($entries,2)));
        $this->assertEquals(2400,array_sum(array_column($entries,3)));
        $this->assertEquals(1,$entries[1][0]->id); // Company QR clearing account, not bus cash.
        $this->assertEquals(2,$entries[1][1]);
    }

    public function test_hash_field_order_casing_leading_zeroes_and_empty_pan(): void
    {
        $client = new AlfalahQrClient;
        $payload = $client->generatePayload('123456789012345','KT123','2400.00');
        $this->assertSame(hash_hmac('sha256','test-user+test-password+123456789012345+11+33+KT123+2400.00+','test-key'), $payload['DataHash']);
        $this->assertSame('000920',$payload['TerminalId']);
        $notification = $client->notificationPayload('KT123','20261209');
        $this->assertSame(hash_hmac('sha256','test-user+test-password+803+000920+KT123+20261209','test-key'),$notification['DataHash']);
        $this->assertArrayHasKey('OrderID',$notification); $this->assertArrayNotHasKey('OrderId',$notification);
    }

    public function test_bank_success_confirms_once_without_repricing_or_departure_changes(): void
    {
        $payment = $this->payment();
        Http::fake(['*'=>Http::response(['responseCode'=>'00','responseDesc'=>'Success'])]);
        $service = app(BookingQrService::class);
        $this->assertSame('paid',$service->check($payment)->status);
        $ticket = Ticket::first();
        $this->assertSame('booked',$ticket->type); $this->assertSame('qr',$ticket->payment_method);
        $this->assertEquals(2800,$ticket->seat_fare); $this->assertEquals(400,$ticket->discount);
        $this->assertSame('23:00:00',$ticket->schedule_time); $this->assertSame('21:00:00',$ticket->schedule_time_exact);
        $paidAt = $payment->fresh()->paid_at;
        $service->check($payment->fresh());
        $this->assertEquals($paidAt,$payment->fresh()->paid_at); Http::assertSentCount(1);
        Bus::assertDispatched(\App\Jobs\VerifyTravelEyeTicket::class,1);
    }

    public function test_not_found_is_pending_and_never_success(): void
    {
        $payment=$this->payment(); Http::fake(['*'=>Http::response(['responseCode'=>'01'])]);
        $this->assertSame('pending',app(BookingQrService::class)->check($payment)->status);
        $this->assertSame('advance booking',Ticket::first()->type); $this->assertNull($payment->fresh()->paid_at);
    }

    public function test_generation_success_is_not_payment_success_and_check_uses_notification_endpoint(): void
    {
        $payment=$this->payment();
        Http::fake(['*GenerateQRString'=>Http::response(['responseCode'=>'00']), '*SendPOSNotification'=>Http::response(['responseCode'=>'01'])]);
        app(AlfalahQrClient::class)->generate($payment->transaction_id,$payment->order_id,$payment->amount);
        $this->assertSame('pending',app(BookingQrService::class)->check($payment)->status);
    }

    public function test_timeout_does_not_expire_or_confirm_hold(): void
    {
        $payment=$this->payment(); $payment->update(['hold_until'=>now()->subMinute()]);
        Http::fake(function () { throw new \Illuminate\Http\Client\ConnectionException('timeout'); });
        $this->assertSame('pending',app(BookingQrService::class)->check($payment)->status);
        $this->assertSame(1,Ticket::count());
    }

    public function test_changed_fare_after_bank_success_goes_to_review_not_paid(): void
    {
        $payment=$this->payment(); Ticket::first()->update(['seat_fare'=>3000]);
        Http::fake(['*'=>Http::response(['responseCode'=>'00'])]);
        $result=app(BookingQrService::class)->check($payment);
        $this->assertSame('paid_needs_review',$result->status); $this->assertNotNull($result->bank_confirmed_at);
        $this->assertNull($result->paid_at); $this->assertSame('advance booking',Ticket::first()->type);
    }

    public function test_expiry_then_late_payment_is_review_and_never_recreates_tickets(): void
    {
        $payment=$this->payment(); $payment->update(['hold_until'=>now()->subMinute()]);
        Http::fake(['*'=>Http::sequence()->push(['responseCode'=>'01'])->push(['responseCode'=>'00'])]);
        $service=app(BookingQrService::class);
        $this->assertSame('expired',$service->check($payment)->status); $this->assertSame(0,Ticket::count());
        $payment->refresh()->update(['last_checked_at'=>now()->subMinute()]);
        $this->assertSame('paid_needs_review',$service->check($payment->fresh())->status);
        $this->assertSame(0,Ticket::count()); $this->assertSame(1,Ticket::withTrashed()->count());
    }

    public function test_configuration_switch_does_not_query_another_merchant(): void
    {
        $payment=$this->payment(); config(['alfalah_qr.merchant_id'=>'different']); Http::fake();
        $this->assertSame('pending',app(BookingQrService::class)->check($payment)->status); Http::assertNothingSent();
    }

    public function test_display_contains_no_customer_credentials_or_booking_payload(): void
    {
        $data=app(BookingQrService::class)->displayData($this->payment());
        foreach (['snapshot','display_token_hash','password','customer_id','user_id'] as $key) $this->assertArrayNotHasKey($key,$data);
        $this->assertSame('2400.00',$data['amount']);
        $html = view('booking.qr-payment',['payment'=>$data,'token'=>str_repeat('a',64)])->render();
        $this->assertStringContainsString('Waiting for bank confirmation',$html);
        $this->assertStringNotContainsString('test-password',$html);
    }

    public function test_invalid_bank_response_cannot_confirm_payment(): void
    {
        $payment=$this->payment(); Http::fake(['*'=>Http::response(['responseCode'=>0,'status'=>'paid'])]);
        $this->assertSame('pending',app(BookingQrService::class)->check($payment)->status);
        $this->assertNull($payment->fresh()->paid_at);
    }

    public function test_bank_push_is_only_a_wake_up_not_payment_authority(): void
    {
        $payment=$this->payment(); Http::fake(['*'=>Http::response(['responseCode'=>'01'])]);
        $request=\Illuminate\Http\Request::create('/', 'POST', ['UserId'=>'test-user','Password'=>'test-password',
            'TerminalID'=>'000920','OrderID'=>$payment->order_id,'TransactionAmount'=>2400,'Datahash'=>'forged','status'=>'paid']);
        app(\App\Http\Controllers\Booking\BookingQrController::class)->notification($request,app(BookingQrService::class));
        $this->assertSame('pending',$payment->fresh()->status); $this->assertSame('advance booking',Ticket::first()->type);
        Http::assertSentCount(1);
    }

    public function test_dropped_departure_after_payment_requires_review(): void
    {
        $payment=$this->payment();
        DB::table('drop_schedules')->insert(['company_id'=>1,'schedule_id'=>10,'schedule_date'=>'2026-12-10','is_drop'=>1]);
        Http::fake(['*'=>Http::response(['responseCode'=>'00'])]);
        $this->assertSame('paid_needs_review',app(BookingQrService::class)->check($payment)->status);
        $this->assertSame('advance booking',Ticket::first()->type);
    }

    public function test_cash_filter_excludes_qr_and_online_sales_but_keeps_legacy_cash(): void
    {
        $payment=$this->payment();
        Ticket::create(['company_id'=>1,'seat_no'=>'1','type'=>'booked','online_terminal'=>0]);
        Ticket::create(['company_id'=>1,'seat_no'=>'2','type'=>'booked','online_terminal'=>1]);
        Ticket::create(['company_id'=>1,'seat_no'=>'3','type'=>'booked','payment_method'=>'cash','online_terminal'=>0]);
        $this->assertEquals(['1','3'],\App\Support\TicketPaymentMethod::filter(Ticket::query(),'cash')->pluck('seat_no')->all());
        $this->assertEquals(['25'],\App\Support\TicketPaymentMethod::filter(Ticket::query(),'qr')->pluck('seat_no')->all());
        $this->assertSame(4,\App\Support\TicketPaymentMethod::filter(Ticket::query(),'')->count());
    }

    public function test_midnight_payment_queries_the_payment_date_without_creating_another_qr(): void
    {
        $payment=$this->payment(); $payment->update(['transaction_date'=>'20261208']);
        Http::fake(['*'=>Http::sequence()->push(['responseCode'=>'01'])->push(['responseCode'=>'00'])]);
        $this->assertSame('paid',app(BookingQrService::class)->check($payment)->status);
        Http::assertSentCount(2);
        Http::assertSent(function ($request) { return str_ends_with($request->url(),'SendPOSNotification') && $request['TransactionDate']==='20261209'; });
    }
}
