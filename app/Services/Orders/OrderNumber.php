<?php

namespace App\Services\Orders;

use App\Models\Company;
use App\Models\Orders\Order;
use App\Models\Sales\SalesCompany;
use Illuminate\Support\Carbon;

/**
 * Order numbers as OrderFlow made them: "<prefix>-<NNN>/<financial year>",
 * e.g. EO-004/26-27. The running number continues per prefix (it does not
 * restart each year), so imported orders carry on seamlessly.
 */
class OrderNumber
{
    /** Next number for the company. Call inside a transaction that has locked the selling company row. */
    public static function next(SalesCompany $company, Carbon|string $orderDate): string
    {
        $prefix = strtoupper($company->prefix);
        $pattern = '/^'.preg_quote($prefix, '/').'-(\d+)/';
        $max = Order::query()->where('order_no', 'like', $prefix.'-%')->pluck('order_no')
            ->reduce(fn (int $max, string $no) => preg_match($pattern, $no, $m) ? max($max, (int) $m[1]) : $max, 0);

        return sprintf('%s-%03d/%s', $prefix, $max + 1, self::financialYear(Carbon::parse($orderDate)));
    }

    /** "26-27" for 1 Apr 2026 – 31 Mar 2027 (start month from Company Settings). */
    public static function financialYear(Carbon $date): string
    {
        $startMonth = Company::current()?->financial_year_start_month ?: 4;
        $startYear = $date->month >= $startMonth ? $date->year : $date->year - 1;

        return sprintf('%02d-%02d', $startYear % 100, ($startYear + 1) % 100);
    }
}
