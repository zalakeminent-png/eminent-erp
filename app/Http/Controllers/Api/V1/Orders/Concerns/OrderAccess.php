<?php

namespace App\Http\Controllers\Api\V1\Orders\Concerns;

use App\Models\Company;
use App\Models\Orders\Order;
use App\Services\Structure\StructureScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which orders a user may see: those of the operating company and, unless
 * they hold factories.access-all, only orders of factories they are assigned
 * to. Out-of-scope orders answer 404 so they are not disclosed.
 */
trait OrderAccess
{
    protected function scopeOrders(Builder $query): Builder
    {
        $query->where($query->qualifyColumn('company_id'), Company::current()?->id);
        $ids = app(StructureScope::class)->factoryIds(request()->user());

        return $ids === null ? $query : $query->whereIn($query->qualifyColumn('factory_id'), $ids);
    }

    /** For dispatches and raw material requests: limit to visible orders. */
    protected function scopeThroughOrder(Builder $query): Builder
    {
        return $query->whereHas('order', fn (Builder $q) => $this->scopeOrders($q));
    }

    protected function ensureOrder(?Order $order): void
    {
        abort_unless($order && $order->company_id === Company::current()?->id, 404);
        abort_unless(app(StructureScope::class)->factoryIds(request()->user()) === null
            || app(StructureScope::class)->canAccessFactory(request()->user(), $order->factory_id), 404);
    }
}
