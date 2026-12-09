<?php

namespace App\Http\Controllers\Booking;

use App\Http\Controllers\Controller;
use App\Models\Booking\BookingCancel;
use App\Models\Booking\RescheduleExtraAmount;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\Booking\TicketAdvancedBooked;
use App\Models\Booking\TicketELT;
use App\Models\Company;
use App\Models\Booking\TicketIsPartial;
use Illuminate\Support\Facades\Http;
use App\Models\Booking\TicketReschedule;
use App\Models\Booking\TicketsOverIssue;
use App\Models\Bus\Bus;
use App\Models\Bus\BusClass;
use App\Models\City;
use App\Models\Discount\Discount;
use App\Models\LoyaltyCard\CardAssign;
use App\Models\LoyaltyCard\CardCategory;
use App\Models\Schedule\ScheduleTerminalSequence;
use App\Models\Schedule\TicketClosingMember;
use App\Models\Schedule\TicketClosingMerge;
use App\Models\Surcharge\Surcharge;
use App\Models\Terminal\TerminalTimeDifference;
use App\Models\TerminalCommission;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\DiscountType\DiscountAssign;
use App\Models\DiscountType\DiscountType;
use App\Models\FareClass;
use App\Models\Terminal\TerminalVisibility;
use App\Models\FareTable;
use App\Models\Route\RouteFare;
use App\Models\Schedule\DropSchedule;
use App\Models\Schedule\Schedule;
use App\Models\Schedule\ScheduleDetail;
use App\Models\Schedule\ScheduleTerminalVisibility;
use App\Models\Schedule\TicketClosing;
use App\Models\Setting\Tickets\TicketsTemplate;
use App\Models\Setting\TicketLabelSetting;
use App\Models\Hrm\Employee\Employee;
use App\Models\Terminal;
use App\Models\TerminalDiscount;
use App\Models\Ticket;
use App\Models\BookkaruApiLog;
use Illuminate\Support\Facades\Session;
use Carbon\Carbon;
use App\Models\Invoice;
use App\Models\User;
use App\Services\TicketCancellationService;
use App\Services\UpcomingScheduleService;
use App\Services\ScheduleQuotaService;
use App\Services\PassengerSummaryService;
use Illuminate\Validation\ValidationException;
use App\Jobs\VerifyTravelEyeTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use App\Support\SeatNumber;
use Exception;

class BookingController extends Controller
{
    private function createTerminalCancellationRequest($tickets, Request $request)
    {
        // Temporarily use the existing direct-cancellation flow. This switch can
        // be enabled after terminal users have completed their training.
        $approvalEnabled = filter_var(
            config('services.terminal_cancellations.approval_enabled', false),
            FILTER_VALIDATE_BOOLEAN
        );
        if (!$approvalEnabled) {
            return null;
        }

        // Reservations are unpaid/unconfirmed and must always remain directly
        // cancellable, even after approval requests are enabled for sold tickets.
        if ($tickets->isNotEmpty() && $tickets->every(function ($ticket) {
            return $ticket->type === 'advance booking';
        })) {
            return null;
        }

        $terminal = Terminal::where('company_id', Auth::user()->company_id)
            ->find(Auth::user()->terminal_id);

        if (!$terminal) {
            return null;
        }

        if (!(bool) $terminal->cancellation_allowed) {
            return response()->json([
                'errors' => ['Cancellation' => ['Cancellation requests are not allowed for your terminal.']],
            ], 422);
        }

        if ($tickets->isEmpty()) {
            return response()->json([
                'errors' => ['Cancellation' => ['No active ticket was found.']],
            ], 422);
        }

        $invoiceGroups = $tickets->groupBy('invoice_id');
        if ($invoiceGroups->count() !== 1 || !$tickets->first()->invoice_id) {
            return response()->json([
                'errors' => ['Cancellation' => ['Selected tickets must belong to one valid invoice.']],
            ], 422);
        }

        $invoiceId = (int) $tickets->first()->invoice_id;
        $seatNumbers = $tickets->pluck('seat_no')->map(fn ($seat) => (string) $seat)->values()->all();
        $existing = BookkaruApiLog::where('normalized_invoice_id', $invoiceId)
            ->where('company_id', Auth::user()->company_id)
            ->where('status', 'pending')
            ->get()
            ->first(function ($log) use ($seatNumbers) {
                return !empty(array_intersect($log->seat_numbers ?? [], $seatNumbers));
            });

        if ($existing) {
            return response()->json([
                'errors' => ['Cancellation' => ['A pending cancellation request already exists for this ticket.']],
            ], 422);
        }

        $deductionPercentage = max(0, min(100, (float) ($request->percentage ?? 0)));
        $sourceType = (int) $terminal->is_online_terminal === 1 ? 'online' : 'offline';
        $source = $sourceType === 'online' ? 'Online Terminal' : 'Offline Terminal';
        $requestId = 'PORTAL-' . strtoupper((string) Str::uuid());
        $reason = trim((string) ($request->remarks ?? $request->reason ?? ''));
        $transactionId = (string) ($tickets->first()->transaction_id ?? '');
        $payload = [
            'request_id' => $requestId,
            'invoice_id' => $invoiceId,
            'transaction_id' => $transactionId,
            'booking_reference' => $transactionId,
            'seat_numbers' => $seatNumbers,
            'cancellation_reason' => $reason ?: 'Cancellation requested from portal terminal',
            'source' => $source,
            'request_type' => $sourceType,
            'terminal_id' => $terminal->id,
            'terminal_name' => $terminal->name,
            'requested_by' => Auth::user()->id,
            'requested_by_name' => Auth::user()->name,
            'deduction_percentage' => $deductionPercentage,
            'refund_percentage' => 100 - $deductionPercentage,
        ];
        $response = [
            'status' => 'pending',
            'message' => 'Cancellation request submitted for approval.',
            'data' => [
                'request_id' => $requestId,
                'invoice_id' => $invoiceId,
                'seat_numbers' => $seatNumbers,
                'request_type' => $sourceType,
            ],
        ];

        $requestIds = [];
        foreach ($tickets as $requestedTicket) {
            $seatRequestId = $tickets->count() === 1 ? $requestId : 'PORTAL-' . strtoupper((string) Str::uuid());
            $requestedSeats = [(string) $requestedTicket->seat_no];
            $seatPayload = array_merge($payload, [
                'request_id' => $seatRequestId,
                'seat_numbers' => $requestedSeats,
                'ticket_ids' => [$requestedTicket->id],
            ]);
            $seatResponse = $response;
            $seatResponse['data']['request_id'] = $seatRequestId;
            $seatResponse['data']['seat_numbers'] = $requestedSeats;
            BookkaruApiLog::create([
                'company_id' => Auth::user()->company_id,
                'request_id' => $seatRequestId,
                'invoice_id' => $invoiceId,
                'normalized_invoice_id' => $invoiceId,
                'booking_reference' => $transactionId,
                'seat_numbers' => $requestedSeats,
                'request_payload' => $seatPayload,
                'response_payload' => $seatResponse,
                'status' => 'pending',
                'approval_status' => 'pending',
                'cancellation_status' => 'pending',
                'success' => true,
                'duplicate' => false,
                'unauthorized' => false,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
            $requestIds[] = $seatRequestId;
        }
        $response['data']['request_id'] = $requestIds[0];
        $response['data']['request_ids'] = $requestIds;

        ActivityLog::create([
            'activity_by' => Auth::user()->id,
            'message' => Auth::user()->name . ' | submitted ' . $sourceType . ' terminal cancellation request | invoice: ' . $invoiceId . ' | seats: ' . implode(',', $seatNumbers),
            'requested_host' => $request->ip(),
            'company_id' => Auth::user()->company_id,
        ]);

        return response()->json(array_merge($response, [
            'pending' => true,
            'tickets' => [],
        ]));
    }

    private function closingForTrip($scheduleId, $scheduleDate, $departureCity, $destinationCity, $departureTime)
    {
        $exactClosing = TicketClosing::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $scheduleId,
            'schedule_date' => $scheduleDate,
            'schedule_start' => $departureCity,
            'schedule_end' => $destinationCity,
            'schedule_time' => $departureTime,
        ])->latest('id')->first(['id', 'bus_id', 'ticket_merge_id']);

        if ($exactClosing) {
            return $exactClosing;
        }

        // A partial journey can share the same bus as a full-route closing. It
        // is safe to inherit that closing only when the service has one bus.
        // If several buses are assigned, leaving the ticket unassigned is safer
        // than silently attaching it to whichever ticket was created last.
        $closings = TicketClosing::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $scheduleId,
            'schedule_date' => $scheduleDate,
        ])->whereNotNull('bus_id')
          ->latest('id')
          ->get(['id', 'bus_id', 'ticket_merge_id']);

        return $closings->pluck('bus_id')->unique()->count() === 1
            ? $closings->first()
            : null;
    }

    private function assignedBus($scheduleId, $scheduleDate)
    {
        $closing = TicketClosing::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $scheduleId,
            'schedule_date' => $scheduleDate,
        ])
            ->whereNotNull('bus_id')
            ->first(['id', 'bus_id']);

        if ($closing) {
            return Bus::withTrashed()->find($closing->bus_id);
        }

        $ticket = Ticket::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $scheduleId,
            'schedule_date' => $scheduleDate,
        ])
            ->whereNotNull('bus_id')
            ->latest('id')
            ->first(['bus_id']);

        return $ticket ? Bus::withTrashed()->find($ticket->bus_id) : null;
    }

    private function hasAssignedBus($scheduleId, $scheduleDate)
    {
        if (TicketClosing::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $scheduleId,
            'schedule_date' => $scheduleDate,
        ])->whereNotNull('bus_id')->exists()) {
            return true;
        }

        return Ticket::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $scheduleId,
            'schedule_date' => $scheduleDate,
        ])->whereNotNull('bus_id')->exists();
    }

    public function index(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }

        $bookings = Ticket::select('schedule_id', 'date', 'schedule_details_id', 'bus_class_id')->with('schedule:id,name', 'scheduleDetail', 'seatClass')->whereDate('date', isset($request->date) ? $request->date : date("Y-m-d"))
            ->where('company_id', Auth::user()->company_id)->get()->groupBy(['date', 'schedule_id']);
        $allBooking = [];
        foreach ($bookings as $i => $singleBooking) {
            $bookingWithDetails = $singleBooking->map(function ($booking) use ($i) {
                $booking[0]->count = $booking->count();
                $booking[0]->date = $i;
                return $booking[0];
            });
            $allBooking[] = $bookingWithDetails->first();
        }
        return $allBooking;
    }

    public function cities()
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        if (Auth::user()->departure_city_ids == "all") {
            $ids = City::where("company_id", Auth::user()->company_id)->pluck('id');
        } else {
            $ids = json_decode(Auth::user()->departure_city_ids);
        }
        return City::with('addedBy')->where(['company_id' => Auth::user()->company_id, "hide" => 0])->whereIn('id', $ids)->get();
    }
    public function users(Request $request)
    {

        return User::where('id', Auth::user()->id)->first();
    }
    public function store(Request $request)
    {
        if (isset($request->rc_flag) || $request->flag == 1 || $request->type !== 'advance booking') {
            \App\Support\BookingPermissions::authorizeBooking();
        }
        // Internal-only attribute. Never allow a client to mark a ticket QR-paid.
        $qrPending = $request->attributes->get('qr_pending', false) === true;

        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }

        $request->validate([
            'discount' => ['nullable', 'numeric', 'min:0'],
        ], [
            'discount.min' => 'Discount cannot be a negative amount.',
        ]);
        if (!isset($request->rc_flag)) {
            $request->validate(['type' => ['required', 'in:booked,advance booking']]);
            $request->merge(['terminalId' => \App\Support\BookingTerminalContext::resolve($request->terminalId)->id]);
        }
        /*
        * Validation Types on Ticket Must be
        * 1) Target => Same ticket for same departure and designation must not be same
        * Example Karachi to Moro could not be re issued at any cost
        *
        * Possible Scenario
        * 1) Same Seat can be issue multipe time ( Partial )
        * For Example Karachi to Moro seat no 35 Then seat 35 can be booked onward from Moro to Rwp
        * 2) Reserved Seat can be issue with Flag 1
        */

        $scheduleId = $request->schedule;
        $lockName = "stayLock:" . $scheduleId;  // Dynamic lock based on schedule ID
        $transactionLevel = DB::transactionLevel();
        try {
            $lock = Cache::lock($lockName, 7);  // 7-second timeout

            if ($lock->get()) {
                // this is for cache lock accuracy so i am calling reschedule method from there.
                if (isset($request->rc_flag)) {
                    return $this->singleReschedule($request);
                }
                DB::beginTransaction();
                if ($request->terminalId == 0 && is_null(Auth::user()->terminal_id)) {
                    //Check if terminal is assigned to user
                    return response()->json(["errors" => ["Booking Error" => ["If You Are Company Admin Please Assign Terminal To Your Account  For Booking the Ticket, If You Are Employee Of Company Please Contact Your Administrator Or IT Team! "]]], 422);
                }
                //Get the Exact Schedule from Database
                $detail = ScheduleDetail::where("departure_id", $request->departureCity)
                    ->where("destination_id", $request->destinationCity)
                    ->where('schedule_id', $request->schedule)
                    ->where('departure_date', $request->date)
                    ->where('company_id', Auth::user()->company_id)
                    ->where('departure_time', date("H:i:s", strtotime($request->departure_time)))
                    ->first();

                if (!$detail) {
                    throw ValidationException::withMessages(['schedule' => 'The selected departure no longer exists. Please refresh schedules.']);
                }
                $quotaDiscountQuotes = $request->flag == 1 ? [] : app(\App\Services\ScheduleQuotaDiscountService::class)->bookingQuotes($detail, $request, 'portal');
                if ($request->flag == 1 || $request->type === 'booked') {
                    $field = $request->flag == 1 ? 'alreadyBookedId' : 'selectedSeats';
                    $request->validate([$field => ['required', 'array', 'min:1'], $field . '.*' => ['required', 'distinct']]);
                    $quota = app(ScheduleQuotaService::class);
                    // Take the same schedule-row lock before loading reservations or counting paid tickets.
                    $quota->context($detail, true);
                    $replacedIds = [];
                    if ($request->flag == 1) {
                        $reservations = Ticket::where('company_id', Auth::user()->company_id)
                            ->where('schedule_id', $detail->schedule_id)->where('schedule_date', $detail->schedule_date)
                            ->whereIn('type', ['advance booking', 'booked'])
                            ->whereIn('id', $request->alreadyBookedId)->lockForUpdate()->get();
                        if ($reservations->count() !== count($request->alreadyBookedId)) {
                            throw ValidationException::withMessages(['quota' => 'One or more selected reservations changed. Please refresh and select them again.']);
                        }
                        if ($reservations->contains(function ($ticket) { return !empty($ticket->qr_payment_id); })) {
                            throw ValidationException::withMessages(['qr' => 'These seats are linked to a QR payment. Use Check QR payment; do not collect cash again.']);
                        }
                        $replacedIds = $reservations->pluck('id')->all();
                    }
                    $paidSeats = $request->flag == 1 ? $reservations->pluck('seat_no')->all() : $request->selectedSeats;
                    $quota->assertAvailable($detail, $paidSeats, $replacedIds);
                }

                //  $schedule_time_exact ( Date At which bus will leave from first terminal )
                $schedule_time_exact = ScheduleDetail::where(["schedule_id" => $detail->schedule_id, "schedule_date" => $detail->schedule_date])->first();
                // $schedule To get Route Details ( Example Child City for example Karachi to RWP contains Karachi to Moro and more )
                $schedule = Schedule::where('id', $request->schedule)->where('company_id', Auth::user()->company_id)->select('id', 'fare_class_id', 'route_id', 'bus_class_id')->with('route:id,name', 'route.fares:id,route_id,departure_city_id,destination_city_id')->first();
                // Resolve the closing from this exact trip. Looking at the latest
                // ticket for only schedule/date can copy another bus's closing.
                $assignedClosing = $this->closingForTrip(
                    $request->schedule,
                    $detail->schedule_date,
                    $request->departureCity,
                    $request->destinationCity,
                    $detail->departure_time
                );

                //To create Invoice Number
                $invoice = Invoice::create([
                    "schedule_id"   => $schedule->id,
                    "route_id"      => $schedule->route_id,
                    "terminal_id"   => $request->terminalId ?? Auth::user()->terminal_id,
                    "schedule_date" => $detail->schedule_date,
                    "schedule_time" => $detail->departure_time,
                    "company_id"    => Auth::user()->company_id,
                    "added_by"      => Auth::user()->id,
                ]);

                $finalAmountDiscount = 0;
                if ((isset($request->flag) && $request->flag == 1) || $request->type == 'booked') {
                    if (bookingUsesPoints($request) && $request->boolean('otp_valid')) {
                        //                  Get Customer's Loyalty Card
                        $cardAssign = CardAssign::where(['id' => $request->pointsCardId, 'company_id' => Auth::user()->company_id])->first();
                        $card = CardCategory::where(['id' => $cardAssign->card_category_id, 'company_id' => Auth::user()->company_id])->first();

                        if ($card->discount_type == 'percentage') {
                            $amountInPercent = (int)$card->percentage_discount * $request->pointsUseInput;
                            $finalAmountDiscount = (int)(($request->totalFare * $amountInPercent) / 100);
                            if ($qrPending) {
                                $request->attributes->set('qr_points_use', ['id' => $cardAssign->id, 'points' => (float) $request->pointsUseInput]);
                            } else {
                                $cardAssign->update(['starting_points' => $cardAssign->starting_points - $request->pointsUseInput]);
                            }
                        }
                        if ($card->discount_type == 'flat') {
                            $finalAmountDiscount = (int)$card->flat_discount * $request->pointsUseInput;
                            if ($qrPending) {
                                $request->attributes->set('qr_points_use', ['id' => $cardAssign->id, 'points' => (float) $request->pointsUseInput]);
                            } else {
                                $cardAssign->update(['starting_points' => $cardAssign->starting_points - $request->pointsUseInput]);
                            }
                        }
                    }
                    if (!is_null($request->customerCNIC)) {

                        $checkCard = CardAssign::where([
                            'cnic' => plainContactAndCnic($request->customerCNIC),
                            'company_id' => Auth::user()->company_id
                        ])->with("cardCategory")->first();

                        if ($checkCard && $checkCard->cardCategory) {

                            $addPoint = 0; // default for safety

                            if ($checkCard->cardCategory->point_type == "flatPoints") {

                                $pointFlat = $checkCard->cardCategory->point_flat;

                                // If zero/null → skip adding points but no error
                                if ($pointFlat > 0) {
                                    $addPoint = $request->totalAmount / $pointFlat;
                                }
                            } else {

                                $fare = FareTable::where([
                                    'from_city_id'    => $request->departureCity,
                                    'to_city_id'      => $request->destinationCity,
                                    'company_id'      => Auth::user()->company_id
                                ])->first();

                                if ($fare && $fare->distance_in_km > 0) {

                                    $pointDistance = $checkCard->cardCategory->point_distance;

                                    if ($pointDistance > 0) {
                                        $addPoint = $fare->distance_in_km / $pointDistance;
                                    }
                                }
                            }

                            // Only increment if points calculated
                            if ($addPoint > 0) {
                                if ($qrPending) {
                                    $request->attributes->set('qr_points_earn', ['id' => $checkCard->id, 'points' => (float) $addPoint]);
                                } else {
                                    $checkCard->increment("starting_points", $addPoint);
                                }
                            }
                        }
                    }
                }
                // -----------------------------
                // Discount Card application (after OTP verification)
                // -----------------------------
                $discountAssign = null;
                $discountCard = null;
                $discountFromCard = 0;
                if (bookingUsesDiscount($request) && $request->boolean('discount_otp_valid')) {
                    $discountAssign = DiscountAssign::where('company_id', Auth::user()->company_id)
                        ->when($request->discountCardId, function ($query) use ($request) {
                            $query->where('id', $request->discountCardId);
                        }, function ($query) use ($request) {
                            $query->where('cnic', plainContactAndCnic($request->customerCNIC));
                        })
                        ->first();

                    if (!$discountAssign) {
                        return response()->json(["errors" => ["Error" => ["Discount card not found"]]], 422);
                    }

                    $discountCard = DiscountType::where([
                        'id' => $discountAssign->card_type_id,
                        'company_id' => Auth::user()->company_id
                    ])->first();

                    if (!$discountCard) {
                        return response()->json(["errors" => ["Error" => ["Discount card category not found"]]], 422);
                    }

                    // Apply discount according to card type
                    if ($discountCard->discount_type === 'flat') {
                        // flat_discount is amount per ticket (assumption)
                        $perSeatFlat = (float)$discountCard->flat_discount;
                        $seatCount = max(1, count($request->selectedSeats ?? []));
                        $discountFromCard = $perSeatFlat * $seatCount;

                        // If discount exceeds total fare -> error (prevents "booking more discount")
                        if ($discountFromCard > (float)$request->totalFare) {
                            return response()->json(["errors" => ["Error" => ["Flat discount (Rs {$discountFromCard}) exceeds total fare. Cannot apply."]]], 422);
                        }

                        // add to finalAmountDiscount (combine with any points discount)
                        $finalAmountDiscount += $discountFromCard;

                        // Optionally: mark this assignment as used or decrement usage if you track counts
                        // $discountAssign->decrement('starting_points', $someValue); // if needed

                    } elseif ($discountCard->discount_type === 'percentage') {
                        // percentage_discount is percentage to apply on totalFare
                        $percent = (float)$discountCard->percentage_discount;
                        // Apply percentage on total fare (if you want percentage on fare-after-points you can change source)
                        $discountFromCard = (($percent / 100) * (float)$request->totalFare);

                        // add to finalAmountDiscount (combine with any points discount)
                        $finalAmountDiscount += $discountFromCard;
                    } else {
                        // Unknown discount type - fail safe
                        return response()->json(["errors" => ["Error" => ["Unknown discount type on card"]]], 422);
                    }
                }

                /*
                *   Validation
                *   Only Purpose to Seat Avoid Duplication
                *   $lastDestination means last destination Route will have, Route are saved as
                *   Route 1) RWP to Moro
                *   Route 2) Moro to Karachi
                *   $lastDestination will have Karachi
                *   $allFaresOfRout will have RWP and Moro
                *
                */
                $lastDestination = $schedule->route->fares->last();
                $allFaresOfRoute = $schedule->route->fares->unique('departure_city_id')->pluck('departure_city_id')->toArray();
                //RWP MORO KARACHI are now single Array
                array_push($allFaresOfRoute, $lastDestination->destination_city_id);
                //Example MORO departure will have 1 index
                $scheduleDepIndex = array_search($request->departureCity, $allFaresOfRoute);
                //Example Karachi destination will have 2 index
                $scheduleDesIndex = array_search($request->destinationCity, $allFaresOfRoute);

                // if seat are going to update then case will be different from newly created
                if (isset($request->flag) && $request->flag == 1) {
                    //Seat 35
                    $checkAlreadyBooked = Ticket::whereIn("seat_no", $request->selectedSeats)
                        ->where([
                            'company_id'    => Auth::user()->company_id,
                            'schedule_date' => date('Y-m-d', strtotime($detail->schedule_date)),
                            'schedule_id'   => $request->schedule,
                            "type"          => "booked"
                        ])
                        ->get();
                } else {
                    //Seat 35
                    $checkAlreadyBooked = Ticket::whereIn("seat_no", $request->selectedSeats)
                        ->where([
                            'company_id'    => Auth::user()->company_id,
                            'schedule_date' => date('Y-m-d', strtotime($detail->schedule_date)),
                            'schedule_id'   => $request->schedule
                        ])
                        ->get();
                }

                foreach ($checkAlreadyBooked as $tkt) {
                    //Check if Ticket is Booked for RWP to MORO Target is to book MORO to Karachi
                    // $ticketDepIndex will have 0 as Karachi is at index 0
                    $ticketDepIndex = array_search($tkt->departure_city_id, $allFaresOfRoute);
                    // $ticketDesIndex will have 1 as MORO is at index 1
                    $ticketDesIndex = array_search($tkt->destination_city_id, $allFaresOfRoute);

                    /*
                    *   $ticketDepIndex for RWP will have 0 and $scheduleDepIndex will have 1 for MORO $scheduleDesIndex will have 2 For Karachi
                    *   Condition 1) ($ticketDepIndex >= $scheduleDepIndex && $ticketDepIndex < $scheduleDesIndex)
                    *   Output 0 >= 1 && 0 < 2 Result False
                    *   Condition 2 )($ticketDesIndex > $scheduleDepIndex && $ticketDesIndex <= $scheduleDesIndex)
                    *   Output 1 > 1 > 1 && 1 <= 2 Result False
                    */
                    if (($ticketDepIndex >= $scheduleDepIndex && $ticketDepIndex < $scheduleDesIndex) // Will Check Partial Seat
                        || ($ticketDesIndex > $scheduleDepIndex && $ticketDesIndex <= $scheduleDesIndex)
                    ) {
                        return response()->json(["errors" => ["Error" => ["One seat of your combination is already booked"]]], 422);
                    }
                    if (($scheduleDepIndex >= $ticketDepIndex && $scheduleDepIndex < $ticketDesIndex) // Will Check Partial Seat
                        || ($scheduleDesIndex > $ticketDepIndex && $scheduleDesIndex <= $ticketDesIndex)
                    ) {
                        return response()->json(["errors" => ["Error" => ["One seat of your combination is already booked"]]], 422);
                    }
                }
                //Reservation To Booking
                if (isset($request->flag) && $request->flag == 1) {
                    //If Reserved seat is converted into Issued/Booked
                    $allTicket = updateAdvancedSeat($request, $invoice, $finalAmountDiscount, $discountAssign, $discountCard, $discountFromCard);

                    ActivityLog::create([
                        "activity_by"    => Auth::user()->id,
                        "message"        => Auth::user()->name . " | update ticket from advance to confirm | time : $detail->schedule_date $detail->departure_time | " . json_encode($request->alreadyBookedId) . " --- " . $request->totalFare,
                        "requested_host" => $request->ip(),
                        "company_id"     => Auth::user()->company_id
                    ]);
                } else {
                    //Book || Issue || Reserve
                    if (count($request->selectedSeats) == 0) {
                        //Check If Seat is already Booked
                        return response()->json(["errors" => ["Error" => ["Please refresh your seat map you entered some wrong/duplicate entry"]]], 422);
                    }

                    $departure_city_id   = $schedule->route->fares->first()->departure_city_id;
                    $destination_city_id = $schedule->route->fares->last()->destination_city_id;
                    $isPartial = 0;
                    if ($request->departureCity != $departure_city_id || $request->destinationCity != $destination_city_id) {
                        $isPartial = 1;
                    }
                    if ($request->customerCNIC && $request->type == 'booked') {
                        $customer = Customer::where('cnic', plainContactAndCnic($request->customerCNIC))->where('company_id', Auth::user()->company_id)->first();
                    } else if ($request->type == 'advance booking') {
                        $customer = Customer::where('contact', plainContactAndCnic($request->contact))->where('company_id', Auth::user()->company_id)->first();
                    } else {
                        $customer = false;
                    }
                    // Fare Fetching About the Schedule
                    if ($customer && $request->type == "booked") {
                        $customer->name = $request->customerName;
                        $customer->cnic = is_null($request->customerCNIC) ? 0 : plainContactAndCnic($request->customerCNIC);
                        $customer->contact = plainContactAndCnic($request->contact);
                        $customer->save();
                    } else {
                        $customer = Customer::create([
                            'company_id' => Auth::user()->company_id,
                            'added_by' => Auth::user()->id,
                            'name' => $request->customerName,
                            'cnic' => is_null($request->customerCNIC) ? 0 : plainContactAndCnic($request->customerCNIC),
                            'contact' => plainContactAndCnic($request->contact),
                        ]);
                    }
                    // Getting Already Booked Tickets
                    if ($request->date == date('Y-m-d')) {
                        $bookingNo = Ticket::where('date', $request->date)->latest()->first()->booking_no ?? 0;
                        ++$bookingNo;
                    } else {
                        $bookingNo = Ticket::where('date', $request->date)->latest()->first()->booking_no ?? 0;
                        ++$bookingNo;
                    }

                    $allTicket = [];
                    foreach ($request->selectedSeats as $i => $seat) {
                        $checkDiscount =  checkDiscountAmount($detail, $request->terminalId, $request->selectedSeatsClass[$i]);
                        $surcharge = checkSurchargeAmount($detail, $request->selectedSeatsClass[$i]);
                        $ticket = Ticket::create([
                            'company_id'          => Auth::user()->company_id,
                            'departure_city_id'   => $request->departureCity,
                            'transaction_id'      => $request->transaction_id,
                            'destination_city_id' => $request->destinationCity,
                            'seat_no'             => $seat,
                            'bus_class_id'        => $detail->bus_class_id,
                            'seat_fare'           => $request->selectedSeatsFare[$i] + ($quotaDiscountQuotes[$i]['quota_discount'] ?? 0),
                            'is_partial'          => $isPartial,
                            'booking_no'          => $bookingNo,
                            'invoice_id'          => $invoice->id,
                            'schedule_date'       => $detail->schedule_date,
                            'schedule_time'       => $detail->departure_time,
                            'schedule_time_exact' => $schedule_time_exact->departure_time,
                            'date'                => $request->date,
                            'customer_id'         => $customer->id,
                            'schedule_id'         => $schedule->id,
                            'route_id'            => $schedule->route_id,
                            'ticket_closing_id'   => $assignedClosing ? $assignedClosing->id : null,
                            'ticket_merge_id'     => $assignedClosing ? $assignedClosing->ticket_merge_id : null,
                            'bus_id'              => $assignedClosing ? $assignedClosing->bus_id : null,
                            'schedule_details_id' => $detail->id,
                            'terminal_id'         => $request->terminalId ?? Auth::user()->terminal_id,
                            'terminal_name'       => Terminal::find($request->terminalId ?? Auth::user()->terminal_id)->name,
                            'online_terminal'     => Terminal::find($request->terminalId ?? Auth::user()->terminal_id)->is_online_terminal,
                            'remarks'             => $request->remarks,
                            'gender'              => $request->gender,
                            'type'                => $qrPending ? 'advance booking' : $request->type,
                            'discount_type'       => ticketDiscountType($request),
                            'discount_card_assign_id' => $discountAssign ? $discountAssign->id : null,
                            'discount_card_type_id' => $discountCard ? $discountCard->id : null,
                            'discount_card_category_name' => $discountCard ? $discountCard->name : null,
                            'discount_card_amount' => $discountAssign && !$request->discount ? round($discountFromCard / count($request->selectedSeats), 2) : 0,
                            'booked_time'         => date("Y-m-d H:i:s"),
                            'added_by'            => Auth::user()->id,
                            'updated_by'          => Auth::user()->id,
                            'discount'            => ($quotaDiscountQuotes[$i]['quota_discount'] ?? 0) + ($request->discount ? round($request->discount / count($request->selectedSeats)) : ($finalAmountDiscount ? ($finalAmountDiscount / count($request->selectedSeats)) : 0)),
                            'schedule_discount'   => max(0, (float) ($checkDiscount->schedule_discount ?? 0)),
                            'terminal_discount'   => max(0, (float) ($checkDiscount->terminal_discount ?? 0)),
                            'surcharge'            => $surcharge,
                            'points_usage'        => bookingUsesPoints($request) ? (($request->pointsUseInput ?? 0) / count($request->selectedSeats)) : 0,
                        ]);
                        if (!empty($quotaDiscountQuotes[$i]['quota_discount'])) {
                            $ticket->update(['quota_discount' => $quotaDiscountQuotes[$i]['quota_discount']]);
                        }
                        if (!$qrPending && $ticket->type === 'booked' && \Illuminate\Support\Facades\Schema::hasColumn('tickets', 'payment_method')) {
                            $ticket->update(['payment_method' => $ticket->online_terminal ? 'online' : 'cash']);
                        }
                        if ($isPartial == 1) {
                            TicketIsPartial::create([
                                'company_id'          => Auth::user()->company_id,
                                'departure_city_id'   => $ticket->departure_city_id,
                                'destination_city_id' => $ticket->destination_city_id,
                                'ticket_id'           => $ticket->id,
                                'seat_no'             => $ticket->seat_no,
                                'seat_fare'           => $ticket->seat_fare,
                                'booking_no'          => $ticket->booking_no,
                                'date'                => $ticket->date,
                                'customer_id'         => $ticket->customer_id,
                                'schedule_id'         => $ticket->schedule_id,
                                'gender'              => $ticket->gender,
                                'type'                => $ticket->type,
                                'added_by'            => Auth::user()->id,
                            ]);
                        }

                        if ($ticket->type == 'advance booking') {
                            TicketAdvancedBooked::create([
                                'company_id'          => Auth::user()->company_id,
                                'departure_city_id'   => $ticket->departure_city_id,
                                'destination_city_id' => $ticket->destination_city_id,
                                'ticket_id'           => $ticket->id,
                                'seat_no'             => $ticket->seat_no,
                                'seat_fare'           => $ticket->seat_fare,
                                'booking_no'          => $ticket->booking_no,
                                'date'                => $ticket->date,
                                'customer_id'         => $ticket->customer_id,
                                'schedule_id'         => $ticket->schedule_id,
                                'gender'              => $ticket->gender,
                                'type'                => $ticket->type,
                                'added_by'            => Auth::user()->id,
                            ]);
                        }
                        $allTicket[] = $ticket->id;
                    }
                    ActivityLog::create([
                        "activity_by"    => Auth::user()->id,
                        "message"        => Auth::user()->name . " | stored ticket (" . ($qrPending ? 'QR pending' : $request->type) . ") | time : $detail->schedule_date $detail->departure_time | seat no :" . json_encode($request->selectedSeats) . " --- " . json_encode($request->selectedSeatsFare),
                        "requested_host" => $request->ip(),
                        "company_id"     => Auth::user()->company_id
                    ]);
                }


                DB::commit();

                // Send only successfully committed, confirmed tickets. The API
                // call runs after the booking response and cannot roll back or
                // delay the customer's booking if Travel Eye is unavailable.
                foreach ($allTicket as $ticketId) {
                    if (!$qrPending) { VerifyTravelEyeTicket::dispatchAfterResponse($ticketId); }
                }

                return [
                    'ids' => implode('-', $allTicket),
                    'ticket' => Ticket::where('company_id', Auth::user()->company_id)->whereIn('id', $allTicket)->get(),
                    'authTerminalId' => Auth::user()->terminal_id,
                ];
            } else {
                return response()->json(["errors" => ["Error" => ['System is busy. Please try again.']]], 422);
            }
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        } finally {
            // Early validation returns must not leave a transaction (and quota lock) open.
            while (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }
            if (isset($lock)) {
                $lock->release();
            }
        }
    }

    public function whatsappMessage(Request $request)
    {

        return ticketConfirmedMessage($request->invoice_id);
    }

    public function whatsappCancelMessage(Request $request)
    {
        return ticketCanceledMessage($request->tickets);
    }

    public function sendMessageToBus(Request $request)
    {
        return sendMessageToAllBus($request);
    }

    public function sendOtp(Request $request)
    {
        return sendOtpForTicket($request);
    }
    public function sendDiscountOtp(Request $request)
    {
        return sendDiscountOtpForTicket($request);
    }

    public function verifyOtp(Request $request)
    {
        $customer = Customer::where("cnic", plainContactAndCnic($request->customerCNIC))->first();

        if (!$customer) {
            return response()->json(["error" => ["Customer not found"]], 409);
        }

        if ((string)$customer->loyalty_otp !== (string)$request->otp) {
            return response()->json(["error" => ["OTP does not match"]], 409);
        }

        if ($customer->loyalty_otp_expiration <= now()) {
            return response()->json(["error" => ["OTP expired"]], 409);
        }

        // Mark OTP as verified (optional)
        $customer->update([
            'loyalty_otp' => null,
            'loyalty_otp_expiration' => null,
        ]);

        return response()->json(["success" => ["OTP verified successfully"]], 200);
    }

    public function verifyDiscountOtp(Request $request)
    {
        // Clean CNIC and get customer
        $customer = Customer::where("cnic", plainContactAndCnic($request->customerCNIC))->first();

        if (!$customer) {
            return response()->json(["error" => ["Customer not found"]], 409);
        }

        // Make sure frontend field matches backend check
        if ((string)$customer->discount_otp !== (string)$request->discountOtp) {
            return response()->json(["error" => ["OTP does not match"]], 409);
        }

        if ($customer->discount_otp_expiration <= now()) {
            return response()->json(["error" => ["OTP expired"]], 409);
        }

        // Mark OTP as verified (optional)
        $customer->update([
            'discount_otp' => null,
            'discount_otp_expiration' => null,
        ]);

        return response()->json(["success" => ["Discount OTP verified successfully"]], 200);
    }



    public function reschedule(Request $request)
    {
        $request->merge(['rc_flag' => 1]);
        return $this->store($request);
    }

    // Not routed: only the approval controller calls this with a stored request.
    public function applyApprovedReschedule(Request $request)
    {
        \App\Support\ReschedulePermissions::authorize('approve');
        $request->attributes->set('approved_reschedule', true);
        return $this->singleReschedule($request);
    }

    private function singleReschedule($request)
    {
        $approvedRequest = $request->attributes->get('approved_reschedule') === true;
        if (!$approvedRequest) {
            \App\Support\BookingPermissions::authorizeBooking();
            if (!checkForSubmenu('bookings') || !checkPermissionButtons("reschedule-seats")) {
                return response()->json(["Error" => ['You are not authorized to access this url']], 403);
            }
        }

        $transactionLevel = DB::transactionLevel();
        try {
            $request->validate([
                'data' => ['required', 'array', 'min:1', 'max:100'],
                'data.*.dataAll.id' => ['required', 'integer', 'distinct'],
                'data.*.rescheduleDate' => ['required', 'date_format:Y-m-d'],
                'data.*.rescheduleSchedule' => ['required', 'integer'],
                'data.*.newDepartureTime' => ['required', 'integer'],
                'data.*.dataDepartureCity' => ['required', 'integer'],
                'data.*.dataDestination' => ['required', 'integer'],
                'data.*.departure_time' => ['required', 'date_format:H:i:s'],
                'data.*.selected_seatNo' => ['required', 'string', 'max:30'],
            ]);
            DB::beginTransaction();
            $scheduleDetail = ScheduleDetail::where([
                'company_id' => Auth::user()->company_id,
                'departure_date' => $request->data[0]['rescheduleDate'],
                'departure_id' => $request->data[0]['dataDepartureCity'],
                'destination_id' => $request->data[0]['dataDestination'],
                'schedule_id' => $request->data[0]['rescheduleSchedule'],
                'departure_time' =>  date("H:i:s", strtotime($request->data[0]['departure_time'])),
            ])->first();
            if (!$scheduleDetail) {
                throw ValidationException::withMessages(['schedule' => 'The selected departure no longer exists. Please refresh schedules.']);
            }
            if ($approvedRequest && ($request->data[0]['target_schedule_date'] !== $scheduleDetail->schedule_date
                || (int) $request->data[0]['target_bus_class_id'] !== (int) $scheduleDetail->bus_class_id)) {
                throw ValidationException::withMessages(['schedule' => 'The target trip or bus class changed. Reject this request and select the departure again.']);
            }
            foreach ($request->data as $item) {
                if ((int) $item['newDepartureTime'] !== (int) $scheduleDetail->schedule_id
                    || (int) $item['rescheduleSchedule'] !== (int) $scheduleDetail->schedule_id
                    || (int) $item['dataDepartureCity'] !== (int) $scheduleDetail->departure_id
                    || (int) $item['dataDestination'] !== (int) $scheduleDetail->destination_id
                    || $item['rescheduleDate'] !== $request->data[0]['rescheduleDate']
                    || $item['departure_time'] !== $request->data[0]['departure_time']) {
                    throw ValidationException::withMessages(['schedule' => 'Please reschedule all selected tickets to the same departure.']);
                }
            }
            $quota = app(ScheduleQuotaService::class);
            $quota->context($scheduleDetail, true);
            $oldTickets = Ticket::where('company_id', Auth::user()->company_id)
                ->whereIn('id', array_column(array_column($request->data, 'dataAll'), 'id'))
                ->lockForUpdate()->get()->keyBy('id');
            if ($oldTickets->contains(function ($ticket) { return !empty($ticket->qr_payment_id); })) {
                throw ValidationException::withMessages(['qr' => 'QR-linked tickets cannot be rescheduled here. Please ask Accounts to review the payment first.']);
            }
            if ($oldTickets->count() !== count($request->data)) {
                throw ValidationException::withMessages(['tickets' => 'A selected ticket has changed. Please refresh and select the tickets again.']);
            }
            if ($oldTickets->contains(fn ($ticket) => !in_array($ticket->type, ['booked', 'advance booking', 'over-issue'], true))) {
                throw ValidationException::withMessages(['tickets' => 'Only active booked or reserved tickets can be rescheduled.']);
            }
            if ($approvedRequest) {
                foreach ($request->data as $item) {
                    $saved = $oldTickets->get($item['dataAll']['id']);
                    foreach ($item['dataAll'] as $field => $value) {
                        if ((string) $saved->getAttribute($field) !== (string) $value) {
                            throw ValidationException::withMessages(['tickets' => 'An original ticket changed after this request. Reject it and submit a fresh request.']);
                        }
                    }
                }
            }
            $paidSeats = collect($request->data)->filter(function ($item) use ($oldTickets) {
                return $oldTickets->get($item['dataAll']['id'])->type === 'booked';
            })->pluck('selected_seatNo')->all();
            $quota->assertAvailable($scheduleDetail, $paidSeats, $oldTickets->keys()->all());
            $schedule_time_exact = ScheduleDetail::where(["schedule_id" => $scheduleDetail->schedule_id, "schedule_date" => $scheduleDetail->schedule_date])->first();
            $schedule = Schedule::where('id', $scheduleDetail->schedule_id)->where('company_id', Auth::user()->company_id)->select('id', 'route_id', 'bus_class_id')->with('route:id,name', 'route.fares:id,route_id,departure_city_id,destination_city_id')->first();
            /*
            *   Validation
            *   Only Purpose to Seat Avoid Duplication
            *   $lastDestination means last destination Route will have, Route are saved as
            *   Route 1) RWP to Moro
            *   Route 2) Moro to Karachi
            *   $lastDestination will have Karachi
            *   $allFaresOfRout will have RWP and Moro
            *
            */
            $lastDestination = $schedule->route->fares->last();
            $allFaresOfRoute = $schedule->route->fares->unique('departure_city_id')->pluck('departure_city_id')->toArray();
            //RWP MORO KARACHI are now single Array
            array_push($allFaresOfRoute, $lastDestination->destination_city_id);
            //Example MORO departure will have 1 index
            $scheduleDepIndex = array_search($scheduleDetail->departure_id, $allFaresOfRoute);
            //Example Karachi destination will have 2 index
            $scheduleDesIndex = array_search($scheduleDetail->destination_id, $allFaresOfRoute);
            if ($scheduleDepIndex === false || $scheduleDesIndex === false || $scheduleDepIndex >= $scheduleDesIndex) {
                throw ValidationException::withMessages(['schedule' => 'The selected journey does not match this schedule route.']);
            }
            $selectedNumbers = [];
            foreach ($request->data as $key => $item) {
                $number = SeatNumber::normalize($item['selected_seatNo']);
                if (in_array($number, $selectedNumbers, true)) {
                    throw ValidationException::withMessages(['seats' => 'Select a different destination seat for each ticket.']);
                }
                $selectedNumbers[] = $number;
                //Seat 35
                $occupied = Ticket::whereRaw('UPPER(TRIM(seat_no)) = ?', [$number])
                    ->where([
                        'company_id'    => Auth::user()->company_id,
                        'schedule_date' => date('Y-m-d', strtotime($scheduleDetail->schedule_date)),
                        'schedule_id'   => $schedule->id
                    ])
                    ->whereNotIn('id', $oldTickets->keys()->all())->lockForUpdate()->get();
                foreach ($occupied as $tkt) {
                    //Check if Ticket is Booked for RWP to MORO Target is to book MORO to Karachi
                    // $ticketDepIndex will have 0 as Karachi is at index 0
                    $ticketDepIndex = array_search($tkt->departure_city_id, $allFaresOfRoute);
                    // $ticketDesIndex will have 1 as MORO is at index 1
                    $ticketDesIndex = array_search($tkt->destination_city_id, $allFaresOfRoute);

                    /*
                    *   $ticketDepIndex for RWP will have 0 and $scheduleDepIndex will have 1 for MORO $scheduleDesIndex will have 2 For Karachi
                    *   Condition 1) ($ticketDepIndex >= $scheduleDepIndex && $ticketDepIndex < $scheduleDesIndex)
                    *   Output 0 >= 1 && 0 < 2 Result False
                    *   Condition 2 )($ticketDesIndex > $scheduleDepIndex && $ticketDesIndex <= $scheduleDesIndex)
                    *   Output 1 > 1 > 1 && 1 <= 2 Result False
                    */
                    if ($ticketDepIndex === false || $ticketDesIndex === false || $scheduleDepIndex === false || $scheduleDesIndex === false
                        || ($ticketDepIndex < $scheduleDesIndex && $ticketDesIndex > $scheduleDepIndex)) {
                        throw ValidationException::withMessages(['seats' => 'One of the selected seats is no longer available. Please select another seat.']);
                    }
                }
            }
            $request->validate([
                'data.*.selected_seatFare' => ['required', 'numeric', 'min:0'],
                'data.*.selected_seatNo' => ['required', 'string', 'max:30'],
                'data.*.selected_seatClass' => ['required', 'integer'],
                'data.*.refund_amount' => ['nullable', 'numeric', 'min:0'],
                'data.*.reason' => ['nullable', 'string', 'max:1000'],
            ]);
            // Never trust old fare, customer, terminal or invoice supplied by a browser.
            $safeData = [];
            foreach ($request->data as $item) {
                $original = $oldTickets->get($item['dataAll']['id']);
                $item = \Illuminate\Support\Arr::only($item, ['selected_seatNo', 'selected_seatClass', 'selected_seatFare',
                    'rescheduleDate', 'rescheduleSchedule', 'newDepartureTime', 'dataDepartureCity', 'dataDestination',
                    'departure_time', 'reason', 'refund_amount', 'overIssueReschedule']);
                $item['overIssueReschedule'] = $item['overIssueReschedule'] ?? 0;
                $item['target_schedule_date'] = $scheduleDetail->schedule_date;
                $item['target_bus_class_id'] = $scheduleDetail->bus_class_id;
                $item['dataAll'] = $original->only(['id', 'company_id', 'terminal_id', 'invoice_id', 'transaction_id', 'seat_no',
                    'seat_fare', 'discount', 'bus_class_id', 'departure_city_id', 'destination_city_id', 'schedule_id',
                    'schedule_details_id', 'schedule_date', 'schedule_time', 'date', 'customer_id', 'gender', 'type']);
                $item['dataCustomer'] = $original->customer_id;
                $item['existingDate'] = $original->date;
                $item['dataSchedule'] = $scheduleDetail->schedule_id;
                $maximumRefund = max(0, round((float) $original->seat_fare - (float) $original->discount - round((float) $item['selected_seatFare']), 2));
                if ((float) ($item['refund_amount'] ?? 0) > $maximumRefund) {
                    throw ValidationException::withMessages(['refund' => 'Refund exceeds the available fare difference for seat ' . $original->seat_no . '.']);
                }
                $safeData[] = $item;
            }
            $request->merge(['data' => $safeData]);
            if ($approvedRequest || \App\Services\TerminalRescheduleService::enabled()) {
                if (Carbon::parse($scheduleDetail->departure_date . ' ' . $scheduleDetail->departure_time)->isPast()
                    || DropSchedule::where('company_id', Auth::user()->company_id)->where('schedule_id', $scheduleDetail->schedule_id)
                        ->where('schedule_date', $scheduleDetail->schedule_date)->where('is_drop', 1)->exists()) {
                    throw ValidationException::withMessages(['schedule' => 'This departure has passed or was dropped. Choose an active future departure.']);
                }
                $seatMap = BusClass::find($scheduleDetail->bus_class_id)->seat_map ?? [];
                if (SeatNumber::canonicalizeMany($selectedNumbers, $seatMap) === null) {
                    throw ValidationException::withMessages(['seats' => 'A selected seat is not in this bus seat map. Refresh and select again.']);
                }
            }
            if (!$approvedRequest) {
                $pending = app(\App\Services\TerminalRescheduleService::class)->submit($request, $oldTickets);
                if ($pending) {
                    DB::commit();
                    return response()->json(['pending' => true, 'reference' => $pending->reference,
                        'message' => 'Reschedule request ' . $pending->reference . ' submitted for approval. Original tickets remain booked; destination seats are not held until approval.']);
                }
            }
            $old_tickets = [];
            $new_tickets = [];
            foreach ($request->data as $key => $item) {
                $ticket = $item['dataAll'];
                if ($item['existingDate'] == $item['rescheduleDate']) {
                    $bookingNo = Ticket::where('date', $item['existingDate'])->latest()->first()->booking_no ?? 0;
                    ++$bookingNo;
                } else {
                    $bookingNo = Ticket::where('date', $item['rescheduleDate'])->latest()->first()->booking_no ?? 0;
                    ++$bookingNo;
                }


                $schedule_time_exact = ScheduleDetail::where(["schedule_id" => $scheduleDetail->schedule_id, "schedule_date" => $scheduleDetail->schedule_date])->first();
                $schedule = Schedule::where('id', $item['newDepartureTime'])->where('company_id', Auth::user()->company_id)->select('id', 'route_id', 'bus_class_id')->with('route:id,name', 'route.fares:id,route_id,departure_city_id,destination_city_id')->first();


                $departure_city_id = $schedule->route->fares->first()->departure_city_id;
                $destination_city_id = $schedule->route->fares->last()->destination_city_id;
                $isPartial = 0;
                if ($item['dataDepartureCity'] != $departure_city_id || $item['dataDestination'] != $destination_city_id) {
                    $isPartial = 1;
                }
                $assignedClosing = $this->closingForTrip(
                    $scheduleDetail->schedule_id,
                    $scheduleDetail->schedule_date,
                    $item['dataDepartureCity'],
                    $item['dataDestination'],
                    $scheduleDetail->departure_time
                );
                if ($item['selected_seatFare'] != $item['dataAll']['seat_fare']) {
                    RescheduleExtraAmount::create([
                        'company_id' => Auth::user()->company_id,
                        'old_ticket_id' => $item['dataAll']['id'],
                        'old_seat_no' => $ticket['seat_no'],
                        'new_seat_no' => $item['selected_seatNo'],
                        'old_seat_class' => $ticket['bus_class_id'],
                        'new_seat_class' => $item['selected_seatClass'],
                        'old_seat_fare' => $ticket['seat_fare'],
                        'new_seat_fare' => $item['selected_seatFare'],
                        'type' => priceDiff($ticket['seat_fare'], $item['selected_seatFare'])['type'],
                        'diff_amount' => priceDiff($ticket['seat_fare'], $item['selected_seatFare'])['diff'],
                        'old_departure_city_id' => $ticket['departure_city_id'],
                        'new_departure_city_id' => $item['dataDepartureCity'],
                        'old_destination_city_id' => $ticket['destination_city_id'],
                        'new_destination_city_id' => $item['dataDestination'],
                        'old_schedule_id' => $ticket['schedule_id'],
                        'new_schedule_id' => $item['dataSchedule'],
                        'old_booking_date' => $ticket['date'],
                        'new_booking_date' => $item['rescheduleDate'],
                    ]);
                }

                $newSeatFare = (int) round((float) $item['selected_seatFare']);
                $savedOldTicket = Ticket::where('company_id', Auth::user()->company_id)
                    ->where('id', $ticket['id'])
                    ->first();
                if (!$savedOldTicket) {
                    DB::rollBack();
                    return response()->json([
                        'errors' => ['Ticket' => ['The original ticket could not be found.']],
                    ], 422);
                }

                $originalPaidFare = (float) $savedOldTicket->seat_fare - (float) ($savedOldTicket->discount ?? 0);
                $maximumRefundAmount = max(0, round($originalPaidFare - $newSeatFare, 2));
                $refundAmount = round((float) ($item['refund_amount'] ?? 0), 2);

                if ($refundAmount < 0 || $refundAmount > $maximumRefundAmount) {
                    DB::rollBack();
                    return response()->json([
                        'errors' => [
                            'Refund Amount' => [
                                'Refund amount must be between 0 and ' . $maximumRefundAmount . ' for seat ' . $ticket['seat_no'] . '.',
                            ],
                        ],
                    ], 422);
                }
                // A refund reduces the value carried forward to the new ticket.
                // Only the unrefunded fare difference remains as an adjustment
                // in the existing discount column.
                $fareAdjustmentDiscount = round($newSeatFare - $originalPaidFare + $refundAmount, 2);

                $newTicket = Ticket::create([
                    'company_id' => Auth::user()->company_id,
                    'departure_city_id' => $item['dataDepartureCity'],
                    'destination_city_id' => $item['dataDestination'],
                    'seat_no' => $item['selected_seatNo'],
                    'terminal_id' => $ticket['terminal_id'],
                    'invoice_id' => $ticket['invoice_id'],
                    'transaction_id' => $ticket['transaction_id'],
                    'ticket_closing_id' => $assignedClosing ? $assignedClosing->id : null,
                    'ticket_merge_id' => $assignedClosing ? $assignedClosing->ticket_merge_id : null,
                    'bus_id' => $assignedClosing ? $assignedClosing->bus_id : null,
                    'bus_class_id' => $scheduleDetail->bus_class_id,
                    'seat_fare' => $newSeatFare,
                    'is_partial' => $isPartial,
                    'booking_no' => $bookingNo,
                    'schedule_date' => $scheduleDetail->schedule_date,
                    'schedule_time' => $scheduleDetail->departure_time,
                    'schedule_time_exact' => $schedule_time_exact->departure_time,
                    'date' => $item['rescheduleDate'],
                    'schedule_details_id' => $scheduleDetail->id,
                    'customer_id' => $item['dataCustomer'],
                    'terminal_name'       => Terminal::find($ticket['terminal_id'])->name,
                    'online_terminal' => Terminal::find($ticket['terminal_id'])->is_online_terminal,
                    'schedule_id' => $item['newDepartureTime'],
                    'route_id' => $schedule->route_id,
                    'remarks' => $item['reason'] ?? "",
                    'gender' => $ticket['gender'],
                    'type' => $oldTickets->get($ticket['id'])->type,
                    'reschedule_type' => $item['overIssueReschedule'],
                    'added_by' => Auth::user()->id,
                    'updated_by' => Auth::user()->id,
                    'discount' => $fareAdjustmentDiscount,
                    'refund_amount' => $refundAmount,
                    'booked_time' => date("Y-m-d H:i:s"),
                ]);
                TicketReschedule::create([
                    'company_id' => Auth::user()->company_id,
                    'old_ticket_id' => $ticket['id'],
                    'new_ticket_id' => $newTicket->id,
                    'schedule_id' => $ticket['schedule_id'],
                    'reSchedule_id' => $item['dataSchedule'],
                    'customer_id' => $ticket['customer_id'],
                    'date' => $ticket['date'],
                    'reschedule_date' => $item['rescheduleDate'],
                    'departure_city_id' => $ticket['departure_city_id'],
                    'reschedule_departure_city_id' => $item['dataDepartureCity'],
                    'reschedule_destination_city_id' => $item['dataDestination'],
                    'destination_city_id' => $ticket['destination_city_id'],
                    'reason' => $item['reason'] ?? null,
                    'added_by' => Auth::user()->id,
                ]);
                $old_ticket = Ticket::where('id', $ticket['id'])->first();
                $eltTicket = TicketELT::where(['company_id' => Auth::user()->company_id, 'ticket_id' => $ticket['id']])->first();
                if ($eltTicket) {
                    $eltTicket->ticket_id = $newTicket->id;
                    $eltTicket->customer_id = $newTicket->customer_id;
                    $eltTicket->departure_city = $newTicket->departure_city_id;
                    $eltTicket->destination_city = $newTicket->destination_city_id;
                    $eltTicket->seat_no = $newTicket->seat_no;
                    $eltTicket->schedule_id = $newTicket->schedule_id;
                    $eltTicket->seat_fare = $newTicket->seat_fare;
                    $eltTicket->date = $newTicket->date;
                    $eltTicket->save();
                }
                $old_ticket->update([
                    'type' => 'reschedule'
                ]);
                $old_tickets[] = $ticket['id'];
                $new_tickets[] = $newTicket->id;
                $old_ticket->delete();
            }
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | rescheduled ticket seat no : " . $ticket['seat_no'] . " to  " . $item['selected_seatNo'] . " | to time : $scheduleDetail->schedule_date $scheduleDetail->departure_time",
                "requested_host" => $request->ip(),
                "company_id" => Auth::user()->company_id
            ]);
            DB::afterCommit(function () use ($old_tickets, $new_tickets) {
                try { ticketRescheduledMessage($old_tickets, $new_tickets); }
                catch (\Throwable $e) { Log::warning('Reschedule notification failed', ['ticket_ids' => $new_tickets]); }
            });
            DB::commit();
            return response()->json(['success' => 'Success', 'new_ticket_ids' => $new_tickets], 200);
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        } finally {
            while (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }
        }
    }

    // public function deleteBooking(Request $request)
    // {
    //     return Ticket::find($request->id)->delete();
    // }

    public function fetchSpecificSchedule(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        if (!$request->date) {
            return "Date is Required";
        }
        $user = Auth::user();
        $companyId = $user->company_id;
        $terminal = \App\Support\BookingTerminalContext::resolve($request->terminal);
        $terminalId = $terminal->id;

        $visibleScheduleIds = ScheduleTerminalVisibility::where(["company_id" => $companyId, "terminal_id" => $terminalId, "visibility" => 1])->pluck("schedule_id");
        $advanceBookingDays = $terminal->advance_booking;

        // Read the synced upcoming copy when covered; keep historical/future fallback.
        // Only schedule discovery uses the copy. Seat state and booking writes stay live.
        $allSchedules = app(UpcomingScheduleService::class)->query($request->date, (int) $companyId)
            ->whereIn("schedule_id", $visibleScheduleIds)
            ->with('schedule')
            ->whereHas('schedule', function ($q) {
                $q->where("hide", 0);
            })
            ->where(['departure_id' => $request->departure_city_id, 'destination_id' => $request->destination_city_id, 'departure_date' => $request->date, 'company_id' => $companyId])
            ->oldest("departure_time")
            ->when($advanceBookingDays != null, function ($q) use ($advanceBookingDays) {
                $q->where("departure_date", '<', now()->addDays($advanceBookingDays)->format("Y-m-d"));
            })
            ->get();

        $routeIds = $allSchedules->pluck('schedule.route_id')->filter()->unique()->values();

        $terminalTimes = TerminalTimeDifference::where('company_id', $companyId)
            ->where('terminal_id', $terminalId)
            ->whereIn('route_id', $routeIds)
            ->get()
            ->keyBy('route_id');

        $visibilities = TerminalVisibility::whereIn('route_id', $routeIds)
            ->where('departure_city_id', $request->departure_city_id)
            ->where('destination_city_id', $request->destination_city_id)
            ->get()
            ->keyBy(function ($visibility) {
                return $visibility->route_id . '-' . $visibility->departure_city_id . '-' . $visibility->destination_city_id;
            });

        foreach ($allSchedules as $key => $single) {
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

            $visibilty = $visibilities->get($single->schedule->route_id . '-' . $single->departure_id . '-' . $single->destination_id);
            if ($user->check_booking_minutes && isset($visibilty->booking_minutes) && $visibilty->booking_minutes >= 0) {

                $bookingTime = strtotime($single->departure_date . ' ' . $single->departure_time) - ($visibilty->booking_minutes * 60);
                $currentTime = strtotime(date("Y-m-d H:i:s"));

                if ($currentTime < $bookingTime) {
                    unset($allSchedules[$key]);
                }
            }
        }
        // return $allSchedules;
        if (checkPermissionButtons("time-lock")) {
            $filteredSchedules = $allSchedules->where("departure_date_time", '>', date("Y-m-d H:i:s", strtotime(date("Y-m-d H:i:s")) - 7200));
            return array_values($filteredSchedules->toArray());
        }
        return $allSchedules;
    }

    public
    function fetchSpecificDestination(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $depart_city = RouteFare::where('departure_city_id', $request->id)->where('company_id', Auth::user()->company_id)->pluck('destination_city_id')->toArray();
        if (Auth::user()->destination_city_ids == "all") {
            $finalArray = $depart_city;
        } else {
            $ids = json_decode(Auth::user()->destination_city_ids);
            $finalArray = array_intersect(array_unique($depart_city), $ids);
        }
        return City::whereIn('id', $finalArray)->where(['company_id' => Auth::user()->company_id, "hide" => 0])->get(['id', 'name']);
    }

    public function fetchSpecificOverIssueSeat(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $ticket = Ticket::where(["company_id" => Auth::user()->company_id, "date" => $request->date, "seat_no" => $request->seat_no, "schedule_id" => $request->schedule_id, "destination_city_id" => $request->destination_id, "departure_city_id" => $request->departure_id])->select('booking_no', 'customer_id', 'gender', 'is_partial', 'type', 'remarks')->first();
        $customer = Customer::where(["company_id" => Auth::user()->company_id, "id" => $ticket->customer_id])->first();
        $ticket = json_decode(json_encode($ticket), true);
        $fare = ["fare" => $request->seat_fare, "seat_no" => $request->seat_no];
        $ticket = array_merge($ticket, $fare);
        $customer = json_decode(json_encode($customer), true);
        return [
            'ticket' => $ticket,
            'customer' => $customer,
        ];
    }

    public function overIssueAddNew(Request $request)
    {
        if (!checkPermissionButtons("overissue-seat")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            $ticket = Ticket::where([
                'company_id' => Auth::user()->company_id,
                'date' => $request->date,
                'schedule_id' => $request->schedule_id,
                'customer_id' => $request->customer_id,
                'departure_city_id' => $request->departure_id,
                'destination_city_id' => $request->destination_id,
                'seat_no' => $request->seat_no,

            ])->first();
            $ticket->update([
                'type' => 'over-issue',
            ]);
            TicketsOverIssue::create([
                'company_id' => Auth::user()->company_id,
                'ticket_id' => $ticket->id,
                'percentage' => $request->percentage,
                'reason' => $request->remarks,
                'added_by' => Auth::user()->id,
            ]);
            $ticket->delete();
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | added seat ($ticket->seat_no) to over issue | time : $ticket->schedule_date $ticket->schedule_time",
                "requested_host" => $request->ip(),
                "company_id" => Auth::user()->company_id
            ]);
            DB::commit();
            return $ticket;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        }
    }

    public
    function getCnic(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        if ($request->status == 'addFormCNIC') {
            $cnic = plainContactAndCnic($request['cnicNumber']);
            return Customer::where('company_id', Auth::user()->company_id)->where('cnic', $cnic)->first();
        }
        if ($request->status == 'addFormContact') {
            return Customer::where('company_id', Auth::user()->company_id)->where('contact', plainContactAndCnic($request['phoneNumber']))->first();
        }
    }

    public
    function getPoints(Request $request)
    {
        if ($request->status == 'addFormCNIC' && $request['cnicNumber']) {
            $cardAssign = CardAssign::where('company_id', Auth::user()->company_id)->where('cnic', plainContactAndCnic($request['cnicNumber']))->first();
            if (!is_null($cardAssign)) {
                if ($cardAssign->expiry_date >= date('Y-m-d')) {
                    return $cardAssign;
                } else {
                    return response()->json(["expiredData" => "Loyalty Card is Expired Please Renew It"], 201);
                }
            }
            return response()->json(["not_found" => "This Customer Dont have loyalty card"], 404);
        }
    }
    function getDiscountCard(Request $request)
    {
        if ($request->status == 'addFormCNIC' && $request['cnicNumber']) {
            $discountCardAssign = DiscountAssign::with('discountCardType')->where('company_id', Auth::user()->company_id)->where('cnic', plainContactAndCnic($request['cnicNumber']))->first();
            if (!is_null($discountCardAssign)) {
                if ($discountCardAssign->expiry_date >= date('Y-m-d')) {
                    return $discountCardAssign;
                } else {
                    return response()->json(["expiredData" => "Loyalty Card is Expired Please Renew It"], 201);
                }
            }
            return response()->json(["not_found" => "This Customer Dont have loyalty card"], 404);
        }
    }

    public
    function usagePoints(Request $request)
    {
        $category = CardAssign::where(['company_id' => Auth::user()->company_id, 'id' => $request->id])->select('card_category_id', 'starting_points')->first();
        $data = CardCategory::where('id', $category->card_category_id)->first(['discount_type', 'flat_discount', 'percentage_discount', 'point_type', 'point_flat', 'point_distance']);
        if ($data->discount_type == 'percentage') {
            return ($data->percentage_discount * $category->starting_points) >= 100 ? 100 . '% Discount' : $data->percentage_discount * $category->starting_points . '% Discount';
        }
        if ($data->discount_type == 'flat') {
            return $data->flat_discount * $category->starting_points . ' Discount In Flat Amount';
        }
    }

    public
    function getTerminals()
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return [
            'terminals' => Terminal::with('city')->where(['company_id' => Auth::user()->company_id, "hide" => 0])->get(),
            'authTerminalId' => Auth::user()->terminal_id ?? 0,
        ];
    }

    // public
    // function detailTicket(Request $request)
    // {
    //     if(!checkPermissionButtons("seat-details"))
    //     {
    //         return response()->json(["Error" => ['You are not authorized to access this url']], 403);
    //     }
    //     return Ticket::with('addedBy', 'customer')->where('company_id', Auth::user()->company_id)
    //         ->whereDate('date', $request->date)
    //         ->where('schedule_id', $request->schedule_id)
    //         ->get();
    // }

    public
    function advanceData(Request $request)
    {
        if (!checkPermissionButtons("seat-details")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $uniqueDate = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->scheduleId,
            'departure_date' => $request->date,
            'departure_id' => $request->departureCity,
            'destination_id' => $request->destinationCity,
            'departure_time' =>  date("H:i:s", strtotime($request->departure_time)),
        ])->first(['schedule_date']);
        $tickets = Ticket::with('scheduleDetail', 'schedule', 'customer', 'company', 'destination_city', 'departure_city', 'busClass', 'added_name')->where('company_id', Auth::user()->company_id)->whereIn('seat_no', $request->seatNO)->where('schedule_id', $request->scheduleId)->where('schedule_date', $uniqueDate->schedule_date)->get()->groupBy('seat_no');
        $checkCustomers = [];
        foreach ($tickets as $key => $single) {
            foreach ($single as $key => $item) {
                $checkCustomers[] = $item->customer_id;
                $item->bookingDate = $item->booked_time ? date('d/m/Y H:i A', strtotime($item->booked_time)) : '---';
            }
        }

        if (count(array_unique($checkCustomers)) == 1) {
            return [
                'showButton' => true,
                'tickets' => $tickets,
            ];
        } else {
            return [
                'showButton' => false,
                'tickets' => $tickets,
            ];
        }
    }

    public
    function getFareClass()
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return FareClass::with('addedBy')->where('company_id', Auth::user()->company_id)->orderBy('id')->get();
    }

    public
    function dropCheck(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $uniqueDate = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->id,
            'departure_date' => $request->date,
            'departure_id' => $request->departureCity,
            'destination_id' => $request->destinationCity,
            'departure_time' =>  date("H:i:s", strtotime($request->departure_time)),
        ])->firstOrFail()->schedule_date;
        $drops = DropSchedule::withTrashed()->with(['drop_by:id,name', 'reactivated_by:id,name'])->where([
            'company_id' => Auth::user()->company_id,
            'schedule_date' => $uniqueDate,
            'schedule_id' => $request->id,
            'is_drop' => 1,
        ])->orderBy('created_at')->orderBy('id')->get();
        $found = $drops->first(fn ($drop) => !$drop->trashed());
        $first = $drops->first();
        $history = [];
        foreach ($drops as $index => $drop) {
            $history[] = [
                'key' => $drop->id . '-drop',
                'action' => $index === 0 ? 'First drop' : 'Dropped again',
                'at' => $drop->created_at ? $drop->created_at->format('Y-m-d H:i:s') : null,
                'at_display' => $drop->created_at ? $drop->created_at->format('d-M-Y h:i A') : 'Not recorded',
                'by' => optional($drop->drop_by)->name ?: 'Not recorded',
                'reason' => $drop->reason,
            ];
            if ($drop->trashed()) {
                $history[] = [
                    'key' => $drop->id . '-reactivate',
                    'action' => 'Reactivated',
                    'at' => $drop->deleted_at->format('Y-m-d H:i:s'),
                    'at_display' => $drop->deleted_at->format('d-M-Y h:i A'),
                    'by' => optional($drop->reactivated_by)->name ?: 'Not recorded',
                    'reason' => null,
                ];
            }
        }

        if ($found) {
            // Reverting soft-deletes the drop; each new drop has its own creation time.
            // Do not use the departure date or updated_at as the drop timestamp.
            $found->dropped_at_display = $found->created_at
                ? $found->created_at->format('d-M-Y h:i A') : null;
        }

        return [
            "checkDrop" => $found,
            'firstDrop' => $first ? [
                'by' => optional($first->drop_by)->name ?: 'Not recorded',
                'at_display' => $first->created_at ? $first->created_at->format('d-M-Y h:i A') : 'Not recorded',
            ] : null,
            'dropHistory' => collect($history)->sortBy('at')->values(),
        ];
    }


    public
    function checkAssignedBus(Request $request)
    {
        $departureTime = ScheduleDetail::where([
            "schedule_id" => $request->scheduleId,
            "departure_id" => $request->departureCity,
            "destination_id" => $request->destinationCity,
            "departure_date" => $request->date,
            "company_id" => Auth::user()->company_id
        ])->first();
        if ($departureTime && $this->hasAssignedBus($departureTime->schedule_id, $departureTime->schedule_date)) {
            return response()->json([], 200);
        } else {
            return response()->json([], 204);
        }
    }

    public
    function fetchELTDetails(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $uniqueDate = ScheduleDetail::where("departure_id", $request->departureCity)
            ->where("destination_id", $request->destinationCity)
            ->where('schedule_id', $request->id)
            ->where('departure_date', $request->date)
            ->where('company_id', Auth::user()->company_id)
            ->first();
        $tickets = Ticket::where("schedule_date", $uniqueDate->schedule_date)->where("schedule_id", $uniqueDate->schedule_id)->pluck("id");
        $eltTickets = TicketELT::with('customer:id,name')->whereIn("ticket_id", $tickets)->get();
        if ($eltTickets) {
            return $eltTickets;
        } else {
            return response()->json([], 204);
        }
    }

    public
    function terminalSeats(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $seats = \App\Support\BookingTerminalContext::resolve($request->terminal_id)->available_seats;
        if (!is_null($seats) && Auth::user()->check_allowed_seats == 1) {
            if (strpos($seats, '-') !== false) {
                $rangeSeats = explode("|", str_replace(',', '|', $seats));
                $output = [];
                foreach ($rangeSeats as $range) {
                    $parts = explode("-", $range);
                    $start = intval($parts[0]);
                    $end = intval($parts[1]);
                    for ($i = $start; $i <= $end; $i++) {
                        $output[] = (int)str_pad($i, 2, "0", STR_PAD_LEFT);
                    }
                }
                return array_unique($output);
            }
            $arrays = explode(",", $seats);
            $seats = [];
            foreach ($arrays as $item) {
                $seats[] = (int)$item;
            }
            return $seats;
        }
        return response()->json([], 204);
    }

    public function selected(Request $request)
    {

        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        if (!$request->departureCity || !$request->destinationCity || !$request->date) {
            echo "Error";
            return [];
        }
        $request->merge(['dropTerminal' => \App\Support\BookingTerminalContext::resolve($request->dropTerminal)->id]);
        $detailQuery = ScheduleDetail::with("bus_class:id,name,seat_map")->where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->id,
            'departure_date' => $request->date,
            'departure_id' => $request->departureCity,
            'destination_id' => $request->destinationCity,
        ]);
        // The dropdown identifies a specific dated departure. Resolve that stable
        // row ID first; its displayed time can lag a fare-table travel-time edit.
        $scheduleDetail = $request->filled('schedule_detail_id')
            ? (clone $detailQuery)->whereKey($request->schedule_detail_id)->first()
            : $detailQuery->where('departure_time', date("H:i:s", strtotime($request->departure_time)))->first();
        if (!$scheduleDetail || !$scheduleDetail->bus_class) {
            return response()->json([
                'errors' => ['Schedule' => ['The selected schedule or its bus class could not be found.']],
            ], 422);
        }
        // Getting Already Booked Tickets
        $tickets = app(\App\Services\BookedTicketsForDeparture::class)->query($scheduleDetail)
            ->with('departure_city', 'destination_city', 'schedule', 'customer', 'company', 'addedBy', 'updated_name')
            ->get();
        $terminalNames = Terminal::withTrashed()
            ->whereIn('id', $tickets->pluck('terminal_id')->filter()->unique())
            ->pluck('name', 'id');
        $ticketSeatNumbers = $tickets->pluck('seat_no')->toArray();
        $normalizedTicketSeatNumbers = array_map([SeatNumber::class, 'normalize'], $ticketSeatNumbers);
        $schedule = Schedule::where('id', $request->id)
            ->where('company_id', Auth::user()->company_id)
            ->select('id', 'route_id', 'bus_class_id', 'time', 'discount_id', 'surcharge_id')
            ->with('route:id,name', 'route.fares:id,route_id,departure_city_id,destination_city_id')
            ->first();
        $scheduleDiscount = Discount::where('id', $schedule->discount_id)
            ->where('is_active', 1)
            ->whereHas("discount_terminals", function ($q) use ($request) {
                $q->where("terminal_id", $request->dropTerminal);
            })
            ->first();
        $scheduleSurcharge = Surcharge::where('id', $schedule->surcharge_id)->where('is_active', 1)->first();
        $fareForAllClasses = FareTable::where('from_city_id', $request->departureCity)->where('to_city_id', $request->destinationCity)
            ->where('company_id', Auth::user()->company_id)
            ->get()->unique('fare_class');
        // getting cities sequence for checking which city will be after other one
        $lastFare = $schedule->route->fares->last();
        $allFaresOfRoute = $schedule->route->fares->unique('departure_city_id')->pluck('departure_city_id')->toArray();
        array_push($allFaresOfRoute, $lastFare->destination_city_id);
        $fareClasses = FareClass::where('company_id', Auth::user()->company_id)->get();
        if (count($fareClasses) != count($fareForAllClasses)) {
            return response()->json([
                "errors" => [
                    "Fare Error" => ["Please Fill the Fare Table Completely First ( For All Fare Classes ) !!!"]
                ]
            ], 422);
        }
        //        //Apply terminal discount
        $terminalDiscount = TerminalDiscount::where(["terminal_id" => $request->dropTerminal ?? 0, "route_id" => $schedule->route_id])->where('start_date', '<=', $request->date)
            ->where('end_date', '>=', $request->date)->first();

        // A bus-class layout can omit seat numbers that were present when tickets
        // were sold. Keep those occupied seats in the returned map so changing the
        // layout never makes an existing ticket disappear from Booking.
        $seatMap = $scheduleDetail->bus_class->seat_map;
        $layoutSeatNumbers = [];
        foreach ($seatMap as $seatRow) {
            foreach ($seatRow as $seatColumn) {
                if (isset($seatColumn['seatNo'])) {
                    $layoutSeatNumbers[] = SeatNumber::normalize($seatColumn['seatNo']);
                }
            }
        }

        $missingSeatColumns = [];
        foreach ($tickets->unique(function ($ticket) {
            return SeatNumber::normalize($ticket->seat_no);
        }) as $ticket) {
            if (!in_array(SeatNumber::normalize($ticket->seat_no), $layoutSeatNumbers, true)) {
                $missingSeatColumns[] = [
                    'seatNo' => $ticket->seat_no,
                    'class' => $ticket->bus_class_id,
                    'reserved' => true,
                    'selected' => false,
                    'historical_ticket' => true,
                ];
            }
        }

        if (!empty($missingSeatColumns)) {
            $columnsPerRow = max(1, collect($seatMap)->map(function ($row) {
                return count($row);
            })->max() ?? 1);

            foreach (array_chunk($missingSeatColumns, $columnsPerRow) as $missingSeatRow) {
                $seatMap[] = $missingSeatRow;
            }
        }

        // Looping Through the seats of the bus
        foreach ($seatMap as $i => $iValue) {
            foreach ($iValue as $j => $column) {
                // adding fare to each seat
                if ($column['reserved']) {
                    $data = $fareForAllClasses->where('fare_class', $column['class'])->first();
                    // Seats carried over from the previous bus layout already
                    // have their sold fare on the ticket. Their old fare class
                    // may not exist in the new layout's fare table.
                    if (!$data && !empty($column['historical_ticket'])) {
                        $data = (object) ['fare' => 0];
                    } elseif (!$data) {
                        return response()->json([
                            'errors' => [
                                'Fare Error' => ['A fare is not configured for one of the selected bus class seat types.'],
                            ],
                        ], 422);
                    }
                    $seatMap[$i][$j]['fare'] = (int)$data->fare;
                    if ($scheduleDiscount) {
                        if ($scheduleDiscount->type == "percentage") {
                            $number = $scheduleDiscount->percentage / 100;
                            $percentage = (int)$data->fare * $number;
                            $seatMap[$i][$j]['fare'] = round((int)$data->fare - $percentage);
                        } else {
                            $seatMap[$i][$j]['fare'] = (int)$data->fare - (int)$scheduleDiscount->flat;
                        }
                    }
                    if ($terminalDiscount) {
                        $tdiscount = ((int)$data->fare / 100) * (float)$terminalDiscount->discount;
                        $seatMap[$i][$j]['fare'] = $seatMap[$i][$j]['fare'] - $tdiscount;
                    }
                    if ($scheduleSurcharge) {
                        if ($scheduleSurcharge->type == "percentage") {
                            $number = $scheduleSurcharge->percentage / 100;
                            $percentage = (int)$data->fare * $number;
                            $seatMap[$i][$j]['fare'] = round($seatMap[$i][$j]['fare'] + $percentage);
                        } else {
                            $seatMap[$i][$j]['fare'] += (int)$scheduleSurcharge->flat;
                        }
                    }
                }
                $result = isset($column['seatNo'])
                    ? array_search(SeatNumber::normalize($column['seatNo']), $normalizedTicketSeatNumbers, true)
                    : false;
               if ($result !== false) {   /*&& $leavingIn30Min != true*/

    $ticket = $tickets[$result] ?? [];

    $seatMap[$i][$j]['id'] = $ticket['id'] ?? null;
    $seatMap[$i][$j]['gender'] = $ticket['gender'] ?? null;
    $seatMap[$i][$j]['partial'] = $ticket['is_partial'] ?? 0;
    $seatMap[$i][$j]['type'] = $ticket['type'] ?? null;
    $seatMap[$i][$j]['terminal'] = $ticket['terminal_id'] ?? null;
    $seatMap[$i][$j]['remarks'] = $ticket['remarks'] ?? 'N/A';

    $seatMap[$i][$j]['customer_cnic'] = $ticket['customer']['cnic'] ?? 'N/A';
    $seatMap[$i][$j]['customer_name'] = $ticket['customer']['name'] ?? 'N/A';
    $seatMap[$i][$j]['customer_phone'] = $ticket['customer']['contact'] ?? 'N/A';

    $seatMap[$i][$j]['seat_fare'] = ($ticket['seat_fare'] ?? 0) - ($ticket['discount'] ?? 0);
    $seatMap[$i][$j]['online_terminal'] = $ticket['online_terminal'] ?? null;
    $seatMap[$i][$j]['terminal_name'] = $terminalNames->get($ticket['terminal_id'] ?? null)
        ?? $ticket['terminal_name']
        ?? 'N/A';
    $seatMap[$i][$j]['booked_by'] = $ticket['updated_name']['name'] ?? 'N/A';

    $seatMap[$i][$j]['departure_city_name'] = $ticket['departure_city']['name'] ?? 'N/A';
    $seatMap[$i][$j]['destination_city_name'] = $ticket['destination_city']['name'] ?? 'N/A';

    $fareClass = $fareClasses->where('id', $column['class'] ?? null)->first();
    $seatMap[$i][$j]['class_name'] = $fareClass->name ?? 'N/A';

    $seatMap[$i][$j]['fare'] = 0;

    if (($ticket['is_partial'] ?? 0) == 1) {

        $resultPartials = isset($column['seatNo'])
            ? array_keys($normalizedTicketSeatNumbers, SeatNumber::normalize($column['seatNo']), true)
            : [];

        foreach ($resultPartials as $singlePartial) {

            $partialTicket = $tickets[$singlePartial] ?? [];

            $seatMap[$i][$j]['id'] = $partialTicket['id'] ?? null;
            $seatMap[$i][$j]['gender'] = $partialTicket['gender'] ?? null;
            $seatMap[$i][$j]['partial'] = $partialTicket['is_partial'] ?? 0;
            $seatMap[$i][$j]['type'] = $partialTicket['type'] ?? null;
            $seatMap[$i][$j]['terminal'] = $partialTicket['terminal_id'] ?? null;
            $seatMap[$i][$j]['remarks'] = $partialTicket['remarks'] ?? 'N/A';

            $seatMap[$i][$j]['customer_cnic'] = $partialTicket['customer']['cnic'] ?? 'N/A';
            $seatMap[$i][$j]['customer_name'] = $partialTicket['customer']['name'] ?? 'N/A';
            $seatMap[$i][$j]['customer_phone'] = $partialTicket['customer']['contact'] ?? 'N/A';

            $seatMap[$i][$j]['seat_fare'] = ($partialTicket['seat_fare'] ?? 0) - ($partialTicket['discount'] ?? 0);
            $seatMap[$i][$j]['online_terminal'] = $partialTicket['online_terminal'] ?? null;
            $seatMap[$i][$j]['terminal_name'] = $terminalNames->get($partialTicket['terminal_id'] ?? null)
                ?? $partialTicket['terminal_name']
                ?? 'N/A';
            $seatMap[$i][$j]['booked_by'] = $partialTicket['updated_name']['name'] ?? 'N/A';

            $seatMap[$i][$j]['departure_city_name'] = $partialTicket['departure_city']['name'] ?? 'N/A';
            $seatMap[$i][$j]['destination_city_name'] = $partialTicket['destination_city']['name'] ?? 'N/A';

            $seatMap[$i][$j]['class_name'] = $fareClass->name ?? 'N/A';
            $seatMap[$i][$j]['fare'] = 0;

            $requestDepartureIndex = array_search($request->departureCity, $allFaresOfRoute, false);
            $requestDestinationIndex = array_search($request->destinationCity, $allFaresOfRoute, false);
            $ticketDepartureIndex = array_search($partialTicket['departure_city_id'] ?? null, $allFaresOfRoute, false);
            $ticketDestinationIndex = array_search($partialTicket['destination_city_id'] ?? null, $allFaresOfRoute, false);

            if (
                $requestDepartureIndex === false ||
                $requestDestinationIndex === false ||
                $ticketDepartureIndex === false ||
                $ticketDestinationIndex === false
            ) {
                continue;
            }

            $before = (
                $requestDepartureIndex < $ticketDepartureIndex &&
                $requestDepartureIndex < $ticketDestinationIndex &&
                $requestDestinationIndex <= $ticketDepartureIndex &&
                $requestDestinationIndex < $ticketDestinationIndex
            );

            $after = (
                $requestDepartureIndex > $ticketDepartureIndex &&
                $requestDepartureIndex >= $ticketDestinationIndex &&
                $requestDestinationIndex > $ticketDepartureIndex &&
                $requestDestinationIndex > $ticketDestinationIndex
            );

            if ($before || $after) {
                unset(
                    $seatMap[$i][$j]['partial'],
                    $seatMap[$i][$j]['type'],
                    $seatMap[$i][$j]['gender']
                );
            } else {
                break;
            }

            $seatMap[$i][$j]['departure_city'] = $partialTicket['departure_city']['name'] ?? 'N/A';
            $seatMap[$i][$j]['destination_city'] = $partialTicket['destination_city']['name'] ?? 'N/A';
        }
    }
}
                if (isset($column['class'])) {
                    $class = $fareClasses->where('id', $column['class'])->first();
                    $seatMap[$i][$j]['color'] = $class ? $class->color : '';
                    $seatMap[$i][$j]['class_name'] = $class ? $class->name : 'N/A';
                    if ($class && $class->is_active == 0) {
                        return response()->json([
                            "errors" => [
                                "Fare Error" => ["This Bus Class Includes a Class Which isn't Active Please Active That Class First !!!"]
                            ]
                        ], 422);
                    }
                    if ($class && empty($column['historical_ticket'])) {
                        $fare = (int)$fareForAllClasses->where('fare_class', $class->id)->first()->fare;
                        $seatMap[$i][$j]['fare'] = $fare;
                        if ($scheduleDiscount) {
                            if ($scheduleDiscount->type == "percentage") {
                                $number = $scheduleDiscount->percentage / 100;
                                $percentage = $fare * $number;
                                $seatMap[$i][$j]['fare'] = round($fare - $percentage);
                            } else {
                                $seatMap[$i][$j]['fare'] = $fare - (int)$scheduleDiscount->flat;
                            }
                        }
                        if ($terminalDiscount) {
                            $tdiscount = ((int)$fare / 100) * (float)$terminalDiscount->discount;
                            $seatMap[$i][$j]['fare'] = $seatMap[$i][$j]['fare'] - $tdiscount;
                        }
                        if ($scheduleSurcharge) {
                            if ($scheduleSurcharge->type == "percentage") {
                                $number = $scheduleSurcharge->percentage / 100;
                                $percentage = $fare * $number;
                                $seatMap[$i][$j]['fare'] = round($seatMap[$i][$j]['fare'] + $percentage);
                            } else {
                                $seatMap[$i][$j]['fare'] += (int)$scheduleSurcharge->flat;
                            }
                        }
                        // check if any discount/surcharge apply then it should apply custom round other wise show fix fare
                        if ($fare != $seatMap[$i][$j]['fare']) {
                            $seatMap[$i][$j]['fare'] = customRound($seatMap[$i][$j]['fare'] ?? 0);
                        }
                    }
                }
                unset($seatMap[$i][$j]['historical_ticket']);
            }
        }
        // A bus class can be changed for one dated service without changing the
        // master schedule. Return the class from that dated schedule detail so
        // its id/name and seat map always describe the same layout.
        $quotaPreview = app(ScheduleQuotaService::class)->preview($scheduleDetail, $tickets, $seatMap);
        $schedule->quota = $quotaPreview['quota'];
        $schedule->departure_passenger_summary = app(PassengerSummaryService::class)->byDepartureCity($tickets);
        $scheduleDetail->bus_class->seat_map = app(\App\Services\ScheduleQuotaDiscountService::class)->preview($scheduleDetail, $tickets, $quotaPreview['seat_map'], Auth::user(), $request->dropTerminal);
        $schedule->setRelation('bus_class', $scheduleDetail->bus_class);
        $schedule->selected_departure_time = $scheduleDetail->departure_time;
        $assignedBus = $this->assignedBus($scheduleDetail->schedule_id, $scheduleDetail->schedule_date);
        $schedule->bus_no = $assignedBus ? $assignedBus->bus_number : "N/A";
        unset($schedule->route);
        $schedule->auth_terminal = Auth::user()->terminal;
        return $schedule;
    }

    public function fixLoadedTicketSchedule(Request $request)
    {
        if (!checkPermissionButtons("assign-bus")) {
            return response()->json(["Error" => ['You are not authorized to perform this action']], 403);
        }

        $validated = $request->validate([
            'id' => ['required', 'integer'],
            'date' => ['required', 'date'],
            'departureCity' => ['required', 'integer'],
            'destinationCity' => ['required', 'integer', 'different:departureCity'],
            'departure_time' => ['required'],
            'ticket_ids' => ['required', 'array', 'min:1', 'max:200'],
            'ticket_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $companyId = Auth::user()->company_id;
        $selectedDetail = ScheduleDetail::where([
            'company_id' => $companyId,
            'schedule_id' => $validated['id'],
            'departure_date' => $validated['date'],
            'departure_id' => $validated['departureCity'],
            'destination_id' => $validated['destinationCity'],
            'departure_time' => date('H:i:s', strtotime($validated['departure_time'])),
        ])->first();

        if (!$selectedDetail) {
            return response()->json([
                'errors' => ['schedule' => ['The selected schedule detail could not be found. Nothing was changed.']],
            ], 422);
        }

        DB::beginTransaction();
        try {
            $tickets = Ticket::where('company_id', $companyId)
                ->where('schedule_id', $selectedDetail->schedule_id)
                ->whereDate('schedule_date', $selectedDetail->schedule_date)
                ->whereIn('id', $validated['ticket_ids'])
                ->lockForUpdate()
                ->get([
                    'id', 'departure_city_id', 'destination_city_id',
                    'date', 'schedule_date', 'schedule_time', 'schedule_time_exact',
                ]);

            if ($tickets->count() !== count($validated['ticket_ids'])) {
                DB::rollBack();
                return response()->json([
                    'errors' => ['tickets' => ['Some selected tickets no longer belong to the loaded seat map. Nothing was changed.']],
                ], 422);
            }

            $serviceDetails = ScheduleDetail::where('company_id', $companyId)
                ->where('schedule_id', $selectedDetail->schedule_id)
                ->whereDate('schedule_date', $selectedDetail->schedule_date)
                ->orderBy('id')
                ->get([
                    'id', 'departure_id', 'destination_id', 'departure_date',
                    'departure_time', 'schedule_date',
                ]);

            $detailMap = $serviceDetails->keyBy(function ($detail) {
                return $detail->departure_id . ':' . $detail->destination_id;
            });
            $serviceStart = $serviceDetails->first();

            if (!$serviceStart) {
                DB::rollBack();
                return response()->json([
                    'errors' => ['schedule' => ['The selected service has no schedule details. Nothing was changed.']],
                ], 422);
            }

            $repairs = [];
            foreach ($tickets as $ticket) {
                $detail = $detailMap->get($ticket->departure_city_id . ':' . $ticket->destination_city_id);

                if (!$detail) {
                    DB::rollBack();
                    return response()->json([
                        'errors' => [
                            'tickets' => ["Ticket {$ticket->id} could not be matched to the updated schedule. Nothing was changed."],
                        ],
                    ], 422);
                }

                $repairs[$ticket->id] = [
                    'date' => $detail->departure_date,
                    'schedule_date' => $detail->schedule_date,
                    'schedule_time' => $detail->departure_time,
                    'schedule_time_exact' => $serviceStart->departure_time,
                ];
            }

            $updated = 0;
            foreach ($tickets as $ticket) {
                $repair = $repairs[$ticket->id];
                $hasChanges = (string) $ticket->date !== (string) $repair['date']
                    || (string) $ticket->schedule_date !== (string) $repair['schedule_date']
                    || (string) $ticket->schedule_time !== (string) $repair['schedule_time']
                    || (string) $ticket->schedule_time_exact !== (string) $repair['schedule_time_exact'];

                if (!$hasChanges) {
                    continue;
                }

                DB::table('tickets')->where('id', $ticket->id)->update($repair);
                $updated++;
            }

            ActivityLog::create([
                'activity_by' => Auth::user()->id,
                'message' => Auth::user()->name
                    . " | fixed schedule date/time for {$updated} of {$tickets->count()} loaded tickets"
                    . " | schedule {$selectedDetail->schedule_id} service {$selectedDetail->schedule_date}",
                'requested_host' => $request->ip(),
                'company_id' => $companyId,
            ]);

            DB::commit();

            return response()->json([
                'message' => $updated > 0
                    ? "{$updated} ticket schedule(s) fixed successfully."
                    : 'All loaded tickets already have the correct schedule date and time.',
                'checked' => $tickets->count(),
                'updated' => $updated,
            ]);
        } catch (\Throwable $error) {
            DB::rollBack();
            Log::error('Unable to fix loaded ticket schedules', [
                'company_id' => $companyId,
                'schedule_id' => $validated['id'],
                'error' => $error->getMessage(),
            ]);

            return response()->json([
                'errors' => ['tickets' => ['Unable to fix ticket schedules. Nothing was changed.']],
            ], 422);
        }
    }

    public function dropSchedule(Request $request)
    {
        if (!checkPermissionButtons("drop-schedule")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            $scheduleDetail = ScheduleDetail::where([
                'company_id' => Auth::user()->company_id,
                'schedule_id' => $request->schedule_id,
                'departure_date' => $request->date,
                'departure_id' => $request->departure_city_id,
                'destination_id' => $request->destination_city_id,
            ])->first();

            $tickets = Ticket::where([
                'company_id' => Auth::user()->company_id,
                'schedule_id' => $request->schedule_id,
                'schedule_date' => $scheduleDetail->schedule_date,
            ])->first();
            $old = DropSchedule::where([
                'company_id' => Auth::user()->company_id,
                'date' => $request->date,
                'schedule_date' => $scheduleDetail->schedule_date,
                'schedule_id' => $request->schedule_id,
            ])->first();

            if (isset($tickets) && $tickets->ticket_closing_id != null) {
                TicketClosingMember::where([
                    'company_id' => Auth::user()->company_id,
                    'ticket_closing_id' => $tickets->ticket_closing_id,
                ])->delete();


                $merge = TicketClosing::where([
                    'company_id' => Auth::user()->company_id,
                    'id' => $tickets->ticket_closing_id,
                ])->first();

                if ($merge) {
                    TicketClosing::where([
                        'company_id' => Auth::user()->company_id,
                        'id' => $tickets->ticket_closing_id,
                    ])->delete();

                    $mergeRecord = TicketClosingMerge::find($merge->ticket_merge_id);
                    if ($mergeRecord->schedule_complete == 1) {
                        TicketClosingMerge::where([
                            'company_id' => Auth::user()->company_id,
                            'id' => $merge->ticket_merge_id,
                        ])->update([
                            "schedule_complete" => 0,
                            "schedule_return_date" => null,
                        ]);
                    } else {
                        $mergeRecord->delete();
                    }
                }
            }
            if (!$old) {
                DropSchedule::create([
                    'company_id' => Auth::user()->company_id,
                    'terminal_id' => Auth::user()->terminal_id,
                    'date' => $request->date,
                    'schedule_date' => $scheduleDetail->schedule_date,
                    'schedule_id' => $request->schedule_id,
                    'added_by' => Auth::user()->id,
                    'is_drop' => 1,
                    'reason' => $request->reason,
                ]);
                ActivityLog::create([
                    "activity_by" => Auth::user()->id,
                    "message" => Auth::user()->name . " | dropped schedule | time : $scheduleDetail->schedule_date $scheduleDetail->departure_time",
                    "requested_host" => $request->ip(),
                    "company_id" => Auth::user()->company_id
                ]);
                DB::commit();
                return response()->json(['success' => 'Success'], 200);
            }
            DB::commit();
            return response()->json(["errors" => ["Error" => ["This Schedule is already Closed"]]], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        }
    }
    public function revertDropSchedule(Request $request)
    {
        if (!checkPermissionButtons("drop-schedule")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            $scheduleDetail = ScheduleDetail::where([
                'company_id' => Auth::user()->company_id,
                'schedule_id' => $request->schedule_id,
                'departure_date' => $request->date,
                'departure_id' => $request->departure_city_id,
                'destination_id' => $request->destination_city_id,
            ])->first();
            $dropIds = DropSchedule::where([
                'company_id' => Auth::user()->company_id,
                'schedule_date' => $scheduleDetail->schedule_date,
                'schedule_id' => $request->schedule_id,
                'is_drop' => 1,
            ])->lockForUpdate()->pluck('id');
            // Preserve who reactivated this specific drop, alongside deleted_at.
            // Legacy reactivations have no directly linked actor and remain unknown.
            DropSchedule::whereIn('id', $dropIds)->update(['updated_by' => Auth::user()->id]);
            DropSchedule::whereIn('id', $dropIds)->delete();
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | revert schedule | time : $scheduleDetail->schedule_date $scheduleDetail->departure_time",
                "requested_host" => $request->ip(),
                "company_id" => Auth::user()->company_id
            ]);
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        }
    }

    public
    function getClosingData(Request $request)
    {
        if (!checkPermissionButtons("assign-bus")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $scheduleDetail = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->scheduleId,
            'departure_date' => $request->date,
            'departure_id' => $request->departureCity,
            'destination_id' => $request->destinationCity,
            'departure_time' =>  date("H:i:s", strtotime($request->departure_time)),
        ])->first();

        if (!$scheduleDetail) {
            return response()->json([
                "errors" => [
                    "Schedule Error" => ["The selected schedule departure could not be found."]
                ]
            ], 422);
        }

        $uniqueDate = $scheduleDetail->schedule_date;

        $schedule = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->scheduleId,
            'schedule_date' => $uniqueDate,
        ])
            ->with("schedule.route:id,name")
            ->first();

        // if already assign
        $checkAssign = TicketClosing::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->scheduleId,
            'schedule_date' => $uniqueDate,
        ])
            ->with("members")
            ->first();

        $infoData = (object)[];
        $infoData->schedule = date("m/d/Y h:i A", strtotime("$schedule->schedule_date $schedule->departure_time")) . ' - ' . $schedule->schedule->name;
        $infoData->ticket_closing_id = $checkAssign ? $checkAssign->id : '';
        $infoData->merge_id = $checkAssign ? $checkAssign->ticket_merge_id : '';
        $infoData->alreadyAssigned = $checkAssign ? 1 : 0;
        $infoData->schedule_date = $schedule->schedule_date;
        $infoData->schedule_id = $schedule->schedule_id;
        $infoData->route_name = $schedule->schedule->route->name;
        $infoData->description = $checkAssign ? $checkAssign->description : '';
        $infoData->bus = $checkAssign ? $checkAssign->bus_id : '';
        $infoData->bus_no = $checkAssign ? Bus::find($checkAssign->bus_id)->bus_number : 'N/A';
        $infoData->drivers = $checkAssign ? $checkAssign->members->where("type", 1)->pluck('user_id') : [];
        $infoData->hosts = $checkAssign ? $checkAssign->members->where("type", 2)->pluck('user_id') : [];
        $infoData->terminal_id = $checkAssign ? $checkAssign->terminal_id : '';
        $buses = Bus::where('company_id', Auth::user()->company_id)->orderBy('id')->get();
        $hosts = Employee::where(['employee_type' => 2, 'company_id' => Auth::user()->company_id, "hide" => 0, "status" => "w"])->orderBy('id')->where("user_id", '!=', 0)->get(["user_id", "name", "cnic"]);
        $drivers = Employee::where(['employee_type' => 1, 'company_id' => Auth::user()->company_id, "hide" => 0, "status" => "w"])->orderBy('id')->get(["id", "user_id", "name", "cnic"]);
        $terminals = Terminal::where([
            'company_id' => Auth::user()->company_id,
            'is_online_terminal' => 0,
            'hide' => 0,
        ])->orderBy('name')->get(['id', 'name']);

        $data = [
            "buses" => $buses,
            "hosts" => $hosts,
            "drivers" => $drivers,
            "terminals" => $terminals,
            "infoData" => $infoData,
        ];
        return $data;
    }

    public
    function getBusClasses(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $bus_classes =  BusClass::with('addedBy')->orderBy('id')->where(['company_id' => Auth::user()->company_id, "hide" => 0])->get();

        $data = [
            "bus_classes" => $bus_classes,
        ];
        return $data;
    }

    function updateBusClass(Request $request)
    {
        if (!checkPermissionButtons("bus-class")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $validated = $request->validate([
            'id' => ['required', 'integer'],
            'date' => ['required', 'date'],
            'departureCity' => ['required', 'integer'],
            'destinationCity' => ['required', 'integer', 'different:departureCity'],
            'departure_time' => ['required'],
            'bus_class' => ['required', 'integer'],
        ]);

        try {
            $busClassExists = BusClass::where('company_id', Auth::user()->company_id)
                ->where('id', $validated['bus_class'])
                ->where('hide', 0)
                ->exists();

            if (!$busClassExists) {
                return response()->json([
                    'errors' => ['Bus Class' => ['The selected bus class is not available.']],
                ], 422);
            }

            $scheduleDetail = ScheduleDetail::where([
                'company_id' => Auth::user()->company_id,
                'schedule_id' => $validated['id'],
                'departure_date' => $validated['date'],
                'departure_id' => $validated['departureCity'],
                'destination_id' => $validated['destinationCity'],
                'departure_time' => date("H:i:s", strtotime($validated['departure_time'])),
            ])->first();

            if (!$scheduleDetail) {
                return response()->json([
                    'errors' => ['Schedule' => ['The selected schedule detail was not found.']],
                ], 422);
            }

            $updated = ScheduleDetail::where([
                'company_id' => Auth::user()->company_id,
                'schedule_id' => $scheduleDetail->schedule_id,
                'schedule_date' => $scheduleDetail->schedule_date,
            ])->update([
                'bus_class_id' => $validated['bus_class'],
            ]);

            return response()->json([
                'message' => 'Bus class updated successfully.',
                'updated_schedule_details' => $updated,
            ]);
        } catch (\Exception $e) {
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        }
    }

    public
    function bookingElt(Request $request)
    {
        if (!checkPermissionButtons("add-elt")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            if (is_null(Auth::user()->terminal_id)) {
                return response()->json(["errors" => ["Booking Error" => ["Some Error Occur, Please Refresh The page, If Error Still Occurs Please Contact to Your IT-Team"]]], 422);
            }
            $ticket = Ticket::where([
                'company_id' => Auth::user()->company_id,
                'date' => $request->date,
                'schedule_id' => $request->schedule_id,
                'customer_id' => $request->customer_id,
                'departure_city_id' => $request->departure_id,
                'destination_city_id' => $request->destination_id,
                'seat_no' => $request->seat_no,
            ])->first();
            $old = TicketELT::where([
                'company_id' => Auth::user()->company_id,
                'ticket_id' => $ticket->id,
                'customer_id' => $request->customer_id,
                'schedule_id' => $request->schedule_id,
                'date' => $request->date,
            ])->first();

            if (!$old && $request->alreadyExist !== 0) {
                $ticketElt = TicketELT::create([
                    'company_id' => Auth::user()->company_id,
                    'ticket_id' => $ticket->id,
                    'customer_id' => $request->customer_id,
                    'departure_city' => $request->departure_id,
                    'destination_city' => $request->destination_id,
                    'schedule_id' => $request->schedule_id,
                    'seat_no' => $request->seat_no,
                    'date' => $request->date,
                    'elt_price' => $request->totalPrice,
                    'seat_fare' => $request->singleFare,
                    'elt_weight' => $request->eltWeight,
                    'elt_description' => $request->eltDescription,
                    'added_by' => Auth::user()->id,
                ]);
                ActivityLog::create([
                    "activity_by" => Auth::user()->id,
                    "message" => Auth::user()->name . " | stored elt against seat no ($request->seat_no) | time : $ticket->schedule_date $ticket->schedule_time",
                    "requested_host" => $request->ip(),
                    "company_id" => Auth::user()->company_id
                ]);

                DB::commit();
                return $ticketElt;
            } else {
                $old->update([
                    'elt_price' => $request->totalPrice,
                    'elt_weight' => $request->eltWeight,
                    'elt_description' => $request->eltDescription,
                    'updated_by' => Auth::user()->company_id,
                ]);
                ActivityLog::create([
                    "activity_by" => Auth::user()->id,
                    "message" => Auth::user()->name . " | update elt against seat no ($request->seat_no) | time : $ticket->schedule_date $ticket->schedule_time",
                    "requested_host" => $request->ip(),
                    "company_id" => Auth::user()->company_id
                ]);
                DB::commit();
                return $old;
            }
            // return response()->json(["errors" => ["Error" => ["Elt Already Exist Against This Seat! Please Select any Other Seat"]]], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        }
    }

    public function cancelingBooking(Request $request)
    {
        if (!checkPermissionButtons("cancel-ticket") && !checkPermissionButtons("reserved-cancel")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }

        $validated = $request->validate([
            'ticket_id' => ['required', 'integer'],
            'percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            DB::beginTransaction();
            $ticket = Ticket::where('company_id', Auth::user()->company_id)
                ->where('id', $validated['ticket_id'])
                ->lockForUpdate()
                ->first();

            if (!$ticket) {
                DB::rollBack();
                return response()->json([
                    'errors' => ['Cancellation' => ['The active ticket was not found or has already been canceled.']],
                ], 422);
            }

            if ($ticket->type === 'advance booking') {
                if (!checkPermissionButtons('reserved-cancel')) {
                    DB::rollBack();
                    return response()->json(["Error" => ['You are not authorized to cancel reserved tickets']], 403);
                }
            } elseif ($ticket->type === 'booked') {
                if (!checkPermissionButtons('cancel-ticket')) {
                    DB::rollBack();
                    return response()->json(["Error" => ['You are not authorized to cancel confirmed tickets']], 403);
                }
            } else {
                DB::rollBack();
                return response()->json([
                    'errors' => ['Cancellation' => ['This ticket type cannot be canceled from Booking.']],
                ], 422);
            }

            if ($ticket->qr_payment_id) {
                DB::rollBack();
                return response()->json(['errors' => ['qr' => ['This ticket is linked to a QR payment. Use Check payment; Accounts must review any bank refund or cancellation.']]], 422);
            }
            $pendingResponse = $this->createTerminalCancellationRequest(collect([$ticket])->filter(), $request);
            if ($pendingResponse) {
                DB::commit();
                return $pendingResponse;
            }

            $type = app(TicketCancellationService::class)->cancelTicket(
                $ticket,
                $validated['percentage'] ?? 0,
                $validated['remarks'] ?? null,
                Auth::user()->id
            );
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | canceled booking. ticket id ($ticket->id), seat no ($ticket->seat_no) | time : $ticket->schedule_date $ticket->schedule_time",
                "requested_host" => $request->ip(),
                "company_id" => Auth::user()->company_id
            ]);

            $tkts = [];
            if ($type == "booked") {
                $tkts[] = $ticket->id;
            }
            $ticket->delete();
            DB::commit();
            return [
                "tickets" => $tkts
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        }
    }
    public
    function cancelingAllBooking(Request $request)
    {
        if (!checkPermissionButtons("cancel-ticket") && !checkPermissionButtons("reserved-cancel")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            $tickets = Ticket::whereIn("id", $request->cancelAllSeat)->where(['company_id' => Auth::user()->company_id])->get();
            if ($tickets->contains(function ($ticket) { return !empty($ticket->qr_payment_id); })) {
                DB::rollBack();
                return response()->json(['errors' => ['qr' => ['Selected tickets include a QR payment. Accounts must review any bank refund or cancellation.']]], 422);
            }
            $pendingResponse = $this->createTerminalCancellationRequest($tickets, $request);
            if ($pendingResponse) {
                DB::commit();
                return $pendingResponse;
            }
            $status = $tickets[0]->type;
            foreach ($tickets as $ticket) {
                $type = app(TicketCancellationService::class)->cancelTicket(
                    $ticket,
                    $request->percentage,
                    $request->reason,
                    Auth::user()->id
                );
            }
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | canceled booking. seat no " . (implode(',', $tickets->pluck('seat_no')->toArray())) . " | time : " . $tickets[0]->schedule_date . " " . $tickets[0]->schedule_time,
                "requested_host" => $request->ip(),
                "company_id" => Auth::user()->company_id
            ]);

            $tkts = [];
            if ($type == "booked") {
                $tkts = $tickets->pluck('id');
            }

            DB::commit();
            return [
                "tickets" => $tkts
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        }
    }

    public
    function terminalInvoice(Request $request)
    {
        if (!checkPermissionButtons("terminal-invoice")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $scheduleDetail = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'departure_date' => $request->date,
            'departure_id' => $request->departure_city_id,
            'destination_id' => $request->destination_city_id,
            'departure_time' =>  date("H:i:s", strtotime($request->departure_time)),
        ])->first();

        $passengerData = Ticket::withTrashed()->with('customer:id,name,cnic,contact', 'addedBy:id,name', 'updated_name:id,name', 'terminal:id,name', 'elt:id,elt_price,ticket_id', 'destination_city:id,name', 'departure_city:id,name')->where([
            'company_id' => Auth::user()->company_id,
            'terminal_id' => $request->terminal_id ?? Auth::user()->terminal_id,
            'schedule_id' => $request->schedule_id,
            'schedule_date' => $scheduleDetail->schedule_date,
        ])->where(function ($query) {
            $query->where("type", "booked")
                ->orWhere("type", "over-issue");
        })
            ->get();

        $routeId = Schedule::where(["id" => $request->schedule_id, 'company_id' => Auth::user()->company_id])->first()->route_id;
        $commission = TerminalCommission::where(["company_id" => Auth::user()->company_id, 'terminal_id' => $request->terminal_id ?? Auth::user()->terminal_id, "route_id" => $routeId])->first();

        $driverInfo = getMembers($passengerData->first(), Auth::user()->company_id, 1) ?? [];
        $hostInfo = getMembers($passengerData->first(), Auth::user()->company_id, 2) ?? [];
        $routeName = routeName($request->schedule_id);
        $bus = (object)[];
        $bus->bus_class = BusClass::find($scheduleDetail->bus_class_id)->name ?? 'N/A';
        $assignedBus = $this->assignedBus($scheduleDetail->schedule_id, $scheduleDetail->schedule_date);
        $bus->bus_no = $assignedBus ? $assignedBus->bus_number : "N/A";

        $date = date_format(date_create($scheduleDetail->schedule_date . ' ' . $scheduleDetail->departure_time), "l") . ' , ' . date_format(date_create($scheduleDetail->schedule_date . ' ' . $scheduleDetail->departure_time), "d F Y H:i:s A");
        $eltAmount = 0;
        foreach ($passengerData as $passenger) {
            $eltAmount += $passenger->elt != null ? $passenger->elt->elt_price : 0;
        }
        $passengerData = $passengerData->sortBy(function ($item) {
            // Extract the integer part of the 'age' values using a regular expression
            preg_match('/\d+/', $item['seat_no'], $matches);

            // Use the extracted integer part for sorting
            return $matches[0] ?? 0;
        })->values();

        $refunds = Ticket::with('cancel_ticket:ticket_id,percentage')->where([
            'company_id' => Auth::user()->company_id,
            'terminal_id' => $request->terminal_id ?? Auth::user()->terminal_id,
            'schedule_id' => $request->schedule_id,
            'schedule_date' => $scheduleDetail->schedule_date,
        ])->onlyTrashed()->get(['id', 'seat_fare', 'discount']);
        $refundData = 0;
        foreach ($refunds as $single) {
            $percentageValue = ((int)$single->seat_fare - ((int)$single->discount)) * (is_null($single->cancel_ticket) ? 0 : $single->cancel_ticket->percentage);
            $final = $percentageValue / 100;
            $refundData += $final;
        };
        $passengerData = ['record' => $passengerData, 'driverInfo' => $driverInfo, 'hostInfo' => $hostInfo, 'routeName' => $routeName, 'bus' => $bus, 'date' => $date, 'terminalGross' => $passengerData->sum('seat_fare'), 'totalElt' => $eltAmount, 'commission' => $commission, 'refund' => round($refundData)];
        $terminal = Terminal::find(Auth::user()->terminal_id);
        $format = TicketsTemplate::with("terminal")
            ->join("ticket_template_terminals", "ticket_template_terminals.ticket_template_id", "tickets_templates.id")
            ->whereNull('tickets_templates.deleted_at')
            ->whereNull('ticket_template_terminals.deleted_at')
            ->where(['tickets_templates.company_id' => Auth::user()->company_id, "ticket_template_terminals.terminal_id" => Auth::user()->terminal_id])->where('tickets_templates.status', 1)
            ->first();
        return view('pdf/TerminalPaxDetails', ['data' => $passengerData, 'terminal' => $terminal, "format" => $format]);
    }

    public
    function busInvoice(Request $request)
    {
        if (!checkPermissionButtons("bus-invoice")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $uniqueDate = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'departure_date' => $request->date,
            'departure_id' => $request->departure_city_id,
            'destination_id' => $request->destination_city_id,
            'departure_time' =>  date("H:i:s", strtotime($request->departure_time)),
        ])->first()->schedule_date;
        $route = Schedule::where([
            'company_id' => Auth::user()->company_id,
            'id' => $request->schedule_id,
        ])->with('route')->first()->route;
        $scheduleDeparture = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'schedule_date' => $uniqueDate,
        ])->first();

        // this is for general data
        $infoData = (object)[];
        $infoData->route = $route->name;
        $infoData->departure_date = $scheduleDeparture->schedule_date;
        $infoData->departure_time = $scheduleDeparture->departure_time;
        $infoData->current_terminal = Terminal::where([
            'company_id' => Auth::user()->company_id,
            'id' => Auth::user()->terminal_id,
        ])->first() ? Terminal::where([
            'company_id' => Auth::user()->company_id,
            'id' => Auth::user()->terminal_id,
        ])->first()->name : "Not Assigned Terminal";

        $mainData = Ticket::withTrashed()->where([
            'tickets.company_id' => Auth::user()->company_id,
            'tickets.schedule_id' => $request->schedule_id,
            'tickets.schedule_date' => $uniqueDate,
        ])->where('type', '!=', 'reschedule')->where('type', '!=', 'canceled')->where('type', '!=', 'advance booking')
            ->with("terminal:id,name", "destination_city:id,name")
            ->with(["commission" => function ($q) use ($route) {
                return $q->where("route_id", $route->id);
            }])
            ->leftJoin("ticket_e_l_t_s", "ticket_e_l_t_s.ticket_id", "tickets.id") //this for if elt exist show else null
            ->select("tickets.*", "ticket_e_l_t_s.elt_price")
            ->get()->groupBy(["terminal_id", "destination_city_id"]);

        // for add cancelation charges into the bus invoice paid by customer
        $cancelTicket = Ticket::onlyTrashed()
            ->where([
                'company_id' => Auth::user()->company_id,
                'schedule_id' => $request->schedule_id,
                'schedule_date' => $uniqueDate,
            ])
            ->where(function ($query) {
                $query->where("type", "canceled")
                    ->whereHas('cancel_ticket', function ($query) {
                        $query->where('percentage', '>', 0);
                    });
            })
            ->with("cancel_ticket:id,ticket_id,percentage", "terminal:id,name")
            ->get(["id", "seat_fare", "discount", "terminal_id", "seat_no"])->groupBy("terminal_id");

        $refundTerminal = [];
        $cancelTicket->map(function ($single) use (&$refundTerminal) {

            $refundAmount = 0;
            $refundSeats = [];
            $single->map(function ($ticket) use (&$refundAmount, &$refundSeats) {

                if ($ticket->cancel_ticket) {
                    $refundAmount += (($ticket->seat_fare - $ticket->discount) / 100) * $ticket->cancel_ticket->percentage;
                    $refundSeats[] = $ticket->seat_no;
                }
            });
            $singleTerminal = [];
            $singleTerminal["terminal"] = $single[0]->terminal->name;
            $singleTerminal["amount"] = $refundAmount;
            $singleTerminal["seats"] = implode(",", $refundSeats);

            $refundTerminal[] = $singleTerminal;
        });
        // $refundAmount = 0;
        // $cancelTicket->map(function($single) use (&$refundAmount){
        //     if($single->cancel_ticket)
        //     {
        //         $refundAmount += (($single->seat_fare - $single->discount) / 100) * $single->cancel_ticket->percentage;
        //     }
        // });

        $busData = TicketClosing::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'schedule_date' => $uniqueDate,
        ])
            ->with("bus:id,bus_number", "members:id,user_id,ticket_closing_id,type", "members.driver_name:id,name,contact", "members.host_name:id,name,contact")
            ->first(["id", "bus_id"]);

        $infoData->bus_data = $busData;


        $format = TicketsTemplate::with("terminal")
            ->join("ticket_template_terminals", "ticket_template_terminals.ticket_template_id", "tickets_templates.id")
            ->whereNull('tickets_templates.deleted_at')
            ->whereNull('ticket_template_terminals.deleted_at')
            ->where(['tickets_templates.company_id' => Auth::user()->company_id, "ticket_template_terminals.terminal_id" => Auth::user()->terminal_id])->where('tickets_templates.status', 1)
            ->first();;
        return view('pdf/PrintBusInvoice', ["infoData" => $infoData, "mainData" => $mainData, "refundTerminal" => $refundTerminal, "format" => $format]);
    }

    public
    function ticketPdf(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        if ((int)$request->duplicate == 0) {
            $ids = explode("-", $request->ticket_ids);
        } else {
            $ids = [$request->ticket_id];
        }
        // return $ids;
        $tickets = Ticket::with(
            'customer',
            'schedule.bus_class:id,seat_map',
            'schedule.surcharge:id,type,percentage,flat,is_active',
            'scheduleDetail',
            'seatClass',
            'destination_city',
            'departure_city',
            'terminal'
        )->where('company_id', Auth::user()->company_id)->withTrashed()->whereIn('id', $ids)->get();
        if ($tickets->contains(function ($ticket) { return $ticket->qr_payment_id && $ticket->type !== 'booked'; })) {
            throw ValidationException::withMessages(['qr' => 'QR payment is not confirmed for these tickets. Check payment status before printing.']);
        }
        $tickets->map(function ($item) {
            $scheduleDetail = $item->scheduleDetail;
            $hasDepartureSegmentTime = $scheduleDetail
                && (int) $scheduleDetail->departure_id === (int) $item->departure_city_id
                && !empty($scheduleDetail->departure_time);

            $departureDate = $hasDepartureSegmentTime
                ? ($scheduleDetail->departure_date ?? $item->date)
                : $item->date;
            $departureTime = $hasDepartureSegmentTime
                ? $scheduleDetail->departure_time
                : $item->schedule_time;
            $sub = 0;

            // ScheduleDetail contains the city-level departure time. Apply the
            // ticket terminal's route-specific adjustment once, matching the
            // departure time displayed in the booking schedule dropdown.
            $terminalTime = TerminalTimeDifference::where([
                'company_id' => Auth::user()->company_id,
                'terminal_id' => $item->terminal_id,
                'route_id' => $item->route_id,
            ])->first();

            if ($terminalTime) {
                $sub = $terminalTime->time_difference * 60;
            }

            $departureDateTime = strtotime($departureDate . ' ' . $departureTime);
            $item->acutal_time = $item->date . " " . $item->schedule_time;
            if ($departureDateTime === false) {
                $item->pdf_departure_date = $departureDate;
                $item->pdf_departure_time = $departureTime;
            } else {
                $departureDateTime += $sub;
                $item->pdf_departure_date = date("Y-m-d", $departureDateTime);
                $item->pdf_departure_time = date("h:i A", $departureDateTime);
            }

            $scheduleDiscount = (float) ($item->schedule_discount ?? 0);
            $terminalDiscount = (float) ($item->terminal_discount ?? 0);
            $directDiscount = (float) ($item->discount ?? 0);
            $grossFare = (float) $item->seat_fare + $scheduleDiscount + $terminalDiscount;
            $baseFare = null;

            $seatMap = optional(optional($item->schedule)->bus_class)->seat_map ?? [];
            $seat = collect($seatMap)
                ->flatten(1)
                ->first(function ($seat) use ($item) {
                    return is_array($seat)
                        && isset($seat['seatNo'])
                        && (string) $seat['seatNo'] === (string) $item->seat_no;
                });

            if (is_array($seat) && isset($seat['class'])) {
                $baseFare = FareTable::where([
                    'company_id' => $item->company_id,
                    'from_city_id' => $item->departure_city_id,
                    'to_city_id' => $item->destination_city_id,
                    'fare_class' => $seat['class'],
                ])->value('fare');
            }

            $surcharge = optional($item->schedule)->surcharge;
            $surchargeAmount = 0;

            if ($surcharge) {
                if ($baseFare !== null) {
                    // seat_fare already contains the rounded surcharge. The
                    // difference gives the amount actually charged without
                    // adding the surcharge to the ticket a second time.
                    $surchargeAmount = max(0, $grossFare - (float) $baseFare);
                } elseif ($surcharge->type === 'percentage') {
                    $percentage = (float) $surcharge->percentage;
                    $surchargeAmount = $percentage > 0
                        ? $grossFare - ($grossFare / (1 + ($percentage / 100)))
                        : 0;
                } else {
                    $surchargeAmount = (float) $surcharge->flat;
                }
            }

            $surchargeAmount = round($surchargeAmount);
            $item->pdf_surcharge = $surchargeAmount;
            $item->pdf_base_fare = $grossFare - $surchargeAmount;
            $item->pdf_discount = $directDiscount + $scheduleDiscount + $terminalDiscount;
            $item->pdf_total_fare = $item->pdf_base_fare
                + $item->pdf_surcharge
                - $item->pdf_discount;
        });
        $format = TicketsTemplate::with("terminal")
            ->join("ticket_template_terminals", "ticket_template_terminals.ticket_template_id", "tickets_templates.id")
            ->whereNull('tickets_templates.deleted_at')
            ->whereNull('ticket_template_terminals.deleted_at')
            ->where(['tickets_templates.company_id' => Auth::user()->company_id, "ticket_template_terminals.terminal_id" => Auth::user()->terminal_id])->where('tickets_templates.status', 1)
            ->first();
        $finalData = [
            'tickets' => $tickets,
            'format' => $format,
            'duplicate' => (int)$request->duplicate,
            'surcharge_label' => TicketLabelSetting::surchargeLabelForCompany(Auth::user()->company_id),
        ];

        return view('pdf/pdf', ['data' => $finalData]);
    }

    public
    function eltPdf(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $ticketsElt = TicketELT::with('schedule', 'customer', 'ticket.seatClass:id,name', 'destination', 'departure')->where(['company_id' => Auth::user()->company_id, 'id' => $request->elt_ids])->first();
        $format = TicketsTemplate::with("terminal")
            ->join("ticket_template_terminals", "ticket_template_terminals.ticket_template_id", "tickets_templates.id")
            ->whereNull('tickets_templates.deleted_at')
            ->whereNull('ticket_template_terminals.deleted_at')
            ->where(['tickets_templates.company_id' => Auth::user()->company_id, "ticket_template_terminals.terminal_id" => Auth::user()->terminal_id])->where('tickets_templates.status', 1)
            ->first();
        $finalData = [
            'elt' => $ticketsElt,
            'format' => $format,
        ];
        return view('pdf/eltPdf', ['data' => $finalData]);
    }

    // public
    // function getPassengersList(Request $request)
    // {
    //     if(!checkPermissionButtons("pax-list"))
    //     {
    //         return response()->json(["Error" => ['You are not authorized to access this url']], 403);
    //     }
    //     $customers_id = Ticket::where([
    //         'company_id' => Auth::user()->company_id,
    //         'schedule_id' => $request->schedule_id,
    //         'departure_city_id' => $request->departure_city_id,
    //         'destination_city_id' => $request->destination_city_id,
    //         'date' => $request->date,
    //     ])->pluck('customer_id')->toArray();
    //     return implode('-', array_unique($customers_id));
    // }

    public
    function passengerListPdf(Request $request)
    {

        if (!checkPermissionButtons("pax-list")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $uniqueDate = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'departure_date' => $request->date,
            'departure_id' => $request->departure_city_id,
            'destination_id' => $request->destination_city_id,
            'departure_time' =>  date("H:i:s", strtotime($request->departure_time)),
        ])->first()->schedule_date;
        $scheduleTime = ScheduleDetail::where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'schedule_date' => $uniqueDate,
        ])->first()->departure_time;
        $passengerData = Ticket::with('customer', 'schedule', 'schedule.bus_class', 'terminal:id,name,city_id', 'terminal.city:id,name', 'destination_city', 'departure_city')->where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'schedule_date' => $uniqueDate,
        ])->whereIn('type', ['booked', 'advanced booking', 'reschedule'])->get();
        $terminalGroup = Ticket::with('terminal:id,name,city_id', 'terminal.city:id,name')->where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'schedule_date' => $uniqueDate,
            'type' => 'booked',
        ])->groupBy('terminal_id')->selectRaw('terminal_id,count(*) as terminalPassengerCount')->get();
        $departureGroup = Ticket::with('departure_city')->where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'schedule_date' => $uniqueDate,
            'type' => 'booked',
        ])->groupBy('departure_city_id')->selectRaw('departure_city_id,count(*) as departurePassengerCount')->get();
        $destinationGroup = Ticket::with('destination_city')->where([
            'company_id' => Auth::user()->company_id,
            'schedule_id' => $request->schedule_id,
            'schedule_date' => $uniqueDate,
            'type' => 'booked',
        ])->groupBy('destination_city_id')->selectRaw('destination_city_id,count(*) as destinationPassengerCount')->get();
        $format = TicketsTemplate::with("terminal")
            ->join("ticket_template_terminals", "ticket_template_terminals.ticket_template_id", "tickets_templates.id")
            ->whereNull('tickets_templates.deleted_at')
            ->whereNull('ticket_template_terminals.deleted_at')
            ->where(['tickets_templates.company_id' => Auth::user()->company_id, "ticket_template_terminals.terminal_id" => Auth::user()->terminal_id])->where('tickets_templates.status', 1)
            ->first();
        $countPassenger = count($passengerData);
        $actualDeparture = date('m/d/Y h:i A', strtotime($uniqueDate . ' ' . $scheduleTime));
        $driverInfo = getMembers($passengerData->first(), Auth::user()->company_id, 1) ?? [];
        $hostInfo = getMembers($passengerData->first(), Auth::user()->company_id, 2) ?? [];
        $scheduleName = Schedule::where('id', $request->schedule_id)->first()->name;
        $busNo = Schedule::with('bus_class:id,name')->where(["id" => $request->schedule_id, 'company_id' => Auth::user()->company_id])->first('bus_class_id');
        $remainData = ['passengerCount' => $countPassenger, 'actualDepart' => $actualDeparture, 'driverInfo' => $driverInfo, 'hostInfo' => $hostInfo, 'scheduleName' => $scheduleName, 'busNo' => $busNo];
        $passengerData = $passengerData->sortBy(function ($item) {
            // Extract the integer part of the 'age' values using a regular expression
            preg_match('/\d+/', $item['seat_no'], $matches);

            // Use the extracted integer part for sorting
            return $matches[0] ?? 0;
        });
        return view('pdf/passengerList', ['data' => $passengerData, 'format' => $format, 'terminalData' => $terminalGroup, 'departureData' => $departureGroup, 'destinationData' => $destinationGroup, 'remain' => $remainData]);
    }

    public
    function fetchScheduleSurchargeDiscount(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $terminalId = \App\Support\BookingTerminalContext::resolve($request->dropTerminal)->id;
        return Schedule::with(['surcharge' => function ($q) {
            $q->where('is_active', 1);
        }])->with(['discount' => function ($q) use ($terminalId) {
            $q->where('is_active', 1)->whereHas('discount_terminals', function ($terminals) use ($terminalId) {
                $terminals->where('terminal_id', $terminalId);
            });
        }])->where(['id' => $request->schedule_id, 'company_id' => Auth::user()->company_id])->first(['id', 'discount_id', 'surcharge_id']);
    }

    public
    function fetchTerminalDiscount(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $terminalId = \App\Support\BookingTerminalContext::resolve($request->dropTerminal)->id;
        $schedule = Schedule::where('id', $request->id)->where('company_id', Auth::user()->company_id)->firstOrFail();
        return $terminalDiscount = TerminalDiscount::where(["terminal_id" => $terminalId, "route_id" => $schedule->route_id])->where('start_date', '<=', $request->date)
            ->where('end_date', '>=', $request->date)->first();
    }

    public
    function fetchOverIssueSeat(Request $request)
    {
        if (!checkForSubmenu("bookings")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $uniqueDate = ScheduleDetail::where("departure_id", $request->departureCity)
            ->where("destination_id", $request->destinationCity)
            ->where('schedule_id', $request->id)
            ->where('departure_date', $request->date)
            ->where('company_id', Auth::user()->company_id)
            ->first();
        $tickets = Ticket::withTrashed()->with('overIssueSeats', 'overIssueSeats.overissue_by', 'scheduleDetail', 'schedule', 'customer', 'company', 'destination_city', 'departure_city', 'busClass')->where(["schedule_date" => $uniqueDate->schedule_date, "schedule_id" => $uniqueDate->schedule_id, 'type' => 'over-issue'])->get();
        foreach ($tickets as $key => $single) {
            $single->bookingDate = date('d/m/Y H:i A', strtotime($single->booked_time));
            $single->OverIssueDate = date('d/m/Y H:i A', strtotime($single->overIssueSeats->created_at));
            $single->overIssueBy = $single->overIssueSeats->overissue_by->name ?? "N/A";
        }
        return $tickets;
    }

    public
    function revertOverIssueSeat(Request $request)
    {
        \App\Support\BookingPermissions::authorizeBooking();
        if (!checkPermissionButtons("overissue-seat")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            return DB::transaction(function () use ($request) {
                $old = Ticket::withTrashed()->where('company_id', Auth::user()->company_id)
                    ->where('type', 'over-issue')->whereNotNull('deleted_at')->findOrFail($request->ticket_id);
                $detail = ScheduleDetail::where('company_id', $old->company_id)
                    ->where('schedule_id', $old->schedule_id)->where('schedule_date', $old->schedule_date)
                    ->where('departure_id', $old->departure_city_id)->where('destination_id', $old->destination_city_id)->firstOrFail();
                app(ScheduleQuotaService::class)->assertAvailable($detail, [$old->seat_no]);
                $ticket = Ticket::where('company_id', $old->company_id)->where('schedule_id', $old->schedule_id)
                    ->where('schedule_date', $old->schedule_date)->where('seat_no', $old->seat_no)->lockForUpdate()->first();
                if ($ticket) {
                    throw ValidationException::withMessages(['Revert Error' => "This seat has been booked by someone else. You cannot revert this seat."]);
                }
                $old->update(['type' => 'booked', 'deleted_at' => null]);
                return TicketsOverIssue::where('ticket_id', $old->id)->delete();
            });
        } catch (ValidationException $e) {
            return response()->json(['errors' => $e->errors()], 422);
        }
    }

    public
    function getFetchOldELT(Request $request)
    {
        if (!checkPermissionButtons("add-elt")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $foundELT = TicketELT::where([
            'date' => $request->date,
            'customer_id' => $request->customer_id,
            'seat_no' => $request->seat_no,
            'schedule_id' => $request->schedule_id,
            'departure_city' => $request->departure_city_id,
            'destination_city' => $request->destination_city_id,
            'company_id' => Auth::user()->company_id,
            'ticket_id' => $request->id,
        ])->first();
        $foundELT->alreadyExist = $foundELT ? 1 : 0;
        if ($foundELT) {
            return $foundELT;
        } else {
            return response()->json([], 204);
        }
    }
}
