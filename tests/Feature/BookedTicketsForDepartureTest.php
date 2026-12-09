<?php

namespace Tests\Feature;

use App\Models\Schedule\ScheduleDetail;
use App\Services\BookedTicketsForDeparture;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BookedTicketsForDepartureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->integer('company_id');
            $table->integer('schedule_id');
            $table->integer('schedule_details_id')->nullable();
            $table->date('schedule_date');
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function test_it_includes_the_trip_and_tickets_linked_to_the_exact_detail_without_mixing_other_trips(): void
    {
        DB::table('tickets')->insert([
            ['id' => 1, 'company_id' => 1, 'schedule_id' => 10, 'schedule_details_id' => 5, 'schedule_date' => '2026-11-22'],
            ['id' => 2, 'company_id' => 1, 'schedule_id' => 10, 'schedule_details_id' => 99, 'schedule_date' => '2026-11-22'],
            ['id' => 3, 'company_id' => 1, 'schedule_id' => 10, 'schedule_details_id' => 5, 'schedule_date' => '2026-11-21'],
            ['id' => 4, 'company_id' => 1, 'schedule_id' => 10, 'schedule_details_id' => 99, 'schedule_date' => '2026-11-21'],
            ['id' => 5, 'company_id' => 2, 'schedule_id' => 10, 'schedule_details_id' => 5, 'schedule_date' => '2026-11-22'],
            ['id' => 6, 'company_id' => 1, 'schedule_id' => 11, 'schedule_details_id' => 5, 'schedule_date' => '2026-11-22'],
        ]);

        $detail = new ScheduleDetail([
            'id' => 5, 'company_id' => 1, 'schedule_id' => 10, 'schedule_date' => '2026-11-22',
        ]);
        $detail->id = 5;
        $ids = app(BookedTicketsForDeparture::class)->query($detail)->orderBy('id')->pluck('id')->all();

        $this->assertSame([1, 2, 3], $ids);
    }
}
