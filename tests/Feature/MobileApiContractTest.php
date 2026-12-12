<?php

namespace Tests\Feature;

use App\Models\MobileBookingQuote;
use App\Models\PassengerAccount;
use App\Services\Mobile\MobileBookingService;
use App\Services\Mobile\MobileTravelService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class MobileApiContractTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('mobile_contract_testing');
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Policy middleware reads schema metadata; keep contract/error tests
        // isolated from the developer's configured database.
        config()->set('database.connections.mobile_contract_testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
        config()->set('database.default', 'mobile_contract_testing');
        config()->set('cache.default', 'array');
        config()->set('mobile.company_id', 1);
    }

    public function test_public_app_configuration_uses_safe_response_contract()
    {
        config()->set('mobile.company_id', null);
        config()->set('mobile.latest_version', '1.2.0');
        config()->set('mobile.minimum_supported_version', '1.0.0');

        $response = $this->getJson('/api/mobile/v1/app/config');

        $response->assertOk()->assertJson([
            'success' => true,
            'data' => [
                'latest_version' => '1.2.0',
                'minimum_supported_version' => '1.0.0',
                'features' => [
                    'wallet' => true,
                    'online_payments' => false,
                    'notifications' => false,
                    'promotions' => false,
                ],
            ],
            'errors' => null,
        ]);
    }

    public function test_social_links_publish_only_enabled_company_destinations_for_the_requesting_platform()
    {
        $endpoint = '/api/mobile/v1/app/config';
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.social_links', []);
        require_once database_path('migrations/2026_12_10_000002_create_mobile_app_social_links_table.php');
        (new \CreateMobileAppSocialLinksTable())->up();
        $instagram = 'https://www.instagram.com/example';
        $apple = 'https://apps.apple.com/app/id123456789?action=write-review';
        $play = 'https://play.google.com/store/apps/details?id=com.example.app';
        foreach ([
            [1, 'app_store', true, $apple], [1, 'google_play', true, $play],
            [1, 'instagram', true, $instagram], [1, 'facebook', false, 'https://www.facebook.com/hidden'],
            [1, 'youtube', true, null], [1, 'tiktok', true, 'invalid'],
            [1, 'unknown', true, 'https://example.org'], [2, 'instagram', true, 'https://www.instagram.com/other'],
        ] as [$company, $channel, $enabled, $url]) {
            DB::table('mobile_app_social_links')->insert(['company_id' => $company, 'channel' => $channel, 'enabled' => $enabled, 'url' => $url]);
        }
        $social = ['channel' => 'instagram', 'url' => $instagram];
        $android = [$social, ['channel' => 'google_play', 'url' => $play]];
        foreach (['', '?platform=android'] as $query) {
            $this->getJson($endpoint . $query)->assertOk()->assertJsonPath('data.social_links', $android);
        }
        $this->getJson($endpoint . '?platform=ios&company_id=2')->assertOk()
            ->assertJsonPath('data.social_links', [$social, ['channel' => 'app_store', 'url' => $apple]]);
        $this->getJson($endpoint . '?platform[]=ios')->assertOk()->assertJsonPath('data.social_links', [$social]);
        DB::table('mobile_app_social_links')->where('company_id', 1)->update(['enabled' => false]);
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.social_links', []);
    }

    public function test_android_minimum_applies_to_legacy_and_explicit_android_without_an_ios_store_link()
    {
        require_once database_path('migrations/2026_07_18_000002_create_mobile_app_configs_table.php');
        (new \CreateMobileAppConfigsTable())->up();
        $store = 'https://play.google.com/store/apps/details?id=com.kainattravels.kt_mobile_app';
        DB::table('mobile_app_configs')->insert([
            'company_id' => 1, 'latest_version' => '1.0.14', 'minimum_supported_version' => '1.0.14',
            'force_update' => true, 'android_store_url' => $store,
        ]);
        config(['mobile.android_required_version' => '1.0.17', 'mobile.ios_store_url' => null]);

        foreach (['', '?platform=android'] as $query) {
            $this->getJson('/api/mobile/v1/app/config' . $query)->assertOk()
                ->assertJsonPath('data.minimum_supported_version', '1.0.17')
                ->assertJsonPath('data.latest_version', '1.0.17')
                ->assertJsonPath('data.force_update', true)
                ->assertJsonPath('data.android_store_url', $store)
                ->assertJsonPath('data.ios_store_url', null);
        }
        foreach (['?platform=ios', '?platform=other', '?platform=', '?platform[]=android'] as $query) {
            $this->getJson('/api/mobile/v1/app/config' . $query)->assertOk()
                ->assertJsonPath('data.minimum_supported_version', '1.0.14')
                ->assertJsonPath('data.latest_version', '1.0.14');
        }
        $this->assertSame('1.0.14', DB::table('mobile_app_configs')->where('company_id', 1)->value('minimum_supported_version'));
    }

    public function test_android_minimum_preserves_newer_optional_releases_and_stricter_shared_requirements()
    {
        config(['mobile.company_id' => null, 'mobile.android_required_version' => '1.0.17',
            'mobile.android_store_url' => 'https://play.google.com/store/apps/details?id=com.kainattravels.kt_mobile_app',
            'mobile.latest_version' => '1.0.20', 'mobile.minimum_supported_version' => '1.0.9', 'mobile.force_update' => false]);
        $url = '/api/mobile/v1/app/config?platform=android';
        $this->getJson($url)->assertOk()->assertJsonPath('data.minimum_supported_version', '1.0.17')
            ->assertJsonPath('data.latest_version', '1.0.20')->assertJsonPath('data.force_update', false);

        config(['mobile.minimum_supported_version' => '1.0.19', 'mobile.force_update' => true]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.minimum_supported_version', '1.0.19')
            ->assertJsonPath('data.latest_version', '1.0.20')->assertJsonPath('data.force_update', true);
    }

    public function test_inactive_or_invalid_android_settings_leave_the_shared_policy_effective()
    {
        config(['mobile.company_id' => null, 'mobile.latest_version' => '1.0.16',
            'mobile.minimum_supported_version' => '1.0.14', 'mobile.force_update' => false]);
        $store = 'https://play.google.com/store/apps/details?id=com.kainattravels.kt_mobile_app';
        foreach ([[null, $store], ['', $store], ['1.0.17+18', $store], ['1.0.17', null], ['1.0.17', 'http://play.google.com/']] as [$required, $link]) {
            config(['mobile.android_required_version' => $required, 'mobile.android_store_url' => $link]);
            $this->getJson('/api/mobile/v1/app/config?platform=android')->assertOk()
                ->assertJsonPath('data.minimum_supported_version', '1.0.14')
                ->assertJsonPath('data.latest_version', '1.0.16')->assertJsonPath('data.force_update', false);
        }
    }

    public function test_platform_policies_preserve_legacy_clients_and_apply_independent_versions_and_links()
    {
        require_once database_path('migrations/2026_07_18_000002_create_mobile_app_configs_table.php');
        require_once database_path('migrations/2026_12_10_000001_create_mobile_app_release_policies_table.php');
        (new \CreateMobileAppConfigsTable())->up();
        DB::table('mobile_app_configs')->insert([
            'company_id' => 1, 'latest_version' => '1.0.16', 'minimum_supported_version' => '1.0.14',
            'android_store_url' => 'https://play.google.com/old', 'support_phone' => '123456',
        ]);
        config(['mobile.android_required_version' => '1.0.15', 'mobile.ios_store_url' => null]);
        $url = '/api/mobile/v1/app/config';
        $fields = ['latest_version', 'minimum_supported_version', 'force_update', 'android_store_url', 'ios_store_url', 'support_phone'];
        $previous = $this->getJson($url)->assertOk()->json('data');
        (new \CreateMobileAppReleasePoliciesTable())->up();
        $inherited = $this->getJson($url)->assertOk()->json('data');
        foreach ($fields as $field) { $this->assertSame($previous[$field], $inherited[$field]); }

        $android = ['company_id' => 1, 'platform' => 'android', 'latest_version' => '1.0.17',
            'minimum_supported_version' => '1.0.14', 'force_update' => true, 'store_url' => 'https://play.google.com/android'];
        DB::table('mobile_app_release_policies')->insert($android);
        DB::table('mobile_app_release_policies')->insert(array_merge($android, [
            'company_id' => 2, 'platform' => 'ios', 'latest_version' => '9.0.0',
        ]));
        foreach (['', '?platform=android'] as $query) {
            $this->getJson($url . $query)->assertOk()->assertJsonPath('data.latest_version', '1.0.17')
                ->assertJsonPath('data.minimum_supported_version', '1.0.14')->assertJsonPath('data.force_update', true)
                ->assertJsonPath('data.android_store_url', $android['store_url'])->assertJsonPath('data.support_phone', '123456');
        }
        $this->getJson($url . '?platform=ios')->assertOk()->assertJsonPath('data.latest_version', '1.0.16')
            ->assertJsonPath('data.force_update', false)->assertJsonPath('data.ios_store_url', null);

        $ios = ['company_id' => 1, 'platform' => 'ios', 'latest_version' => '2.0.2',
            'minimum_supported_version' => '2.0.0', 'force_update' => false, 'store_url' => 'https://apps.apple.com/app/id1234'];
        DB::table('mobile_app_release_policies')->insert($ios);
        $this->getJson($url . '?platform=ios')->assertOk()->assertJsonPath('data.latest_version', '2.0.2')
            ->assertJsonPath('data.minimum_supported_version', '2.0.0')->assertJsonPath('data.force_update', false)
            ->assertJsonPath('data.ios_store_url', $ios['store_url']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.latest_version', '1.0.17')->assertJsonPath('data.force_update', true);
        foreach (['other', '', '%5B%5D'] as $value) {
            $this->getJson($url . '?platform=' . $value)->assertOk()->assertJsonPath('data.latest_version', '1.0.16');
        }

        // Rolling Android back in the portal takes precedence over the old environment minimum.
        DB::table('mobile_app_release_policies')->where('company_id', 1)->where('platform', 'android')
            ->update(['latest_version' => '1.0.14', 'force_update' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.latest_version', '1.0.14')->assertJsonPath('data.force_update', false);
        $this->getJson($url . '?platform=ios')->assertOk()->assertJsonPath('data.minimum_supported_version', '2.0.0');
    }

    public function test_app_calendar_uses_pakistan_server_date_across_midnight()
    {
        config()->set('mobile.company_id', null);
        config()->set('app.timezone', 'Asia/Karachi');
        Carbon::setTestNow(Carbon::parse('2026-11-07T18:59:59Z'));

        $before = $this->getJson('/api/mobile/v1/app/config');
        $before->assertOk()->assertJsonPath('data.server_time', '2026-11-07T23:59:59+05:00')
            ->assertJsonPath('data.server_date', '2026-11-07')
            ->assertJsonPath('data.timezone', 'Asia/Karachi');
        $this->assertStringContainsString('no-store', $before->headers->get('Cache-Control'));

        Carbon::setTestNow(Carbon::parse('2026-11-07T19:00:00Z'));
        $this->getJson('/api/mobile/v1/app/config?date=2000-01-01')
            ->assertOk()->assertJsonPath('data.server_time', '2026-11-08T00:00:00+05:00')
            ->assertJsonPath('data.server_date', '2026-11-08');
    }

    public function test_registration_validation_uses_mobile_error_contract()
    {
        $response = $this->postJson('/api/mobile/v1/auth/register', []);

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'message' => 'The request is invalid.',
            'data' => null,
        ])->assertJsonStructure([
            'errors' => ['full_name', 'mobile', 'cnic', 'password'],
        ]);
    }

    public function test_personal_routes_require_a_passenger_token()
    {
        $this->getJson('/api/mobile/v1/profile')->assertUnauthorized();
        $this->getJson('/api/mobile/v1/bookings')->assertUnauthorized();
        $this->getJson('/api/mobile/v1/cities')->assertUnauthorized();
        $this->getJson('/api/mobile/v1/saved-passengers')->assertUnauthorized();
        $this->getJson('/api/mobile/v1/fleet')->assertUnauthorized();
        $this->getJson('/api/mobile/v1/wallet')->assertUnauthorized();
    }

    public function test_saved_passenger_validation_uses_mobile_error_contract()
    {
        $this->authenticatePassenger();

        $this->postJson('/api/mobile/v1/saved-passengers', [])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'The request is invalid.',
                'data' => null,
            ])
            ->assertJsonStructure([
                'errors' => ['full_name', 'cnic', 'mobile', 'gender'],
            ]);
    }

    public function test_password_reset_validation_uses_mobile_error_contract()
    {
        $this->postJson('/api/mobile/v1/auth/reset-password', [])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'The request is invalid.',
                'data' => null,
            ])
            ->assertJsonStructure([
                'errors' => ['mobile', 'reset_token', 'password'],
            ]);
    }

    public function test_authenticated_schedule_search_returns_dynamic_service_data()
    {
        $this->authenticatePassenger();
        $date = now()->addDay()->toDateString();
        $travel = Mockery::mock(MobileTravelService::class);
        $travel->shouldReceive('schedules')->once()->with(1, 2, $date)->andReturn(collect([
            [
                'id' => 9,
                'schedule_detail_id' => 19,
                'route_id' => 29,
                'origin' => ['id' => 1, 'name' => 'Lahore'],
                'destination' => ['id' => 2, 'name' => 'Islamabad'],
                'departure_at' => $date . 'T08:00:00',
                'arrival_at' => null,
                'bus_class' => ['id' => 3, 'name' => 'Business'],
                'available_seats' => 12,
                'available_special_seats' => 3,
                'total_seats' => 36,
                'fares' => [['class_id' => 3, 'amount' => 2500]],
            ],
        ]));
        $this->app->instance(MobileTravelService::class, $travel);

        $this->getJson("/api/mobile/v1/schedules?origin_id=1&destination_id=2&date={$date}")
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [[
                    'schedule_detail_id' => 19,
                    'available_seats' => 12,
                    'available_special_seats' => 3,
                ]],
            ]);
    }

    public function test_authenticated_seat_availability_preserves_backend_statuses()
    {
        $this->authenticatePassenger();
        $date = now()->addDay()->toDateString();
        $travel = Mockery::mock(MobileTravelService::class);
        $travel->shouldReceive('seatLayout')->once()->with(19, 1, 2, $date)->andReturn([
            'schedule_id' => 9,
            'schedule_detail_id' => 19,
            'maximum_selectable_seats' => 5,
            'seats' => [
                ['number' => '1', 'row' => 0, 'column' => 0, 'status' => 'available', 'price' => 2500],
                ['number' => '2', 'row' => 0, 'column' => 1, 'status' => 'booked', 'price' => 2500],
            ],
        ]);
        $this->app->instance(MobileTravelService::class, $travel);

        $this->getJson("/api/mobile/v1/schedules/19/seats?origin_id=1&destination_id=2&date={$date}")
            ->assertOk()
            ->assertJsonPath('data.maximum_selectable_seats', 5)
            ->assertJsonPath('data.seats.1.status', 'booked');
    }

    public function test_fare_quote_uses_server_totals_and_payment_methods()
    {
        $this->authenticatePassenger();
        $date = now()->addDay()->toDateString();
        $quote = new MobileBookingQuote([
            'token' => str_repeat('q', 64),
            'expires_at' => now()->addMinutes(10),
            'base_fare' => 2700,
            'discount' => 200,
            'taxes' => 0,
            'fees' => 0,
            'total' => 2500,
        ]);
        $bookings = Mockery::mock(MobileBookingService::class);
        $bookings->shouldReceive('quote')->once()->andReturn($quote);
        $bookings->shouldReceive('paymentMethods')->once()->andReturn(['counter']);
        $this->app->instance(MobileBookingService::class, $bookings);

        $this->postJson('/api/mobile/v1/bookings/quote', [
            'origin_id' => 1,
            'destination_id' => 2,
            'date' => $date,
            'schedule_detail_id' => 19,
            'seats' => ['1'],
            'passengers' => [[
                'seat_number' => '1',
                'full_name' => 'Test Passenger',
                'cnic' => '3520212345671',
                'mobile' => '03001234567',
                'gender' => 'male',
            ]],
        ])->assertOk()
            ->assertJsonPath('data.base_fare', 2700)
            ->assertJsonPath('data.discount', 200)
            ->assertJsonPath('data.total', 2500)
            ->assertJsonPath('data.payment_methods.0', 'counter');
    }

    public function test_booking_creation_rejects_missing_quote_and_payment_method()
    {
        $this->authenticatePassenger();

        $this->postJson('/api/mobile/v1/bookings', [])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['quote_token', 'payment_method']]);
    }

    public function test_passenger_can_retrieve_an_owned_ticket_contract()
    {
        $this->authenticatePassenger();
        $bookings = Mockery::mock(MobileBookingService::class);
        $bookings->shouldReceive('findFor')->once()->withArgs(function ($account, $invoiceId) {
            return $account instanceof PassengerAccount && $invoiceId === 42;
        })->andReturn([
            'id' => 42,
            'reference' => 'KT-00000042',
            'status' => 'pending',
            'payment_status' => 'pending',
            'origin_name' => 'Lahore',
            'destination_name' => 'Islamabad',
            'departure_at' => now()->addDay()->format('Y-m-d\TH:i:s'),
            'seats' => ['1'],
            'total' => 2500,
            'qr_value' => 'KAINAT:42',
            'passengers' => [],
        ]);
        $this->app->instance(MobileBookingService::class, $bookings);

        $this->getJson('/api/mobile/v1/bookings/42')
            ->assertOk()
            ->assertJsonPath('data.reference', 'KT-00000042')
            ->assertJsonPath('data.qr_value', 'KAINAT:42');
    }

    private function authenticatePassenger(): PassengerAccount
    {
        $passenger = new PassengerAccount([
            'id' => 99,
            'company_id' => 1,
            'mobile' => '03001234567',
            'mobile_verified_at' => now(),
        ]);
        Sanctum::actingAs($passenger);

        return $passenger;
    }
}
