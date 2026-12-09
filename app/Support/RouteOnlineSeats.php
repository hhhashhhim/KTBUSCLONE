<?php

namespace App\Support;

use App\Models\Route\RouteOnlineTerminal;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class RouteOnlineSeats
{
    public static function available(): bool
    {
        return Schema::hasColumn('route_online_terminals', 'allowed_seats');
    }

    /** One lookup for a whole departure search; never accept terminal identity from the request. */
    public static function overrides(array $routeIds, int $companyId, int $terminalId): array
    {
        if (!$routeIds || !static::available()) return [];
        return RouteOnlineTerminal::where('company_id', $companyId)->where('terminal_id', $terminalId)
            ->whereIn('route_id', $routeIds)->pluck('allowed_seats', 'route_id')->all();
    }

    public static function restriction($route, array $overrides): ?string
    {
        if (!$route) return null;
        $value = $overrides[$route->id] ?? $route->online_seat_choices;
        return trim((string) $value) === '' ? null : $value;
    }

    public static function choices($route, $user): ?array
    {
        $restriction = static::restriction($route, static::overrides([$route->id], (int) $user->company_id, (int) $user->terminal_id));
        return $restriction === null ? null : array_values(array_filter(array_map('trim', explode(',', $restriction)), 'strlen'));
    }

    public static function normalize($value, string $field): string
    {
        $value = trim((string) $value);
        if ($value === '') return '';
        if (!preg_match('/^\d+(?:\s*,\s*\d+)*\s*,?$/', $value)) {
            throw ValidationException::withMessages([$field => 'Enter comma-separated seat numbers, for example 1,2,3.']);
        }
        $seats = array_unique(array_map('intval', array_filter(explode(',', rtrim($value, ',')), 'strlen')));
        if (min($seats) < 1 || max($seats) > 9999) {
            throw ValidationException::withMessages([$field => 'Seat numbers must be between 1 and 9999.']);
        }
        return implode(',', $seats);
    }
}
