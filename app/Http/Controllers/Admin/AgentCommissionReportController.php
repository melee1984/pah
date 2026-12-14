<?php

namespace App\Http\Controllers\Admin;

use App\Agent;
use App\AgentCommission;
use App\Http\Controllers\Controller;
use App\LibraryStatus;
use App\Model\Bookings\BookingStatus;
use App\Model\Cart;
use App\Partners;
use App\Services\AdminCityScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AgentCommissionReportController extends Controller
{
    public function __invoke(Request $request, AdminCityScope $cityScope): View
    {
        $validated = $request->validate([
            'agent_id' => ['nullable', 'integer', 'exists:agents,id'],
            'restaurant_id' => ['nullable', 'integer', 'exists:partners,id'],
            'status' => ['nullable', Rule::in([
                AgentCommission::STATUS_PENDING,
                AgentCommission::STATUS_APPROVED,
                AgentCommission::STATUS_PAID,
                AgentCommission::STATUS_REVERSED,
            ])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $from = Carbon::createFromFormat(
            'Y-m-d',
            $validated['from'] ?? now()->startOfMonth()->toDateString(),
        )->startOfDay();
        $to = Carbon::createFromFormat(
            'Y-m-d',
            $validated['to'] ?? now()->toDateString(),
        )->endOfDay();
        
        $selectedAgentId = isset($validated['agent_id']) ? (int) $validated['agent_id'] : null;
        $selectedRestaurantId = isset($validated['restaurant_id']) ? (int) $validated['restaurant_id'] : null;
        $selectedStatus = $validated['status'] ?? null;

        $baseQuery = AgentCommission::query()
            ->whereBetween('qualified_at', [$from, $to])
            ->whereHas('order', fn (Builder $query) => $query->where(function (Builder $statusQuery) {
                $statusQuery
                    ->whereIn('order_status_id', LibraryStatus::COMPLETED_STATUSES)
                    ->orWhere('booking_status_id', BookingStatus::STATUS_BOOKING_DELIVERED)
                    ->orWhereNotNull('delivered_at');
            }))
            ->when($selectedAgentId, fn ($query) => $query->where('agent_id', $selectedAgentId))
            ->when($selectedRestaurantId, fn ($query) => $query->where('restaurant_id', $selectedRestaurantId))
            ->when($selectedStatus, fn ($query) => $query->where('status', $selectedStatus));

        if ($cityScope->restricted()) {
            $baseQuery->whereHas('restaurant', fn ($query) => $cityScope->partners($query));
        }

        $commissionCount = (clone $baseQuery)->count();
        $earnedQuery = (clone $baseQuery)->where('status', '!=', AgentCommission::STATUS_REVERSED);
        $reversedQuery = (clone $baseQuery)->where('status', AgentCommission::STATUS_REVERSED);

        $commissions = $baseQuery
            ->with([
                'agent:id,name,email',
                'restaurant:id,restaurant_name,agent_id,percentage',
                'order:id,cart_id',
                'order.cart',
                'order.cart.details:id,cart_id,qty,price,variance_total,price_comm_total,variance_total_comm_total',
            ])
            ->latest('qualified_at')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        $commissions->getCollection()->each(function (AgentCommission $commission) {
            $cart = $commission->order?->cart;

            if (! $cart || $cart->commission_pricing !== null || $cart->details->isEmpty()) {
                return;
            }

            $pahatudCommission = round((float) $cart->cartItemAmounts()['total_comm'], 2);
            $commission->setAttribute('report_pahatud_commission_amount', $pahatudCommission);
            $commission->setAttribute(
                'report_commission_amount',
                round($pahatudCommission * ((float) $commission->commission_percentage / 100), 2),
            );
        });

        $agents = $cityScope->agents(Agent::query())->orderBy('name')->get(['id', 'name']);
        $restaurants = $cityScope->partners(Partners::query())
            ->whereNotNull('agent_id')
            ->when($selectedAgentId, fn ($query) => $query->where('agent_id', $selectedAgentId))
            ->orderBy('restaurant_name')
            ->get(['id', 'restaurant_name', 'agent_id']);

        return view('dashboard.pages.report.agent-commissions', [
            'commissions' => $commissions,
            'agents' => $agents,
            'restaurants' => $restaurants,
            'selectedAgentId' => $selectedAgentId,
            'selectedRestaurantId' => $selectedRestaurantId,
            'selectedStatus' => $selectedStatus,
            'from' => $from,
            'to' => $to,
            'metrics' => [
                'count' => $commissionCount,
                'subtotal' => (float) (clone $earnedQuery)->sum(DB::raw('COALESCE(subtotal_amount, order_amount)')),
                'commission' => $this->calculatedCommissionTotal($earnedQuery),
                'reversed' => $this->calculatedCommissionTotal($reversedQuery),
            ],
        ]);
    }

    private function calculatedCommissionTotal(Builder $query): float
    {
        $calculated = $query
            ->leftJoin('order as report_orders', 'report_orders.id', '=', 'agent_commissions.order_id')
            ->leftJoin('cart as report_carts', 'report_carts.id', '=', 'report_orders.cart_id')
            ->leftJoin('cart_details as report_items', 'report_items.cart_id', '=', 'report_orders.cart_id')
            ->selectRaw('agent_commissions.id')
            ->selectRaw(
                'CASE WHEN MAX(CASE WHEN report_carts.commission_pricing IS NULL THEN 0 ELSE 1 END) = 0 AND COUNT(report_items.id) > 0'
                .' THEN ROUND(CASE WHEN report_carts.fulfillment_type IN (?, ?)'
                .' THEN COALESCE(SUM(report_items.qty * (report_items.price + report_items.variance_total)), 0) * ? / 100'
                .' ELSE COALESCE(SUM(report_items.qty * (report_items.price_comm_total + report_items.variance_total_comm_total)), 0) END'
                .' * agent_commissions.commission_percentage / 100, 2)'
                .' ELSE agent_commissions.commission_amount END as calculated_commission',
                [
                    Cart::FULFILLMENT_PICKUP,
                    Cart::FULFILLMENT_DINE_IN,
                    (float) config('checkout.non_delivery_commission_percentage', 5),
                ],
            )
            ->groupBy(
                'agent_commissions.id',
                'agent_commissions.commission_percentage',
                'agent_commissions.commission_amount',
                'report_carts.fulfillment_type',
            );

        return (float) DB::query()
            ->fromSub($calculated, 'calculated_agent_commissions')
            ->sum('calculated_commission');
    }
}
