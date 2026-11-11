<?php

use App\Helpers\BusColorHelper;
use App\Models\Booking\TicketELT;
use App\Models\City;
use App\Models\Customer;
use App\Models\FareClass;
use App\Models\FareTable;
use App\Models\Hrm\Employee\Employee;
use App\Http\Resources\ConflictResource;
use Illuminate\Support\Facades\Http;
use App\Models\Surcharge\Surcharge;
use App\Models\Route\Route;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\Account\AccountHead;
use App\Models\Route\RouteFare;
use App\Models\Discount\Discount;
use App\Models\Schedule\Schedule;
use App\Models\Route\SubRoute;
use App\Models\Terminal;
use App\Models\Booking\TicketIsPartial;
use App\Models\Company;
use App\Models\Terminal\TerminalTimeDifference;
use App\Models\Schedule\ScheduleDetail;
use App\Models\TerminalDiscount;
use App\Models\Schedule\TicketClosing;
use App\Http\Resources\CreatedResource;
use App\Models\Schedule\TicketClosingMember;
use App\Models\Schedule\TicketClosingMerge;
use App\Models\admin\Role;
use App\Models\Setting\Tickets\TicketsTemplate;
use App\Models\Ticket;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Rawilk\Printing\Facades\Printing;
use Rawilk\Printing\Receipts\ReceiptPrinter;

if (!function_exists('confirmJazzcashPendingPayment')) {
    function confirmJazzcashPendingPayment($txnRefNo)
    {
        $data = [
            "pp_MerchantID" => jazzcash()->merchant,
            "pp_Password" => jazzcash()->password,
            "pp_TxnRefNo" => $txnRefNo,
        ];
        // Sort data keys by ASCII
        ksort($data);
        // Concatenate
        $concatenatedString = jazzcash()->salt;
        foreach ($data as $key => $value) {
            $concatenatedString .= "&$value";
        }
        // return $concatenatedString;
        $secureHash = hash_hmac('sha256', $concatenatedString, jazzcash()->salt);
        $data["pp_SecureHash"] = $secureHash;

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])->post(jazzcash()->statusUrl, $data);

            $response = json_decode(json_encode($response->json()));

            if (
                ($response->pp_ResponseCode ?? null) === "000"
                && (
                    ($response->pp_PaymentResponseCode ?? null) === "121"
                    || ($response->pp_Status ?? null) === "Completed"
                )
            ) {
                return (object)[
                    "status" => true,
                    "response" => $response
                ];
            } else {
                return (object)[
                    "status" => false,
                    "response" => $response
                ];
            }
        } catch (\Exception $e) {
            return (object)[
                "status" => false,
                "response" => $e->getMessage()
            ];
        }
    }
}
if (!function_exists('jazzcash')) {
    function jazzcash()
    {
        // live url
        return (object) [
            // "returnUrl" => '',
            "redirectionUrl" => 'https://onlinepayments.jazzcash.com.pk/payment-orchestrator/CustomerPortal/transactionmanagement/merchantform',
            // with cnic
            "walletUrl" => 'https://onlinepayments.jazzcash.com.pk/payment-orchestrator/api/v2/rest/payments/m-wallet',

            "statusUrl" => 'https://onlinepayments.jazzcash.com.pk/payment-orchestrator/api/v2/rest/payments/status/inquiry',
            "salt" => '8335zz8zuu',
            "merchant" => '00151726',
            "password" => 'vs8z12syy0',
        ];


        // sandobx url malik.rehman7272
        // return (object) [
        //     "returnUrl" => '',
        //     "redirectionUrl" => 'https://onlinepayments.jazzcash.com.pk/payment-orchestrator/CustomerPortal/transactionmanagement/merchantform',
        //     "walletUrl" => 'https://onlinepayments.jazzcash.com.pk/payment-orchestrator/api/v2/rest/payments/m-wallet',
        //     "statusUrl" => 'https://onlinepayments.jazzcash.com.pk/payment-orchestrator/api/v2/rest/payments/status/inquiry',
        //     "salt" => 'ces2y7499t',
        //     "merchant" => 'MC990110',
        //     "password" => 'rld04xm066',
        // ];
    }
}
if (!function_exists('checkForSubmenu')) {
    function checkForSubmenu($moduleName)
    {
        $role = Role::find(Auth::user()->role_id);

        if (!$role || empty($role->permissions)) {
            return false;
        }

        foreach ($role->permissions as $permission) {

            // 🔴 Parent check
            if (isset($permission['allow']) && !$permission['allow']) {
                continue; // Skip this parent
            }

            if (!empty($permission['childs'])) {

                foreach ($permission['childs'] as $child) {

                    // 🔴 Child level match
                    if ($child['name'] == $moduleName) {

                        if (!$child['allow']) {
                            return false;
                        }

                        return true;
                    }

                    // 🔴 Button level check
                    if (!empty($child['buttons'])) {

                        foreach ($child['buttons'] as $button) {

                            if ($button['name'] == $moduleName) {

                                // Parent false
                                if (!$permission['allow']) {
                                    return false;
                                }

                                // Child false
                                if (!$child['allow']) {
                                    return false;
                                }

                                // Button allow
                                return $button['allow'];
                            }
                        }
                    }
                }
            }
        }

        return false;
    }
}
// if (!function_exists('checkForSubmenu')) {
//     function checkForSubmenu($moduleName)
//     {
//         $permissions = Role::find(Auth::user()->role_id)->permissions;
//         $valid = false;

//         // Loop through each permission item
//         foreach ($permissions as $permission) {
//             // Check if 'childs' key exists and is an array
//             if (isset($permission['childs']) && is_array($permission['childs'])) {
//                 // Loop through each submenu item
//                 foreach ($permission['childs'] as $subMenuItem) {
//                     // Check if 'name' matches the moduleName
//                     if ($subMenuItem['name'] == $moduleName) {
//                         // Set valid to the 'allow' value of the matching submenu item
//                         $valid = $subMenuItem['allow'];
//                         // Exit the loop since we found the match
//                         break 2; // Exit both foreach loops
//                     }
//                 }
//             }
//         }

//         return $valid;
//     }
// }
if (!function_exists('countSeatFromMap')) {
    function countSeatFromMap($seatMap)
    {

        $flattenedSeatMap = array_merge(...$seatMap);
        $reservedSeatsOfType0 = array_filter($flattenedSeatMap, function ($seat) {
            return isset($seat['reserved']) && $seat['reserved'] === true &&
                isset($seat['type']) && $seat['type'] === 0;
        });
        $count = array_reduce($reservedSeatsOfType0, function ($carry, $seat) {
            return $carry + 1;
        }, 0);

        return $count;
    }
}
if (!function_exists('checkPermissionButtons')) {
    function checkPermissionButtons($name)
    {
        if ($name === 'assign-bus') {
            return (bool) Auth::user()->allow_assign_bus;
        }

        $permissions = Role::find(Auth::user()->role_id)->permissions;
        foreach ($permissions as $menu) {
            foreach ($menu['childs'] as $submenu) {
                if (isset($submenu['buttons'])) {
                    foreach ($submenu['buttons'] as $button) {
                        if ($button['name'] == $name && $button['allow']) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }
}
if (!function_exists('storeFare')) {
    function storeFare($request, $company_id)
    {
        $fare1Side = FareTable::create([
            'fare' => $request->fare,
            'from_city_id' => $request->from,
            'to_city_id' => $request->to,
            'fare_class' => $request->fare_class,
            'company_id' => $company_id,
            'time_difference' => $request->time_difference,
            'distance_in_km' => $request->distance_in_km,
            'added_by' => Auth::user()->id,
        ]);
        /*Creating Route Fares those fare added after creating the route of one side*/
        $routeFares1Side = RouteFare::where('departure_city_id', $request->from_city_id)
            ->where('destination_city_id', $request->to_city_id)
            ->get();
        foreach ($routeFares1Side as $i => $routeFare) {
            $routeFare->fare_id = $fare1Side->id;
            RouteFare::create($routeFare->toArray());
        }

        $fare2Side = FareTable::create([
            'fare' => $request->fare,
            'from_city_id' => $request->to,
            'to_city_id' => $request->from,
            'fare_class' => $request->fare_class,
            'company_id' => $company_id,
            'time_difference' => $request->time_difference,
            'distance_in_km' => $request->distance_in_km,
            'added_by' => Auth::user()->id,
        ]);

        $routeFares2Side = RouteFare::where('departure_city_id', $fare2Side->from_city_id)
            ->where('destination_city_id', $fare2Side->to_city_id)
            ->get();
        foreach ($routeFares2Side as $i => $routeFare) {
            RouteFare::create([
                ...$routeFare,
                'fare_id' => $fare2Side->id
            ]);
        }
    }
}

if (!function_exists('plainContactAndCnic')) {
    function plainContactAndCnic(string $input_string)
    {
        if (preg_match('/[\'^£$%&*()}{@#~?><,|=_+¬-]/', $input_string)) {
            return str_replace('-', '', $input_string);
        }
        return $input_string;
    }
}

if (!function_exists('formatContact')) {
    function formatContact(string $phone_no)
    {
        return preg_replace(
            "/.*(\d{4})[^\d]{0,7}(\d{7})/",
            '$1-$2',
            $phone_no
        );
    }
}

if (!function_exists('formatCNIC')) {
    function formatCNIC(string $phone_no)
    {
        return preg_replace(
            "/.*(\d{5})[^\d]{0,7}(\d{7})[^\d]{0,7}(\d{1})/",
            '$1-$2-$3',
            $phone_no
        );
    }
}

if (!function_exists('formatUAN')) {
    function formatUAN(string $phone_no)
    {
        return preg_replace(
            "/.*(\d{2})[^\d]{0,7}(\d{3})[^\d]{0,7}(\d{3})[^\d]{0,7}(\d{3})/",
            '$1-$2-$3-$4',
            $phone_no
        );
    }
}

if (!function_exists('priceDiff')) {
    function priceDiff(int $old, int $new)
    {
        if ($new == $old) {
            return [
                'diff' => $new - $old,
                'type' => 'same',
            ];
        }
        if ($new > $old) {
            return [
                'diff' => $new - $old,
                'type' => 'receivable by customer',
            ];
        }
        if ($new < $old) {
            return [
                'diff' => $new - $old,
                'type' => 'refund to customer',
            ];
        }
    }
}

if (!function_exists('checkDiscountAmount')) {
    function checkDiscountAmount($detail, $terminalId, $fare_class)
    {

        $scheduleDiscount = Discount::where('id', $detail->schedule->discount_id)
            ->where('is_active', 1)
            ->whereHas("discount_terminals", function ($q) use ($terminalId) {
                $q->where("terminal_id", $terminalId ?? Auth::user()->terminal_id);
            })
            ->first();

        $terminalDiscount = TerminalDiscount::where(["terminal_id" => $terminalId ?? 0, "route_id" => $detail->schedule->route_id])
            ->where('start_date', '<=', $detail->departure_date)
            ->where('end_date', '>=', $detail->departure_date)->first();

        $fare = FareTable::where('from_city_id', $detail->departure_id)
            ->where('to_city_id', $detail->destination_id)
            ->where('fare_class', $fare_class)
            ->where('company_id', Auth::user()->company_id)
            ->first()->fare;

        $discounted_fare = $fare;
        $sdiscount = 0;
        if ($scheduleDiscount) {
            if ($scheduleDiscount->type == "percentage") {
                $number = $scheduleDiscount->percentage / 100;
                $percentage = (int)$fare * $number;
                $discounted_fare = round((int)$fare - $percentage);
                $sdiscount = $percentage;
            } else {
                $discounted_fare = (int)$fare - (int)$scheduleDiscount->flat;
                $sdiscount = (int)$scheduleDiscount->flat;
            }
        }
        $tdiscount = 0;
        if ($terminalDiscount) {
            $tdiscount = ((int)$fare / 100) * (float)$terminalDiscount->discount;
            $discounted_fare = $discounted_fare - $tdiscount;
        }
        // check if any discount/surcharge apply then it should apply custom round other wise show fix fare
        if ($fare == $discounted_fare) {
            return (object)[
                "schedule_discount" => 0,
                "terminal_discount" => 0,
            ];
        }

        $appliedFare = customRound($discounted_fare);

        $roundAmount = $discounted_fare - $appliedFare;

        if ($sdiscount > 0 && $tdiscount > 0) {
            return (object)[
                "schedule_discount" => round($sdiscount + ($roundAmount / 2)),
                "terminal_discount" => intVal($tdiscount + ($roundAmount / 2)),
            ];
        } elseif ($sdiscount > 0) {
            return (object)[
                "schedule_discount" => $sdiscount + $roundAmount,
                "terminal_discount" => 0,
            ];
        } elseif ($tdiscount > 0) {
            return (object)[
                "schedule_discount" => 0,
                "terminal_discount" => $tdiscount + $roundAmount,
            ];
        }


        // $result = $discount % 100;
        // if($result == 0)
        // {
        //     return $discount;
        // }
        // else
        // {
        //     return $discount - $result;
        // }


    }
}

if (!function_exists('checkSurchargeAmount')) {
    function checkSurchargeAmount($detail, $fareClass)
    {
        $schedule = $detail->schedule ?? Schedule::find($detail->schedule_id);
        if (!$schedule || !$schedule->surcharge_id) {
            return null;
        }

        $surcharge = Surcharge::where('id', $schedule->surcharge_id)
            ->where('is_active', 1)
            ->first();
        if (!$surcharge) {
            return null;
        }

        $fare = FareTable::where('from_city_id', $detail->departure_id)
            ->where('to_city_id', $detail->destination_id)
            ->where('fare_class', $fareClass)
            ->where('company_id', Auth::user()->company_id)
            ->value('fare');
        if ($fare === null) {
            return null;
        }

        $amount = $surcharge->type === 'percentage'
            ? round(((float) $fare * (float) $surcharge->percentage) / 100)
            : (float) $surcharge->flat;

        return max(0, $amount);
    }
}

if (!function_exists('seatFareIsWrong')) {
    function seatFareIsWrong($request)
    {
        foreach ($request->selected_seats_fare as $i => $value) {
            $fareForAllClasses = FareTable::where('from_city_id', $request->departure_city_id)->where('to_city_id', $request->destination_city_id)
                ->where('company_id', Auth::user()->company_id)
                ->get()->unique('fare_class');
            $schedule = Schedule::where('id', $request->schedule_id)
                ->where('company_id', Auth::user()->company_id)
                ->first();
            $scheduleDiscount = Discount::where('id', $schedule->discount_id)
                ->where('is_active', 1)
                ->whereHas("discount_terminals", function ($q) {
                    $q->where("terminal_id", Auth::user()->terminal_id);
                })
                ->first();
            $terminalDiscount = TerminalDiscount::where(["terminal_id" => Auth::user()->terminal_id, "route_id" => $schedule->route_id])->where('start_date', '<=', date('Y-m-d', strtotime($request->date)))
                ->where('end_date', '>=', date('Y-m-d', strtotime($request->date)))->first();
            $scheduleSurcharge = Surcharge::where('id', $schedule->surcharge_id)->where('is_active', 1)->first();

            $data = $fareForAllClasses->where('fare_class', $request->selected_seats_class[$i])->first();
            $fare = (int)$data->fare;
            $startFare = (int)$data->fare;
            if ($scheduleDiscount) {
                if ($scheduleDiscount->type == "percentage") {
                    $number = $scheduleDiscount->percentage / 100;
                    $percentage = (int)$data->fare * $number;
                    $fare = round((int)$data->fare - $percentage);
                } else {
                    $fare = (int)$data->fare - (int)$scheduleDiscount->flat;
                }
            }
            if ($terminalDiscount) {
                $tdiscount = ((int)$data->fare / 100) * (float)$terminalDiscount->discount;
                $fare = $fare - $tdiscount;
            }
            if ($scheduleSurcharge) {
                if ($scheduleSurcharge->type == "percentage") {
                    $number = $scheduleSurcharge->percentage / 100;
                    $percentage = (int)$data->fare * $number;
                    $fare = round($fare + $percentage);
                } else {
                    $fare += (int)$scheduleSurcharge->flat;
                }
            }
            if ($fare != $startFare) {
                $fare = customRound($fare ?? 0);
            }

          if ($fare != $request->selected_seats_fare[$i]) {

    Log::info('Seat Fare/Class Validation Failed', [
        'seat' => $request->selected_seats[$i] ?? null,
        'request_class' => $request->selected_seats_class[$i],
        'request_fare' => $request->selected_seats_fare[$i],
        'expected_class' => $data->fare_class ?? null,
        'expected_fare' => $fare,
    ]);

    return [
        'status' => true,
        'message' => 'Invalid selected_seats_class or fare',
        'expected_class' => $data->fare_class ?? null,
        'expected_fare' => $fare,
        'request_class' => $request->selected_seats_class[$i],
        'request_fare' => $request->selected_seats_fare[$i],
    ];
}
        }
    }
}

if (!function_exists('updateFare')) {
    function updateFare($request, $company_id)
    {
        FareTable::where('id', $request->id)->update([
            'fare' => $request->fare,
            'from_city_id' => $request->from,
            'to_city_id' => $request->to,
            'fare_class' => $request->fare_class,
            'company_id' => $company_id,
            'time_difference' => $request->time_difference,
            'distance_in_km' => $request->distance_in_km,
            'updated_by' => Auth::user()->id,
        ]);
        FareTable::where('from_city_id', $request->to)->where('to_city_id', $request->from)->where(
            'fare_class',
            $request->fare_class
        )->update([
            'fare' => $request->fare,
            'from_city_id' => $request->to,
            'to_city_id' => $request->from,
            'fare_class' => $request->fare_class,
            'company_id' => $company_id,
            'time_difference' => $request->time_difference,
            'distance_in_km' => $request->distance_in_km,
            'updated_by' => Auth::user()->id,
        ]);
        // this is for automatic store time diffrence against all fare classes
        FareTable::where('from_city_id', $request->from)->where('to_city_id', $request->to)
            ->where('company_id', $company_id)->update([
                'time_difference' => $request->time_difference,
                'distance_in_km' => $request->distance_in_km,
            ]);
        FareTable::where('from_city_id', $request->to)->where('to_city_id', $request->from)
            ->where('company_id', $company_id)->update([
                'time_difference' => $request->time_difference,
                'distance_in_km' => $request->distance_in_km,
            ]);
    }
}

if (!function_exists('bookingUsesDiscount')) {
    function bookingUsesDiscount($request)
    {
        return $request->boolean('discount_usage')
            || $request->boolean('usageDiscount')
            || $request->boolean('discount_otp_valid');
    }
}

if (!function_exists('bookingUsesPoints')) {
    function bookingUsesPoints($request)
    {
        return $request->boolean('points_usage')
            || $request->boolean('usagePoints');
    }
}

if (!function_exists('ticketDiscountType')) {
    function ticketDiscountType($request)
    {
        if (bookingUsesDiscount($request)) {
            return 'discount';
        }

        if (bookingUsesPoints($request)) {
            return 'card';
        }

        return null;
    }
}

//Updated Already advanced Booked Seat
if (!function_exists('updateAdvancedSeat')) {
    function updateAdvancedSeat($request, $invoice, $finalAmountDiscount, $discountAssign = null, $discountCard = null, $discountFromCard = 0)
    {
        // $customerData =  Customer::where('company_id', Auth::user()->company_id)->where('cnic', plainContactAndCnic($request->customerCNIC))->orWhere("contact",plainContactAndCnic($request->contact))->first();
        $customerData =  Customer::where('company_id', Auth::user()->company_id)->where('cnic', plainContactAndCnic($request->customerCNIC))->first();
        // $customerAll = [];
        if ($customerData) {
            $customerData->update([
                'name' => $request->customerName,
                'cnic' => is_null($request->customerCNIC) ? 0 : plainContactAndCnic($request->customerCNIC),
                'contact' => plainContactAndCnic($request->contact),
            ]);
        } else {
            $customerData = Customer::create([
                'company_id' => Auth::user()->company_id,
                'added_by' => Auth::user()->id,
                'name' => $request->customerName,
                'cnic' => is_null($request->customerCNIC) ? 0 : plainContactAndCnic($request->customerCNIC),
                'contact' => plainContactAndCnic($request->contact),
            ]);
        }

        $detail = ScheduleDetail::where("departure_id", $request->departureCity)
            ->where("destination_id", $request->destinationCity)
            ->where('schedule_id', $request->schedule)
            ->where('departure_date', date('Y-m-d', strtotime($request->date)))
            ->where('company_id', Auth::user()->company_id)
            ->where('departure_time', date("H:i:s", strtotime($request->departure_time)))
            ->first();

        foreach ($request->alreadyBookedId as $key => $single) {
            $customer_id = Ticket::where('company_id', Auth::user()->company_id)->where('id', $single)->first();
            $checkDiscount =  checkDiscountAmount($detail, $request->terminalId, $request->advanceSeatClass[$key]);
            $customer_id->update([
                'type' => 'booked',
                'schedule_time' => $request->departure_time,
                'invoice_id' => $invoice->id,
                'seat_fare' => $request->reservedFare[$key] + (float) ($customer_id->quota_discount ?? 0),
                'discount' => (float) ($customer_id->quota_discount ?? 0) + ($request->discount ? round($request->discount / count($request->alreadyBookedId)) : ($finalAmountDiscount ? ($finalAmountDiscount / count($request->alreadyBookedId)) : 0)),
                'schedule_discount'   => $checkDiscount->schedule_discount,
                'terminal_discount'   => $checkDiscount->terminal_discount,
                'remarks' => $request->remarks,
                'customer_id' => $customerData->id,
                'updated_by' => Auth::user()->id,
                'booked_time' => date("Y-m-d H:i:s"),
                'discount_type'       => ticketDiscountType($request),
                'discount_card_assign_id' => $discountAssign ? $discountAssign->id : null,
                'discount_card_type_id' => $discountCard ? $discountCard->id : null,
                'discount_card_category_name' => $discountCard ? $discountCard->name : null,
                'discount_card_amount' => $discountAssign && !$request->discount ? round($discountFromCard / count($request->alreadyBookedId), 2) : 0,
                'points_usage' => bookingUsesPoints($request) ? (($request->pointsUseInput ?? 0) / count($request->alreadyBookedId)) : 0,
            ]);

            // online terminal request will be differrent so it is in if condition
            if ($request->destinationCity) {
                // checking partial
                $schedule = Schedule::where('id', $customer_id->schedule_id)->where('company_id', Auth::user()->company_id)->select('id', 'fare_class_id', 'route_id', 'bus_class_id')->with('route:id,name', 'route.fares:id,route_id,departure_city_id,destination_city_id')->first();
                $departure_city_id = $schedule->route->fares->first()->departure_city_id;
                $destination_city_id = $schedule->route->fares->last()->destination_city_id;
                $isPartial = 0;
                if ($request->departureCity != $departure_city_id || $request->destinationCity != $destination_city_id) {
                    $isPartial = 1;
                }

                $customer_id->update([
                    'terminal_id' => $request->terminalId,
                    'departure_city_id' => $request->departureCity,
                    'terminal_name' => "",
                    'online_terminal' => 0,
                    'is_partial' => $isPartial,
                    'destination_city_id' => $request->destinationCity,
                ]);


                if ($isPartial == 1) {
                    TicketIsPartial::create([
                        'company_id' => Auth::user()->company_id,
                        'departure_city_id' => $customer_id->departure_city_id,
                        'destination_city_id' => $customer_id->destination_city_id,
                        'ticket_id' => $customer_id->id,
                        'seat_no' => $customer_id->seat_no,
                        'seat_fare' => $customer_id->seat_fare,
                        'booking_no' => $customer_id->booking_no,
                        'date' => $customer_id->date,
                        'customer_id' => $customer_id->customer_id,
                        'schedule_id' => $customer_id->schedule_id,
                        'gender' => $customer_id->gender,
                        'type' => $customer_id->type,
                        'added_by' => Auth::user()->id,
                    ]);
                } else {
                    TicketIsPartial::where([
                        'ticket_id' => $customer_id->id,
                    ])->delete();
                }
            }
            // $customerAll[] = Ticket::where('company_id', Auth::user()->company_id)->where('id',
            //     $single)->first(['customer_id'])->customer_id;
        }
        // $updateId = Customer::where('company_id', Auth::user()->company_id)->where('id', array_unique($customerAll)[0])->first();
        // $updateId->update([
        //     'name' => $request->customerName,
        //     'cnic' => is_null($request->customerCNIC) ? 0 : plainContactAndCnic($request->customerCNIC),
        //     'contact' => plainContactAndCnic($request->contact),
        // ]);
        return $request->alreadyBookedId;
    }
}

if (!function_exists('terminalTimes')) {
    function terminalTimes($detail, $route)
    {
        $departure_times = [];
        $terminalTime = TerminalTimeDifference::where(['company_id' => Auth::user()->company_id, 'city_id' => $detail->departure_id, 'route_id' => $route, 'show' => 1])->with("terminal:id,name")->get();
        if ($terminalTime->count() > 0) {
            foreach ($terminalTime as $single) {
                $time = (object)[];
                $sub = 0;
                $sub = $single->time_difference * 60;
                $time->terminal_name = $single->display_name ? $single->display_name : 'time';
                $time->terminal_time = date("h:i A", strtotime($detail->departure_date . " " . $detail->departure_time) + $sub);
                $departure_times[] = $time;
            }
        } else {
            $time = (object)[];
            $time->terminal_name = 'time';
            $time->terminal_time = date("h:i A", strtotime($detail->departure_time));
            $departure_times[] = $time;
        }

        return $departure_times;
    }
}


if (!function_exists('superDataWhatsappMessage')) {
    function superDataWhatsappMessage()
    {
        $auth_key = "@+_VbdTWAYv4c1kkuIO!NQQupcb@yNw%_I^qNWJ1cp+owvKF35";

        $today = now()->subDays(1)->format("Y-m-d");

        // confirm | reserve | over issue | today | lastday tickets
        $ticketData = Ticket::withTrashed()
            ->where("date", $today)
            ->get();

        // today new customer
        $newCustomer = Ticket::where("date", $today)
            ->whereNotIn('customer_id', function ($query) use ($today) {
                $query->select('customer_id')
                    ->from('tickets')
                    ->whereDate('date', '<', $today);
            })
            ->select('customer_id', 'date')
            ->distinct()
            ->get();

        // today customer repeat
        $oldCustomer = Ticket::where("date", $today)
            ->whereIn('customer_id', function ($query) use ($today) {
                $query->select('customer_id')
                    ->from('tickets')
                    ->whereDate('date', '<', $today);
            })
            ->select('customer_id', 'date')
            ->distinct()
            ->get();

        $pending_merges = TicketClosing::where('company_id', Auth::user()->company_id)
            ->where("hide", 0)
            ->get()
            ->groupBy('ticket_merge_id')
            ->filter(function ($group) {
                return $group->count() == 1;
            })
            ->count();

        $today_confirm = $ticketData->where("date", $today)->where("type", "booked")->count();
        $today_reserve = $ticketData->where("date", $today)->where("type", "advance booking")->count();
        $today_cancel = $ticketData->where("date", $today)->where("type", "canceled")->count();
        $today_overissue = $ticketData->where("date", $today)->where("type", "over-issue")->count();
        $today_discount = $ticketData->where("type", "booked")->where("date", $today)->sum(function ($ticket) {
            return $ticket->discount + $ticket->terminal_discount + $ticket->schedule_discount;
        });
        $today_new_customers = $newCustomer->where("date", $today)->count();
        $today_old_customers = $oldCustomer->where("date", $today)->count();
        $today_sale = $ticketData->whereIn('type', ['booked', 'over-issue'])->where("date", $today)->sum(function ($ticket) {
            return $ticket->seat_fare - $ticket->discount;
        });

        $url = "https://whatsapp.sarzone.com/api/send-messages";
        $mobile = "923203948283";
        $mobile2 = "923167347272";
        $mobile3 = "923056198121";
        // $mobile2 = "923333068686";
        $session = "Muhammad-Shahzaib_3-sarzone";
        $messageConfirmed = "*Dear Sir following is the report of Kainat Travels for the date of " . date('d M Y', strtotime($today)) . "*

* Total Confirmed Seats : *$today_confirm*
* Total Reserved Seats : *$today_reserve*
* Total Cancelled Seats : *$today_cancel*
* Total Overissue Seats : *$today_overissue*
* Total Discount Amount : *$today_discount*
* New Customers : *$today_new_customers*
* Repeated Customers : *$today_old_customers*
* Gross Sale : *$today_sale*
* Pending Merges : *$pending_merges*";

        $response = Http::withHeaders([
            'X-Api-Key' => $auth_key,
        ])->post($url, [
            "session" => $session,
            "message_type" =>  'text',
            "receiver_number" => $mobile,
            "message_body" => $messageConfirmed
        ]);
        $response2 = Http::withHeaders([
            'X-Api-Key' => $auth_key,
        ])->post($url, [
            "session" => $session,
            "message_type" =>  'text',
            "receiver_number" => $mobile2,
            "message_body" => $messageConfirmed
        ]);
        $response2 = Http::withHeaders([
            'X-Api-Key' => $auth_key,
        ])->post($url, [
            "session" => $session,
            "message_type" =>  'text',
            "receiver_number" => $mobile3,
            "message_body" => $messageConfirmed
        ]);
    }
}
if (!function_exists('ticketConfirmedMessage')) {
    function ticketConfirmedMessage($invoice_id)
    {
        $ticket = Ticket::withTrashed()->where("invoice_id", $invoice_id)->first();

        if (!$ticket) {
            return ['status' => 'skipped', 'reason' => 'No tickets found'];
        }

        $companyId = $ticket->company_id;
        $terminalId = $ticket->terminal_id;
        $terminal = Terminal::find($terminalId);

        $auth_key = Company::where("id", $companyId)->value('whatsapp_auth_key');
        $message_allow = Terminal::where("id", $terminalId)->value('send_message');

        if (!$terminal) {
            return ['status' => 'skipped', 'reason' => 'Terminal not found'];
        }

        if (!$auth_key || !$message_allow) {
            return ['status' => 'skipped', 'reason' => 'No auth key or messaging disabled'];
        }

        $tickets = Ticket::with('customer', 'schedule', 'seatClass', 'destination_city', 'departure_city')
            ->where('company_id', $companyId)
            ->withTrashed()
            ->where("invoice_id", $invoice_id)
            ->get();

        if ($tickets->isEmpty()) {
            return ['status' => 'skipped', 'reason' => 'No tickets found'];
        }

        $ticket = $tickets[0];
        $type = $ticket->type; // booked / advance booking

        $cancelMessage = SubRoute::where([
            "from_city" => $ticket->departure_city_id,
            "to_city" => $ticket->destination_city_id
        ])->value('cancel_message') ?? '';

        // Terminal timing display
        $html = "";
        $terminalTimes = TerminalTimeDifference::where([
            'company_id' => $ticket->company_id,
            'city_id' => $ticket->departure_city_id,
            'route_id' => $ticket->route_id,
            'show' => 1
        ])->with("terminal:id,name")->get();

        if ($terminalTimes->isNotEmpty()) {
            foreach ($terminalTimes as $tt) {
                $sub = $tt->time_difference * 60;
                $html .= "*" . ($tt->display_name ?: 'Time') . ":* " . date("h:i A", strtotime($ticket->date . " " . $ticket->schedule_time) + $sub) . "\n";
            }
        } else {
            $html .= "*Time:* " . date("h:i A", strtotime($ticket->schedule_time)) . "\n";
        }

        // Random device/session
        $devices = [
            1 => 'Hamza_4-Device1',
            2 => 'Hamza_4-Device2-201-samsung-a20',
            3 => 'Hamza_4-Device3-204-samsung-a20',
            4 => 'Hamza_4-Device4',
        ];
        $session = $devices[rand(1, 4)];
        $mobile = "92" . substr($ticket->customer->contact, -10);

        $format = TicketsTemplate::with("terminal")
            ->join("ticket_template_terminals", "ticket_template_terminals.ticket_template_id", "tickets_templates.id")
            ->whereNull('tickets_templates.deleted_at')
            ->whereNull('ticket_template_terminals.deleted_at')
            ->where(['tickets_templates.company_id' => $companyId, "ticket_template_terminals.terminal_id" => $terminalId])
            ->where('tickets_templates.status', 1)
            ->first();

        $finalData = ['tickets' => $tickets, 'format' => $format, 'terminal' => $terminal];
        $base64Pdf = base64_encode(Pdf::loadView('pdf/singleTicket', ['data' => $finalData])->output());

        // Messages
        $messageConfirmed = "Dear " . $ticket->customer->name . ",
Seat# " . implode(',', $tickets->pluck('seat_no')->toArray()) . ",
" . $ticket->departure_city->name . " to " . $ticket->destination_city->name . "
Date " . $ticket->date . "
has been Confirmed
Departure at:
$html
*This E-Ticket can be used for boarding and there is no need of hard copy/printed ticket.*

For any inquiries/Complains Dial UAN 03111777333

Terms & conditions applied
1:Arrive terminal 30 before departure Bus will not delayed for passenger.
2: Per person allowed luggage is upto 30kg only,Commercial or additional luggage will booked additionally.
3: Wifi upto 350mb,Refreshment/Food & Multimedia services are Complementary & non claimable.
4:For passenger safety Bus will not pick/drop passengers from Roadside or outside Company Terminal
5: Keep your personal belongings Safe Company is not responsible for any loss or damage.";

        $messageReserved = "🌐 Online Ticket (Reservation)

Dear " . $ticket->customer->name . ",

Your seat has been reserved:

Seat No." . implode(',', $tickets->pluck('seat_no')->toArray()) . ",

[" . $ticket->departure_city->name . "  → " . $ticket->destination_city->name . "]
📅 [" . $ticket->date . "] | ⏰ [$html]

⚠️ Important:
Your reservation is valid for 2 hours only. After that, the seat will be considered on chance.

Terms & Conditions:

1. Please arrive at the terminal 30 minutes before departure.
2. Luggage allowance is up to 30kg per person. Extra/commercial luggage will be charged.
3. WiFi (up to 350MB), refreshments & multimedia are complimentary and non-claimable.
4. No roadside pick/drop. Use only company terminals.
5. Keep your belongings safe. Company is not responsible for loss or damage.

" . $cancelMessage . "

Terms & conditions applied.";

        // Decide which messages to send
        $sendTypes = match ((int)$message_allow) {
            1 => ['confirm'],
            2 => ['reserved'],
            3 => ['confirm', 'reserved'],
            default => null,
        };

        // Skip if no messages to send
        if (empty($sendTypes)) {
            return [
                'status' => 'skipped',
                'reason' => 'No messages to send for this terminal/message_allow value'
            ];
        }

        // Filter $sendTypes based on ticket type
        if ($type == 'booked') {
            $sendTypes = array_filter($sendTypes, fn($s) => $s == 'confirm');
        } elseif ($type == 'advance booking') {
            $sendTypes = array_filter($sendTypes, fn($s) => $s == 'reserved');
        }

        $messagesSent = [];
        $session_response = [];

        try {
            foreach ($sendTypes as $sendType) {
                $response = Http::withHeaders(['X-Api-Key' => $auth_key])
                    ->timeout(3)
                    ->post("https://whatsapp.sarzone.com/api/send-messages", [
                        "session" => $session,
                        "receiver_number" => $mobile,
                        "message_body" => $sendType == 'confirm' ? $messageConfirmed : $messageReserved,
                        "message_type" => $sendType == 'confirm' ? 'media' : 'text',
                        "file_type" => $sendType == 'confirm' ? 'base64' : null,
                        "file" => $sendType == 'confirm' ? $base64Pdf : null,
                        "file_name" => $sendType == 'confirm' ? $ticket->customer->name : null
                    ]);

                $messagesSent[] = $sendType;
                $session_response[$sendType] = $response->json();
            }
        } catch (\Exception $e) {
            Log::error("WhatsApp send error: " . $e->getMessage());
            return ['status' => 'error', 'message' => $e->getMessage()];
        }

        return [
            'status' => 'success',
            'messages_sent' => $messagesSent,
            'session_used' => $session,
            'session_response' => $session_response
        ];
    }
}

if (!function_exists('ticketRescheduledMessage')) {
    function ticketRescheduledMessage($old_tickets, $new_tickets)
    {
        $auth_key = Company::where("id", Auth::user()->company_id)->first()->whatsapp_auth_key;
        $message_allow = Terminal::where("id", Auth::user()->terminal_id)->first()->send_message;
        if ($auth_key && $message_allow) {
            $old_seats = implode(",", Ticket::withTrashed()->whereIn("id", $old_tickets)->pluck("seat_no")->toArray());
            $new_seats = implode(",", Ticket::whereIn("id", $new_tickets)->pluck("seat_no")->toArray());
            $old_detail = Ticket::withTrashed()->where("id", $old_tickets[0])->with("departure_city:id,name", "destination_city:id,name", "customer:id,name,contact", "terminal:id,name")->first();
            $new_detail = Ticket::where("id", $new_tickets[0])->with("departure_city:id,name", "destination_city:id,name", "customer:id,name,contact", "terminal:id,name")->first();
            $cancelMessage = SubRoute::where(["from_city" => $old_detail->departure_city_id, "to_city" => $old_detail->destination_city_id])->first()->cancel_message ?? '';
            $type = $new_detail->type;
            // this is for timing from different terminal
            $old_html = "";
            $oldTerminalTime = TerminalTimeDifference::where(['company_id' => $old_detail->company_id, 'city_id' => $old_detail->departure_city_id, 'route_id' => $old_detail->route_id, 'show' => 1])->with("terminal:id,name")->get();
            if ($oldTerminalTime->count() > 0) {
                foreach ($oldTerminalTime as $single) {
                    $sub = 0;
                    $sub = $single->time_difference * 60;
                    $old_html .= "*" . ($single->display_name ? $single->display_name : 'Time') . ":* " . date("h:i A", strtotime($old_detail->date . " " . $old_detail->schedule_time) + $sub) . "\n";
                }
            } else {
                $old_html .= "*Time:* " . date("h:i A", strtotime($old_detail->schedule_time)) . "\n";
            }

            $new_html = "";
            $newTerminalTime = TerminalTimeDifference::where(['company_id' => $new_detail->company_id, 'city_id' => $new_detail->departure_city_id, 'route_id' => $new_detail->route_id, 'show' => 1])->with("terminal:id,name")->get();
            if ($newTerminalTime->count() > 0) {
                foreach ($newTerminalTime as $new) {
                    $sub = 0;
                    $sub = $new->time_difference * 60;
                    $new_html .= "*" . ($new->display_name ? $new->display_name : 'Time') . ":* " . date("h:i A", strtotime($new_detail->date . " " . $new_detail->schedule_time) + $sub) . "\n";
                }
            } else {
                $new_html .= "*Time:* " . date("h:i A", strtotime($new_detail->schedule_time)) . "\n";
            }


            // to choose random device
            // Define an array of names
            $names = [
                1 => 'Hamza_4-Device1',
                2 => 'Hamza_4-Device2-201-samsung-a20',
                3 => 'Hamza_4-Device3-204-samsung-a20',
                4 => 'Hamza_4-Device4',
                5 => 'Hamza_4-Device-5'
            ];
            $randomNumber = rand(1, 4);




            $url = "https://whatsapp.sarzone.com/api/send-messages";
            $mobile = "92" . substr($old_detail->customer->contact, -10);
            $session = $names[$randomNumber];
            $messageConfirmed = "🔄 Ticket Reschedule Notice

Dear " . $old_detail->customer->name . ",

Your ticket has been rescheduled:

Old:
Seat# $old_seats,
[" . $old_detail->departure_city->name . " → " . $old_detail->destination_city->name . "]
📅 [" . $old_detail->date . "] | ⏰ [$old_html]


New:
Seat No. [$new_seats]
[" . $new_detail->departure_city->name . " → " . $new_detail->destination_city->name . "]
📅 [" . $new_detail->date . "] | ⏰ [$new_html]

For any inquiries/Complains Dial UAN 03111777333

Terms & conditions applied
1:Arrive terminal 30 before departure Bus will not delayed for passenger.
2: Per person allowed luggage is upto 30kg only,Commercial or additional luggage will booked additionally.
3: Wifi upto 350mb,Refreshment/Food & Multimedia services are Complementary & non claimable.
4:For passenger safety Bus will not pick/drop passengers from Roadside or outside Company Terminal
5: Keep your personal belongings Safe Company is not responsible for any loss or damage.";

$messageReserved = "Dear " . $old_detail->customer->name . ",
Old:
Seat# $old_seats,
[" . $old_detail->departure_city->name . " → " . $old_detail->destination_city->name . "]
📅 [" . $old_detail->date . "] | ⏰ [$old_html]


New:
Seat No. [$new_seats]
[" . $new_detail->departure_city->name . " → " . $new_detail->destination_city->name . "]
📅 [" . $new_detail->date . "] | ⏰ [$new_html]
" . $cancelMessage . "

Terms & conditions applied.";

// Date " . $old_detail->date . "
// Departure at:
// $old_html
// Is shifted to


// Seat# $new_seats,
// " . $new_detail->departure_city->name . " to " . $new_detail->destination_city->name . "
// Date " . $new_detail->date . "
// Departure at:
// $new_html
try {
    $response = Http::withHeaders([
                    'X-Api-Key' => $auth_key,
                ])
                    ->timeout(1)
                    ->post($url, [
                        "session" => $session,
                        "message_type" =>  'text',
                        "receiver_number" => $mobile,
                        "message_body" => $type == "advance booking" ? $messageReserved : $messageConfirmed
                    ]);
                return $response;
            } catch (\Exception $e) {
            }
        }
    }
}

if (!function_exists('ticketcanceledMessage')) {
    function ticketCanceledMessage($tickets)
    {
        $auth_key = Company::where("id", Auth::user()->company_id)->first()->whatsapp_auth_key;
        $message_allow = Terminal::where("id", Auth::user()->terminal_id)->first()->send_message;
        if ($auth_key && $message_allow) {
            $seats = implode(",", Ticket::withTrashed()->whereIn("id", $tickets)->pluck("seat_no")->toArray());
            $detail = Ticket::withTrashed()->where("id", $tickets[0])->with("cancel_ticket:id,ticket_id,percentage", "departure_city:id,name", "destination_city:id,name", "customer:id,name,contact", "terminal:id,name")->first();
            $cancelMessage = SubRoute::where(["from_city" => $detail->departure_city_id, "to_city" => $detail->destination_city_id])->first()->cancel_message ?? '';
            // this is for timing from different terminal
            $html = "";
            $terminalTime = TerminalTimeDifference::where(['company_id' => $detail->company_id, 'city_id' => $detail->departure_city_id, 'route_id' => $detail->route_id, 'show' => 1])->with("terminal:id,name")->get();
            if ($terminalTime->count() > 0) {
                foreach ($terminalTime as $single) {
                    $sub = 0;
                    $sub = $single->time_difference * 60;
                    $html .= "*" . ($single->display_name ? $single->display_name : 'Time') . ":* " . date("h:i A", strtotime($detail->date . " " . $detail->schedule_time) + $sub) . "\n";
                }
            } else {
                $html .= "*Time:* " . date("h:i A", strtotime($detail->schedule_time));
            }


            // to choose random device
            // Define an array of names
            $names = [
                1 => 'Hamza_4-Device1',
                2 => 'Hamza_4-Device2-201-samsung-a20',
                3 => 'Hamza_4-Device3-204-samsung-a20',
                4 => 'Hamza_4-Device4',
                5 => 'Hamza_4-Device-5'
            ];
            $randomNumber = rand(1, 4);


            $url = "https://whatsapp.sarzone.com/api/send-messages";
            $mobile = "92" . substr($detail->customer->contact, -10);
            $session = $names[$randomNumber];



            $canceledMessage = "
🧾 Ticket Cancellation Notice

Dear " . $detail->customer->name . ",

Your ticket for Seat No. [$seats] from [" . $detail->departure_city->name . "] to [" . $detail->destination_city->name . "] has been successfully cancelled.

📅 Cancellation Date: [" . $detail->date . "]
💰 Deduction Charges: [" . $detail->cancel_ticket->percentage . " %]

Kindly visit the same booking counter or the relevant online platform from where the ticket was purchased to process your claim/refund.


For any inquiries or complaints, please contact:
📞 0310-8886220
Or
📞 UAN: 0311-1777333


Terms & Conditions apply.";


// Seat# $seats,
// *" . $detail->departure_city->name . "* to *" . $detail->destination_city->name . "*
// $html

// Date " . $detail->date . " Is cancelled
// at " . $detail->cancel_ticket->percentage . "% deduction charges

// Please visit  counter from where ticket purchased or relevant online platform for claim

            $response = Http::withHeaders([
                'X-Api-Key' => $auth_key,
            ])->post($url, [
                "session" => $session,
                "message_type" =>  'text',
                "receiver_number" => $mobile,
                "message_body" => $canceledMessage
            ]);
            return $response;
        }
    }
}

if (!function_exists('sendMessageToAllBus')) {
    function sendMessageToAllBus($request)
    {
        $scheduleDetail = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->scheduleId,
            'departure_date' => date('Y-m-d', strtotime($request->date)),
            'departure_id' => $request->departureCity,
            'destination_id' => $request->destinationCity,
            'departure_time' =>  date("H:i:s", strtotime($request->departure_time)),
        ])->first();

        $customerIds =  Ticket::where(["schedule_id" => $scheduleDetail->schedule_id, "schedule_date" => $scheduleDetail->schedule_date])
            ->distinct("invoice_no")->pluck("customer_id")->toArray();

        $customers = Customer::whereIn("id", $customerIds)->get();

        $auth_key = Company::where("id", Auth::user()->company_id)->first()->whatsapp_auth_key;

        foreach ($customers as $key => $customer) {
            // to choose random device
            // Define an array of names
            $names = [
                1 => 'Hamza_4-Device1',
                2 => 'Hamza_4-Device2-201-samsung-a20',
                3 => 'Hamza_4-Device3-204-samsung-a20',
                4 => 'Hamza_4-Device4',
                5 => 'Hamza_4-Device-5'
            ];
            $randomNumber = rand(1, 4);




            $url = "https://whatsapp.sarzone.com/api/send-messages";
            $mobile = "92" . substr($customer->contact, -10);
            $session = $names[$randomNumber];
            $messageConfirmed = "*$request->title*

$request->body";


            try {
                $response = Http::withHeaders([
                    'X-Api-Key' => $auth_key,
                ])
                    ->timeout(1)
                    ->post($url, [
                        "session" => $session,
                        "receiver_number" => $mobile,
                        "message_body" => $messageConfirmed,
                        "message_type" => 'text'
                    ]);
                return $response;
            } catch (\Exception $e) {
            }
        }
    }
}
if (!function_exists('sendOtpForTicket')) {
    function sendOtpForTicket($request)
    {
        $middlewareApiKey = 'sz_HGbn6ASieGhi5RuKAkhxgaM80nz9DgAoqHcyaT5PvPpjLwUghe6hqvqbvyBq2m6k';

        $customer = Customer::where("cnic", plainContactAndCnic($request->customerCNIC))->first();

        if (!$customer) {
            return response()->json(["error" => ['Customer not found']], 409);
        }

        $otp = rand(100000, 999999);

        $customer->update([
            "loyalty_otp" => $otp,
            "loyalty_otp_expiration" => Carbon::now()->addMinutes(5),
        ]);

        $rawContact = plainContactAndCnic($request->contact ?? $customer->contact);

        if (substr($rawContact, 0, 2) === '92' && strlen($rawContact) === 12) {
            $mobile = $rawContact;
        } elseif (substr($rawContact, 0, 1) === '0' && strlen($rawContact) === 11) {
            $mobile = '92' . substr($rawContact, 1);
        } elseif (strlen($rawContact) === 10) {
            $mobile = '92' . $rawContact;
        } elseif (strlen($rawContact) > 10) {
            $mobile = '92' . substr($rawContact, -10);
        } else {
            return response()->json([
                "success" => false,
                "message" => "Invalid WhatsApp number format.",
                "errors" => [
                    "to" => ["Unable to normalize customer WhatsApp number."]
                ]
            ], 422);
        }

        $referenceId = 'KAINAT_TRAVELS_OTP_' . $customer->id . '_' . now()->format('YmdHis');

        $payload = [
            "client_code" => "kainat-travels",
            "to" => $mobile,
            "template_name" => "otp",
            "language_code" => "en",
            "variables" => [
                "code" => (string) $otp,
            ],
            "reference_id" => $referenceId,
        ];

        try {
            $response = Http::withToken($middlewareApiKey)
                ->acceptJson()
                ->withHeaders([
                    'Content-Type' => 'application/json',
                ])
                ->timeout(10)
                ->post("https://wa.sarzone.com/api/v1/whatsapp/send-template", $payload);

            if (!$response->successful() || ($response->json('success') === false)) {
                Log::error('SAR ZONE OTP WhatsApp API failed.', [
                    'function' => 'sendOtpForTicket',
                    'customer_id' => $customer->id,
                    'mobile' => $mobile,
                    'payload' => $payload,
                    'status' => $response->status(),
                    'response' => $response->json(),
                    'body' => $response->body(),
                ]);
            }

            return response()->json($response->json(), $response->status());

        } catch (\Exception $e) {
            Log::error('SAR ZONE OTP WhatsApp exception.', [
                'function' => 'sendOtpForTicket',
                'customer_id' => $customer->id,
                'mobile' => $mobile,
                'payload' => $payload,
                'exception' => $e->getMessage(),
            ]);

            return response()->json([
                "success" => false,
                "message" => "Failed to send WhatsApp message.",
                "errors" => [
                    "exception" => [$e->getMessage()]
                ]
            ], 500);
        }
    }
}
if (!function_exists('sendDiscountOtpForTicket')) {
    function sendDiscountOtpForTicket($request)
    {
        $middlewareApiKey = 'sz_HGbn6ASieGhi5RuKAkhxgaM80nz9DgAoqHcyaT5PvPpjLwUghe6hqvqbvyBq2m6k';

        $customer = Customer::where("cnic", plainContactAndCnic($request->customerCNIC))->first();

        if (!$customer) {
            return response()->json(["error" => ['Customer not found']], 409);
        }

        $otp = rand(100000, 999999);

        $customer->update([
            "discount_otp" => $otp,
            "discount_otp_expiration" => Carbon::now()->addMinutes(5),
        ]);

        $rawContact = plainContactAndCnic($request->contact ?? $customer->contact);

        if (substr($rawContact, 0, 2) === '92' && strlen($rawContact) === 12) {
            $mobile = $rawContact;
        } elseif (substr($rawContact, 0, 1) === '0' && strlen($rawContact) === 11) {
            $mobile = '92' . substr($rawContact, 1);
        } elseif (strlen($rawContact) === 10) {
            $mobile = '92' . $rawContact;
        } elseif (strlen($rawContact) > 10) {
            $mobile = '92' . substr($rawContact, -10);
        } else {
            return response()->json([
                "success" => false,
                "message" => "Invalid WhatsApp number format.",
                "errors" => [
                    "to" => ["Unable to normalize customer WhatsApp number."]
                ]
            ], 422);
        }

        $referenceId = 'KAINAT_TRAVELS_DISCOUNT_OTP_' . $customer->id . '_' . now()->format('YmdHis');

        $payload = [
            "client_code" => "kainat-travels",
            "to" => $mobile,
            "template_name" => "otp",
            "language_code" => "en",
            "variables" => [
                "code" => (string) $otp,
            ],
            "reference_id" => $referenceId,
        ];

        try {
            $response = Http::withToken($middlewareApiKey)
                ->acceptJson()
                ->withHeaders([
                    'Content-Type' => 'application/json',
                ])
                ->timeout(15)
                ->post("https://wa.sarzone.com/api/v1/whatsapp/send-template", $payload);

            if (!$response->successful() || ($response->json('success') === false)) {
                Log::error('SAR ZONE discount OTP WhatsApp API failed.', [
                    'function' => 'sendDiscountOtpForTicket',
                    'customer_id' => $customer->id,
                    'mobile' => $mobile,
                    'payload' => $payload,
                    'status' => $response->status(),
                    'response' => $response->json(),
                    'body' => $response->body(),
                ]);
            }

            return response()->json($response->json(), $response->status());

        } catch (\Exception $e) {
            Log::error('SAR ZONE discount OTP WhatsApp exception.', [
                'function' => 'sendDiscountOtpForTicket',
                'customer_id' => $customer->id,
                'mobile' => $mobile,
                'payload' => $payload,
                'exception' => $e->getMessage(),
            ]);

            return response()->json([
                "success" => false,
                "message" => "Failed to send WhatsApp message.",
                "errors" => [
                    "exception" => [$e->getMessage()]
                ]
            ], 500);
        }
    }
}
//Updated Already advanced Booked Seat Api
if (!function_exists('updateAdvancedSeatApi')) {
    function updateAdvancedSeatApi($request, $company_id)
    {
        $customerData =  Customer::where('company_id', $company_id)->where('cnic', plainContactAndCnic($request->customer_cnic))->orWhere("contact", plainContactAndCnic($request->contact))->first();
        // $customerAll = [];
        if ($customerData) {
            $customerData->update([
                'name' => $request->customerName,
                'cnic' => is_null($request->customerCNIC) ? 0 : plainContactAndCnic($request->customerCNIC),
                'contact' => plainContactAndCnic($request->contact),
            ]);
        } else {
            $customerData = Customer::create([
                'company_id' => Auth::user()->company_id,
                'added_by' => Auth::user()->id,
                'name' => $request->customerName,
                'cnic' => is_null($request->customerCNIC) ? 0 : plainContactAndCnic($request->customerCNIC),
                'contact' => plainContactAndCnic($request->contact),
            ]);
        }
        foreach ($request->alreadyBookedId as $key => $single) {
            $customer_id = Ticket::where('company_id', $company_id)->where('id', $single)->first();
            $customer_id->update([
                'type' => 'booked',
                'customer_id' => $customerData->id,
                'updated_by' => Auth::user()->id,
            ]);

            // online terminal request will be differrent so it is in if condition
            if ($request->destinationCity) {
                // checking partial
                $schedule = Schedule::where('id', $customer_id->schedule_id)->where('company_id', Auth::user()->company_id)->select('id', 'fare_class_id', 'route_id', 'bus_class_id')->with('route:id,name', 'route.fares:id,route_id,departure_city_id,destination_city_id')->first();
                $departure_city_id = $schedule->route->fares->first()->departure_city_id;
                $destination_city_id = $schedule->route->fares->last()->destination_city_id;
                $isPartial = 0;
                if ($request->departureCity != $departure_city_id || $request->destinationCity != $destination_city_id) {
                    $isPartial = 1;
                }

                $customer_id->update([
                    'terminal_id' => $request->terminalId,
                    'departure_city_id' => $request->departureCity,
                    'is_partial' => $isPartial,
                    'destination_city_id' => $request->destinationCity,
                ]);


                if ($isPartial == 1) {
                    TicketIsPartial::create([
                        'company_id' => Auth::user()->company_id,
                        'departure_city_id' => $customer_id->departure_city_id,
                        'destination_city_id' => $customer_id->destination_city_id,
                        'ticket_id' => $customer_id->id,
                        'seat_no' => $customer_id->seat_no,
                        'seat_fare' => $customer_id->seat_fare,
                        'booking_no' => $customer_id->booking_no,
                        'date' => $customer_id->date,
                        'customer_id' => $customer_id->customer_id,
                        'schedule_id' => $customer_id->schedule_id,
                        'gender' => $customer_id->gender,
                        'type' => $customer_id->type,
                        'added_by' => Auth::user()->id,
                    ]);
                } else {
                    TicketIsPartial::where([
                        'ticket_id' => $customer_id->id,
                    ])->delete();
                }
            }
            // $customerAll[] = Ticket::where('company_id', $company_id)->where('id',
            //     $single)->first(['customer_id'])->customer_id;
        }
        // $updateId = Customer::where('company_id', $company_id)->where('id', array_unique($customerAll)[0])->first();
        // $updateId->update([
        //     'name' => $request->customerName,
        //     'cnic' => is_null($request->customerCNIC) ? 0 : plainContactAndCnic($request->customerCNIC),
        //     'contact' => plainContactAndCnic($request->contact),
        // ]);
        return $request->alreadyBookedId;
    }
}

//updated Fare Table for first time
if (!function_exists('updateFareTable')) {
    function updateFareTable($company_id)
    {
        // these method create record in fare table with combination of fare class|city from|city to


        $fareClasses = FareClass::where('company_id', $company_id)->get();
        $cities = City::where('company_id', $company_id)->get();
        $cityIds = $cities->pluck('id')->all();

        // Step 1: Get all existing fares in one go
        $existingFares = FareTable::where('company_id', $company_id)->get()->keyBy(function ($item) {
            return $item->fare_class . '_' . $item->from_city_id . '_' . $item->to_city_id;
        });

        // Step 2: Prepare insert data
        $insertData = [];
        $firstFareClassId = $fareClasses->first()->id;
        $firstFareMap = FareTable::where('company_id', $company_id)
            ->where('fare_class', $firstFareClassId)
            ->get()
            ->keyBy(function ($item) {
                return $item->from_city_id . '_' . $item->to_city_id;
            });

        foreach ($fareClasses as $fareClass) {
            foreach ($cityIds as $fromId) {
                foreach ($cityIds as $toId) {
                    if ($fromId == $toId) continue;

                    $key = $fareClass->id . '_' . $fromId . '_' . $toId;

                    // If fare does not exist
                    if (!isset($existingFares[$key])) {
                        $defaultTime = $fareClass->time_difference;
                        $defaultDistance = $fareClass->distance_in_km;

                        // Copy from first fare class if needed
                        if ($fareClass->id != $firstFareClassId) {
                            $firstKey = $fromId . '_' . $toId;
                            if (isset($firstFareMap[$firstKey])) {
                                $defaultTime = $firstFareMap[$firstKey]->time_difference;
                                $defaultDistance = $firstFareMap[$firstKey]->distance_in_km;
                            }
                        }

                        $insertData[] = [
                            "fare" => 0,
                            "fare_class" => $fareClass->id,
                            "from_city_id" => $fromId,
                            "to_city_id" => $toId,
                            "company_id" => $company_id,
                            "time_difference" => $defaultTime,
                            "distance_in_km" => $defaultDistance,
                            "added_by" => Auth::id(),
                            "created_at" => now(),
                            "updated_at" => now(),
                        ];
                    }
                }
            }
        }

        // Step 3: Insert all at once (chunked if large)
        if (!empty($insertData)) {
            foreach (array_chunk($insertData, 1000) as $chunk) {
                FareTable::insert($chunk);
            }
        }
    }
    // function updateFareTable($company_id)
    // {
    //     $fareClasses = FareClass::where('company_id', $company_id)->get();
    //     // Loop through each fare class
    //     foreach ($fareClasses as $fareClass) {
    //         // Get all cities for the company
    //         $cities = City::where('company_id', $company_id)->get();
    //         // Loop through each city as the first city
    //         foreach ($cities as $firstCity) {
    //             // Loop through each city as the second city
    //             foreach ($cities as $secondCity) {
    //                 // Check if the first city and second city are different
    //                 if ($firstCity->id != $secondCity->id) {
    //                     // Check if there is an existing fare for the fare class, first city, and second city
    //                     $oldFare = FareTable::where([
    //                         'company_id' => $company_id,
    //                         "fare_class" => $fareClass->id,
    //                         "from_city_id" => $firstCity->id,
    //                         "to_city_id" => $secondCity->id,
    //                     ])->first();
    //                     // If there is no existing fare, create a new one with a fare of 0
    //                     if (!$oldFare) {
    //                         FareTable::create([
    //                             "fare" => 0,
    //                             "fare_class" => $fareClass->id,
    //                             "from_city_id" => $firstCity->id,
    //                             "to_city_id" => $secondCity->id,
    //                             "company_id" => $company_id,
    //                             "time_difference" => $fareClass->time_difference,
    //                             "distance_in_km" => $fareClass->distance_in_km,
    //                             "added_by" => Auth::user()->id,
    //                         ]);
    //                         // If the fare class is not the first fare class, update the new fare with the fare from the first fare class
    //                         if ($fareClass->id != $fareClasses->first()->id) {
    //                             $firstFare = FareTable::where([
    //                                 'company_id' => $company_id,
    //                                 "fare_class" => $fareClasses->first()->id,
    //                                 "from_city_id" => $firstCity->id,
    //                                 "to_city_id" => $secondCity->id,
    //                             ])->first();
    //                             if ($firstFare) {
    //                                 $newFare = FareTable::where([
    //                                     'company_id' => $company_id,
    //                                     "fare_class" => $fareClass->id,
    //                                     "from_city_id" => $firstCity->id,
    //                                     "to_city_id" => $secondCity->id,
    //                                 ])->first();
    //                                 $newFare->time_difference = $firstFare->time_difference;
    //                                 $newFare->distance_in_km = $firstFare->distance_in_km;
    //                                 $newFare->save();
    //                             }
    //                         }
    //                     }
    //                 }
    //             }
    //         }
    //     }
    // }
}

//Print Ticket function
if (!function_exists('printTicket')) {
    function printTicket($ticketIds, $company_id, $duplicate = 0)
    {
        $format = TicketsTemplate::where(['company_id' => $company_id, 'status' => 1])->first();
        $tickets = Ticket::with('customer', 'schedule', 'departure_city', 'destination_city', 'seatClass')->where('company_id', $company_id)->whereIn('id', $ticketIds)->get();
        foreach ($tickets as $single) {
            $receipt = (string)(new ReceiptPrinter)
                ->centerAlign()
                ->text('Kainat Travels')
                ->feed()
                ->text($format->address)
                ->feed()
                ->text('UAN(24/7) : ' . formatUAN($format->uan))
                ->feed()
                ->text('Phone : ' . formatContact($format->phone))
                ->feed(2)
                ->twoColumnText('Customer Name : ', $single['customer']->name)
                ->feed()
                ->twoColumnText('Seat No : ', $single->seat_no)
                ->feed()
                ->twoColumnText('Bus Class : ', $single['schedule']['bus_class']->name)
                ->feed()
                ->twoColumnText('From : ', $single['departure_city']->name)
                ->feed()
                ->twoColumnText('To : ', $single['destination_city']->name)
                ->feed()
                ->twoColumnText('Departure Date : ', date('d/m/Y', strtotime($single->date)))
                ->feed()
                ->twoColumnText('Departure Time : ', date('H:i A', strtotime($single['schedule']->time)))
                ->feed()
                ->twoColumnText('Booking Date : ', date('d/m/Y H:i A', strtotime($single->created_at)))
                ->feed()
                ->twoColumnText('Fare : ', $single->seat_fare)
                ->feed()
                ->line()
                ->centerAlign()
                ->text('Terms and Condition Applied')
                ->feed()
                ->text($format->terms_condition)
                ->feed(3)
                ->text('© Rights Reserved By Kainat Travels')
                ->cut()
                ->twoColumnText('Seat No : ', $single->seat_no)
                ->feed()
                ->twoColumnText('Bus Class : ', $single['schedule']['bus_class']->name)
                ->feed()
                ->twoColumnText('From : ', $single['departure_city']->name)
                ->feed()
                ->twoColumnText('To : ', $single['destination_city']->name)
                ->feed()
                ->twoColumnText('Departure Date : ', date('d/m/Y', strtotime($single->date)))
                ->feed()
                ->twoColumnText('Customer Name : ', $single['customer']->name)
                ->feed()
                ->twoColumnText('Customer CNIC : ', formatCNIC($single['customer']->cnic))
                ->feed()
                ->twoColumnText('Customer Contact : ', formatContact($single['customer']->contact))
                ->feed()
                ->cut();
            // Now send the string to your receipt printer
            Printing::newPrintTask()
                ->printer(Session('printerId'))
                ->content($receipt)
                ->send();
        }
    }
}

//Elt Ticket Details
if (!function_exists('printEltTicket')) {
    function printEltTicket($eltId, $company_id)
    {
        $format = TicketsTemplate::where(['company_id' => 1, 'status' => 1, 'terminal_id' =>
        Auth::user()->terminal_id])->first();
        $eltTicket = TicketELT::with(
            'departure:id,name',
            'destination:id,name',
            'company',
            'ticket.seatClass',
            'customer',
            'schedule',
            'schedule.bus_class:id,name'
        )->where(['company_id' => $company_id, 'id' =>
        $eltId])->first();

        $receipt = (string)(new ReceiptPrinter)
            ->centerAlign()
            ->text('Kainat Travels')
            ->text($format->address)
            ->text('UAN(24/7) : ' . formatUAN($format->uan))
            ->text('Phone : ' . formatContact($format->phone))
            ->feed(2)
            ->twoColumnText('Customer Name : ', $eltTicket['customer']->name)
            ->feed()
            ->twoColumnText('Seat No : ', $eltTicket->seat_no)
            ->feed()
            ->twoColumnText('Bus Class : ', $eltTicket['schedule']['bus_class']->name)
            ->feed()
            ->twoColumnText('From : ', $eltTicket['departure_city']->name)
            ->feed()
            ->twoColumnText('To : ', $eltTicket['destination_city']->name)
            ->feed()
            ->twoColumnText('Departure Date : ', date('d/m/Y', strtotime($eltTicket->date)))
            ->feed()
            ->twoColumnText('Departure Time : ', date('H:i A', strtotime($eltTicket['schedule']->time)))
            ->feed()
            ->twoColumnText('Booking Date : ', date('d/m/Y H:i A', strtotime($eltTicket->created_at)))
            ->feed()
            ->twoColumnText('Fare : ', $eltTicket->seat_fare)
            ->feed()
            ->line()
            ->centerAlign()
            ->text('Terms and Condition Applied')
            ->feed()
            ->text($format->terms_condition)
            ->feed(3)
            ->text('© Rights Reserved By Kainat Travels')
            ->feed(2)
            ->cut()
            ->twoColumnText('Seat No :', $eltTicket->seat_no)
            ->feed()
            ->twoColumnText('Bus Class :', $eltTicket['schedule']['bus_class']->name)
            ->feed()
            ->twoColumnText('From :', $eltTicket['departure_city']->name)
            ->feed()
            ->twoColumnText('To :', $eltTicket['destination_city']->name)
            ->feed()
            ->twoColumnText('Departure Date :', date('d/m/Y', strtotime($eltTicket->date)))
            ->feed()
            ->twoColumnText('Customer Name :', $eltTicket['customer']->name)
            ->feed()
            ->twoColumnText('Customer CNIC :', formatCNIC($eltTicket['customer']->cnic))
            ->feed()
            ->twoColumnText('Customer Contact :', formatContact($eltTicket['customer']->contact))
            ->feed()
            ->cut();

        // Now send the string to your receipt printer
        Printing::newPrintTask()
            ->printer(Session('printerId'))
            ->content($receipt)
            ->send();
    }
}

//Upload Image API
if (!function_exists('codeImage')) {
    function codeImage($code)
    {
        $codeEncode = urlencode($code);
        $data = file_get_contents("https://api.qrserver.com/v1/create-qr-code/?data=$codeEncode&size=350x350");
        $id = explode("| ", $code)[10];
        $nameToStore = "ticketId" . "-" . (int)explode(":", $id)[1] . "-" . time() . ".png";
        $path = public_path() . '/Customers/Qrs/';
        if (!File::exists($path)) {
            File::makeDirectory($path, 0777, true, true);
        }
        file_put_contents(public_path("Customers/Qrs/$nameToStore"), $data);
        return $nameToStore;
    }
}

//Custom round value function
if (!function_exists('customRound')) {
    function customRound($value)
    {
        $value = round($value);
        // round 50 multiple
        $result = $value % 100;
        if ($result < 25) {
            $round = 0;
        } elseif ($result >= 25 && $result < 75) {
            $round = 50;
        } elseif ($result >= 75) {
            $round = 100;
        }
        $result = $value - $result + $round;

        return $result;


        // multiple of 10
        // $result = $value % 10;
        // if($result == 0)
        // {
        //     return $value;
        // }
        // else
        // {
        //     return $value - $result + 10;
        // }

    }
}

//Upload ELt Image API
if (!function_exists('codeImageElt')) {
    function codeImageElt($code)
    {
        $codeEncode = urlencode($code);
        $data = file_get_contents("https://api.qrserver.com/v1/create-qr-code/?data=$codeEncode&size=250x250");
        $id = explode("| ", $code)[10];
        $nameToStore = "ticketId" . "-" . (int)explode(":", $id)[1] . "-" . time() . ".png";
        $path = public_path() . '/Customers/Elt/';
        if (!File::exists($path)) {
            File::makeDirectory($path, 0777, true, true);
        }
        file_put_contents(public_path("Customers/Elt/$nameToStore"), $data);
        return $nameToStore;
    }
}
//Get Drivers
if (!function_exists('getMembers')) {
    function getMembers($data, $company_id, $type)
    {
        //        dd($data, $company_id, $type);
        if ($data && $company_id && $type) {
            $dataMember = TicketClosingMember::where([
                'company_id' => $company_id,
                'ticket_closing_id' => $data->ticket_closing_id,
                'type' => $type,
            ])->pluck('user_id');
            //            for drivers
            if ($type == 1) {
                return Employee::where('company_id', $company_id)->whereIn('id', $dataMember)->get(['name', 'contact']) ?? [];
            } else {
                return Employee::where('company_id', $company_id)->whereIn('user_id', $dataMember)->get(['name', 'contact']) ??
                    [];
            }
        }
        return [];
    }
}

//Get Buses
if (!function_exists('getBusName')) {
    function getBusName($id)
    {
        return \App\Models\Bus\Bus::where('id', $id)->first()->bus_number;
    }
}


//Get route name
if (!function_exists('routeName')) {
    function routeName($id)
    {
        $routeId = Schedule::where('id', $id)->first(['route_id'])->route_id;
        return Route::where('id', $routeId)->first(['id', 'name'])->name;
    }
}

//Get online Terminals
if (!function_exists('getTerminals')) {
    function getTerminals()
    {
        return \App\Models\Terminal::where('is_online_terminal', 1)->where('company_id', Auth::user()->company_id)->get();
    }
}

//Get Dynamic Headers
if (!function_exists('getDynamicHeaders')) {
    function getDynamicHeaders()
    {
        return \App\Models\ReportsHeader::where('company_id', Auth::user()->company_id)->get(['id', 'name']);
    }
}

//Get getRowBadgeColor
if (!function_exists('getRowBadgeColor')) {
    function getRowBadgeColor($departureTime, $cancellationTime)
    {
        return BusColorHelper::getColor($departureTime, $cancellationTime);
    }
}

//Update Closed Schedule Function
if (!function_exists('updateCloseSchedule')) {
    function updateCloseSchedule($request)
    {
        // this is for get route id that will be followed by schedule
        $route = Schedule::find($request->schedule)->route_id;
        // this is for get schedule start city
        $departure = RouteFare::where("route_id", $route)->orderBy('id', 'ASC')->first();
        // this is for get schedule end city
        $destination = RouteFare::where("route_id", $route)->orderBy('id', 'DESC')->first();
        // this is for get schedule departure time
        $depTime = ScheduleDetail::where([
            "schedule_id" => $request->schedule,
            "departure_id" => $departure->departure_city_id,
            "destination_id" => $departure->destination_city_id,
            "departure_date" => date('Y-m-d', strtotime($request->date)),
            "company_id" => Auth::user()->company_id
        ])->first();
        $bookingAvailable = Ticket::where(["company_id" => Auth::user()->company_id, "schedule_id" => $request->schedule, 'schedule_date' => $depTime->schedule_date])->get();
        if (count($bookingAvailable) == 0) {
            return response()->json(["errors" => ["Tickets Error" => ["No Booking Found! \n\n Booked Any Single Seat First"]]], 422);
        } else {
            foreach ($bookingAvailable as $key => $single) {
                $single->ticket_closing_id = null;
                $single->bus_id = null;
                $single->save();
            }
        }
        $checkMergeRecord = TicketClosingMerge::where(["company_id" => Auth::user()->company_id, "id" => $request->ticket_merge_id])->first();
        if ($checkMergeRecord) {
            TicketClosingMerge::where(["company_id" => Auth::user()->company_id, "id" => $request->ticket_merge_id])->update([
                "schedule_return_date" => null,
                "schedule_complete" => 0,
            ]);
        }
        $closings = TicketClosing::where('id', $request->ticket_closing_id)->first();
        $members = TicketClosingMember::where([
            "ticket_closing_id" => $closings->id,
            "bus_id" => $request->bus,
            'company_id' => Auth::user()->company_id,
            'added_by' => Auth::user()->id,
        ])->get();
        foreach ($members as $key => $singleMember) {
            $singleMember->delete();
        }
        Ticket::where(["company_id" => Auth::user()->company_id, "schedule_id" => $request->schedule, "schedule_date" => date('Y-m-d', strtotime($request->date))])->update([
            "bus_id" => null,
            "ticket_closing_id" => null,
            "ticket_merge_id" => null,
        ]);
        $closings->delete();
    }

    //  this function for creation of account head / Tier 5
    if (!function_exists('accountHeadCreate')) {
        function accountHeadCreate($name, $first, $second, $third, $fourth)
        {

            $code = AccountHead::latest('id')->where('group_id', $fourth)->limit(1)->value('code') + 1;
            $code = str_pad($code, 4, '0', STR_PAD_LEFT);

            $head = AccountHead::create([
                'name' => strtoupper($name),
                'code' => $code,
                'parent_account_id' => $first,
                'account_id' => $second,
                'parent_group_id' => $third,
                'group_id' => $fourth,
                'company_id' => Auth::user()->company_id,
                'added_by' => Auth::user()->id
            ]);

            return $head;
        }
    }
}
