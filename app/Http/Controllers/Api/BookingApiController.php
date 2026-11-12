<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use App\Http\Resources\ValidationResource;
use App\Http\Resources\ConflictResource;
use App\Models\Schedule\ScheduleDetail;
use App\Models\Booking\TicketAdvancedBooked;
use App\Models\Bus\BusClass;
use App\Models\Terminal\TerminalVisibility;
use App\Models\Booking\TicketIsPartial;
use App\Models\Schedule\DropSchedule;
use App\Http\Resources\CreatedResource;
use App\Models\Discount\Discount;
use App\Models\Surcharge\Surcharge;
use App\Models\FareTable;
use App\Models\User;
use App\Models\FareClass;
use App\Models\ActivityLog;
use App\Models\TerminalDiscount;
use App\Models\Route\RouteOnlineTerminal;
use App\Models\Route\RouteFare;
use App\Models\Ticket;
use App\Models\Invoice;
use App\Http\Resources\SuccessResource;
use App\Http\Resources\EmptyResource;
use App\Models\Terminal;
use App\Models\Customer;
use App\Models\Schedule\Schedule;
use App\Models\Schedule\ScheduleTerminalVisibility;
use App\Models\City;
use Illuminate\Support\Facades\DB;
use App\Http\Resources\BreakResource;
use App\Models\Booking\Booking;
use App\Models\LimitedSeat;
use App\Models\Terminal\TerminalTimeDifference;
use Illuminate\Support\Facades\Cache;
use Exception;
use Illuminate\Support\Facades\Log;
use App\Support\SeatNumber;
use App\Support\CallCenterSeatAvailability;
use App\Services\UpcomingScheduleService;

class BookingApiController extends Controller
{

    public function updateTransactionReference(Request $request)
    {
        Log::info('=============>', [$request->all()]);
        Ticket::where('invoice_id', $request->invoice)->update([
            'transaction_id' => $request->reference
        ]);
        return ['message' => 'Hello'];
    }
    public function departureCities(Request $request)
    {
        try {

            $companyId = Auth::user()->company_id;
            // Data

            $data = City::where(['company_id' => $companyId, "hide" => 0])->get(["id", "name"]);

            if ($data->count() > 0) {
                return new SuccessResource($data);
            } else {
                return new EmptyResource($data);
            }
        } catch (\Exception $e) {
            return new BreakResource($e->getMessage());
        }
    }

    public function destinationCities(Request $request)
    {

        try {

            $validator = Validator::make($request->all(), [
                'departure_city_id' => 'required',
            ]);

            // if validation fails
            if ($validator->fails()) {
                return new ValidationResource($validator->errors());
            }

            $companyId = Auth::user()->company_id;
            // Data

            $destination_cities = RouteFare::where('departure_city_id', $request->departure_city_id)->where('company_id', $companyId)->pluck('destination_city_id')->toArray();
            $data = City::whereIn('id', $destination_cities)->where(['company_id' => $companyId, "hide" => 0])->get(['id', 'name']);


            if ($data->count() > 0) {
                return new SuccessResource($data);
            } else {
                return new EmptyResource($data);
            }
        } catch (\Exception $e) {
            return new BreakResource($e->getMessage());
        }
    }

    public function checkTicketsStatus(Request $request)
    {

        try {

            $validator = Validator::make($request->all(), [
                'invoice_id' => 'required',
            ]);

            // if validation fails
            if ($validator->fails()) {
                return new ValidationResource($validator->errors());
            }

            $companyId = Auth::user()->company_id;
            $terminalId = Auth::user()->terminal_id;

            // Data
            $data = Ticket::where(['company_id' => $companyId, 'invoice_id' => $request->invoice_id])
                ->where(function ($query) use ($companyId, $terminalId) {
                    $query->where('terminal_id', $terminalId);
                    // Website invoices remain readable after checkout assigns the 1Link terminal.
                    // Invoice ownership is retained even when ticket attribution changes.
                    if ((int) Auth::id() === 36) {
                        $query->orWhereIn('invoice_id', Invoice::select('id')
                            ->where('company_id', $companyId)->where('added_by', Auth::id()));
                    }
                })->get(['invoice_id', 'departure_city_id', 'destination_city_id', 'date', 'type', 'created_at']);

            if ($data->count() > 0) {
                return new SuccessResource($data);
            } else {
                return new EmptyResource($data);
            }
        } catch (\Exception $e) {
            return new BreakResource($e->getMessage());
        }
    }

    public function availableSchedules(Request $request)
    {

        try {
            $validator = Validator::make($request->all(), [
                'departure_city_id' => 'required',
                'destination_city_id' => 'required',
                'date' => 'required',
            ]);

            // if validation fails
            if ($validator->fails()) {
                return new ValidationResource($validator->errors());
            }

            $companyId = Auth::user()->company_id;
            $terminalId = Auth::user()->terminal_id;
            // Data
            $visibleScheduleIds = ScheduleTerminalVisibility::where(["company_id" => Auth::user()->company_id, "terminal_id" => $request->terminal ?? Auth::user()->terminal_id, "visibility" => 1])->pluck("schedule_id");
            $bookingTerminal = Terminal::where('id', $terminalId)->firstOrFail();
            $advanceBookingDays = $bookingTerminal->advance_booking;

            $data = app(UpcomingScheduleService::class)->query($request->date, (int) $companyId)
                ->whereIn("schedule_id", $visibleScheduleIds)
                ->whereHas('schedule', function ($q) {
                    $q->where("hide", 0);
                })
                ->with("departure_city:id,name", "destination_city:id,name", "bus_class:id,name,front_icons", "bus_class_map:id,name,seat_map")
                ->with('schedule:id,name,bus_class_id,route_id,discount_id,surcharge_id,intermediate_quota,quota_exempt_routes,time', 'schedule.route:id,online_seat_choices')
                ->where(['departure_id' => $request->departure_city_id, 'destination_id' => $request->destination_city_id, 'departure_date' => date('Y-m-d', strtotime($request->date)), 'company_id' => $companyId])
                ->when($advanceBookingDays != null, function ($q) use ($advanceBookingDays) {
                    $q->where("departure_date", '<', now()->addDays($advanceBookingDays)->format("Y-m-d"));
                })
                ->get(["id", "schedule_id", "departure_id", "destination_id", "departure_time", "departure_date", "schedule_id", "schedule_date", "bus_class_id"]);


            if ($data->isEmpty()) {
                return new EmptyResource($data);
            }

            // Load shared rules once per request; keep the first matching rule,
            // as the previous per-schedule first() queries did.
            $scheduleIds = $data->pluck('schedule_id')->unique();
            $scheduleDates = $data->pluck('schedule_date')->unique();
            $routeIds = $data->pluck('schedule.route_id')->unique();
            $tripKey = function ($row) {
                return $row->schedule_id . '|' . $row->schedule_date;
            };
            $droppedSchedules = DropSchedule::whereIn('schedule_id', $scheduleIds)
                ->whereIn('schedule_date', $scheduleDates)
                ->get(['schedule_id', 'schedule_date'])->keyBy($tripKey);
            $visibilities = TerminalVisibility::where([
                'departure_city_id' => $request->departure_city_id,
                'destination_city_id' => $request->destination_city_id,
            ])->whereIn('route_id', $routeIds)->get()->unique('route_id')->keyBy('route_id');

            $data = $data->filter(function ($single) use ($droppedSchedules, $visibilities, $tripKey) {
                $visibility = $visibilities->get($single->schedule->route_id);
                return !$droppedSchedules->has($tripKey($single))
                    && !($visibility && $visibility->online_visibilty == 1);
            });
            if ($data->isEmpty()) {
                return new EmptyResource(collect());
            }

            $availableSeats = app(CallCenterSeatAvailability::class)->forPartnerSchedules($data, Auth::user(), $bookingTerminal);
            $terminalTimes = TerminalTimeDifference::where([
                'company_id' => $companyId, 'terminal_id' => $terminalId,
            ])->whereIn('route_id', $routeIds)->get()->unique('route_id')->keyBy('route_id');
            $fareClassIds = [];
            foreach ($data as $single) {
                foreach ($single->bus_class_map->seat_map as $row) {
                    foreach ($row as $seat) {
                        if (isset($seat['class'])) {
                            $fareClassIds[] = $seat['class'];
                        }
                    }
                }
            }
            $fareClasses = FareClass::whereIn('id', array_unique($fareClassIds))->get()->keyBy('id');
            $fares = FareTable::where([
                'from_city_id' => $request->departure_city_id,
                'to_city_id' => $request->destination_city_id,
                'company_id' => $companyId,
            ])->get()->unique('fare_class')->keyBy('fare_class');
            $surcharges = Surcharge::whereIn('id', $data->pluck('schedule.surcharge_id')->filter()->unique())
                ->where('is_active', 1)->get()->keyBy('id');
            $discounts = Discount::whereIn('id', $data->pluck('schedule.discount_id')->filter()->unique())
                ->where('is_active', 1)->whereHas('discount_terminals', function ($q) use ($terminalId) {
                    $q->where('terminal_id', $terminalId);
                })->get()->keyBy('id');
            $terminalDiscounts = TerminalDiscount::where('terminal_id', $terminalId ?? 0)
                ->whereIn('route_id', $routeIds)
                ->where('start_date', '<=', date('Y-m-d', strtotime($request->date)))
                ->where('end_date', '>=', date('Y-m-d', strtotime($request->date)))
                ->get()->unique('route_id')->keyBy('route_id');
            $fareTableTime = FareTable::where([
                'from_city_id' => $request->departure_city_id,
                'to_city_id' => $request->destination_city_id,
            ])->first()->time_difference ?? '00:00';

            $data->each(function ($single) use ($availableSeats, $terminalTimes, $fareClasses, $fares, $surcharges, $discounts, $terminalDiscounts, $fareTableTime) {
                $sub = 0;
                $terminalTime = $terminalTimes->get($single->schedule->route_id);
                if ($terminalTime) {
                    $sub = $terminalTime->time_difference * 60;
                }

                $single->departure_city_time = $single->departure_time;
                $exactDate = date("Y-m-d h:i A", strtotime($single->departure_date . ' ' . $single->departure_time) + $sub);
                $single->departure_date_time = date("Y-m-d H:i:s", strtotime($exactDate));
                $single->departure_date = date("m/d/Y", strtotime($exactDate));
                $single->departure_time = date("h:i A", strtotime($exactDate));


                $seatMap = $single->bus_class_map->seat_map;

                $flattenedSeatMap = array_merge(...$seatMap);
                $reservedSeatsOfType0 = array_filter($flattenedSeatMap, function ($seat) {
                    return isset($seat['reserved']) && $seat['reserved'] === true &&
                        isset($seat['type']) && $seat['type'] === 0;
                });
                $count = array_reduce($reservedSeatsOfType0, function ($carry, $seat) {
                    return $carry + 1;
                }, 0);


                $classes = array_reduce($flattenedSeatMap, function ($carry, $seat) {
                    if (isset($seat['class'])) {
                        $carry[] = $seat['class'];
                    }
                    return $carry;
                }, []);
                $class_id = array_unique($classes);

                unset($single->bus_class_map);

                $single->total_seats = $count;
                $single->available_seats = $availableSeats[$single->id] ?? null;
                $single->schedule->makeHidden(['intermediate_quota', 'quota_exempt_routes', 'time']);


                $original_fare = [];
                $discounted_fare = [];
                $scheduleSurcharge = $surcharges->get($single->schedule->surcharge_id);
                $scheduleDiscount = $discounts->get($single->schedule->discount_id);
                $terminalDiscount = $terminalDiscounts->get($single->schedule->route_id);
                // Calculate fares using the batched rules without additional queries.
                foreach ($class_id as $value) {
                    // orginal fare
                    $name = $fareClasses->get($value)->name;
                    $fare = $fares->get($value)->fare;

                    // total_fare represents the price before discounts, so include
                    // the schedule surcharge just like the preview seat fare.
                    $totalFare = (int)$fare;
                    if ($scheduleSurcharge) {
                        if ($scheduleSurcharge->type == "percentage") {
                            $totalFare += round(((int)$fare * $scheduleSurcharge->percentage) / 100);
                        } else {
                            $totalFare += (int)$scheduleSurcharge->flat;
                        }
                    }
                    $original_fare[] = [
                        "name" => $name,
                        "fare" => $scheduleSurcharge ? customRound($totalFare) : $totalFare,
                    ];

                    // this is for discounted price
                    $editFare = $fare;
                    if ($scheduleDiscount) {
                        if ($scheduleDiscount->type == "percentage") {
                            $number = $scheduleDiscount->percentage / 100;
                            $percentage = (int)$editFare * $number;
                            $editFare = round((int)$editFare - $percentage);
                        } else {
                            $editFare = (int)$editFare - (int)$scheduleDiscount->flat;
                        }
                    }
                    if ($terminalDiscount) {
                        $tdiscount = ((int) $fare / 100) * (float)$terminalDiscount->discount;
                        $editFare = $editFare - $tdiscount;
                    }
                    if ($scheduleSurcharge) {
                        if ($scheduleSurcharge->type == "percentage") {
                            $number = $scheduleSurcharge->percentage / 100;
                            $percentage = (int)$fare * $number;
                            $editFare = round((int)$editFare + $percentage);
                        } else {
                            $editFare = (int)$editFare + $scheduleSurcharge->flat;
                        }
                    }
                    // check if any discount/surcharge apply then it should apply custom round other wise show fix fare
                    if ($fare != $editFare) {
                        $discounted_fare[] = ["name" => $name, "fare" => customRound((int)$editFare)];
                    } else {
                        $discounted_fare[] = ["name" => $name, "fare" => (int)$editFare];
                    }
                }

                $faresOriginal = array_column($original_fare, 'fare');
                array_multisort($faresOriginal, SORT_ASC, $original_fare);

                $faresDiscounted = array_column($discounted_fare, 'fare');
                array_multisort($faresDiscounted, SORT_ASC, $discounted_fare);

                $single->total_fare = $original_fare;
                $single->final_fare = $discounted_fare;

                $timeDiff = explode(':', $fareTableTime);
                $totalTime = (($timeDiff[0] * 3600) + ($timeDiff[1] * 60));

                $single->arrival_date_time = date("Y-m-d H:i:s", strtotime($single->departure_date . ' ' . $single->departure_time) + $totalTime);
                $single->departure_date_time = date("Y-m-d H:i:s", strtotime($single->departure_date . ' ' . $single->departure_time));
            });

            $data = $data->where("departure_date_time", '>', date("Y-m-d H:i:s", strtotime(date("Y-m-d H:i:s")) + 5400))->sortBy("departure_date_time");
            $arrayData = json_decode($data, true);
            $data = collect(array_values($arrayData));

            // data found | not found
            if ($data->count() > 0) {
                return new SuccessResource($data);
            } else {
                return new EmptyResource($data);
            }
        } catch (\Exception $e) {
            return new BreakResource($e->getMessage());
        }
    }

    public function previewSchedule(Request $request)
    {
        try {

            // to make array of terminal's available seats
            $available_seats = Terminal::where('id', Auth::user()->terminal_id)->value('available_seats');
            if (!is_null($available_seats)) {
                if (strpos($available_seats, '-') !== false) {
                    $rangeSeats = explode("|", str_replace(',', '|', $available_seats));
                    $output = [];
                    foreach ($rangeSeats as $range) {
                        $parts = explode("-", $range);
                        $start = intval($parts[0]);
                        $end = intval($parts[1]);
                        for ($i = $start; $i <= $end; $i++) {
                            $output[] = (int)str_pad($i, 2, "0", STR_PAD_LEFT);
                        }
                    }
                    $seats = array_unique($output);
                } else {
                    $arrays = explode(",", $available_seats);
                    $seats = [];
                    foreach ($arrays as $item) {
                        $seats[] = (int)$item;
                    }
                }
            }

            $validator = Validator::make($request->all(), [
                'departure_city_id' => 'required',
                'destination_city_id' => 'required',
                'date' => 'required',
                'schedule_id' => 'required',
                'departure_time' => 'required',
            ]);

            // if validation fails
            if ($validator->fails()) {
                return new ValidationResource($validator->errors());
            }

            $companyId = Auth::user()->company_id;
            $terminalId = Auth::user()->terminal_id;

            $scheduleDetail = app(UpcomingScheduleService::class)->query($request->date, (int) $companyId)
                ->with("bus_class:id,front_icons,seat_map")->where([
                'company_id' => $companyId,
                'schedule_id' => $request->schedule_id,
                'departure_date' => date('Y-m-d', strtotime($request->date)),
                'departure_id' => $request->departure_city_id,
                'destination_id' => $request->destination_city_id,
                'departure_time' =>  date("H:i:s", strtotime($request->departure_time)),
            ])->first();
            if (!$scheduleDetail || DropSchedule::where('schedule_id', $request->schedule_id)
                ->where('schedule_date', $scheduleDetail->schedule_date)->exists()) {
                return new EmptyResource(collect());
            }
            // if ($terminalId == 14){


            //   $scheduleDetail = ScheduleDetail::with("bus_class:id,front_icons,seat_map")->where([
            //     'company_id' => $companyId,
            //     'schedule_id' => $request->schedule_id,
            //     'departure_date' => date('Y-m-d', strtotime($request->date)),
            //     'departure_id' => $request->departure_city_id,
            //     'destination_id' => $request->destination_city_id,
            //     'departure_time' =>  date("H:i:s", strtotime($request->departure_time)),
            // ])->first();
            // return [
            //     'testtttt' => $scheduleDetail,
            //     're' => $request->all(),
            // ];
            // }
            $schedule = Schedule::where('id', $request->schedule_id)
                ->where('company_id', $companyId)
                ->where('hide', 0)
                ->select('id', 'route_id', 'bus_class_id', 'time', 'discount_id', 'surcharge_id')
                ->with('route:id,name,online_seat_choices,online_seats', 'route.fares:id,route_id,departure_city_id,destination_city_id')
                ->first();

            // Restrict route preview only when route-specific online terminal mappings exist.
            if (!$schedule) {
                return new EmptyResource(collect());
            }
            $currentTerminalId = $terminalId;
            $terminalAllowedForRoute = true;
            $hasOnlineTerminalMappings = RouteOnlineTerminal::where([
                'route_id' => $schedule->route_id,
                'company_id' => $companyId,
            ])->exists();
            if ($hasOnlineTerminalMappings) {
                $terminalAllowedForRoute = RouteOnlineTerminal::where([
                    'route_id' => $schedule->route_id,
                    'terminal_id' => $currentTerminalId,
                    'company_id' => $companyId,
                ])->exists();
            }

            // Getting Already Booked Tickets
            $tickets = Ticket::with('departure_city:id,name', 'destination_city:id,name')
                ->where('company_id', $companyId)->where('schedule_id', $request->schedule_id)
                ->where('schedule_date', $scheduleDetail->schedule_date)
                ->get(['id', 'seat_no', 'gender', 'is_partial', 'type', 'departure_city_id', 'destination_city_id', 'online_terminal', 'booked_time', 'deleted_at']);
            $ticketSeatNumbers = $tickets->pluck('seat_no')->toArray();
            $normalizedTicketSeatNumbers = array_map([SeatNumber::class, 'normalize'], $ticketSeatNumbers);
            $scheduleDiscount = Discount::where('id', $schedule->discount_id)
                ->where('is_active', 1)
                ->whereHas("discount_terminals", function ($q) use ($terminalId) {
                    $q->where("terminal_id", $terminalId);
                })
                ->first();
            $scheduleSurcharge = Surcharge::where('id', $schedule->surcharge_id)->where('is_active', 1)->first();
            $fareForAllClasses = FareTable::where('from_city_id', $request->departure_city_id)->where('to_city_id', $request->destination_city_id)
                ->where('company_id', $companyId)
                ->get()->unique('fare_class')->keyBy('fare_class');
            // getting cities sequence for checking which city will be after other one
            $lastFare = $schedule->route->fares->last();
            $allFaresOfRoute = $schedule->route->fares->unique('departure_city_id')->pluck('departure_city_id')->toArray();
            array_push($allFaresOfRoute, $lastFare->destination_city_id);
            $fareClasses = FareClass::where('company_id', $companyId)->get()->keyBy('id');
            if (count($fareClasses) != count($fareForAllClasses)) {
                return response()->json([
                    "errors" => [
                        "Fare Error" => ["Please Fill the Fare Table Completely First ( For All Fare Classes ) !!!"]
                    ]
                ], 422);
            }
            //        //Apply terminal discount
            $terminalDiscount = TerminalDiscount::where(["terminal_id" => $terminalId ?? 0, "route_id" => $schedule->route_id])->where('start_date', '<=', date('Y-m-d', strtotime($request->date)))
                ->where('end_date', '>=', date('Y-m-d', strtotime($request->date)))->first();
            $seatChoices =  $schedule->route->online_seat_choices ? explode(",", $schedule->route->online_seat_choices) : null;
            // Looping Through the seat of the bus
            $seatMap = $scheduleDetail->bus_class->seat_map;
            $quota = $schedule->route->online_seats - $tickets->where("online_terminal", 1)->count();
            $checkLimitedSeat = LimitedSeat::where([
                'company_id' => $companyId,
                'route_id' => $schedule->route_id,
                'departure_city_id' => $request->departure_city_id,
                'destination_city_id' => $request->destination_city_id,
                'limited_seat' =>  1,
            ])->first() ? true : false;
            $count = 0;
            $seatPrices = [];
            foreach ($seatMap as $i => &$iValue) {
                foreach ($iValue as $j => &$column) {
                    // Seat restrictions are applied in the existing map order.
                    if ($column['reserved']) {
                        $count++;
                        // allow seat manage terminal wise
                        if (isset($seats) && !in_array(preg_replace("/[^0-9]/", "", $column['seatNo']), $seats)) {
                            $column['terminal_allow'] = false;
                        } else {
                            $column['terminal_allow'] = true;
                        }

                        // allow seat manage route wise
                        if ($seatChoices) {
                            if (in_array(preg_replace("/[^0-9]/", "", $column['seatNo']), $seatChoices) &&  $column['terminal_allow'] == true) {
                                $column['terminal_allow'] = true;
                            } else {
                                $column['terminal_allow'] = false;
                            }
                        }

                        // check midway quota route base seats
                        if ($checkLimitedSeat && ($quota < 1)) {
                            $column['terminal_allow'] = false;
                        }

                        // If route online terminal mappings exist, unmapped terminals can preview seats but cannot book them.
                        if (!$terminalAllowedForRoute) {
                            $column['terminal_allow'] = false;
                        }

                        if ($column['terminal_allow'] == true) {
                            $quota--;
                        }
                    }
                    $result = isset($column['seatNo'])
                        ? array_search(SeatNumber::normalize($column['seatNo']), $normalizedTicketSeatNumbers, true)
                        : false;
                    if ($result !== false) {   /*&& $leavingIn30Min != true*/
                        $seatMap[$i][$j]['id'] = $tickets[$result]['id'];
                        $seatMap[$i][$j]['gender'] = $tickets[$result]['gender'];
                        $seatMap[$i][$j]['partial'] = $tickets[$result]['is_partial'];
                        $seatMap[$i][$j]['type'] = $tickets[$result]['type'];
                        // $seatMap[$i][$j]['remarks'] = $tickets[$result]['remarks'] == null ? 'N/A' : $tickets[$result]['remarks'];
                        // $seatMap[$i][$j]['customer_cnic'] = $tickets[$result]['customer']['cnic'];
                        // $seatMap[$i][$j]['customer_name'] = $tickets[$result]['customer']['name'];
                        // $seatMap[$i][$j]['customer_phone'] = $tickets[$result]['customer']['contact'];
                        // $seatMap[$i][$j]['booked_by'] = $tickets[$result]['addedBy']['name'];
                        $seatMap[$i][$j]['departure_city_name'] = $tickets[$result]['departure_city']['name'];
                        $seatMap[$i][$j]['destination_city_name'] = $tickets[$result]['destination_city']['name'];
                        $seatMap[$i][$j]['class_name'] = $fareClasses->get($column['class'])->name;
                        $seatMap[$i][$j]['fare'] = 0;
                        if ($tickets[$result]['is_partial'] == 1) {
                            $resultPartials = isset($column['seatNo'])
                                ? array_keys($normalizedTicketSeatNumbers, SeatNumber::normalize($column['seatNo']), true)
                                : [];
                            foreach ($resultPartials as $singlePartial) {
                                $seatMap[$i][$j]['id'] = $tickets[$singlePartial]['id'];
                                $seatMap[$i][$j]['gender'] = $tickets[$singlePartial]['gender'];
                                $seatMap[$i][$j]['partial'] = $tickets[$singlePartial]['is_partial'];
                                $seatMap[$i][$j]['type'] = $tickets[$singlePartial]['type'];
                                // $seatMap[$i][$j]['remarks'] = $tickets[$singlePartial]['remarks'] == null ? 'N/A' : $tickets[$singlePartial]['remarks'];
                                // $seatMap[$i][$j]['customer_cnic'] = $tickets[$singlePartial]['customer']['cnic'];
                                // $seatMap[$i][$j]['customer_name'] = $tickets[$singlePartial]['customer']['name'];
                                // $seatMap[$i][$j]['customer_phone'] = $tickets[$singlePartial]['customer']['contact'];
                                // $seatMap[$i][$j]['booked_by'] = $tickets[$singlePartial]['addedBy']['name'];
                                $seatMap[$i][$j]['departure_city_name'] = $tickets[$singlePartial]['departure_city']['name'];
                                $seatMap[$i][$j]['destination_city_name'] = $tickets[$singlePartial]['destination_city']['name'];
                                $seatMap[$i][$j]['class_name'] = $fareClasses->get($column['class'])->name;
                                $seatMap[$i][$j]['fare'] = 0;

                                $before = (array_search($request->departure_city_id, $allFaresOfRoute, false) < array_search($tickets[$singlePartial]['departure_city_id'], $allFaresOfRoute, false) &&
                                    array_search($request->departure_city_id, $allFaresOfRoute, false) < array_search($tickets[$singlePartial]['destination_city_id'], $allFaresOfRoute, false) &&
                                    array_search($request->destination_city_id, $allFaresOfRoute, false) <= array_search($tickets[$singlePartial]['departure_city_id'], $allFaresOfRoute, false) &&
                                    array_search($request->destination_city_id, $allFaresOfRoute, false) < array_search($tickets[$singlePartial]['destination_city_id'], $allFaresOfRoute, false));

                                // Condition for validation that departure city and destination city in the request should be "After" the partial seat's targeted cities
                                $after = (array_search($request->departure_city_id, $allFaresOfRoute, false) > array_search($tickets[$singlePartial]['departure_city_id'], $allFaresOfRoute, false) &&
                                    array_search($request->departure_city_id, $allFaresOfRoute, false) >= array_search($tickets[$singlePartial]['destination_city_id'], $allFaresOfRoute, false) &&
                                    array_search($request->destination_city_id, $allFaresOfRoute, false) > array_search($tickets[$singlePartial]['departure_city_id'], $allFaresOfRoute, false) &&
                                    array_search($request->destination_city_id, $allFaresOfRoute, false) > array_search($tickets[$singlePartial]['destination_city_id'], $allFaresOfRoute, false)
                                );

                                if ($before || $after) {
                                    // removing partial tag for that seats which fulfill the conditions
                                    unset($seatMap[$i][$j]['partial'], $seatMap[$i][$j]['type'], $seatMap[$i][$j]['gender']);
                                } else {
                                    break;
                                }
                                $seatMap[$i][$j]['departure_city'] = $tickets[$singlePartial]['departure_city']->name;
                                $seatMap[$i][$j]['destination_city'] = $tickets[$singlePartial]['destination_city']->name;
                            }
                        }
                    }
                    if (isset($column['class'])) {
                        $class = $fareClasses->get($column['class']);
                        $seatMap[$i][$j]['color'] = $class ? $class->color : '';
                        $seatMap[$i][$j]['class_name'] = $class->name;
                        if ($class && $class->is_active == 0) {
                            return response()->json([
                                "errors" => [
                                    "Fare Error" => ["This Bus Class Includes a Class Which isn't Active Please Active That Class First !!!"]
                                ]
                            ], 422);
                        }
                        if ($class) {
                            if (!isset($seatPrices[$class->id])) {
                                $fare = (int)$fareForAllClasses->get($class->id)->fare;
                                $surchargeAmount = 0;
                                if ($scheduleSurcharge) {
                                    $surchargeAmount = $scheduleSurcharge->type == "percentage"
                                        ? round(($fare * $scheduleSurcharge->percentage) / 100)
                                        : (int)$scheduleSurcharge->flat;
                                }
                                $price = $fare;
                                if ($scheduleDiscount) {
                                    if ($scheduleDiscount->type == "percentage") {
                                        $price = round($fare - ($fare * ($scheduleDiscount->percentage / 100)));
                                    } else {
                                        $price = $fare - (int)$scheduleDiscount->flat;
                                    }
                                }
                                if ($terminalDiscount) {
                                    $price -= ($fare / 100) * (float)$terminalDiscount->discount;
                                }
                                if ($scheduleSurcharge) {
                                    $price += $surchargeAmount;
                                }
                                $seatPrices[$class->id] = [
                                    'fare' => $fare != $price ? customRound($price) : $price,
                                    'original_fare' => $scheduleSurcharge ? customRound($fare + $surchargeAmount) : $fare,
                                ];
                            }
                            $seatMap[$i][$j]['fare'] = $seatPrices[$class->id]['fare'];
                            $seatMap[$i][$j]['original_fare'] = $seatPrices[$class->id]['original_fare'];
                        }
                    }
                }
            }
            $discountedMap = app(\App\Services\ScheduleQuotaDiscountService::class)->preview($scheduleDetail, $tickets, $seatMap, Auth::user());
            $quotaPreview = app(\App\Services\ScheduleQuotaService::class)->partnerPreview($scheduleDetail, $tickets, $discountedMap);
            $schedule->bus_class->seat_map = $quotaPreview['seat_map'];
            $schedule->bus_class->quota = $quotaPreview['quota'];
            $data = $schedule->bus_class;
            $data->total_seats = $count;
            $data->terminal_times = terminalTimes($scheduleDetail, $schedule->route_id);



            // data found | not found
            if ($data) {
                return new SuccessResource($data);
            } else {
                return new EmptyResource($data);
            }
        } catch (\Exception $e) {
            return new BreakResource($e->getMessage());
        }
    }

    public function updateSeatTerminalData(Request $request)
    {
        if (Auth::user()->id != 36) {
            return response()->json(["Error" => "You have not authorized for this url"], 403);
        }

        // Route a website reservation to the payment provider before its gateway handoff.
        $validator = Validator::make($request->all(), [
            'invoice_id' => 'required|integer',
            'secure_flag' => 'required|in:1,2',
        ]);

        // if validation fails
        if ($validator->fails()) {
            return new ValidationResource($validator->errors());
        }
        return DB::transaction(function () use ($request) {
            $companyId = Auth::user()->company_id;
            $invoice = Invoice::where('company_id', $companyId)->where('added_by', Auth::id())
                ->whereKey($request->invoice_id)->lockForUpdate()->first();
            if (!$invoice) {
                return response()->json(['Error' => 'Website reservation not found.'], 404);
            }
            $tickets = Ticket::where('company_id', $companyId)->where('invoice_id', $invoice->id)
                ->lockForUpdate()->get();
            if ($tickets->isEmpty() || $tickets->contains(function ($ticket) {
                return !in_array($ticket->type, ['advance booking', 'reserved', 'pending booking'], true);
            })) {
                return response()->json(['Error' => 'Only pending reservations can change payment terminal.'], 409);
            }
            $provider = User::with('terminal')->where('company_id', $companyId)
                ->find((int) $request->secure_flag === 1 ? 88 : 36);
            if (!$provider || !$provider->terminal || (int) $provider->terminal->company_id !== (int) $companyId) {
                return response()->json(['Error' => 'Payment terminal unavailable.'], 503);
            }
            Ticket::whereIn('id', $tickets->modelKeys())->update([
                'added_by' => $provider->id,
                'updated_by' => $provider->id,
                'terminal_id' => $provider->terminal_id,
                'terminal_name' => $provider->terminal->name,
                'online_terminal' => $provider->terminal->is_online_terminal,
            ]);
            // Preserve the creating website account for ownership checks and resume.
            $invoice->update(['terminal_id' => $provider->terminal_id]);
            return response()->json(['Success' => 'Terminal data updated']);
        });
    }
    public function bookSeat(Request $request)
    {
        $transactionLevel = DB::transactionLevel();
        $scheduleId = $request->schedule_id;
        $lockName = "stayLock:" . $scheduleId;  // Dynamic lock based on schedule ID
        try {
            $lock = Cache::lock($lockName, 7)->block(10);  // 7-second timeout

            try {

                $companyId = Auth::user()->company_id;
                $terminalId = Auth::user()->terminal_id;
                $terminalId = $request->terminal_id ? $request->terminal_id : $terminalId;
                $pendingSeatTypes = ['advance booking', 'reserved', 'pending booking'];
              
                // for reserved to confirm
                if (isset($request->flag) && $request->flag == 1) {
                    $validator = Validator::make($request->all(), [
                        'invoice_id' => 'required|integer',
                    ]);
                    if ($validator->fails()) {
                        return new ValidationResource($validator->errors());
                    }
                    // checking only reserved seats will go through this process
                    $checkAlreadyBooked = Ticket::where("invoice_id", $request->invoice_id)
                        ->where('company_id', $companyId)
                        ->whereIn("type", $pendingSeatTypes)
                        ->get();

                    if ($checkAlreadyBooked->count() > 0) {
                        // this is for fare validation how much amount received from payment gateway
                        $checkTotal = Ticket::where("invoice_id", $request->invoice_id)
                            ->where('company_id', $companyId)
                            ->whereIn("type", $pendingSeatTypes)
                            ->selectRaw('(SUM(seat_fare) - SUM(discount)) as amount')
                            ->first()->amount;
                        if (isset($request->total_amount) && $request->total_amount != $checkTotal) {
                            $error = ["Please Enter Valid Amount"];
                            return new ConflictResource($error);
                        }
                        if ($request->boolean('only_transaction_id')) {
                            Ticket::where("invoice_id", $request->invoice_id)
                                ->where('company_id', $companyId)
                                ->update([
                                    'transaction_id' => $request->transaction_id,
                                ]);
                            return 'Transaction id updated';
                        }
                        DB::beginTransaction();
                        app(\App\Services\ScheduleQuotaService::class)->assertConfirmation($checkAlreadyBooked);
                        Ticket::where("invoice_id", $request->invoice_id)
                            ->where('company_id', $companyId)
                            ->whereIn('type', $pendingSeatTypes)
                            ->update([
                                'type'           => 'booked',
                                'updated_by'     => Auth::user()->id,
                                'transaction_id' => $request->transaction_id,
                                'booked_time'    => date("Y-m-d H:i:s"),
                            ]);
                        DB::commit();

                        Log::info('Ticket booking updated successfully', [
                            'invoice_id'     => $request->invoice_id,
                            'transaction_id' => $request->transaction_id,
                            'payload'        => json_encode($request->all(), JSON_PRETTY_PRINT),
                        ]);
                        try {
                            ticketConfirmedMessage($request->invoice_id);
                        } catch (\Throwable $e) {
                            Log::error('Ticket confirmation message failed after booking confirmation', [
                                'invoice_id' => $request->invoice_id,
                                'transaction_id' => $request->transaction_id,
                                'message' => $e->getMessage(),
                                'file' => $e->getFile(),
                                'line' => $e->getLine(),

                            ]);
                        }
                        //////////////////////////////////////////////
                        ActivityLog::create([
                            "activity_by" => Auth::user()->id,
                            "message" => Auth::user()->name . " | update ticket (advance to confirm) | time : " . $checkAlreadyBooked[0]->schedule_date . " " . $checkAlreadyBooked[0]->schedule_time . " | invoice id :" . $request->invoice_id . " / " . json_encode($request->all()),
                            "requested_host" => $request->ip(),
                            "company_id" => Auth::user()->company_id
                        ]);
                        return new CreatedResource(["invoice_id" => $request->invoice_id]);
                    } else {
                        $error = ["your seat combinations are not reserved for confirm booking"];
                        return new ConflictResource($error);
                    }
                }

                $validator = Validator::make($request->all(), [
                    'departure_city_id' => 'required',
                    'destination_city_id' => 'required',
                    'date' => 'required',
                    'gender' => 'required',
                    'book_type' => 'required',
                    'selected_seats' => 'required',
                    'selected_seats_class' => 'required',
                    'selected_seats_fare' => 'required',
                    'customer_name' => 'required',
                    'customer_cnic' => 'required',
                    'contact' => 'required',
                    'schedule_id' => 'required',
                    'departure_time' => 'required',
                ]);


                // if validation fails
                if ($validator->fails()) {
                    return new ValidationResource($validator->errors());
                }

                if ($request->book_type != "booked" && $request->book_type != "advance booking") {
                    $error = ["Please Enter Type booked/advance booking"];
                    return new ConflictResource($error);
                }

                // Fare validation runs below, under the same trip lock as quota-discount eligibility.

                // to make array of terminal's available seats
                $available_seats = Terminal::where('id', Auth::user()->terminal_id)->value('available_seats');
                if (!is_null($available_seats)) {
                    if (strpos($available_seats, '-') !== false) {
                        $rangeSeats = explode("|", str_replace(',', '|', $available_seats));
                        $output = [];
                        foreach ($rangeSeats as $range) {
                            $parts = explode("-", $range);
                            $start = intval($parts[0]);
                            $end = intval($parts[1]);
                            for ($i = $start; $i <= $end; $i++) {
                                $output[] = (int)str_pad($i, 2, "0", STR_PAD_LEFT);
                            }
                        }
                        $seats = array_unique($output);
                    } else {
                        $arrays = explode(",", $available_seats);
                        $seats = [];
                        foreach ($arrays as $item) {
                            $seats[] = (int)$item;
                        }
                    }
                }
                // Data
                DB::beginTransaction();

                // this is for get actual schedule date
                $detail = ScheduleDetail::where("departure_id", $request->departure_city_id)
                    ->where("destination_id", $request->destination_city_id)
                    ->where('schedule_id', $request->schedule_id)
                    ->where('departure_date', date('Y-m-d', strtotime($request->date)))
                    ->where('company_id', $companyId)
                    ->where('departure_time', date("H:i:s", strtotime($request->departure_time)))
                    ->first();

                $busClass = BusClass::where('company_id', $companyId)->find($detail->bus_class_id);
                $canonicalSeats = $busClass
                    ? SeatNumber::canonicalizeMany((array) $request->selected_seats, (array) $busClass->seat_map)
                    : null;

                if ($canonicalSeats === null) {
                    DB::rollBack();
                    return new ConflictResource(["One or more selected seats do not exist in this bus class"]);
                }

                $request->merge(['selected_seats' => $canonicalSeats]);

                if ($request->book_type === 'booked') {
                    app(\App\Services\ScheduleQuotaService::class)->assertAvailable($detail, $canonicalSeats);
                }

                $quotaDiscountQuotes = app(\App\Services\ScheduleQuotaDiscountService::class)->bookingQuotes($detail, $request, 'api');
                if (!$quotaDiscountQuotes && ($fareValidation = seatFareIsWrong($request))) {
                    return new ConflictResource([$fareValidation['message'], 'Expected fare: ' . $fareValidation['expected_fare']]);
                }

                $schedule_time_exact = ScheduleDetail::where(["schedule_id" => $detail->schedule_id, "schedule_date" => $detail->schedule_date])->first();
                $existingTicket = Ticket::where(['company_id' => $companyId, 'schedule_date' => $detail->schedule_date, 'schedule_id' => $request->schedule_id])->latest()->first(['bus_id', 'ticket_closing_id', 'ticket_merge_id']);

                $allTicket = [];
                // if (isset($request->flag) && $request->flag == 1) {
                //     // checking only reserved seats will go through this process
                //     $checkAlreadyBooked = Ticket::whereIn("id",$request->alreadyBookedId)->where(['company_id' => $companyId, 'schedule_date' => $detail->schedule_date, 'schedule_id' => $request->schedule_id,"type" => "advance booking"])->get();
                //     if($checkAlreadyBooked->count() != count($request->alreadyBookedId))
                //     {
                //         $error = ["Some of your seat combinations are not reserved for confirm booking"];
                //         return new ConflictResource($error);
                //     }
                //     $allTicket = updateAdvancedSeatApi($request, $companyId);
                // } else {

                // checking booking available with these seat selection
                // check seat duplication
                $schedule = Schedule::where('id', $request->schedule_id)->where('company_id', $companyId)->select('id', 'fare_class_id', 'route_id', 'bus_class_id')->with('route:id,name,online_seat_choices', 'route.fares:id,route_id,departure_city_id,destination_city_id')->first();
                $lastFare = $schedule->route->fares->last();
                $allFaresOfRoute = $schedule->route->fares->unique('departure_city_id')->pluck('departure_city_id')->toArray();
                array_push($allFaresOfRoute, $lastFare->destination_city_id);
                $scheduleDepIndex = array_search($request->departure_city_id, $allFaresOfRoute);
                $scheduleDesIndex = array_search($request->destination_city_id, $allFaresOfRoute);
                $normalizedSelectedSeats = array_map([SeatNumber::class, 'normalize'], $request->selected_seats);
                $checkAlreadyBooked = Ticket::whereIn(DB::raw('UPPER(TRIM(seat_no))'), $normalizedSelectedSeats)->where(['company_id' => $companyId, 'schedule_date' => $detail->schedule_date, 'schedule_id' => $request->schedule_id])->get();
                foreach ($checkAlreadyBooked as $tkt) {
                    $ticketDepIndex = array_search($tkt->departure_city_id, $allFaresOfRoute);
                    $ticketDesIndex = array_search($tkt->destination_city_id, $allFaresOfRoute);
                    if (($ticketDepIndex >= $scheduleDepIndex && $ticketDepIndex < $scheduleDesIndex)
                        || ($ticketDesIndex > $scheduleDepIndex && $ticketDesIndex <= $scheduleDesIndex)
                    ) {
                        return response()->json(["errors" => ["Error" => ["One seat of your combination already booked"]]], 422);
                    }
                    if (($scheduleDepIndex >= $ticketDepIndex && $scheduleDepIndex < $ticketDesIndex)
                        || ($scheduleDesIndex > $ticketDepIndex && $scheduleDesIndex <= $ticketDesIndex)
                    ) {
                        return response()->json(["errors" => ["Error" => ["One seat of your combination already booked"]]], 422);
                    }
                }
                $seatChoices =  $schedule->route->online_seat_choices ? explode(",", $schedule->route->online_seat_choices) : null;
                // check allow seat
                foreach ($request->selected_seats as $seatNo) {
                    // allow seat manage
                    if (isset($seats) && !in_array(preg_replace("/[^0-9]/", "", $seatNo), $seats)) {
                        $error = ["One seat of your combination is not allow to book"];
                        return new ConflictResource($error);
                    }
                    // allow seat manage route wise
                    if ($seatChoices) {
                        if (!in_array(preg_replace("/[^0-9]/", "", $seatNo), $seatChoices)) {
                            $error = ["One seat of your combination is not allow to book"];
                            return new ConflictResource($error);
                        }
                    }
                }


                $departure_city_id = $schedule->route->fares->first()->departure_city_id;
                $destination_city_id = $schedule->route->fares->last()->destination_city_id;
                $isPartial = 0;
                if ($request->departure_city_id != $departure_city_id || $request->destination_city_id != $destination_city_id) {
                    $isPartial = 1;
                }
                if ($request->customer_cnic && $request->book_type == 'booked') {
                    $customer = Customer::where('cnic', plainContactAndCnic($request->customer_cnic))->where('company_id', $companyId)->first();
                } else if ($request->book_type == 'advance booking') {
                    $customer = Customer::where('contact', plainContactAndCnic($request->contact))->where('company_id', $companyId)->first();
                } else {
                    $customer = false;
                }
                // Fare Fetching About the Schedule
                if ($customer) {
                    $customer->name = $request->customer_name;
                    $customer->cnic = is_null($request->customer_cnic) ? 0 : plainContactAndCnic($request->customer_cnic);
                    $customer->contact = plainContactAndCnic($request->contact);
                    $customer->save();
                } else {
                    $customer = Customer::create([
                        'company_id' => $companyId,
                        'added_by' => Auth::user()->id,
                        'name' => $request->customer_name,
                        'cnic' => is_null($request->customer_cnic) ? 0 : plainContactAndCnic($request->customer_cnic),
                        'contact' => plainContactAndCnic($request->contact),
                    ]);
                }

                // Getting Already Booked Tickets
                if (date('Y-m-d', strtotime($request->date)) == date('Y-m-d')) {
                    $bookingNo = Ticket::where('date', date('Y-m-d', strtotime($request->date)))->latest()->first()->booking_no ?? 0;
                    ++$bookingNo;
                } else {
                    $bookingNo = Ticket::where('date', date('Y-m-d', strtotime($request->date)))->latest()->first()->booking_no ?? 0;
                    ++$bookingNo;
                }
                $invoice = Invoice::create([
                    "schedule_id" => $schedule->id,
                    "route_id" => $schedule->route_id,
                    "terminal_id" => $terminalId,
                    "schedule_date" => $detail->schedule_date,
                    "schedule_time" => $detail->departure_time,
                    "company_id" => Auth::user()->company_id,
                    "added_by" => Auth::user()->id,
                ]);
                $allTicket = [];
                foreach ($request->selected_seats as $i => $seat) {
                    $checkDiscount =  checkDiscountAmount($detail, $terminalId, $request->selected_seats_class[$i]);
                    $surcharge = checkSurchargeAmount($detail, $request->selected_seats_class[$i]);

                    $ticket = Ticket::create([
                        'company_id' => $companyId,
                        'departure_city_id' => $request->departure_city_id,
                        'destination_city_id' => $request->destination_city_id,
                        'seat_no' => $seat,
                        'bus_class_id' => $detail->bus_class_id,
                        'seat_fare' => $request->selected_seats_fare[$i] + ($quotaDiscountQuotes[$i]['quota_discount'] ?? 0),
                        'is_partial' => $isPartial,
                        'booking_no' => $bookingNo,
                        'invoice_id' => $invoice->id,
                        'schedule_date' => $detail->schedule_date,
                        'schedule_time' => $detail->departure_time,
                        'schedule_time_exact' => $schedule_time_exact->departure_time,
                        'date' =>  date('Y-m-d', strtotime($request->date)),
                        'customer_id' => $customer->id,
                        'schedule_id' => $schedule->id,
                        'route_id' => $schedule->route_id,
                        'ticket_closing_id' => $existingTicket ? $existingTicket->ticket_closing_id : null,
                        'ticket_merge_id' => $existingTicket ? $existingTicket->ticket_merge_id : null,
                        'bus_id' => $existingTicket ? $existingTicket->bus_id : null,
                        'schedule_details_id' => $detail->id,
                        'terminal_id' => $terminalId,
                        'terminal_name' => Terminal::find($terminalId)->name,
                        'online_terminal' => Terminal::find($terminalId)->is_online_terminal,
                        'remarks' => $request->remarks,
                        'gender' => $request->gender[$i],
                        'type' => $request->book_type,
                        'discount_type' => null,
                        'booked_time' => date("Y-m-d H:i:s"),
                        'added_by' => Auth::user()->id,
                        'updated_by' => Auth::user()->id,
                        'discount' => $quotaDiscountQuotes[$i]['quota_discount'] ?? 0,
                        'schedule_discount'   => $checkDiscount->schedule_discount,
                        'terminal_discount'   => $checkDiscount->terminal_discount,
                        'surcharge' => $surcharge,
                        'points_usage' => 0,
                        'transaction_id' => $request->pp_TxnRefNo ?? null,
                    ]);
                    if (!empty($quotaDiscountQuotes[$i]['quota_discount'])) {
                        $ticket->update(['quota_discount' => $quotaDiscountQuotes[$i]['quota_discount']]);
                    }
                    if ($isPartial == 1) {

                        TicketIsPartial::create([
                            'company_id' => $companyId,
                            'departure_city_id' => $ticket->departure_city_id,
                            'destination_city_id' => $ticket->destination_city_id,
                            'ticket_id' => $ticket->id,
                            'seat_no' => $ticket->seat_no,
                            'seat_fare' => $ticket->seat_fare,
                            'booking_no' => $ticket->booking_no,
                            'date' => date('Y-m-d', strtotime($ticket->date)),
                            'customer_id' => $ticket->customer_id,
                            'schedule_id' => $ticket->schedule_id,
                            'gender' => $request->gender[$i],
                            'type' => $ticket->type,
                            'added_by' => Auth::user()->id,
                        ]);
                    }

                    if ($request->book_type == 'advance booking') {
                        TicketAdvancedBooked::create([
                            'company_id' => $companyId,
                            'departure_city_id' => $ticket->departure_city_id,
                            'destination_city_id' => $ticket->destination_city_id,
                            'ticket_id' => $ticket->id,
                            'seat_no' => $ticket->seat_no,
                            'seat_fare' => $ticket->seat_fare,
                            'booking_no' => $ticket->booking_no,
                            'date' => date('Y-m-d', strtotime($ticket->date)),
                            'customer_id' => $ticket->customer_id,
                            'schedule_id' => $ticket->schedule_id,
                            'gender' => $request->gender[$i],
                            'type' => $ticket->type,
                            'added_by' => Auth::user()->id,

                        ]);
                    }
                    $allTicket[] = $ticket->id;
                }
                // }
                ActivityLog::create([
                    "activity_by" => Auth::user()->id,
                    "message" => Auth::user()->name . " | stored ticket ($request->book_type) | time : $detail->schedule_date $detail->departure_time | seat no :" . json_encode($request->selected_seats),
                    "requested_host" => $request->ip(),
                    "company_id" => Auth::user()->company_id
                ]);
                DB::commit();

                return new CreatedResource(["invoice_id" => $invoice->id]);
            } finally {
                while (DB::transactionLevel() > $transactionLevel) { DB::rollBack(); }
                // Always release the lock, regardless of success or failure in the inner try block
                optional($lock)->release();
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => 'Please refresh the seat map.', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            Log::error('Break error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
                'trace'   => $e->getTraceAsString(),
            ]);

            return new BreakResource([
                'message' => $e->getMessage(),
                'line'    => $e->getLine(),
            ]);
        }
    }
}
