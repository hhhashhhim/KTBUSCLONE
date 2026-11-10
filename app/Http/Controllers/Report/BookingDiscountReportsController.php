<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\Bus\BusClass;
use App\Models\admin\Role;
use App\Models\Route\Route;
use App\Models\Terminal;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BookingDiscountReportsController extends Controller
{
    private const REPORTS = [
        'loyalty-customers', 'customer-discounts', 'routes', 'terminals',
        'staff', 'bus-classes', 'daily', 'monthly', 'methods', 'tickets',
    ];

    public function options()
    {
        if (!$this->canViewReports()) {
            return response()->json(['message' => 'You are not authorized to view booking discount reports.'], 403);
        }

        $companyId = Auth::user()->company_id;

        return response()->json([
            'routes' => Route::where('company_id', $companyId)->orderBy('name')->get(['id', 'name']),
            'terminals' => Terminal::where('company_id', $companyId)->orderBy('name')->get(['id', 'name']),
            'users' => User::where('company_id', $companyId)->orderBy('name')->get(['id', 'name']),
            'bus_classes' => BusClass::where('company_id', $companyId)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function run(Request $request)
    {
        if (!$this->canViewReports()) {
            return response()->json(['message' => 'You are not authorized to view booking discount reports.'], 403);
        }

        $data = $request->validate([
            'report' => ['required', Rule::in(self::REPORTS)],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'route_id' => ['nullable', 'integer', 'min:1'],
            'terminal_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'bus_class_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $from = Carbon::parse($data['from']);
        $to = Carbon::parse($data['to']);
        if ($from->diffInDays($to) > 366) {
            return response()->json(['message' => 'Choose a date range of one year or less.'], 422);
        }

        $report = $data['report'];
        $base = $this->tickets($data, $report);
        $summary = (clone $base)->selectRaw($this->measures())->first();

        if ($report === 'tickets') {
            $page = $this->ticketRows($base)->simplePaginate(50);
        } else {
            $page = $this->groupedRows($base, $report)->simplePaginate(50);
        }

        return response()->json([
            'rows' => $page->items(),
            'page' => $page->currentPage(),
            'has_more' => $page->hasMorePages(),
            'summary' => $summary,
            'from' => $data['from'],
            'to' => $data['to'],
        ]);
    }

    private function tickets(array $filters, string $report)
    {
        $query = DB::table('tickets as t')
            ->where('t.company_id', Auth::user()->company_id)
            ->where('t.type', 'booked')
            ->whereNull('t.deleted_at')
            ->where('t.created_at', '>=', $filters['from'].' 00:00:00')
            ->where('t.created_at', '<', Carbon::parse($filters['to'])->addDay()->format('Y-m-d').' 00:00:00');

        foreach (['route_id' => 'route_id', 'terminal_id' => 'terminal_id', 'user_id' => 'added_by', 'bus_class_id' => 'bus_class_id'] as $filter => $column) {
            if (!empty($filters[$filter])) {
                $query->where('t.'.$column, $filters[$filter]);
            }
        }

        if ($report === 'loyalty-customers') {
            $query->where(function ($q) {
                $q->where('t.points_usage', '>', 0)->orWhere('t.discount_type', 'card');
            });
        } else {
            $query->where(function ($q) {
                $q->where('t.discount', '>', 0)
                    ->orWhere('t.terminal_discount', '>', 0)
                    ->orWhere('t.schedule_discount', '>', 0)
                    ->orWhere('t.points_usage', '>', 0);
            });
        }

        return $query;
    }

    private function canViewReports(): bool
    {
        $role = Role::find(Auth::user()->role_id);
        $reportModule = collect($role->permissions ?? [])->firstWhere('name', 'reports');
        $hasNewPermission = collect($reportModule['childs'] ?? [])->contains('name', 'booking-discount-reports');

        // Existing sessions and roles may still have the old report menu shape.
        // An explicit denial of the new permission always takes precedence.
        return checkForSubmenu($hasNewPermission ? 'booking-discount-reports' : 'close-trip');
    }

    private function measures(): string
    {
        // quota_discount is already included in discount: never add it twice.
        return 'COUNT(t.id) AS seats, COUNT(DISTINCT t.invoice_id) AS invoices, '
            .'COALESCE(SUM(COALESCE(t.seat_fare,0) + COALESCE(t.terminal_discount,0) + COALESCE(t.schedule_discount,0)),0) AS gross_fare, '
            .'COALESCE(SUM(COALESCE(t.discount,0)),0) AS ticket_discount, '
            .'COALESCE(SUM(COALESCE(t.quota_discount,0)),0) AS quota_discount, '
            .'COALESCE(SUM(COALESCE(t.terminal_discount,0)),0) AS terminal_discount, '
            .'COALESCE(SUM(COALESCE(t.schedule_discount,0)),0) AS schedule_discount, '
            .'COALESCE(SUM(COALESCE(t.points_usage,0)),0) AS loyalty_points, '
            .'COALESCE(SUM(COALESCE(t.seat_fare,0) - COALESCE(t.discount,0)),0) AS net_sales';
    }

    private function dateExpression(string $format): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "strftime('{$format}', t.created_at)";
        }

        return "DATE_FORMAT(t.created_at, '{$format}')";
    }

    private function groupedRows($query, string $report)
    {
        $month = $this->dateExpression('%Y-%m');
        $day = $this->dateExpression('%Y-%m-%d');

        switch ($report) {
            case 'loyalty-customers':
                $query->leftJoin('customers as c', 'c.id', '=', 't.customer_id')
                    ->selectRaw("COALESCE(c.name, 'Unknown customer') AS group_label, COALESCE(c.cnic, '') AS reference, {$month} AS period")
                    ->groupBy('c.id', 'c.name', 'c.cnic')->groupByRaw($month);
                break;
            case 'customer-discounts':
                $query->leftJoin('customers as c', 'c.id', '=', 't.customer_id')
                    ->selectRaw("COALESCE(c.name, 'Unknown customer') AS group_label, COALESCE(c.cnic, '') AS reference")
                    ->groupBy('c.id', 'c.name', 'c.cnic');
                break;
            case 'routes':
                $query->leftJoin('routes as r', 'r.id', '=', 't.route_id')
                    ->selectRaw("COALESCE(r.name, 'Unknown route') AS group_label")
                    ->groupBy('r.id', 'r.name');
                break;
            case 'terminals':
                $query->leftJoin('terminals as tr', 'tr.id', '=', 't.terminal_id')
                    ->selectRaw("COALESCE(tr.name, 'Unknown terminal') AS group_label")
                    ->groupBy('tr.id', 'tr.name');
                break;
            case 'staff':
                $query->leftJoin('users as u', 'u.id', '=', 't.added_by')
                    ->selectRaw("COALESCE(u.name, 'Unknown user') AS group_label")
                    ->groupBy('u.id', 'u.name');
                break;
            case 'bus-classes':
                $query->leftJoin('bus_classes as bc', 'bc.id', '=', 't.bus_class_id')
                    ->selectRaw("COALESCE(bc.name, 'Unknown bus class') AS group_label")
                    ->groupBy('bc.id', 'bc.name');
                break;
            case 'daily':
                $query->selectRaw("{$day} AS group_label")->groupByRaw($day);
                break;
            case 'monthly':
                $query->selectRaw("{$month} AS group_label")->groupByRaw($month);
                break;
            case 'methods':
                $method = "CASE WHEN t.discount_type = 'card' THEN 'Loyalty card' WHEN t.discount_type = 'discount' THEN 'Discount card' WHEN COALESCE(t.discount_type,'') = '' THEN 'Fare/other discount' ELSE t.discount_type END";
                $query->selectRaw("{$method} AS group_label")->groupByRaw($method);
                break;
        }

        return $query->selectRaw($this->measures())->orderBy('group_label');
    }

    private function ticketRows($query)
    {
        return $query
            ->leftJoin('customers as c', 'c.id', '=', 't.customer_id')
            ->leftJoin('routes as r', 'r.id', '=', 't.route_id')
            ->leftJoin('terminals as tr', 'tr.id', '=', 't.terminal_id')
            ->leftJoin('users as u', 'u.id', '=', 't.added_by')
            ->selectRaw('t.id, t.invoice_id, t.created_at, t.seat_no, t.discount_type, '
                .'COALESCE(c.name, \'Unknown customer\') AS customer, '
                .'COALESCE(r.name, \'Unknown route\') AS route, '
                .'COALESCE(tr.name, \'Unknown terminal\') AS terminal, '
                .'COALESCE(u.name, \'Unknown user\') AS user_name, '
                .'COALESCE(t.seat_fare,0) + COALESCE(t.terminal_discount,0) + COALESCE(t.schedule_discount,0) AS gross_fare, '
                .'COALESCE(t.discount,0) AS ticket_discount, COALESCE(t.quota_discount,0) AS quota_discount, '
                .'COALESCE(t.terminal_discount,0) AS terminal_discount, COALESCE(t.schedule_discount,0) AS schedule_discount, '
                .'COALESCE(t.points_usage,0) AS loyalty_points, '
                .'COALESCE(t.seat_fare,0) - COALESCE(t.discount,0) AS net_sales')
            ->orderByDesc('t.created_at')->orderByDesc('t.id');
    }
}
