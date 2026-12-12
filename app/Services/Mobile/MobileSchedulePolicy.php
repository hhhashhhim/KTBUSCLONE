<?php

namespace App\Services\Mobile;

use App\Models\LimitedSeat;
use App\Models\Schedule\DropSchedule;
use App\Models\Schedule\ScheduleDetail;
use App\Models\Schedule\ScheduleTerminalVisibility;
use App\Models\Terminal;
use App\Models\Terminal\TerminalTimeDifference;
use App\Models\Terminal\TerminalVisibility;
use App\Models\Ticket;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

class MobileSchedulePolicy
{
    public function eligibleDetails(int $companyId, int $terminalId, int $originId, int $destinationId, string $date, bool $forSearch = false): Builder
    {
        $query = $this->visibleDetails($companyId, $terminalId)
            ->with([
                'departure_city:id,name', 'destination_city:id,name', 'bus_class:id,name,seat_map',
                'schedule',
                'schedule.route:id,name,online_seat_choices,online_seats,hide',
                'schedule.route.fares:id,route_id,departure_city_id,destination_city_id',
            ]);
        $journey = ['departure_id' => $originId, 'destination_id' => $destinationId, 'departure_date' => $date];
        if (!$forSearch) {
            return $query->where($journey);
        }

        $day = app(MobileScheduleCandidates::class)->forDay($companyId, $date);
        if ($day !== null) {
            $ids = $day['pairs'][$originId][$destinationId] ?? [];
            // Recheck every candidate and include newly appended ERP rows in the same live query.
            return $query->where($journey)->where(function ($candidates) use ($ids, $day) {
                $candidates->whereIntegerInRaw('schedule_details.id', $ids)
                    ->orWhere('schedule_details.id', '>', $day['last_id']);
            });
        }

        // Materialize only this journey before applying the correlated visibility checks.
        // DISTINCT prevents merging in MySQL/MariaDB. Selecting the full row retains the detail ID.
        $segments = ScheduleDetail::query()->distinct()->where('company_id', $companyId)->where($journey);
        return $query->fromSub($segments, 'schedule_details');
    }

    public static function onlineTerminal(int $companyId, int $terminalId): Terminal
    {
        $terminal = Terminal::query()->whereKey($terminalId)
            ->where('company_id', $companyId)->where('hide', 0)->first();
        if (!$terminal || (int) $terminal->is_online_terminal !== 1) {
            throw new RuntimeException('Configure an active online terminal for mobile bookings.', 503);
        }

        return $terminal;
    }

    /** Shared city-catalog and journey visibility; no fares or seat maps are loaded here. */
    public function visibleDetails(int $companyId, int $terminalId, bool $cityCatalog = false, ?int $originId = null): Builder
    {
        $terminal = self::onlineTerminal($companyId, $terminalId);
        $now = now();
        $endDate = is_null($terminal->advance_booking)
            ? null : $now->copy()->addDays((int) $terminal->advance_booking)->toDateString();
        $query = ScheduleDetail::query();
        if ($cityCatalog) {
            // Materialize upcoming segments before the correlated ERP visibility checks.
            // DISTINCT keeps the optimizer from merging this back into a historical scan.
            $segments = ScheduleDetail::query()->distinct()->select([
                'company_id', 'schedule_id', 'schedule_date', 'departure_id',
                'destination_id', 'departure_date', 'departure_time', 'deleted_at',
            ])->where('company_id', $companyId)->where('departure_date', '>=', $now->toDateString());
            if ($endDate !== null) {
                $segments->where('departure_date', '<', $endDate);
            }
            if ($originId !== null) {
                $segments->where('departure_id', $originId);
            }
            $query->fromSub($segments, 'schedule_details');
        }
        $query
            ->where('company_id', $companyId)
            // Use this passenger's boarding segment, not the bus's first stop.
            ->where(function ($upcoming) use ($now) {
                $upcoming->where('departure_date', '>', $now->toDateString())
                    ->orWhere(function ($today) use ($now) {
                        $today->where('departure_date', $now->toDateString())
                            ->where('departure_time', '>', $now->toTimeString());
                    });
            })
            // An empty permission set must never expose every schedule.
            ->whereIn('schedule_id', ScheduleTerminalVisibility::query()
                ->select('schedule_id')->where('company_id', $companyId)
                ->where('terminal_id', $terminalId)->where('visibility', 1))
            ->whereHas('departure_city', function ($city) use ($companyId) {
                $city->where('company_id', $companyId)->where('hide', 0);
            })
            ->whereHas('destination_city', function ($city) use ($companyId) {
                $city->where('company_id', $companyId)->where('hide', 0);
            })
            ->whereHas('schedule', function ($schedule) use ($companyId, $terminalId) {
                $schedule->where('company_id', $companyId)->where('hide', 0)
                    ->whereHas('route', function ($route) use ($companyId, $terminalId) {
                        $route->where('company_id', $companyId)->where('hide', 0)
                            ->whereNotIn('id', TerminalVisibility::query()->select('route_id')
                                ->where('company_id', $companyId)->whereNotNull('route_id')
                                ->whereColumn('departure_city_id', 'schedule_details.departure_id')
                                ->whereColumn('destination_city_id', 'schedule_details.destination_id')
                                // The spelling and inverted flag are from the existing ERP schema.
                                ->where('online_visibilty', 1))
                            ->where(function ($allowed) use ($companyId, $terminalId) {
                                $allowed->whereDoesntHave('onlineTerminalAssignments', function ($mapping) use ($companyId) {
                                    $mapping->where('company_id', $companyId);
                                })->orWhereHas('onlineTerminalAssignments', function ($mapping) use ($companyId, $terminalId) {
                                    $mapping->where('company_id', $companyId)->where('terminal_id', $terminalId);
                                });
                            });
                    });
            })
            ->whereNotIn('schedule_id', DropSchedule::query()->select('schedule_id')
                ->where('company_id', $companyId)->whereNotNull('schedule_id')
                ->whereColumn('schedule_date', 'schedule_details.schedule_date'));

        if ($endDate !== null) {
            // ERP uses an exclusive upper date: one day means today only.
            $query->where('departure_date', '<', $endDate);
        }

        return $query;
    }

    /** A new mobile reservation needs the full terminal window before boarding. */
    public static function reservationDeadline(ScheduleDetail $detail, Terminal $terminal): ?Carbon
    {
        $departure = Carbon::parse($detail->departure_date . ' ' . $detail->departure_time, config('app.timezone'));
        $minutes = max(0, (int) $terminal->reservation_cancel);
        $deadline = now()->addMinutes($minutes);
        if ($departure->lte($deadline)) {
            return null;
        }

        // With no terminal timer, checkout stays open until the passenger boards.
        return $minutes > 0 ? $deadline : $departure;
    }

    public function bookingIsOpen(ScheduleDetail $detail, int $companyId, int $terminalId, ?MobileSearchData $search = null): bool
    {
        // The reservation cutoff applies independently of the ERP sales opening time.
        $terminal = $search ? $search->terminal : self::onlineTerminal($companyId, $terminalId);
        if (self::reservationDeadline($detail, $terminal) === null) {
            return false;
        }

        $user = $search ? $search->user : User::query()->whereKey((int) config('mobile.booking_user_id'))
            ->where('company_id', $companyId)->where('hide', 0)->first();
        if (!$user) {
            throw new RuntimeException('The mobile booking service user is not configured.', 503);
        }
        if (!$user->check_booking_minutes) {
            return true;
        }

        $visibility = $search ? $search->visibilities->get($detail->schedule->route_id) : TerminalVisibility::query()->where('company_id', $companyId)
            ->where('route_id', $detail->schedule->route_id)
            ->where('departure_city_id', $detail->departure_id)
            ->where('destination_city_id', $detail->destination_id)->first();
        if (!$visibility || is_null($visibility->booking_minutes) || $visibility->booking_minutes < 0) {
            return true;
        }

        $offset = $search ? $search->offsets->get($detail->schedule->route_id) : TerminalTimeDifference::query()->where('company_id', $companyId)
            ->where('terminal_id', $terminalId)->where('route_id', $detail->schedule->route_id)
            ->value('time_difference');
        // ERP booking_minutes opens sales this many minutes BEFORE adjusted departure;
        // it is not a cutoff that closes sales this many minutes before departure.
        $opensAt = Carbon::parse($detail->departure_date . ' ' . $detail->departure_time)
            ->addMinutes((int) $offset)->subMinutes((int) $visibility->booking_minutes);

        return now()->greaterThanOrEqualTo($opensAt);
    }

    public function remainingOnlineSeats(ScheduleDetail $detail, int $companyId, ?MobileSearchData $search = null, ?\Illuminate\Support\Collection $tickets = null): ?int
    {
        $limited = $search ? $search->limitedRoutes->has($detail->schedule->route_id) : LimitedSeat::query()->where('company_id', $companyId)
            ->where('route_id', $detail->schedule->route_id)
            ->where('departure_city_id', $detail->departure_id)
            ->where('destination_city_id', $detail->destination_id)->where('limited_seat', 1)->exists();
        if (!$limited) {
            return null;
        }

        // ERP's online quota covers the whole run, across online terminals and city pairs.
        $tickets = $tickets ?? ($search ? $search->ticketsFor($detail) : null);
        $sold = $tickets !== null ? $tickets->where('online_terminal', 1)->count() : Ticket::query()->where('company_id', $companyId)
            ->where('schedule_id', $detail->schedule_id)->where('schedule_date', $detail->schedule_date)
            ->where('online_terminal', 1)->whereNotIn('type', ['cancelled'])->count();

        return max(0, (int) $detail->schedule->route->online_seats - $sold);
    }
}
