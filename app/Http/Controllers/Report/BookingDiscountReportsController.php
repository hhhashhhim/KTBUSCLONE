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
        'card-categories', 'card-usage', 'card-register', 'card-expiry',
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
            'card_categories' => DB::table('discount_types')->where('company_id', $companyId)
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function run(Request $request)
    {
        if (!$this->canViewReports()) {
            return response()->json(['message' => 'You are not authorized to view booking discount reports.'], 403);
        }

        $data = $request->validate([
            'report' => ['required', Rule::in(self::REPORTS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'source' => ['nullable', Rule::in(['all', 'discount_card', 'other'])],
            'cnic' => ['nullable', 'string', 'max:20'],
            'card_category_ids' => ['nullable', 'array'],
            'card_category_ids.*' => ['integer', 'min:1'],
            'include_removed' => ['nullable', 'boolean'],
            'route_id' => ['nullable', 'integer', 'min:1'],
            'terminal_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'bus_class_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        if (!empty($data['from']) && $data['from'] > $data['to']) {
            return response()->json(['message' => 'The end date must be on or after the start date.'], 422);
        }

        $data['cnic'] = preg_replace('/\D+/', '', $data['cnic'] ?? '');
        $data['card_category_ids'] = array_values(array_unique(array_map('intval', $data['card_category_ids'] ?? [])));
        if ($data['card_category_ids']) {
            $valid = DB::table('discount_types')->where('company_id', Auth::user()->company_id)
                ->whereIn('id', $data['card_category_ids'])->count();
            if ($valid !== count($data['card_category_ids'])) {
                return response()->json(['message' => 'Choose card categories belonging to your company.'], 422);
            }
        }
        $report = $data['report'];
        if (in_array($report, ['card-register', 'card-expiry'], true)) {
            return $this->cardDirectory($data, $report);
        }
        $base = $this->tickets($data, $report);
        $summary = (clone $base)->selectRaw($this->measures())->first();

        if (in_array($report, ['tickets', 'card-usage'], true)) {
            $page = $this->ticketRows($base)->simplePaginate(50, ['*'], 'page', $data['page'] ?? 1);
        } else {
            $page = $this->groupedRows($base, $report)->simplePaginate(50, ['*'], 'page', $data['page'] ?? 1);
        }

        return response()->json([
            'rows' => $page->items(),
            'page' => $page->currentPage(),
            'has_more' => $page->hasMorePages(),
            'summary' => $summary,
            'from' => $data['from'] ?? null,
            'to' => $data['to'],
            'unattributed_card_tickets' => (int) ($summary->unattributed_card_tickets ?? 0),
        ]);
    }

    private function tickets(array $filters, string $report)
    {
        $query = DB::table('tickets as t')
            ->where('t.company_id', Auth::user()->company_id)
            ->where('t.type', 'booked');
        if (empty($filters['include_removed'])) $query->whereNull('t.deleted_at');

        $toExclusive = Carbon::parse($filters['to'])->addDay()->format('Y-m-d').' 00:00:00';
        $query->where(function ($q) use ($filters, $toExclusive) {
            $q->where(function ($booked) use ($filters, $toExclusive) {
                $booked->whereNotNull('t.booked_time')->where('t.booked_time', '<', $toExclusive);
                if (!empty($filters['from'])) $booked->where('t.booked_time', '>=', $filters['from'].' 00:00:00');
            })->orWhere(function ($created) use ($filters, $toExclusive) {
                $created->whereNull('t.booked_time')->where('t.created_at', '<', $toExclusive);
                if (!empty($filters['from'])) $created->where('t.created_at', '>=', $filters['from'].' 00:00:00');
            });
        });

        // Older tickets did not save the card category. A unique card assignment
        // for the same CNIC can be displayed as an inference, never as a snapshot.
        $legacy = DB::table('discount_assigns')
            ->where('company_id', Auth::user()->company_id)
            ->whereNotNull('cnic')->where('cnic', '<>', '')
            ->selectRaw('company_id, cnic, MAX(card_type_id) AS card_type_id, MIN(created_at) AS first_assigned_at')
            ->groupBy('company_id', 'cnic')->havingRaw('COUNT(*) = 1');
        $query->leftJoin('customers as c', 'c.id', '=', 't.customer_id')
            ->leftJoinSub($legacy, 'legacy_card', function ($join) {
                $join->on('legacy_card.company_id', '=', 't.company_id')
                    ->on('legacy_card.cnic', '=', 'c.cnic')
                    ->on('legacy_card.first_assigned_at', '<=', DB::raw('COALESCE(t.booked_time, t.created_at)'));
            });

        foreach (['route_id' => 'route_id', 'terminal_id' => 'terminal_id', 'user_id' => 'added_by', 'bus_class_id' => 'bus_class_id'] as $filter => $column) {
            if (!empty($filters[$filter])) {
                $query->where('t.'.$column, $filters[$filter]);
            }
        }

        if (!empty($filters['cnic'])) {
            $query->whereRaw("REPLACE(c.cnic, '-', '') = ?", [$filters['cnic']]);
        }

        $source = $filters['source'] ?? 'all';
        if ($source === 'discount_card' || in_array($report, ['card-categories', 'card-usage'], true)) {
            $query->where('t.discount_type', 'discount');
        } elseif ($source === 'other') {
            $query->where(function ($q) {
                $q->whereNull('t.discount_type')->orWhere('t.discount_type', '<>', 'discount');
            });
        }
        if (!empty($filters['card_category_ids'])) {
            $query->where('t.discount_type', 'discount')
                ->whereIn(DB::raw('COALESCE(t.discount_card_type_id, legacy_card.card_type_id)'), array_map('strval', $filters['card_category_ids']));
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
                    ->orWhere('t.points_usage', '>', 0)
                    ->orWhere('t.discount_type', 'discount');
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
            .'COALESCE(SUM(CASE WHEN t.deleted_at IS NOT NULL THEN 1 ELSE 0 END),0) AS removed_tickets, '
            .'COALESCE(SUM(COALESCE(t.seat_fare,0) + COALESCE(t.terminal_discount,0) + COALESCE(t.schedule_discount,0)),0) AS gross_fare, '
            .'COALESCE(SUM(COALESCE(t.discount,0)),0) AS ticket_discount, '
            .'COALESCE(SUM(COALESCE(t.quota_discount,0)),0) AS quota_discount, '
            .'COALESCE(SUM(COALESCE(t.terminal_discount,0)),0) AS terminal_discount, '
            .'COALESCE(SUM(COALESCE(t.schedule_discount,0)),0) AS schedule_discount, '
            .'COALESCE(SUM(COALESCE(t.points_usage,0)),0) AS loyalty_points, '
            .'COALESCE(SUM(COALESCE(t.discount_card_amount,0)),0) AS recorded_card_savings, '
            ."COALESCE(SUM(CASE WHEN t.discount_type = 'discount' AND t.discount_card_type_id IS NULL AND legacy_card.card_type_id IS NULL THEN 1 ELSE 0 END),0) AS unattributed_card_tickets, "
            .'COALESCE(SUM(COALESCE(t.seat_fare,0) - COALESCE(t.discount,0)),0) AS net_sales';
    }

    private function dateExpression(string $format): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return "strftime('{$format}', COALESCE(t.booked_time, t.created_at))";
        }

        return "DATE_FORMAT(COALESCE(t.booked_time, t.created_at), '{$format}')";
    }

    private function groupedRows($query, string $report)
    {
        $month = $this->dateExpression('%Y-%m');
        $day = $this->dateExpression('%Y-%m-%d');

        switch ($report) {
            case 'loyalty-customers':
                $query->selectRaw("COALESCE(c.name, 'Unknown customer') AS group_label, COALESCE(c.cnic, '') AS reference, {$month} AS period")
                    ->groupBy('c.id', 'c.name', 'c.cnic')->groupByRaw($month);
                break;
            case 'customer-discounts':
                $query->selectRaw("COALESCE(c.name, 'Unknown customer') AS group_label, COALESCE(c.cnic, '') AS reference")
                    ->groupBy('c.id', 'c.name', 'c.cnic');
                break;
            case 'card-categories':
                $category = 'COALESCE(t.discount_card_type_id, legacy_card.card_type_id)';
                $query->leftJoin('discount_types as dc', function ($join) use ($category) {
                    $join->on('dc.id', '=', DB::raw($category))->on('dc.company_id', '=', 't.company_id');
                })->selectRaw("COALESCE(t.discount_card_category_name, dc.name, 'Unattributed legacy card') AS group_label, {$category} AS category_id, "
                    ."CASE WHEN t.discount_card_type_id IS NOT NULL THEN 'Recorded' WHEN legacy_card.card_type_id IS NOT NULL THEN 'Inferred from current card' ELSE 'Unknown' END AS attribution")
                    ->groupByRaw("{$category}, t.discount_card_category_name, dc.name, CASE WHEN t.discount_card_type_id IS NOT NULL THEN 'Recorded' WHEN legacy_card.card_type_id IS NOT NULL THEN 'Inferred from current card' ELSE 'Unknown' END");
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
            ->leftJoin('discount_types as dc', function ($join) {
                $join->on('dc.id', '=', DB::raw('COALESCE(t.discount_card_type_id, legacy_card.card_type_id)'))
                    ->on('dc.company_id', '=', 't.company_id');
            })
            ->leftJoin('routes as r', 'r.id', '=', 't.route_id')
            ->leftJoin('terminals as tr', 'tr.id', '=', 't.terminal_id')
            ->leftJoin('users as u', 'u.id', '=', 't.added_by')
            ->selectRaw('t.id, t.invoice_id, COALESCE(t.booked_time, t.created_at) AS created_at, t.seat_no, t.discount_type, c.cnic, '
                ."CASE WHEN t.deleted_at IS NOT NULL THEN 'Removed / cancelled' ELSE 'Active' END AS ticket_status, "
                .'COALESCE(c.name, \'Unknown customer\') AS customer, '
                ."COALESCE(t.discount_card_category_name, dc.name, CASE WHEN t.discount_type = 'discount' THEN 'Unattributed legacy card' ELSE '' END) AS card_category, "
                ."CASE WHEN t.discount_type <> 'discount' OR t.discount_type IS NULL THEN '' WHEN t.discount_card_type_id IS NOT NULL THEN 'Recorded' WHEN legacy_card.card_type_id IS NOT NULL THEN 'Inferred from current card' ELSE 'Unknown' END AS attribution, "
                .'COALESCE(r.name, \'Unknown route\') AS route, '
                .'COALESCE(tr.name, \'Unknown terminal\') AS terminal, '
                .'COALESCE(u.name, \'Unknown user\') AS user_name, '
                .'COALESCE(t.seat_fare,0) + COALESCE(t.terminal_discount,0) + COALESCE(t.schedule_discount,0) AS gross_fare, '
                .'COALESCE(t.discount,0) AS ticket_discount, COALESCE(t.quota_discount,0) AS quota_discount, '
                .'COALESCE(t.terminal_discount,0) AS terminal_discount, COALESCE(t.schedule_discount,0) AS schedule_discount, '
                .'COALESCE(t.points_usage,0) AS loyalty_points, COALESCE(t.discount_card_amount,0) AS recorded_card_savings, '
                .'COALESCE(t.seat_fare,0) - COALESCE(t.discount,0) AS net_sales')
            ->orderByDesc(DB::raw('COALESCE(t.booked_time, t.created_at)'))->orderByDesc('t.id');
    }

    private function cardDirectory(array $filters, string $report)
    {
        $byExpiry = $report === 'card-expiry';
        $query = DB::table('discount_assigns as da')
            ->leftJoin('discount_types as dc', function ($join) {
                $join->on('dc.id', '=', 'da.card_type_id')->on('dc.company_id', '=', 'da.company_id');
            })
            ->where('da.company_id', Auth::user()->company_id);
        if ($byExpiry) {
            $query->whereNotNull('da.expiry_date')->where('da.expiry_date', '<=', $filters['to']);
            if (!empty($filters['from'])) $query->where('da.expiry_date', '>=', $filters['from']);
        } else {
            $query->where('da.created_at', '<', Carbon::parse($filters['to'])->addDay()->format('Y-m-d').' 00:00:00');
            if (!empty($filters['from'])) $query->where('da.created_at', '>=', $filters['from'].' 00:00:00');
        }
        if (!empty($filters['cnic'])) $query->whereRaw("REPLACE(da.cnic, '-', '') = ?", [$filters['cnic']]);
        if (!empty($filters['card_category_ids'])) $query->whereIn('da.card_type_id', $filters['card_category_ids']);

        $summary = (clone $query)->selectRaw('COUNT(*) AS cards, '
            ."SUM(CASE WHEN da.deleted_at IS NULL AND da.expiry_date < CURRENT_DATE THEN 1 ELSE 0 END) AS expired, "
            ."SUM(CASE WHEN da.deleted_at IS NULL AND da.expiry_date >= CURRENT_DATE THEN 1 ELSE 0 END) AS active, "
            ."SUM(CASE WHEN da.deleted_at IS NULL AND da.expiry_date IS NULL THEN 1 ELSE 0 END) AS no_expiry, "
            .'SUM(CASE WHEN da.deleted_at IS NOT NULL THEN 1 ELSE 0 END) AS removed')->first();
        $page = $query->selectRaw('da.id, da.name AS customer, da.cnic, da.rfId AS card_number, '
            .'dc.name AS card_category, da.expiry_date, da.created_at AS assigned_at, '
            ."CASE WHEN da.deleted_at IS NOT NULL THEN 'Removed' WHEN da.expiry_date IS NULL THEN 'No expiry' WHEN da.expiry_date < CURRENT_DATE THEN 'Expired' ELSE 'Active' END AS card_status")
            ->orderBy($byExpiry ? 'da.expiry_date' : 'da.created_at')->orderBy('da.id')
            ->simplePaginate(50, ['*'], 'page', $filters['page'] ?? 1);

        return response()->json([
            'rows' => $page->items(), 'page' => $page->currentPage(), 'has_more' => $page->hasMorePages(),
            'summary' => $summary, 'from' => $filters['from'] ?? null, 'to' => $filters['to'],
            'unattributed_card_tickets' => 0,
        ]);
    }
}
