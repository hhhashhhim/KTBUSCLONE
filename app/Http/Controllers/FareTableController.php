<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\FareClass;
use App\Models\FareTable;
use Illuminate\Http\Request;
use App\Models\Route\RouteFare;
use App\Models\ActivityLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FareTableController extends Controller
{ 
    // public function store(Request $request)
    // {
    //     try {
    //             DB::beginTransaction();
    //             $request->validate([
    //                 'fare' => 'required',
    //                 'fare_class' => 'required',
    //             ]);

    //             $company_id = auth()->user()->is_super_admin == 0 ? auth()->user()->company_id : $request->company_id;
    //             if ($request->created == 1) {
    //                 updateFare($request, $company_id);
    //             } else {
    //                 storeFare($request, $company_id);
    //             }
    //             ActivityLog::create([
    //                 "activity_by" => Auth::user()->id,
    //                 "message" => Auth::user()->name." | updated fare table ($request->from $request->to $request->fare_class)",
    //                 "requested_host" => $request->ip(),
    //                 "company_id" => Auth::user()->company_id
    //             ]);
    //             DB::commit();
    //             return $this->getFarePrices($request->fare_class);

    //         } catch (\Exception $e) {
    //             DB::rollBack();
    //             Log::error('Database transaction error: ' . $e->getMessage());
    //             return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
    //         }

    // }

    public function record(Request $request)
    {
        if(!checkForSubmenu("fare-table"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        // whereHas query only for if city deleted then deleted city data should not be visible
        $fareTable = FareTable::
            whereHas("city_from", function($q){
                $q->where("hide",'=',0);
            })
            ->whereHas("city_to", function($q){
                $q->where("hide",'=',0);
            })
            ->with("city_from:id,name","city_to:id,name","class:id,name")->where(["company_id"=>Auth::user()->company_id])
            ->when($request->class && $request->class != '0',function($q) use ($request){
                $q->where("fare_class",$request->class);
            })
            ->when($request->fromCity && $request->fromCity != '0',function($q) use ($request){
                $q->where("from_city_id",$request->fromCity);
            })
            ->when($request->toCity && $request->toCity != '0',function($q) use ($request){
                $q->where("to_city_id",$request->toCity);
            })
            ->where("hide",$request->hide)
            ->get()
            ->makeHidden(["added_by","created_at","time","updated_by","updated_at","deleted_at","is_active"]);

        return [
            "fareTable" => $fareTable
        ];
        
    }

    public function getCitiesClasses()
    {
        if(!checkForSubmenu("fare-table"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $cities = City::where(['company_id' => Auth::user()->company_id,"hide"=>0])->get(['id', 'name']);
        $classes = FareClass::where(['company_id' => Auth::user()->company_id])->get(['id', 'name']);
        return [
            "cities" => $cities,
            "classes" => $classes
        ];
    }

    public function getFarePrices($fare_class)
    {
        if(!checkForSubmenu("fare-table"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $cities = City::with(['city_to' => function ($q) {
            $q->orderBy('name')->where('cities.company_id', Auth::user()->company_id);
        }])
            ->where('cities.company_id', Auth::user()->company_id)
            ->orderBy('name')->get();

        $subRoutes = $cities->map(function ($city_from) use ($fare_class) {

            // Storing Destination Cities into new Array Index
            $city_from['destinationCities'] = $city_from->city_to;
            // Fetching and storing the fare of the Departure and the Destination city Fare.
            foreach ($city_from['destinationCities'] as $j => $city_to) {
                $routeCities = $city_to->pivot;
                $city_from['destinationCities'][$j]['fare'] = FareTable::where('from_city_id', $routeCities->departure_city_id)
                    ->where('to_city_id', $routeCities->destination_city_id)
                    ->where('fare_class', $fare_class)
                    ->value('fare');
                $city_from['destinationCities'][$j]['time_difference'] = FareTable::where('from_city_id', $routeCities->departure_city_id)
                    ->where('to_city_id', $routeCities->destination_city_id)
                    ->where('fare_class', $fare_class)
                    ->value('time_difference');
            }
            unset($city_from['city_to']);
            return $city_from;
        });

        return $subRoutes;
    }

    public function getFareClass()
    {
        if(!checkForSubmenu("fare-table"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return FareClass::where('company_id', Auth::user()->company_id)->orderBy('id')->select('id', 'name')->get(['name', 'id']);
    }

    public function check(Request $request)
    {
        if(!checkForSubmenu("fare-table"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $checkFare = FareTable::where('fare_class', $request->fare_class)->where('from_city_id', $request->from)->where('to_city_id', $request->to)->where('company_id', Auth::user()->company_id)->select('id', 'fare', 'distance_in_km', 'time_difference', 'fare_class')->first();
        return response($checkFare, 200);
    }

    public function fareUpdate(Request $request)
    {
        if(!checkForSubmenu("fare-table"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
                DB::beginTransaction();
                FareTable::where(['from_city_id' => $request->fromCity, 'to_city_id' => $request->toCity, 'fare_class' => $request->fareClass, 'company_id' => Auth::user()->company_id])->update([
                    'fare' => $request->updatedFare,
                    'updated_by' => Auth::user()->id,
                ]);
                if ($request->reverse == true) {
                    FareTable::where(['from_city_id' => $request->toCity, 'to_city_id' => $request->fromCity, 'fare_class' => $request->fareClass, 'company_id' => Auth::user()->company_id])->update([
                        'fare' => $request->updatedFare,
                        'updated_by' => Auth::user()->id,
                    ]);
                }
                ActivityLog::create([
                    "activity_by" => Auth::user()->id,
                    "message" => Auth::user()->name." | updated fare table ($request->fromCity $request->toCity $request->fareClass)",
                    "requested_host" => $request->ip(),
                    "company_id" => Auth::user()->company_id
                ]);
                DB::commit();
                return response()->json([
                    'message' => 'Updated Successfully',
                ], 200);

            } catch (\Exception $e) {
                DB::rollBack();
                Log::error('Database transaction error: ' . $e->getMessage());
                return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
            }
    }
    
    public function fareUpdateMultiple(Request $request)
    {
        if(!checkForSubmenu("fare-table"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $validated = $request->validate([
            'mydata' => 'required|array|min:1',
            'mydata.*.id' => 'required|integer|min:1|distinct',
            'mydata.*.fare' => 'required|numeric|min:0',
            'mydata.*.time_difference' => ['required', 'regex:/^\d{1,2}:[0-5]\d$/'],
            'mydata.*.distance_in_km' => 'nullable|integer|min:0',
            'mydata.*.hide' => 'required|boolean',
            'mydata.*.reverse' => 'nullable|boolean',
        ]);

        try {
            $result = DB::transaction(function () use ($validated, $request) {
                $companyId = Auth::user()->company_id;
                $ids = array_column($validated['mydata'], 'id');
                $fares = FareTable::where('company_id', $companyId)
                    ->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
                if ($fares->count() !== count($ids)) {
                    throw new \InvalidArgumentException('One or more fare rows no longer exist. Refresh the fare table and try again.');
                }

                $changedTimes = [];
                $pairTimes = [];
                foreach ($validated['mydata'] as $single) {
                    $fare = $fares->get($single['id']);
                    $pair = $fare->from_city_id . ':' . $fare->to_city_id;
                    if (isset($pairTimes[$pair]) && $pairTimes[$pair] !== $single['time_difference']) {
                        throw new \InvalidArgumentException('The same city pair has conflicting travel times. Use one travel time for all fare classes.');
                    }
                    if ($fare->time_difference !== $single['time_difference']) {
                        $pairTimes[$pair] = $single['time_difference'];
                    }
                    $values = [
                        'fare' => $single['fare'],
                        'time_difference' => $single['time_difference'],
                        'distance_in_km' => $single['distance_in_km'] ?? null,
                        'hide' => $single['hide'],
                        'updated_by' => Auth::id(),
                    ];
                    $this->saveFareRow($fare, $values, $changedTimes);
                    if (!empty($single['reverse'])) {
                        $reverse = FareTable::where('company_id', $companyId)
                            ->where('from_city_id', $fare->to_city_id)
                            ->where('to_city_id', $fare->from_city_id)
                            ->where('fare_class', $fare->fare_class)
                            ->lockForUpdate()->first();
                        if ($reverse) {
                            $reversePair = $fare->to_city_id . ':' . $fare->from_city_id;
                            if (isset($pairTimes[$reversePair]) && $pairTimes[$reversePair] !== $single['time_difference']) {
                                throw new \InvalidArgumentException('The reverse city pair has conflicting travel times.');
                            }
                            if ($reverse->time_difference !== $single['time_difference']) {
                                $pairTimes[$reversePair] = $single['time_difference'];
                            }
                            $this->saveFareRow($reverse, $values, $changedTimes);
                        }
                    }
                }

                // Travel time belongs to the city leg, not the fare class: a dated
                // schedule has only one departure time for each city on its route.
                foreach ($pairTimes as $pair => $time) {
                    [$fromCity, $toCity] = array_map('intval', explode(':', $pair));
                    $otherClasses = FareTable::where('company_id', $companyId)
                        ->where('from_city_id', $fromCity)->where('to_city_id', $toCity)
                        ->lockForUpdate()->get();
                    foreach ($otherClasses as $otherFare) {
                        if ($otherFare->time_difference !== $time) {
                            $this->saveFareRow($otherFare, [
                                'time_difference' => $time,
                                'updated_by' => Auth::id(),
                            ], $changedTimes);
                        }
                    }
                }

                // Temporarily keep fare edits separate from existing dated trips.
                // Updating every future schedule detail and ticket during a fare
                // save is unsafe until production trip/ticket mismatches are audited.
                $updatedDepartures = 0;
                ActivityLog::create([
                    "activity_by" => Auth::user()->id,
                    "message" => Auth::user()->name." | updated ".count($validated['mydata'])." fare table row(s)",
                    "requested_host" => $request->ip(),
                    "company_id" => $companyId
                ]);
                return ['message' => 'Fare table saved. Existing departures and tickets were not changed.', 'updated_departures' => $updatedDepartures];
            }, 3);

            return response()->json($result);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['errors' => ['fare' => [$e->getMessage()]]], 422);
        } catch (\Throwable $e) {
            Log::error('Fare table update failed', ['exception' => $e]);
            return response()->json(['errors' => ['fare' => ['The fare table could not be saved. Please try again or contact support.']]], 500);
        }
    }

    private function saveFareRow(FareTable $fare, array $values, array &$changedTimes): void
    {
        $oldTime = $fare->time_difference;
        $fare->fill($values);
        $fare->save();
        if ($oldTime !== $fare->time_difference) {
            $changedTimes[$fare->id] = [$oldTime, $fare->time_difference];
        }
    }

    // public function updateScheduleTimes(Request $request)
    // {
    //     try {
    //             DB::beginTransaction();
    //             $job = (new UpdateSchedulesTime(Auth::user()))->onQueue("UpdateSchedulesTime");
    //             $id = $this->dispatch($job);
    //             // DB::table("jobs")->where("queue","default")->update([
    //             //     "progress" => 3233
    //             // ]);

    //             // return UpdateSchedulesTime::dispatch(Auth::user());
    //             DB::commit();
    //             return $id;
    //         } catch (\Exception $e) {
    //             DB::rollBack();
    //             Log::error('Database transaction error: ' . $e->getMessage());
    //             return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
    //         }
    // }

    public function farePrint(Request $request)
    {
        if(!checkForSubmenu("fare-table"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $routeFareCities = RouteFare::where('route_id', $request->route_id)->where('company_id', Auth::user()->company_id)->with('city_to:id,name', 'city_from:id,name', 'fare_details:id,fare,fare_class', 'fare_details.class:id,name')->get()->groupBy(['departure_city_id', 'destination_city_id']);
        $data = [];
        foreach ($routeFareCities as $cities) {
            foreach ($cities as $city) {
                $data[$city[0]->city_from->name][$city[0]->city_to->name]['departure_city'] = $city[0]->city_from->name;
                $data[$city[0]->city_from->name][$city[0]->city_to->name]['destination_city'] = $city[0]->city_to->name;
                foreach ($city as $fare) {
                    $data[$city[0]->city_from->name][$city[0]->city_to->name][$fare->fare_details->class->name] = $fare->fare_details->class->name . '---';
                    $data[$city[0]->city_from->name][$city[0]->city_to->name][$fare->fare_details->class->name . '_fare'] = $fare->fare_details->fare;
                }
            }
        }
        
        return view('reports.farePrintReport', [
            'data' => $data,
            'th' => FareClass::where('company_id', Auth::user()->company_id)->orderBY('name', 'ASC')->get(),
        ]);
    }

    public function getDays($start, $end)
    {
        return (strtotime(date("Y-m-d", strtotime($end))) - strtotime(date("Y-m-d", strtotime($start)))) / 86400;
    }

    // public function updateScheduleTimesProgress()
    // {
    //     $data = DB::table("jobs")->where("queue", "UpdateSchedulesTime")->latest()->first();
    //     if ($data) {
    //         return $data;
    //     } else {
    //         return 0;
    //     }
    // }

}
