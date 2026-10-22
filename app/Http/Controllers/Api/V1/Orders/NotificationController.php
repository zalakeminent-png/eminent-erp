<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Orders\OrderNotification;
use App\Models\User;
use App\Services\Structure\StructureScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The current user's order notifications (office or factory side). */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $read = DB::table('order_notification_reads')->where('user_id', $user->id)->pluck('notification_id')->flip();
        $items = $this->visible($user)->with('order:id,order_no')->latest('created_at')->latest('id')->limit(50)->get();

        return response()->json([
            'data' => $items->map(fn (OrderNotification $n) => [
                'id' => $n->id, 'type' => $n->type, 'priority' => $n->priority, 'message' => $n->message, 'target' => $n->target,
                'order' => $n->order ? ['id' => $n->order->id, 'order_no' => $n->order->order_no] : null,
                'read' => $read->has($n->id), 'created_at' => $n->created_at?->toIso8601String(),
            ]),
            'unread' => $this->visible($user)->where('created_at', '>=', now()->subDays(90))->whereNotIn('id', $read->keys())->count(),
        ]);
    }

    public function markRead(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['nullable', 'array', 'max:500'], 'ids.*' => ['integer'], 'all' => ['sometimes', 'boolean']]);
        $user = $request->user();
        $ids = $this->visible($user)->when(empty($data['all']), fn ($q) => $q->whereIn('id', $data['ids'] ?? []))->pluck('id');
        DB::table('order_notification_reads')->insertOrIgnore($ids->map(fn ($id) => ['notification_id' => $id, 'user_id' => $user->id, 'read_at' => now()])->all());

        return response()->json(['message' => 'Marked as read.']);
    }

    /** Office users get office notifications; factory users those of their factories. Never their own actions. */
    private function visible(User $user): Builder
    {
        $query = OrderNotification::query()->where('company_id', Company::current()?->id)
            ->where(fn ($q) => $q->whereNull('actor_id')->orWhere('actor_id', '!=', $user->id));
        if ($user->can('orders.update')) {
            return $query->where('audience', OrderNotification::OFFICE);
        }
        $query->where('audience', OrderNotification::FACTORY);
        $factories = app(StructureScope::class)->factoryIds($user);

        return $factories === null ? $query : $query->whereIn('factory_id', $factories);
    }
}
