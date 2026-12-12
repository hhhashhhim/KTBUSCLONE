<?php

namespace App\Services\Mobile;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MobileScheduleCandidates
{
    /** A short-lived list of possible detail IDs. The normal policy still authorizes every result. */
    public function forDay(int $companyId, string $date): ?array
    {
        // Rotate calendar slots so expired file-cache entries cannot grow with every year.
        $key = 'mobile:boarding-day:v1:' . $companyId . ':' . substr($date, 5);
        try {
            $cache = Cache::store('file');
            $saved = $cache->get($key);
            if (($saved['date'] ?? null) === $date) {
                return $saved;
            }
            return $cache->lock($key . ':build', 15)->block(2, function () use ($cache, $key, $companyId, $date) {
                $saved = $cache->get($key);
                if (($saved['date'] ?? null) === $date) {
                    return $saved;
                }

                $expires = now()->addSeconds(30);
                $lastId = (int) DB::table('schedule_details')->max('id');
                $rows = DB::table('schedule_details')->where('company_id', $companyId)
                    ->where('departure_date', $date)->where('id', '<=', $lastId)
                    ->limit(20001)->get(['id', 'departure_id', 'destination_id']);
                if ($rows->count() > 20000 || now()->gte($expires)) {
                    return null;
                }
                $pairs = [];
                foreach ($rows as $row) {
                    $pairs[$row->departure_id][$row->destination_id][] = (int) $row->id;
                }
                $saved = ['date' => $date, 'last_id' => $lastId, 'pairs' => $pairs];
                $cache->put($key, $saved, $expires);
                return $saved;
            });
        } catch (\Exception $exception) {
            // A busy or unavailable cache falls back to the regular live search.
            return null;
        }
    }
}
