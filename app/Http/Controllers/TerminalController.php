<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\Company;
use App\Models\Terminal;
use App\Models\TerminalCommission;
use App\Models\Terminal\TerminalTimeDifference;
use App\Models\Bus\BusClass;
use App\Models\CounterExpense;
use App\Models\Schedule\Schedule;
use App\Models\Ticket;
use App\Models\User;
use App\Models\TerminalDiscount;
use App\Models\Route\Route;
use App\Support\ReportFilterScope;
use Illuminate\Http\Request;
use App\Models\ActivityLog;
use App\Models\Schedule\DropSchedule;
use App\Models\Schedule\ScheduleDetail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TerminalController extends Controller
{
    private const TERMINAL_SALES_COLUMNS = [
        'bus_time',
        'bus_number',
        'bus_class',
        'route',
        'passenger_name',
        'passenger_cnic',
        'passenger_contact',
        'seat_no',
        'invoice_id',
        'transaction_id',
        'terminal_name',
        'status',
        'action_by',
        'sale',
        'refund',
        'cancellation_charges',
        'terminal_commission',
        'seat_commission',
        'net_cash',
    ];

    public function index()
    {
        if (!checkForSubmenu("terminals")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return City::has('terminal', '>', 0)->withCount(['terminal' => function ($q) {
            $q->where("hide", 0);
        }])->with('addedBy')->where('company_id', Auth::user()->company_id)->get();
    }

    public function companies()
    {
        if (!checkForSubmenu("terminals")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return Company::orderBy('id', 'desc')->get();
    }

    public function cities()
    {
        if (!checkForSubmenu("terminals")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return City::with('addedBy')->where(['company_id' => Auth::user()->company_id, "hide" => 0])->orderBy('id')->get();
    }

    public function allTerminals()
    {
        if (!checkForSubmenu("terminals")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return [
            'terminals' => Terminal::with('city')->where(['company_id' => Auth::user()->company_id, "hide" => 0])->get(['id', 'name', 'city_id']),
            'authTerminalId' => Auth::user()->terminal_id,
        ];
    }

    public function getTerminal(Request $request)
    {
        if (!checkForSubmenu("terminals")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return Terminal::with('addedBy')->where('city_id', $request->id)->where(['company_id' => Auth::user()->company_id, "hide" => 0])->get();
    }

    public function smarteyeSettings(Request $request)
    {
        if (!checkPermissionButtons("edit-terminal")) {
            return response()->json(["Error" => ['You are not authorized to access these settings']], 403);
        }

        $request->validate([
            'id' => 'required|integer',
        ]);

        $terminal = Terminal::where('company_id', Auth::user()->company_id)
            ->where('hide', 0)
            ->findOrFail($request->id);

        return response()->json([
            'smarteye_password' => $terminal->smarteye_password ?? '',
            'smarteye_api' => $terminal->smarteye_api ?? '',
        ]);
    }

    public function getRoutes(Request $request)
    {
        if (!checkForSubmenu("terminals")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return Route::where(['company_id' => Auth::user()->company_id, "hide" => 0])->get(["id", "name", "via"]);
    }

    public function store(Request $request)
    {
        if (!checkPermissionButtons("add-terminal")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            $rules = [
                'name' => ['required', Rule::unique('terminals', 'name')->where('city_id', $request->city_id)->where('company_id', Auth::user()->company_id)->whereNull('deleted_at')],
                'urdu_name' => ['required', Rule::unique('terminals', 'urdu_name')->where('city_id', $request->city_id)->where('company_id', Auth::user()->company_id)->whereNull('deleted_at')],
                'city_id' => 'required',
                'contact' => 'required',
            ];

            $customMessages = [
                'name.required' => 'Name Field is Required!',
                'name.unique' => 'Terminal Name already exist against This City',
                'city_id.required' => 'Please Select Any City ',
                'contact.required' => 'Please Enter your Phone Number',
            ];
            $this->validate($request, $rules, $customMessages);


            Terminal::create([
                'name' => $request->name,
                'urdu_name' => $request->urdu_name,
                'contact' => plainContactAndCnic($request->contact),
                'address' => $request->address ?? " ",
                'longitude' => $request->longitude,
                'latitude' => $request->latitude,
                'time_difference' => $request->time_difference,
                'available_seats' => $request->available_seats,
                'advance_booking' => $request->advance_booking,
                'reservation_cancel' => $request->reservation_cancel,
                'cancellation_allowed' => $request->boolean('cancellation_allowed'),
                'reschedule_allowed' => $request->boolean('reschedule_allowed'),
                'active_sms' => $request->active_sms ? 1 : 0,
                'city_id' => $request->city_id,
                'online_terminal_name' => $request->online_terminal_name ?? " ",
                'is_online_terminal' => isset($request->is_online) ? 1 : 0,
                'recovery_method' => $request->recovery_method,
                'status' => $request->active ? 1 : 0,
                'is_main' => $request->is_main ? 1 : 0,
                'allowed_type' => $request->seatNumberType,
                'fixed_commission' => $request->commission ?? 0,
                'ticket_flat_commission' => $request->flatCommission ?? 0,
                'ticket_percentage_commission' => $request->percentageCommission ?? 0,
                'added_by' => Auth::user()->id,
                'send_message' => (int) $request->send_message,
                'company_id' => Auth::user()->is_super_admin == 0 ? Auth::user()->company_id : $request->company_id,
            ]);
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | added terminal ($request->name)",
                "requested_host" => $request->ip(),
                "company_id" => Auth::user()->company_id
            ]);
            DB::commit();
            return $this->index();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        }
    }

    public function hideTerminal(Request $request)
    {
        if (!checkPermissionButtons("delete-terminal")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $terminal = Terminal::find($request->id);
        ActivityLog::create([
            "activity_by" => Auth::user()->id,
            "message" => Auth::user()->name . " | deleted terminal ($terminal->name)",
            "requested_host" => $request->ip(),
            "company_id" => Auth::user()->company_id
        ]);
        return $terminal->update([
            "hide" => 1
        ]);
    }

    public function update(Request $request)
    {
        // return $request;

        if (!checkPermissionButtons("edit-terminal")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            $this->validate($request, [
                'name' => 'required',
                'urdu_name' => 'required',
                // 'online_terminal_name' => 'required',
                'contact' => 'required',
                'smarteye_email' => 'nullable|email|max:255',
                'smarteye_id' => 'nullable|string|max:255',
                'smarteye_password' => 'nullable|string|max:1000',
                'smarteye_api' => 'nullable|string|max:5000',
            ]);
            Terminal::where("city_id", $request->city_id)->update(["is_main" => 0]);
$sendMessage = 0;

if (is_array($request->send_message)) {
    if (in_array('confirm', $request->send_message) && in_array('reserved', $request->send_message)) {
        $sendMessage = 3;
    } elseif (in_array('confirm', $request->send_message)) {
        $sendMessage = 1;
    } elseif (in_array('reserved', $request->send_message)) {
        $sendMessage = 2;
    }
}
            $terminalData = [
                'name' => $request->name,
                'urdu_name' => $request->urdu_name,
                'contact' => plainContactAndCnic($request->contact),
                'address' => $request->address,
                'longitude' => $request->longitude,
                'latitude' => $request->latitude,
                'time_difference' => $request->time_difference,
                'advance_booking' => $request->advance_booking,
                'reservation_cancel' => $request->reservation_cancel,
                'cancellation_allowed' => $request->boolean('cancellation_allowed'),
                'reschedule_allowed' => $request->boolean('reschedule_allowed'),
                'available_seats' => $request->available_seats,
                'city_id' => $request->city_id,
                'online_terminal_name' => $request->online_terminal_name ?? "",
                'is_online_terminal' => $request->is_online_terminal == true ? 1 : 0,
                'recovery_method' => $request->recovery_method,
                'is_main' => (int)$request->is_main,
                'fixed_commission' => $request->fixed_commission ?? 0,
                'ticket_flat_commission' => $request->ticket_flat_commission ?? 0,
                'ticket_percentage_commission' => $request->ticket_percentage_commission ?? 0,
                'allowed_type' => $request->allowed_type,
                'active_sms' => $request->active_sms ? 1 : 0,
                'status' => (int)$request->status,
                'other_terminal_passenger_detail' => $request->other_terminal_passenger_detail,
                'send_message' => $sendMessage,
                'smarteye_email' => $request->smarteye_email,
                'smarteye_id' => $request->smarteye_id,
            ];

            // An empty secret field means the existing value should be retained.
            if ($request->filled('smarteye_password')) {
                $terminalData['smarteye_password'] = $request->smarteye_password;
            }

            if ($request->filled('smarteye_api')) {
                $terminalData['smarteye_api'] = $request->smarteye_api;
            }

            Terminal::findOrFail($request->id)->update($terminalData);
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | updated terminal ($request->name)",
                "requested_host" => $request->ip(),
                "company_id" => Auth::user()->company_id
            ]);
            DB::commit();

            return response()->json([
                'message' => 'Updated Successfully',
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Database transaction error: ' . $e->getMessage());
            return response()->json(["errors" => ["Error" => ['An error occurred during the database transaction.']]], 422);
        }
    }

    public function terminalCommissions(Request $request)
    {
        if (!checkPermissionButtons("commission")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $request->validate([
            "terminal_id" => 'required|integer',
        ]);

        $terminal = Terminal::where(["id" => $request->terminal_id, 'company_id' => Auth::user()->company_id])->first();
        if (!$terminal) {
            return response()->json([
                "errors" => [
                    "terminal_id" => ["Selected terminal was not found."],
                ],
            ], 404);
        }

        $terminalCommission = TerminalCommission::where(["terminal_id" => $request->terminal_id, 'company_id' => Auth::user()->company_id])->orderBy('id')->get();
        return [
            "terminalCommission" => $terminalCommission,
            "terminal" => $terminal,
        ];
    }

    public function commissionStore(Request $request)
    {
        if (!checkPermissionButtons("commission")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            $request->validate([
                "terminal_id" => 'required|integer',
                "route" => 'required|array|min:1',
                "route.*" => 'required|integer',
                "fixCommission" => 'required|array|min:1',
                "flatCommission" => 'required|array|min:1',
                "percentCommission" => 'required|array|min:1',
                "adjustmentCommission" => 'required|array|min:1',
            ]);

            $terminal = Terminal::where(["id" => $request->terminal_id, 'company_id' => Auth::user()->company_id])->first();
            if (!$terminal) {
                DB::rollBack();
                return response()->json([
                    "errors" => [
                        "terminal_id" => ["Selected terminal was not found."],
                    ],
                ], 404);
            }

            TerminalCommission::where("terminal_id", $request->terminal_id)->delete();
            foreach ($request->route as $key => $value) {
                $checkExist = TerminalCommission::where(["terminal_id" => $request->terminal_id, "route_id" => $request->route[$key], 'company_id' => Auth::user()->company_id])->first();
                if (!$checkExist) {
                    TerminalCommission::create([
                        'terminal_id' => $request->terminal_id,
                        'route_id' => $request->route[$key],
                        'fix_commission' => $request->fixCommission[$key],
                        'flat_commission' => $request->flatCommission[$key],
                        'percentage_commission' => $request->percentCommission[$key],
                        'adjustment_commission' => $request->adjustmentCommission[$key],
                        'company_id' => Auth::user()->company_id,
                        'added_by' => Auth::user()->id,
                    ]);
                }
            }
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | updated terminal commission ($request->terminal_id)",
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

    public function terminalDiscounts(Request $request)
    {
        if (!checkPermissionButtons("discount")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $request->validate([
            "terminal_id" => 'required|integer',
        ]);

        $terminal = Terminal::where(["id" => $request->terminal_id, 'company_id' => Auth::user()->company_id])->first();
        if (!$terminal) {
            return response()->json([
                "errors" => [
                    "terminal_id" => ["Selected terminal was not found."],
                ],
            ], 404);
        }

        $terminalDiscount = TerminalDiscount::where(["terminal_id" => $request->terminal_id, 'company_id' => Auth::user()->company_id])->orderBy('id')->get();
        return [
            "terminalDiscount" => $terminalDiscount,
            "terminal" => $terminal,
        ];
    }

    public function discountStore(Request $request)
    {
        if (!checkPermissionButtons("discount")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            $request->validate([
                "terminal_id" => 'required|integer',
                "route" => 'required|array|min:1',
                "route.*" => 'required|integer',
                "discount" => 'required|array|min:1',
                "startDate" => 'required|array|min:1',
                "endDate" => 'required|array|min:1',
            ]);

            $terminal = Terminal::where(["id" => $request->terminal_id, 'company_id' => Auth::user()->company_id])->first();
            if (!$terminal) {
                DB::rollBack();
                return response()->json([
                    "errors" => [
                        "terminal_id" => ["Selected terminal was not found."],
                    ],
                ], 404);
            }

            TerminalDiscount::where("terminal_id", $request->terminal_id)->delete();
            foreach ($request->route as $key => $value) {
                $checkExist = TerminalDiscount::where(["terminal_id" => $request->terminal_id, "route_id" => $request->route[$key], 'company_id' => Auth::user()->company_id])->first();
                if (!$checkExist) {
                    TerminalDiscount::create([
                        'terminal_id' => $request->terminal_id,
                        'route_id' => $request->route[$key],
                        'discount' => $request->discount[$key],
                        'start_date' => $request->startDate[$key],
                        'end_date' => $request->endDate[$key],
                        'company_id' => Auth::user()->company_id,
                        'added_by' => Auth::user()->id,
                    ]);
                }
            }
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | updated terminal discount ($request->terminal_id)",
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

    public function terminalTimes(Request $request)
    {
        if (!checkPermissionButtons("edit-terminal")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $request->validate([
            "terminal_id" => 'required|integer',
        ]);

        $terminal = Terminal::where(["id" => $request->terminal_id, 'company_id' => Auth::user()->company_id])->first();
        if (!$terminal) {
            return response()->json([
                "errors" => [
                    "terminal_id" => ["Selected terminal was not found."],
                ],
            ], 404);
        }

        $terminalTimes = TerminalTimeDifference::where(["terminal_id" => $request->terminal_id, 'company_id' => Auth::user()->company_id])->orderBy('id')->get();
        return [
            "terminalTimes" => $terminalTimes,
            "terminal" => $terminal,
        ];
    }

    public function timeStore(Request $request)
    {
        if (!checkPermissionButtons("edit-terminal")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        try {
            DB::beginTransaction();
            $request->validate([
                "terminal_id" => 'required|integer',
                "route" => 'required|array|min:1',
                "route.*" => 'required|integer',
                "name" => 'required|array|min:1',
                "time" => 'required|array|min:1',
            ]);

            TerminalTimeDifference::where("terminal_id", $request->terminal_id)->delete();
            $terminal = Terminal::where(["id" => $request->terminal_id, 'company_id' => Auth::user()->company_id])->first();
            if (!$terminal) {
                DB::rollBack();
                return response()->json([
                    "errors" => [
                        "terminal_id" => ["Selected terminal was not found."],
                    ],
                ], 404);
            }

            $city_id = $terminal->city_id;
            foreach ($request->route as $key => $value) {
                $checkExist = TerminalTimeDifference::where(["terminal_id" => $request->terminal_id, "route_id" => $request->route[$key], 'company_id' => Auth::user()->company_id])->first();
                if (!$checkExist) {
                    TerminalTimeDifference::create([
                        'terminal_id' => $request->terminal_id,
                        'city_id' => $city_id,
                        'route_id' => $request->route[$key],
                        'display_name' => $request->name[$key],
                        'show' => $request->show[$key],
                        'time_difference' => $request->time[$key],
                        'company_id' => Auth::user()->company_id,
                        'added_by' => Auth::user()->id,
                    ]);
                }
            }
            ActivityLog::create([
                "activity_by" => Auth::user()->id,
                "message" => Auth::user()->name . " | updated terminal time ($request->terminal_id)",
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


public function filterData(Request $request)
{
    if (!checkForSubmenu("terminal-sale")) {
        return response()->json([
            "Error" => ['You are not authorized to access this url']
        ], 403);
    }

    \App\Support\TerminalSaleFilters::validate($request);
    $terminalId = ReportFilterScope::terminalId($request, 'terminal-sale-terminal-filter');
    $routeIds = \App\Support\TerminalSalesRouteGroups::routeIds($request);
    $userId = ReportFilterScope::terminalUserId($request, 'terminal-sale-user-filter');

    // Load all commissions once
    $commissions = TerminalCommission::select(
        'id',
        'terminal_id',
        'route_id',
        'fix_commission',
        'flat_commission',
        'percentage_commission',
        'adjustment_commission'
    )
    ->whereNull('deleted_at')
    ->get()
    ->keyBy(function ($item) {
        return $item->terminal_id . '_' . $item->route_id;
    });

    $tickets = Ticket::with([
        'updated_name:id,name',
        'terminal:id,name',
        'busClass:id,name',
        'schedule:id,name,time',
        'bus:id,bus_number',
        'customer:id,name,cnic,contact',
        'route:id,name,via',
        'cancel_ticket:id,percentage,ticket_id,type,reason',
    ])
        ->when($request->payment_method, function ($query) use ($request) { return \App\Support\TicketPaymentMethod::filter($query, $request->payment_method); })
        ->withTrashed()
        ->select([
            'id',
            'terminal_id',
            'route_id',
            'bus_class_id',
            'schedule_date',
            'schedule_time',
            'schedule_time_exact',
            'updated_by',
            'bus_id',
            'invoice_id',
            'seat_fare',
            'discount',
            'seat_no',
            'customer_id',
            'type',
            'transaction_id',
            'refund_amount',
        ])
        ->where('company_id', Auth::user()->company_id)

        ->where(function ($query) {
            $query->whereIn('type', ['booked', 'over-issue'])
                ->orWhere(function ($query) {
                    $query->where('type', 'canceled')
                        ->whereHas('cancel_ticket');
                });
        })

        ->when($terminalId, function ($query) use ($terminalId) {
            $query->where('terminal_id', $terminalId);
        })

        ->when($userId, function ($query) use ($userId) {
            $query->where('updated_by', $userId);
        })

        ->when($routeIds !== null, function ($query) use ($routeIds) {
            empty($routeIds) ? $query->whereRaw('1 = 0') : $query->whereIn('route_id', $routeIds);
        })

        ->when($request->invoice_id != '', function ($query) use ($request) {
            $query->where('invoice_id', 'LIKE', '%' . trim($request->invoice_id) . '%');
        })

        ->when($request->transaction_id != '', function ($query) use ($request) {
            $query->where('transaction_id', 'LIKE', '%' . trim($request->transaction_id) . '%');
        })

        ->whereHas('customer', function ($query) use ($request) {

            if ($request->passenger_name) {
                $query->where('name', 'LIKE', '%' . trim($request->passenger_name) . '%');
            }

            if ($request->passenger_contact) {
                $query->where(
                    'contact',
                    'LIKE',
                    '%' . str_replace("-", "", trim($request->passenger_contact)) . '%'
                );
            }

            if ($request->passenger_cnic) {
                $query->where(
                    'cnic',
                    'LIKE',
                    '%' . str_replace("-", "", trim($request->passenger_cnic)) . '%'
                );
            }
        })

        ->when($request->fromDateTime, function ($query) use ($request) {
            $query->whereRaw(
                "STR_TO_DATE(CONCAT(schedule_date, ' ', schedule_time_exact), '%Y-%m-%d %H:%i:%s') >= ?",
                [date("Y-m-d H:i:s", strtotime($request->fromDateTime))]
            );
        })

        ->when($request->toDateTime, function ($query) use ($request) {
            $query->whereRaw(
                "STR_TO_DATE(CONCAT(schedule_date, ' ', schedule_time_exact), '%Y-%m-%d %H:%i:%s') <= ?",
                [date("Y-m-d H:i:s", strtotime($request->toDateTime))]
            );
        })

        ->orderBy('schedule_date')
        ->orderBy('schedule_time_exact')
        ->when(\Illuminate\Support\Facades\Schema::hasColumn('tickets', 'payment_method'), function ($query) { $query->addSelect('payment_method'); })
        ->get();

    $tickets->map(function ($ticket) use ($commissions) {

        $datetime = $ticket->schedule_date . ' ' . $ticket->schedule_time_exact;

        $ticket->schedule_date_time = date(
            'Y-m-d H:i:s',
            strtotime($datetime)
        );

        $fare = $ticket->seat_fare - $ticket->discount;

        // Match commission by terminal + route
        $key = $ticket->terminal_id . '_' . $ticket->route_id;

        $commission = $commissions[$key] ?? null;

      if ($commission) {

    $ticket->commission = $commission;

    if ($ticket->type === 'canceled') {
        $ticket->seat_commission = 0;
    } elseif ($commission->percentage_commission > 0) {
        $ticket->seat_commission = round(($fare * $commission->percentage_commission) / 100);
    } elseif ($commission->flat_commission > 0) {
        $ticket->seat_commission = $commission->flat_commission;
    } else {
        $ticket->seat_commission = 0;
    }

    // Main commission (ONLY FIX)
    $ticket->comsn = $commission->fix_commission > 0
        ? $commission->fix_commission
        : null;

} else {

    $ticket->commission = null;
    $ticket->seat_commission = 0;
    $ticket->comsn = null;
}

        $ticket->refund = 0;
        $ticket->cancellation_charges = 0;
        $ticket->is_unpaid_cancellation = \App\Support\TerminalSaleStatus::isUnpaidCancellation($ticket);
        $ticket->report_status = \App\Support\TerminalSaleStatus::label($ticket);

        if ($ticket->type === 'canceled' && $ticket->cancel_ticket && !$ticket->is_unpaid_cancellation) {

            $ticket->cancellation_charges = (
                $fare * $ticket->cancel_ticket->percentage
            ) / 100;

            $ticket->refund = max($fare - $ticket->cancellation_charges, 0);
        }

        $ticket->sale = $ticket->type !== 'canceled' ? $fare : 0;
        $ticket->terminal_commission = $ticket->type !== 'canceled' ? (float) ($ticket->comsn ?? 0) : 0;
        $ticket->net_cash = $ticket->type === 'canceled'
            ? $ticket->cancellation_charges
            : $ticket->sale - $ticket->seat_commission;

        return $ticket;
    });

    $sortedTickets = $tickets
        ->filter(fn ($ticket) => \App\Support\TerminalSaleFilters::includes($ticket, $request))
        ->sortBy('schedule_date_time')->values();
    $terminalCommissionTotal = $sortedTickets
        ->filter(fn ($ticket) => $ticket->type !== 'canceled')
        ->unique(function ($ticket) {
            return implode('_', [
                $ticket->terminal_id,
                $ticket->bus_id,
                $ticket->schedule_date,
                $ticket->schedule_time_exact ?: $ticket->schedule_time,
            ]);
        })
        ->sum('terminal_commission');

    $saleTotal = $sortedTickets->sum('sale');
    $cancellationChargesTotal = $sortedTickets->sum('cancellation_charges');
    $seatCommissionTotal = $sortedTickets->sum('seat_commission');

    return [
        'record' => $sortedTickets,
        'total' => [
            'sale' => round($saleTotal, 2),
            'refund' => round($sortedTickets->sum('refund'), 2),
            'cancellation_charges' => round($cancellationChargesTotal, 2),
            'terminal_commission' => round($terminalCommissionTotal, 2),
            'seat_commission' => round($seatCommissionTotal, 2),
            'net_cash' => round($saleTotal - $terminalCommissionTotal - $seatCommissionTotal + $cancellationChargesTotal, 2),
        ],
    ];
}

    public function terminalSalesTerminals()
    {
        if (!checkForSubmenu("terminal-sale")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return ReportFilterScope::terminals('terminal-sale-terminal-filter');
    }

    public function terminalSalesUsers()
    {
        if (!checkForSubmenu("terminal-sale")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return ReportFilterScope::terminalUsers('terminal-sale-user-filter');
    }

    public function terminalSalesRoutes()
    {
        if (!checkForSubmenu("terminal-sale")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return ReportFilterScope::routes('terminal-sale-route-filter');
    }
    public function terminalSalesPdf(Request $request)
    {
        if (!checkForSubmenu("terminal-sale")) {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }

        $request->validate([
            'fromDateTime' => ['nullable', 'date'],
            'toDateTime' => ['nullable', 'date'],
        ]);
        $reportData = $this->filterData($request);
        $tickets = $reportData['record'];
        // Use the same effective terminal scope as the data query, not an
        // untrusted filter value that a restricted user may have submitted.
        $terminalId = ReportFilterScope::terminalId($request, 'terminal-sale-terminal-filter');
        $terminalName = $terminalId
            ? (Terminal::withTrashed()->where('company_id', Auth::user()->company_id)->where('id', $terminalId)->value('name') ?? 'Terminal unavailable')
            : 'All permitted terminals';

        return view('reports.terminalSaleReport', [
            'tickets' => $tickets,
            'visibleColumns' => $this->getVisibleColumns($request),
            'reportFilters' => [
                'from' => $request->filled('fromDateTime') ? date('d-M-Y h:i A', strtotime($request->fromDateTime)) : 'Not specified',
                'to' => $request->filled('toDateTime') ? date('d-M-Y h:i A', strtotime($request->toDateTime)) : 'Not specified',
                'terminal' => $terminalName,
                'status' => \App\Support\TerminalSaleFilters::summary($request),
            ],
        ]);
    }

    private function getVisibleColumns(Request $request): array
    {
        if (!$request->has('visible_columns')) {
            return self::TERMINAL_SALES_COLUMNS;
        }

        $visibleColumns = $request->input('visible_columns');

        if (is_string($visibleColumns)) {
            $visibleColumns = trim($visibleColumns) === ''
                ? []
                : array_map('trim', explode(',', $visibleColumns));
        } elseif (!is_array($visibleColumns)) {
            return self::TERMINAL_SALES_COLUMNS;
        }

        return array_values(array_intersect(self::TERMINAL_SALES_COLUMNS, $visibleColumns));
    }

   public function filterDataDiscount(Request $request)
{
    if (!checkForSubmenu("terminal-sale")) {
        return response()->json(["Error" => ['You are not authorized to access this url']], 403);
    }

    $contact = preg_replace('/[^0-9]/', '', $request->contact ?? '');
    $cnic = preg_replace('/[^0-9]/', '', $request->cnic ?? '');

    $routeIds = is_array($request->route)
        ? array_filter($request->route, fn($r) => $r != 0 && $r != '')
        : [];

    $busIds = is_array($request->bus_number)
        ? array_filter($request->bus_number, fn($b) => $b != 0 && $b != '')
        : [];

    $tickets = Ticket::with([
            'terminal:id,name',
            'busClass:id,name',
            'schedule:id,name,time',
            'bus:id,bus_number',
            'customer:id,name,cnic,contact',
            'route:id,name,via',
        ])
        ->select([
            'id',
            'company_id',
            'terminal_id',
            'bus_class_id',
            'schedule_id',
            'bus_id',
            'customer_id',
            'route_id',
            'schedule_date',
            'schedule_time_exact',
            'seat_no',
            'invoice_id',
            'seat_fare',
            'discount',
            'terminal_discount',
            'schedule_discount',
            'type',
        ])
        ->where('company_id', Auth::user()->company_id)
        ->where(function ($query) use ($request) {
            if (!empty($request->status)) {
                $query->where('type', $request->status);
            } else {
                $query->where('type', 'booked');
            }
        })
        ->where(function ($query) {
            $query->where('discount', '>', 0)
                ->orWhere('terminal_discount', '>', 0)
                ->orWhere('schedule_discount', '>', 0);
        })
        ->when($request->terminal != 0, function ($query) use ($request) {
            return $query->where('terminal_id', $request->terminal);
        })
        ->when($request->schedule != 0, function ($query) use ($request) {
            return $query->where('schedule_id', $request->schedule);
        })
        ->when(!empty($routeIds), function ($query) use ($routeIds) {
            return $query->whereIn('route_id', $routeIds);
        })
        ->when(!empty($busIds), function ($query) use ($busIds) {
            return $query->whereIn('bus_id', $busIds);
        })
        ->when($request->seat_no, function ($query) use ($request) {
            return $query->where('seat_no', 'LIKE', '%' . $request->seat_no . '%');
        })
        ->when($request->invoice, function ($query) use ($request) {
            return $query->where('invoice_id', 'LIKE', '%' . $request->invoice . '%');
        })
        ->when($request->fromDateTime, function ($query) use ($request) {
            return $query->whereRaw(
                "CONCAT(schedule_date, ' ', schedule_time_exact) >= ?",
                [date("Y-m-d H:i:s", strtotime($request->fromDateTime))]
            );
        })
        ->when($request->toDateTime, function ($query) use ($request) {
            return $query->whereRaw(
                "CONCAT(schedule_date, ' ', schedule_time_exact) <= ?",
                [date("Y-m-d H:i:s", strtotime($request->toDateTime))]
            );
        })
        ->when($request->name || $contact || $cnic, function ($query) use ($request, $contact, $cnic) {
            $query->whereHas('customer', function ($q) use ($request, $contact, $cnic) {
                if ($request->name) {
                    $q->where('name', 'LIKE', '%' . $request->name . '%');
                }

                if ($contact) {
                    $q->whereRaw(
                        "REPLACE(REPLACE(REPLACE(contact, '-', ''), ' ', ''), '+', '') LIKE ?",
                        ['%' . $contact . '%']
                    );
                }

                if ($cnic) {
                    $q->whereRaw("REPLACE(cnic, '-', '') LIKE ?", ['%' . $cnic . '%']);
                }
            });
        })
        ->orderBy('schedule_date', 'asc')
        ->orderBy('schedule_time_exact', 'asc')
        ->get();

    return [
        'record' => $tickets
    ];
}
    public function dashboardData(Request $request)
    {
        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $fromDate = isset($validated['from_date']) ? \Carbon\Carbon::parse($validated['from_date'])->startOfDay() : now()->startOfDay();
        $toDate = isset($validated['to_date']) ? \Carbon\Carbon::parse($validated['to_date'])->startOfDay() : now()->startOfDay();
        $limitToTerminal = !checkPermissionButtons("super-data");
        $user = Auth::user();
        $scopeTickets = function ($query) use ($limitToTerminal, $user) {
            $query->where('company_id', $user->company_id);
            if ($limitToTerminal) {
                $query->where('terminal_id', $user->terminal_id);
                }
            };


        // Load the selected period once, then calculate all ticket KPIs in memory.
        $tickets = Ticket::withTrashed()
            ->whereBetween('date', [$fromDate->format('Y-m-d'), $toDate->format('Y-m-d')])
            ->get([
                'company_id', 'terminal_id', 'type', 'customer_id',
                'discount', 'terminal_discount', 'schedule_discount',
                'seat_fare', 'deleted_at',
            ])
            ->where('company_id', $user->company_id);

        if ($limitToTerminal) {
            $tickets = $tickets->where('terminal_id', $user->terminal_id);
        }

        $tickets = $tickets->values();

        $activeCustomerIds = $tickets
            ->whereNull('deleted_at')
            ->pluck('customer_id')
            ->filter()
            ->unique()
            ->values();

        // One historical lookup classifies only customers present in the selected period.
        $repeatCustomerIds = collect();
        if ($activeCustomerIds->isNotEmpty()) {
            $historyQuery = Ticket::query()
                ->whereIn('customer_id', $activeCustomerIds)
                ->where('date', '<', $fromDate->format('Y-m-d'));
            $scopeTickets($historyQuery);
            $repeatCustomerIds = $historyQuery->distinct()->pluck('customer_id');
        }

        $cart = [
            'today_confirm' => 0,
            'today_reserve' => 0,
            'today_cancel' => 0,
            'today_overissue' => 0,
            'today_discount' => 0.0,
            'today_sale' => 0.0,
        ];

        foreach ($tickets as $ticket) {
            if ($ticket->type === 'booked') {
                $cart['today_confirm']++;
                $cart['today_discount'] += (float) $ticket->discount
                    + (float) $ticket->terminal_discount
                    + (float) $ticket->schedule_discount;
            } elseif ($ticket->type === 'advance booking') {
                $cart['today_reserve']++;
            } elseif ($ticket->type === 'canceled') {
                $cart['today_cancel']++;
            } elseif ($ticket->type === 'over-issue') {
                $cart['today_overissue']++;
            }

            if (in_array($ticket->type, ['booked', 'over-issue'], true)) {
                $cart['today_sale'] += (float) $ticket->seat_fare - (float) $ticket->discount;
            }
        }

        $cart['today_new_customers'] = $activeCustomerIds->diff($repeatCustomerIds)->count();
        $cart['today_old_customers'] = $repeatCustomerIds->count();

        $scheduleDate = $toDate->format('Y-m-d');
        $details = ScheduleDetail::where('company_id', $user->company_id)
            ->where('schedule_date', $scheduleDate)
            ->get()
            ->unique('schedule_id')
            ->keyBy('schedule_id');
        $scheduleIds = $details->keys();
        $bookedSeats = Ticket::where('schedule_date', $scheduleDate)
            ->get(['company_id', 'schedule_id', 'seat_no', 'type'])
            ->where('company_id', $user->company_id)
            ->whereIn('schedule_id', $scheduleIds)
            ->where('type', 'booked')
            ->groupBy('schedule_id')
            ->map(function ($tickets) {
                return $tickets->pluck('seat_no')->unique()->count();
            });
        $droppedSchedules = DropSchedule::whereIn('schedule_id', $scheduleIds)
            ->where('schedule_date', $scheduleDate)
            ->pluck('schedule_id')
            ->flip();
        $schedules = Schedule::whereIn('id', $scheduleIds)
            ->with('bus_class:id,seat_map')
            ->get(['id', 'name', 'bus_class_id'])
            ->map(function ($schedule) use ($details, $bookedSeats, $droppedSchedules) {
                $detail = $details->get($schedule->id);
                $schedule->total_seat = $schedule->bus_class ? countSeatFromMap($schedule->bus_class->seat_map) : 0;
                $schedule->booked_seats = (int) ($bookedSeats[$schedule->id] ?? 0);
                $schedule->progress = $schedule->total_seat > 0
                    ? (int) round(($schedule->booked_seats / $schedule->total_seat) * 100)
                    : 0;
                $schedule->departure_time = $detail
                    ? date('h:i A d/m/Y', strtotime($detail->departure_date . ' ' . $detail->departure_time))
                    : '-';
                $schedule->schedule_date = $detail ? date('d/m/Y', strtotime($detail->schedule_date)) : '-';
                $schedule->drop = $droppedSchedules->has($schedule->id);
                return $schedule;
            })->values();

        return [
            'cart' => $cart,
            'schedules' => $schedules,
            'range' => [
                'from' => $fromDate->format('Y-m-d'),
                'to' => $toDate->format('Y-m-d'),
            ],
        ];
    }
}
