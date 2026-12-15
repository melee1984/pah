<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Model\Orders\Orders;
use App\Model\Cart;
use App\LibraryStatus;
use App\Services\MerchantStatementAmounts;
use Carbon\Carbon;
use Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
        //
    public function getList(Request $request)
    {
        $validated = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $startDate = Carbon::createFromFormat('Y-m-d', $validated['start_date'] ?? now()->toDateString())->startOfDay();
        $endDate = Carbon::createFromFormat('Y-m-d', $validated['end_date'] ?? ($validated['start_date'] ?? now()->toDateString()))->endOfDay();

        $totalSummary = array();
        $qty =0;
        $fee =0;
        $sub_total =0;
        $total =0;
        $discount =0;
        $total_comm = 0;
        $total_net = 0;

        $orders = Orders::with([
                'cart.payment',
                'cart.address',
                'cart.partnerlocation',
                'cart.diningTable',
                'partner',
                'orderStatus',
                'status',
            ])
            ->wherePartnerId(Auth::User()->merchant->id)
            ->whereNotNull('submitted_at')
            ->whereBetween('submitted_at', [$startDate, $endDate])
            ->orderBy('created_at', 'desc')->get();

        $deliveries = DB::table('rider_api_deliveries')
            ->whereIn('legacy_order_id', $orders->pluck('id'))
            ->get(['id', 'reference', 'legacy_order_id']);

        $proofsByDelivery = DB::table('rider_api_delivery_proofs')
            ->whereIn('delivery_id', $deliveries->pluck('id'))
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('delivery_id');

        $proofsByOrder = $deliveries
            ->groupBy('legacy_order_id')
            ->map(function ($orderDeliveries) use ($proofsByDelivery) {
                return $orderDeliveries->flatMap(function ($delivery) use ($proofsByDelivery) {
                    return $proofsByDelivery->get($delivery->id, collect())->map(function ($proof) use ($delivery) {
                        return [
                            'id' => $proof->reference,
                            'method' => $proof->method,
                            'processing_status' => $proof->processing_status,
                            'created_at' => $proof->created_at,
                            'file_url' => $proof->path
                                ? route('merchant.orders.delivery-proof', [
                                    'delivery' => $delivery->reference,
                                    'proof' => $proof->reference,
                                ])
                                : null,
                        ];
                    });
                })->values();
            });

         foreach($orders as $order) {

            $order->rider;
            $order->submitted_date = Carbon::parse($order->submitted_at ?: $order->created_at)->format('m/d/Y h:i a');
            $summary= $order->cart->cartItemSummary();
            
            $order->cart->cartItemVariance();

            $qty+= (int)$summary['qty'];
            $fee+= number_format((float)$summary['delivery_fee'],2);
            $sub_total+= number_format((float)$summary['sub_total'],2);
            $total+= number_format((float)$summary['total'],2);
            $discount+= number_format((float)$summary['discount'],2);
            $total_comm += number_format((float)$summary['total_comm'],2);
            $total_net += number_format((float)$summary['total'] - (float)$summary['total_comm'],2);

            $order->summary = $summary;
            $order->delivery_proofs = $proofsByOrder->get($order->id, collect())->values();
        }

        $totalSummary['qty'] = $qty;
        $totalSummary['fee'] = number_format($fee,2);
        $totalSummary['discount'] = number_format($discount,2);
        $totalSummary['sub_total'] = number_format($sub_total,2);
        $totalSummary['total'] = number_format($total,2);
        $totalSummary['total_comm'] = number_format($total_comm,2);
        $totalSummary['total_net'] = number_format($total_net,2);
        
        $data['totalSummary'] = $totalSummary;
        $data['orders'] = $orders;

        return response()->json($data, 200)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    public function viewDeliveryProof(string $delivery, string $proof): StreamedResponse
    {
        $attachedProof = DB::table('rider_api_delivery_proofs as proofs')
            ->join('rider_api_deliveries as deliveries', 'deliveries.id', '=', 'proofs.delivery_id')
            ->join('order as orders', 'orders.id', '=', 'deliveries.legacy_order_id')
            ->where('orders.partner_id', Auth::User()->merchant->id)
            ->where('deliveries.reference', $delivery)
            ->where('proofs.reference', $proof)
            ->select('proofs.path')
            ->first();

        abort_if(! $attachedProof || ! $attachedProof->path, 404);
        abort_unless(Storage::disk('local')->exists($attachedProof->path), 404);

        return Storage::disk('local')->response($attachedProof->path);
    }

    public function getListwithFilter(Request $request) {

        $request->validate([
            'dateFilter' => ['sometimes', 'string', 'max:100'],
            'fulfillment_type' => ['nullable', 'in:delivery,pickup,dine_in'],
        ]);

        $totalSummary = array();
        $qty =0;
        $fee =0;
        $convenienceFee = 0;
        $vat = 0;
        $sub_total =0;
        $total =0;
        $discount =0;
        $total_comm = 0;
        $total_net = 0;
        $completedAt = DB::raw('COALESCE(delivered_at, updated_at, submitted_at)');
        $query = Orders::with(['cart', 'cart.address', 'cart.diningTable', 'partner', 'rider', 'orderStatus', 'status'])
            ->wherePartnerId(Auth::User()->merchant->id)
            ->whereNotNull('submitted_at')
            ->whereIn('order_status_id', LibraryStatus::COMPLETED_STATUSES);

        if ($request->filled('dateFilter')) {
            $dateFilter = explode(' - ', $request->input('dateFilter'), 2);

            if (count($dateFilter) !== 2) {
                return response()->json(['message' => 'Please select a valid date and time range.'], 422);
            }

            try {
                $start = Carbon::parse(trim($dateFilter[0]));
                $end = Carbon::parse(trim($dateFilter[1]));
            } catch (\Throwable $exception) {
                return response()->json(['message' => 'Please select a valid date and time range.'], 422);
            }

            if ($start->greaterThan($end)) {
                return response()->json(['message' => 'The report start must be before its end.'], 422);
            }

            $query->whereBetween($completedAt, [$start, $end]);
        } else {
            $query->whereBetween($completedAt, [now()->startOfDay(), now()->endOfDay()]);
        }

        if ($request->filled('fulfillment_type')) {
            $fulfillmentType = $request->input('fulfillment_type');

            $query->whereHas('cart', function ($cartQuery) use ($fulfillmentType) {
                $cartQuery->where(function ($typeQuery) use ($fulfillmentType) {
                    $typeQuery->where('fulfillment_type', $fulfillmentType);

                    if ($fulfillmentType === Cart::FULFILLMENT_DELIVERY) {
                        $typeQuery->orWhereNull('fulfillment_type');
                    }
                });
            });
        }

        $orders = $query->orderByDesc($completedAt)->get();
        $number = fn ($value) => (float) str_replace(',', '', (string) $value);


        foreach($orders as $order) {

            $completedDate = $order->delivered_at ?: $order->updated_at ?: $order->submitted_at;
            $order->completed_date = Carbon::parse($completedDate)->format('m/d/Y h:i a');
            $summary= $order->cart->cartItemSummary();
            
            $order->cart->cartItemVariance();

            $qty+= (int)$summary['qty'];
            $deliveryFee = $number($summary['delivery_fee']);
            $orderTotal = $number($summary['total']);
            $commission = $number($summary['total_comm']);
            $net = MerchantStatementAmounts::net($orderTotal, $commission, $deliveryFee);

            $fee += $deliveryFee;
            $convenienceFee += $number($summary['convenience_fee']);
            $vat += $number($summary['vat_amount']);
            $sub_total += $number($summary['sub_total']);
            $total += $orderTotal;
            $discount += $number($summary['discount']);
            $total_comm += $commission;
            $total_net += $net;

            $summary['gross'] = number_format(MerchantStatementAmounts::gross($orderTotal, $deliveryFee), 2);
            $summary['net'] = number_format($net, 2);
            $order->summary = $summary;
        }

        $totalSummary['qty'] = $qty;
        $totalSummary['fee'] = number_format($fee,2);
        $totalSummary['convenience_fee'] = number_format($convenienceFee, 2);
        $totalSummary['vat_amount'] = number_format($vat, 2);
        $totalSummary['discount'] = number_format($discount,2);
        $totalSummary['sub_total'] = number_format($sub_total,2);
        $totalSummary['total'] = number_format($total,2);
        $totalSummary['gross'] = number_format(MerchantStatementAmounts::gross($total, $fee), 2);
        $totalSummary['total_comm'] = number_format($total_comm,2);
        $totalSummary['total_net'] = number_format($total_net,2);
        
        $data['totalSummary'] = $totalSummary;
        $data['orders'] = $orders;

        return response()->json($data, 200)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');


    }

    public function orderSummary() {
        return $this->merchantOrderSummary((int) Auth::user()->merchant->id);
    }

    public function mobileAwaitingSoaSummary(Request $request)
    {
        $merchant = $request->attributes->get('merchantAccount');
        abort_unless(
            $merchant && ($request->attributes->get('merchantAccessType') === 'parent'
                || $request->user()?->hasRole(\App\Support\MerchantStaffRoles::APP_USER)),
            403,
            'Only merchant owners can view statement totals.',
        );

        return $this->merchantOrderSummary((int) $merchant->id, awaitingSoaOnly: true);
    }

    private function merchantOrderSummary(int $partnerId, bool $awaitingSoaOnly = false)
    {
        $orders = Orders::query()
            ->wherePartnerId($partnerId)
            ->whereNotNull('submitted_at')
            ->when($awaitingSoaOnly, fn ($query) => $query->whereIn('order_status_id', LibraryStatus::COMPLETED_STATUSES))
            ->latest('submitted_at')
            ->get();

        $completed = $orders->whereIn('order_status_id', LibraryStatus::COMPLETED_STATUSES);
        $completed->load('statementItem');
        // Orders assigned to any SOA, including drafts, are excluded.
        $awaitingStatement = $completed->whereNull('statementItem');

        $ordersToPrice = $awaitingSoaOnly ? $awaitingStatement : $completed;
        $ordersToPrice->load('cart.details');
        $number = fn ($value) => (float) str_replace(',', '', (string) $value);
        $ordersToPrice->each(function ($order) use ($number) {
            $summary = $order->cart ? $order->cart->cartItemSummary() : [];
            $order->dashboard_total = $number($summary['total'] ?? 0);
            $order->dashboard_commission = $number($summary['total_comm'] ?? 0);
            $order->dashboard_delivery_fee = $number($summary['delivery_fee'] ?? 0);
        });

        $orderTotal = (float) $awaitingStatement->sum('dashboard_total');
        $commission = (float) $awaitingStatement->sum('dashboard_commission');
        $deliveryFees = round((float) $awaitingStatement->sum('dashboard_delivery_fee'), 2);
        $awaitingSoa = [
            'grossRevenue' => MerchantStatementAmounts::gross($orderTotal, $deliveryFees),
            'commission' => $commission,
            'netRevenue' => MerchantStatementAmounts::net($orderTotal, $commission, $deliveryFees),
            'deliveryFees' => $deliveryFees,
            'awaitingStatementOrders' => $awaitingStatement->count(),
        ];

        if ($awaitingSoaOnly) {
            return response()->json(['record' => $awaitingSoa])
                ->header('Cache-Control', 'no-store');
        }

        $now = now();
        $salesForPeriod = function (Carbon $start) use ($completed, $now) {
            return $completed->filter(function ($order) use ($start, $now) {
                $date = $order->delivered_at ?: $order->updated_at ?: $order->submitted_at;

                return $date && Carbon::parse($date)->between($start, $now);
            })->sum('dashboard_total');
        };

        $salesTrend = collect(range(6, 0))->map(function ($daysAgo) use ($completed, $now) {
            $date = $now->copy()->subDays($daysAgo);
            $sales = $completed->filter(function ($order) use ($date) {
                $completedAt = $order->delivered_at ?: $order->updated_at ?: $order->submitted_at;

                return $completedAt && Carbon::parse($completedAt)->isSameDay($date);
            })->sum('dashboard_total');

            return ['label' => $date->format('D'), 'sales' => $sales];
        })->values();

        $data['record'] = [
            'pendingOrder' => $orders->whereBetween('order_status_id', [1, 6])->count(),
            'completed' => $completed->count(),
            'cancelled' => $orders->where('order_status_id', LibraryStatus::STATUS_CANCELLED)->count(),
            'totalOrders' => $orders->count(),
            'salesToday' => $salesForPeriod($now->copy()->startOfDay()),
            'salesWeek' => $salesForPeriod($now->copy()->startOfWeek()),
            'salesMonth' => $salesForPeriod($now->copy()->startOfMonth()),
            ...$awaitingSoa,
            'averageOrder' => $completed->count() ? $completed->avg('dashboard_total') : 0,
            'completionRate' => $orders->count() ? ($completed->count() / $orders->count()) * 100 : 0,
            'salesTrend' => $salesTrend,
        ];

        return response()->json($data, 200)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');

    }


}
