<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Models\Schedule\ScheduleDetail;
use App\Models\Ticket;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditBookingSeats extends Command
{
    protected $signature = 'booking:audit-seats {date : Departure city date, YYYY-MM-DD} {--company=1} {--from=Rawalpindi} {--to=Karachi} {--time= : Optional 24-hour departure time}';

    protected $description = 'Read-only comparison of live schedule details, booked tickets, and the next-60-days copy';

    public function handle(): int
    {
        $date = Carbon::parse($this->argument('date'))->toDateString();
        $companyId = (int) $this->option('company');
        $from = City::where('company_id', $companyId)->where('name', $this->option('from'))->first();
        $to = City::where('company_id', $companyId)->where('name', $this->option('to'))->first();
        if (!$from || !$to) {
            $this->error('The requested city names were not found for this company. No data was changed.');
            return 1;
        }

        $details = ScheduleDetail::withTrashed()
            ->where('company_id', $companyId)
            ->where('departure_id', $from->id)
            ->where('destination_id', $to->id)
            ->where('departure_date', $date)
            ->when($this->option('time'), function ($query) {
                $query->where('departure_time', Carbon::parse($this->option('time'))->format('H:i:s'));
            })
            ->orderBy('departure_time')->get();

        if ($details->isEmpty()) {
            $this->warn('No live schedule detail matched this departure. Checking tickets by route/date below.');
        }

        $hasCopy = Schema::hasTable('schedule_details_next_60_days');
        $rows = [];
        foreach ($details as $detail) {
            $baseTickets = Ticket::withTrashed()
                ->where('company_id', $companyId)
                ->where('schedule_id', $detail->schedule_id);
            $tripTickets = (clone $baseTickets)->where('schedule_date', $detail->schedule_date);
            $linkedTickets = (clone $baseTickets)->where('schedule_details_id', $detail->id);
            $copy = $hasCopy ? DB::table('schedule_details_next_60_days')->where('id', $detail->id)->first() : null;
            $rows[] = [
                $detail->schedule_id,
                $detail->id,
                $detail->schedule_date,
                $detail->departure_time,
                $detail->deleted_at ? 'yes' : 'no',
                (clone $tripTickets)->whereNull('deleted_at')->count(),
                (clone $tripTickets)->whereNotNull('deleted_at')->count(),
                (clone $linkedTickets)->whereNull('deleted_at')->count(),
                $copy ? $copy->departure_date . ' ' . $copy->departure_time : 'missing',
            ];
        }
        $this->table(['Schedule', 'Detail', 'Trip date', 'Live time', 'Detail deleted', 'Active trip tickets', 'Deleted trip tickets', 'Active linked tickets', '60-day copy'], $rows);

        $scheduleIds = $details->pluck('schedule_id')->unique()->all();
        $ticketQuery = Ticket::withTrashed()->where('company_id', $companyId)
            ->where('departure_city_id', $from->id)
            ->where('destination_city_id', $to->id)
            ->whereBetween('schedule_date', [Carbon::parse($date)->subDay()->toDateString(), Carbon::parse($date)->addDay()->toDateString()]);
        if ($scheduleIds) {
            $ticketQuery->whereIn('schedule_id', $scheduleIds);
        }
        $ticketGroups = $ticketQuery->selectRaw('schedule_id, schedule_date, type, deleted_at IS NOT NULL AS is_deleted, COUNT(*) AS seats')
            ->groupBy('schedule_id', 'schedule_date', 'type', 'is_deleted')
            ->orderBy('schedule_id')->orderBy('schedule_date')->get();
        $this->table(['Schedule', 'Trip date', 'Ticket type', 'Deleted', 'Seats'], $ticketGroups->map(function ($row) {
            return [$row->schedule_id, $row->schedule_date, $row->type, $row->is_deleted ? 'yes' : 'no', $row->seats];
        })->all());
        $this->info('Read-only audit complete; no tickets or schedules were changed.');
        return 0;
    }
}
