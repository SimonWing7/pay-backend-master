<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Times are stored in UTC; people read them in Dubai time. These helpers turn
 * a date someone picks on a dashboard ("9 Dec") into the UTC moments that
 * Dubai day covers, so a payment at 02:00 Dubai time on 9 Dec is counted on
 * the 9th, not on the 8th as a plain whereDate() on UTC would.
 */
class DubaiTime
{
    public static function zone(): string
    {
        return (string) config('app.display_timezone', 'Asia/Dubai');
    }

    /** The first UTC moment of that Dubai day. */
    public static function dayStartUtc(string $date): Carbon
    {
        return Carbon::parse($date, self::zone())->startOfDay()->utc();
    }

    /** The first UTC moment after that Dubai day ends. */
    public static function dayEndUtc(string $date): Carbon
    {
        return Carbon::parse($date, self::zone())->startOfDay()->addDay()->utc();
    }

    /** Limit $column to the Dubai days from $from to $to (both inclusive, either optional). */
    public static function whereBetweenDays(EloquentBuilder|QueryBuilder $query, ?string $from, ?string $to, string $column = 'created_at'): EloquentBuilder|QueryBuilder
    {
        if (!empty($from)) {
            $query->where($column, '>=', self::dayStartUtc($from));
        }
        if (!empty($to)) {
            $query->where($column, '<', self::dayEndUtc($to));
        }

        return $query;
    }

    /**
     * One value per Dubai day for the last $days days (oldest first), for the
     * dashboard charts: a count of rows, or the sum of $sumColumn when given.
     *
     * @return array{labels: list<string>, data: list<int|float>}
     */
    public static function daily(EloquentBuilder $query, int $days, string $column = 'created_at', ?string $sumColumn = null): array
    {
        $today = now(self::zone())->startOfDay();
        $values = [];
        $labels = [];
        for ($i = $days; $i >= 0; $i--) {
            $day = $today->copy()->subDays($i);
            $values[$day->format('Y-m-d')] = $sumColumn ? 0.0 : 0;
            $labels[] = $day->format('M d');
        }

        $select = [$column . ' as dubai_day_at'];
        if ($sumColumn) {
            $select[] = $sumColumn . ' as dubai_day_value';
        }

        $query->where($column, '>=', $today->copy()->subDays($days)->utc())
            ->toBase()
            ->get($select)
            ->each(function ($row) use (&$values, $sumColumn) {
                $key = Carbon::parse($row->dubai_day_at, 'UTC')->setTimezone(self::zone())->format('Y-m-d');
                if (isset($values[$key])) {
                    $values[$key] += $sumColumn ? (float) $row->dubai_day_value : 1;
                }
            });

        return ['labels' => $labels, 'data' => array_values($values)];
    }

    /** [first, last] UTC moments of the current Dubai calendar month. */
    public static function currentMonthUtc(): array
    {
        $now = now(self::zone());

        return [$now->copy()->startOfMonth()->utc(), $now->copy()->endOfMonth()->utc()];
    }
}
