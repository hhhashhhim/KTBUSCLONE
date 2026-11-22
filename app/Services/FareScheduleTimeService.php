<?php

namespace App\Services;

use App\Models\Route\RouteFare;
use App\Models\Schedule\Schedule;
use App\Models\Schedule\ScheduleDetail;
use App\Models\Ticket;
use Carbon\Carbon;

/** Keep future city departures and their booked tickets in step with fare-table travel times. */
class FareScheduleTimeService
{
    public function applyChanges(int $companyId, array $changedTimes): int
    {
        if (!$changedTimes) {
            return 0;
        }

        $routeIds = RouteFare::where('company_id', $companyId)
            ->whereIn('fare_id', array_keys($changedTimes))
            ->distinct()->pluck('route_id');
        $updated = 0;
        $now = Carbon::now();

        foreach ($routeIds as $routeId) {
            // Schedule creation uses the first fare class's ordered route legs.
            $fares = RouteFare::where('company_id', $companyId)
                ->where('route_id', $routeId)->orderBy('id')->get();
            if ($fares->isEmpty()) {
                continue;
            }
            $referenceClass = $fares->first()->fare_class_id;
            $routeFares = $fares->where('fare_class_id', $referenceClass)->values();
            $cities = $routeFares->pluck('departure_city_id')->unique()->values()->all();
            $cities[] = $routeFares->last()->destination_city_id;

            foreach ($cities as $index => $cityId) {
                if ($index === 0) {
                    continue;
                }
                $fromCity = $cities[$index - 1];
                $leg = $routeFares->first(function ($fare) use ($fromCity, $cityId) {
                    return (int) $fare->departure_city_id === (int) $fromCity
                        && (int) $fare->destination_city_id === (int) $cityId;
                });
                if (!$leg || !isset($changedTimes[$leg->fare_id])) {
                    continue;
                }
                [$oldTime, $newTime] = $changedTimes[$leg->fare_id];
                $delta = $this->minutes($newTime) - $this->minutes($oldTime);
                if ($delta === 0) {
                    continue;
                }

                $downstreamCities = array_slice($cities, $index, -1);
                $scheduleIds = Schedule::where('company_id', $companyId)
                    ->where('route_id', $routeId)->pluck('id');
                if ($scheduleIds->isEmpty()) {
                    continue;
                }

                ScheduleDetail::where('company_id', $companyId)
                    ->whereIn('schedule_id', $scheduleIds)
                    ->whereIn('departure_id', $downstreamCities)
                    ->where('departure_date', '>=', $now->toDateString())
                    ->orderBy('id')
                    ->chunkById(500, function ($details) use ($companyId, $delta, $now, &$updated) {
                        foreach ($details as $detail) {
                            $departure = Carbon::parse($detail->departure_date . ' ' . $detail->departure_time);
                            if ($departure->lessThan($now)) {
                                continue; // Never rewrite an already departed or historical trip.
                            }
                            $newDeparture = $departure->addMinutes($delta);
                            $newDate = $newDeparture->toDateString();
                            $newTime = $newDeparture->format('H:i:s');
                            $detail->departure_date = $newDate;
                            $detail->departure_time = $newTime;
                            $detail->save(); // Keeps the next-60-days projection's update trigger in sync.

                            Ticket::where('company_id', $companyId)
                                ->where('schedule_details_id', $detail->id)
                                ->update(['date' => $newDate, 'schedule_time' => $newTime]);
                            $updated++;
                        }
                    });
            }
        }

        return $updated;
    }

    private function minutes(?string $time): int
    {
        [$hours, $minutes] = array_pad(array_map('intval', explode(':', $time ?: '00:00')), 2, 0);
        return $hours * 60 + $minutes;
    }
}
