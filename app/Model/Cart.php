<?php

namespace App\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use DateTime;
use DateInterval;
use DatePeriod;
use Cache;

use DB;


use App\Model\DeliveryDistance;
use Symfony\Component\HttpFoundation\Session\Session;

class Cart extends Model
{
  protected $table = 'cart';
  public const FULFILLMENT_DELIVERY = 'delivery';

  public const FULFILLMENT_PICKUP = 'pickup';

  public const FULFILLMENT_DINE_IN = 'dine_in';

  public const ORDER_SOURCE_POS = 'pos';

  public const ORDER_SOURCE_QR = 'qr_ordering';

  public const FULFILLMENT_TYPES = [
    self::FULFILLMENT_DELIVERY,
    self::FULFILLMENT_PICKUP,
    self::FULFILLMENT_DINE_IN,
  ];

  protected $fillable = array('user_id', 'session_id', 'active', 'ip_address', 'partner_id', 'address_id', 'payment_id', 'user_long', 'user_lat', 'delivery_date', 'delivery_time', 'sms_code_validated_at', 'partner_location_address_id', 'fulfillment_type', 'dining_table_id', 'order_source', 'qr_ordering_code_id', 'delivery_fee', 'distance_rate', 'duration', 'origin', 'destination', 'discount_amount', 'discount_code', 'notes', 'pos_request_hash');
  protected $hidden = array('created_at', 'updated_at', 'processed_at', 'user_id', 'ip_address', 'pos_request_hash');

  protected $casts = ['commission_pricing' => 'array'];

  public $timestamps = true;

  protected static function booted(): void
  {
    static::saving(function (Cart $cart) {
      if ($cart->order_no && $cart->isDirty('order_no') && ! $cart->getRawOriginal('order_no')
          && $cart->commission_pricing === null
          && Schema::hasColumn('cart', 'commission_pricing')) {
        $cart->commission_pricing = $cart->currentCommissionPricing();
      }
    });
  }

  /**
   * Validate User if has Admin Roles 
   * @return boolean
   */
  public function details()
  {
    return $this->hasMany('App\Model\CartItem', 'cart_id', 'id')->with('item');
  }

  public function address()
  {
    return $this->hasOne('App\Model\CartUserAddress', 'cart_id', 'id');
  }

  public function payment()
  {
    return $this->hasOne('App\PaymentMethod', 'id', 'payment_id');
  }

  public function user()
  {
    return $this->hasOne('App\User', 'id', 'user_id');
  }

  public function partner()
  {
    return $this->hasOne('App\Partners', 'id', 'partner_id');
  }

  public function order()
  {
    return $this->hasOne('App\Model\Orders\Orders', 'cart_id', 'id');
  }

  public function partnerlocation()
  {
    return $this->hasOne('App\PartnerLocation', 'id', 'partner_location_address_id');
  }

  public function diningTable()
  {
    return $this->belongsTo('App\PartnerLocationTable', 'dining_table_id');
  }

  public function requiresDelivery(): bool
  {
    return ($this->fulfillment_type ?: self::FULFILLMENT_DELIVERY) === self::FULFILLMENT_DELIVERY;
  }

  public function hasUnavailableProductsAtLocation(?string $channel = null): bool
  {
    if (! $this->partner_location_address_id) {
      return true;
    }

    $this->loadMissing('details.item.locationAvailability');
    if ($channel !== null) {
      $this->loadMissing('details.item.locationChannelAvailability');
    }

    return $this->details->contains(function ($detail) use ($channel) {
      return ! $detail->item
        || ! $detail->item->isAvailableAtLocation((int) $this->partner_location_address_id, $channel);
    });
  }

  /**
   * [cartSummary description]
   * @return [type] [description]
   */
  public function cartItemSummary()
  {

    $amounts = $this->cartItemAmounts();

    $summary = array(
      'sub_total' => number_format($amounts['sub_total'], 2),
      'delivery_fee' => number_format($amounts['delivery_fee'], 2),
      'convenience_fee' => number_format($amounts['convenience_fee'], 2),
      'vat_amount' => number_format($amounts['vat_amount'], 2),
      'discount' => number_format($amounts['discount'], 2),
      'fulfillment_discount' => number_format($amounts['fulfillment_discount'], 2),
      'total' => number_format($amounts['total'], 2),
      'qty' => $amounts['qty'],
      'total_comm' => number_format($amounts['total_comm'], 2),
      'currency' => "₱",
    );

    return $summary;
  }
  /**
   * [cartItemList description]
   * @return [type] [description]
   */
  public function cartItemList()
  {

    return $this->details;
  }

  public function cartItemVariance()
  {

    foreach ($this->details as $list) {

      $list->variance_content = unserialize($list->variance_content);

      if ($list->item) {
        // I can call this because I am using hasOne 
        $list->item->price = $list->item->getPrice() + $list->variance_total;
      }
    }

    return $this->details;
  }

  /**
   * [getTotalCartForToday description]
   * @return [type] [description]
   */
  public function generateOrderNo()
  {

    $order = Cart::count();
    $length = 6;
    return $orderNo = substr(str_repeat(0, $length) . "82" . $order, -$length);
  }
  /**
   * [getTimingsSchedule description]
   * @return [type] [description]
   */
  // public function getTimingsSchedule()
  // {

  //   $data = array();
  //   $begin = new DateTime(date('H:m', time()));
  //   $end = new DateTime("19:00");

  //   array_push($data, array('time' => 'ASAP'));
  //   $interval = DateInterval::createFromDateString('45 min');

  //   $times = new DatePeriod($begin, $interval, $end);

  //   foreach ($times as $time) {
  //     array_push($data, array('time' => $time->add($interval)->format('M d Y - g:i A')));
  //   }

  //   return $data;
  // }

 public function getTimingsSchedule(
    $days = 2, 
    $customDurationMinutes = 30, 
    $customStartDate = null, 
    $dayStartTime = '08:00', 
    $dayEndTime = '23:00',
    $intervalMinutes = 45
) {
    $data = [];

    // Determine start date
    $startDate = $customStartDate 
        ? new DateTime($customStartDate) 
        : new DateTime(); // default: today

    $now = new DateTime(); // current time for comparison

    for ($i = 0; $i < $days; $i++) {
        $date = clone $startDate;
        $date->modify("+$i day");
        $dateString = $date->format('F d, Y');

        $times = [];

        // Determine start time
        if ($i === 0) {
            // First day: current time + custom duration
            $begin = clone $now;
            $begin->add(new DateInterval("PT{$customDurationMinutes}M"));

            // Round up to the next interval
            $minutes = (int)$begin->format('i');
            $remainder = $intervalMinutes - ($minutes % $intervalMinutes);
            if ($remainder != $intervalMinutes) {
                $begin->add(new DateInterval("PT{$remainder}M"));
            }

            // Add ASAP as the first slot
            $times[] = [
                'time' => 'ASAP',
                'disabled' => false
            ];
        } else {
            // Other days: fixed start time
            $begin = DateTime::createFromFormat('Y-m-d H:i', $date->format('Y-m-d') . " $dayStartTime");
        }

        // End time for the day
        $end = DateTime::createFromFormat('Y-m-d H:i', $date->format('Y-m-d') . " $dayEndTime");

        $interval = new DateInterval("PT{$intervalMinutes}M");
        $period = new DatePeriod($begin, $interval, $end);

        foreach ($period as $time) {
            // Compare with current time only for today
            $disabled = false;
            if ($i === 0 && $time < $now) {
                $disabled = true;
            }

            $times[] = [
                'time' => $time->format('g:i A'),
                'disabled' => $disabled
            ];
        }

        $data[] = [
            'date'  => $dateString,
            'times' => $times,
        ];
    }

    return $data;
}

  /**
   * Validate and get the current delivery for this cart 
   * @return [type] [description]
   */
  public function deliveryRate($store_location_id = null)
  {

    try {

      if (!$this->partner)
        return;

      // recheck the number of partner available 
      // and if multiple then validate asa ang pinaka duol 

      

      if ($store_location_id == null) {
          $nearest_store_location = DB::table('partner_location')
          ->select('id', 'latitude', 'longtitude', 'address_1', DB::raw('
                  (select ST_Distance_Sphere(
                    point(partner_location.longtitude, partner_location.latitude),
                    point(' . $this->user_long . ', ' . $this->user_lat . ')) * 0.001 / 1000)  as meter'))
          ->whereActive(1)
          ->wherePartnerId($this->partner->id)
          ->orderby('meter', 'asc')
          ->first();
      }
      else 
      { 
        $nearest_store_location = DB::table('partner_location')
          ->select('id', 'latitude', 'longtitude', 'address_1')
          ->whereActive(1)
          ->wherePartnerId($this->partner->id)
          ->whereId($store_location_id)
          ->first();
      }

      if (!$nearest_store_location) {
        return false;
      }
     
      // Saving location of the partner 
      // $this->partner_location_address_id = $nearest_store_location->id; // removing this since this doesn't require anymore. 
      // we have this partner_location_address_id sa cart table. so we can use that instead of this.
      // $part_coordinate = $this->partner->location->latitude.",".$this->partner->location->longtitude;
      $part_coordinate = $nearest_store_location->latitude . "," . $nearest_store_location->longtitude;
    // mau coordinate niiya sa user 
      $user_coordinate = $this->user_lat . "," . $this->user_long;

      // \Log::info('Computing delivery rate for cart', [
      //   'cart_id' => $this->id,
      //   'partner_id' => $this->partner->id,
      //   'user_coordinate' => $user_coordinate,
      //   'partner_coordinate' => $part_coordinate,
      // ]);

      \Log::info(['Partner/Merchant/Restuarnat Information' => $nearest_store_location]);
      // \Log::info(['Cart Information' => $this]);

      $data = DeliveryDistance::getCoordinateComputation($part_coordinate, $user_coordinate);

      // \Log::info(['delivery_rate_data' => $data]);
      // \Log::info(['Nearest Partner Location' => $nearest_store_location]);

      //
      $delivery_fee = str_replace(',', '', (string) ($data['rate'] ?? 0));
      $this->delivery_fee = is_numeric($delivery_fee) ? round((float) $delivery_fee, 2) : 0;
      $this->distance_rate = $data['distance'] ?? 0;
      $this->duration = $data['duration'] ?? '';
      $this->origin = $data['origin'] ?? '';
      $this->destination = $data['destination'] ?? '';

      // $this->delivery_fee = 50;
      // $this->distance_rate = "7KM";
      // $this->duration = "10mins";
      // $this->origin = "";
      // $this->destination = "";

      // Check if with special features for the delivery fee;
      $this->validateDeliveryFee();

      return $this->save();

    } catch (\Throwable $e) {

      \Log::error('Error during delivery rate computation. ' . $e->getMessage());

      return false;
    }
  }

  public function validateDeliveryFee()
  {

    if ($this->partner->account_type_id == 4) {
      if ($this->partner->no_delivery_fee) {
        $this->delivery_fee = 0;
      }
    }

  }

  public function cartItemTotal()
  {
    return $this->cartItemAmounts()['total'];
  }

  public function cartItemAmounts(): array
  {
    $qty = 0;
    $subTotal = 0;
    $totalCommission = 0;
    $fulfillmentDiscount = 0;
    $discount = (float) $this->discount_amount;
    $deliveryFee = (float) $this->delivery_fee;
    $items = $this->relationLoaded('details')
      ? $this->getRelation('details')
      : CartItem::query()->where('cart_id', $this->getKey())->get();

    $pricing = $this->commissionPricing();

    foreach ($items as $item) {
      $itemQty = (int) $item->qty;
      [$itemPrice, $itemCommission, $legacyAdjustment] = $this->commissionLineAmounts($item, $pricing);

      $qty += $itemQty;
      $subTotal += $itemQty * $itemPrice;
      $totalCommission += $itemQty * $itemCommission;
      $discount += $itemQty * (float) $item->discount_amount;
      $fulfillmentDiscount += $itemQty * $legacyAdjustment;
    }

    $discount += $fulfillmentDiscount;

    if ($pricing['rate'] !== null && ! $pricing['addup']) {
      $totalCommission = round($subTotal * ($pricing['rate'] / 100), 2);
    }

    $convenienceFeeBase = max(0, $subTotal - $fulfillmentDiscount);
    $convenienceFee = round($convenienceFeeBase * (float) config('checkout.convenience_fee_rate', 0.05), 2);
    $vatAmount = round($convenienceFee * ((float) config('checkout.vat_rate', 0) / 100), 2);

    return [
      'qty' => $qty,
      'sub_total' => $subTotal,
      'delivery_fee' => $deliveryFee,
      'convenience_fee' => $convenienceFee,
      'vat_amount' => $vatAmount,
      'discount' => $discount,
      'fulfillment_discount' => $fulfillmentDiscount,
      'total' => max(0, ($subTotal + $deliveryFee + ($convenienceFee - $vatAmount)) - $discount),
      'total_comm' => $totalCommission,
    ];
  }

  public function fulfillmentCommissionPercentage(): ?float
  {
    return $this->commissionPricing()['rate'];
  }

  public function unitPrice(CartItem $item): float
  {
    return $this->commissionLineAmounts($item, $this->commissionPricing())[0];
  }

  private function commissionLineAmounts(CartItem $item, array $pricing): array
  {
    $price = (float) $item->price + (float) $item->variance_total;
    $commission = (float) $item->price_comm_total + (float) $item->variance_total_comm_total;

    if ($pricing['rate'] === null || ! $pricing['addup']) {
      return [$price, $commission, 0];
    }

    $basePrice = max(0, $price - $commission);
    $adjustedCommission = round($basePrice * ($pricing['rate'] / 100), 2);

    if ($pricing['legacy']) {
      return [$price, $adjustedCommission, max(0, $commission - $adjustedCommission)];
    }

    return [$basePrice + $adjustedCommission, $adjustedCommission, 0];
  }

  public function commissionPricing(): array
  {
    if ($this->commission_pricing !== null) {
      return $this->commission_pricing;
    }

    // Orders placed before rates were saved must retain their original pricing.
    if ($this->order_no || $this->submitted_at) {
      return [
        'rate' => $this->requiresDelivery() ? null : (float) config('checkout.non_delivery_commission_percentage', 5),
        'addup' => (bool) ($this->partner_id || $this->relationLoaded('partner') ? $this->partner?->addup : false),
        'legacy' => true,
      ];
    }

    return $this->currentCommissionPricing();
  }

  private function currentCommissionPricing(): array
  {
    $merchant = $this->partner_id || $this->relationLoaded('partner') ? $this->partner : null;
    $channel = $this->order_source === self::ORDER_SOURCE_POS
      ? self::ORDER_SOURCE_POS
      : ($this->fulfillment_type ?: self::FULFILLMENT_DELIVERY);
    $default = in_array($channel, [self::FULFILLMENT_PICKUP, self::FULFILLMENT_DINE_IN], true)
      ? (float) config('checkout.non_delivery_commission_percentage', 5)
      : null;
    $rate = $merchant?->pahatud_comm_discount ? null : ($merchant?->commission_rates[$channel] ?? $default);

    return ['rate' => $rate === null ? null : (float) $rate, 'addup' => (bool) $merchant?->addup, 'legacy' => false];
  }

  public function isEmpty(): bool
  {
     $session_id = session()->getId();
     // Retrieve cart for current session
      $cart = Cart::where('session_id', $session_id)->first();

      // If no cart exists or it has no items, return true
      if (!$cart || $cart->cartItemList()->count() === 0) {
          return true;
      }

      return false;
  }

}
