<?php

namespace App\Http\Controllers\Api\Mobile\Rider;

use App\Http\Controllers\Controller;
use App\LibraryItemStatus;
use App\LibraryStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use Session;
use Validator;

use App\Model\Orders\Orders;
use App\Model\Orders\OrderProcess;
use App\Model\Rider\RiderDeclineOrder;
use Carbon\Carbon;
use App\Model\Bookings\BookingOrderProcess;

use App\PushNotification;
use App\QuickPayCheckout;

use App\Model\Bookings\Bookings;
use App\Model\Bookings\BookingStatus;
use App\Services\RiderCommissionService;
use App\Services\RiderOfferDispatcher;
use Illuminate\Support\Str;


class OrderController extends Controller
{
     public function __construct(
        private readonly RiderCommissionService $riderCommissions,
        private readonly RiderOfferDispatcher $offerDispatcher,
     ) {}

     public function bookings(Request $request) {

     	$data = array();
     	$dataContainer = array();

        $orders = Orders::whereRiderId($request->user()->rider->id)
                        ->whereDoesntHave('riderDeclines', function ($query) use ($request) {
                            $query->where('rider_id', $request->user()->rider->id);
                        })
                        ->whereNull('accepted_at')
                        ->orderby('submitted_at','desc')
                        ->with('cart.payment')
                        ->get();
						
		foreach($orders as $order) {

			$order->job_order_format = "JO " . $order->cart->order_no;
			$order->summary = $order->cart->cartItemSummary();
			$order->cart->address;
			$order->cart->payment;
			$order->payment_method = $order->cart->payment?->title;
			$order->cart->partnerlocation;
			$product_items = $order->cart->cartItemList();    
			$order->cart_total = $order->cart->cartItemTotal();
			
			foreach($product_items as $list) {
			    $list->variance_content = unserialize($list->variance_content);

			    if ($list->item) {
			        $list->price = number_format($list->item->getPrice() + number_format($list->variance_total,2),2);
			    }
			}

			$order->status;  
			$order->submitted_at_ = date("d-m-Y h:ia", strtotime($order->submitted_at));
			$order->formated_submitted_at_ = date("D, d M h:ia", strtotime($order->submitted_at));

			$order->logs = $order->getActionLogs();
			$order->option = 1;

			array_push($dataContainer, $order);
		}


		// Getting the bookings 
		$bookings = Bookings::whereRiderId($request->user()->rider->id)
                        ->orderBy('created_at', 'desc')
                        ->whereNull('accepted_at')
                        ->get();

        foreach($bookings as $booking) {
            
            $booking->job_order_format = "JO " . $booking->job_order;
			$booking->created_at_format = date("D, d M h:ia", strtotime($booking->created_at));

            $booking->booking_date_and_time_format = date('F d, Y', strtotime($booking->booking_date)) . " @ " .  date('h:ia', strtotime($booking->booking_time));
            $booking->delivery_rate_format = number_format($booking->delivery_rate, 2);
            $booking->dropoff;
            $booking->pickup;
            $booking->status;
            $booking->logs = $booking->getActionLogs();
			$booking->option = 2;

            array_push($dataContainer, $booking);
            
        }

		// array_push($dataContainer, array('booking'=>'YES'));
		$data['data'] = $dataContainer;

    	return response()->json($data, 200);

    }
    public function getAcceptedBooking(Request $request) {

    	$data = array();
     	$dataContainer = array();

    	$orders = Orders::whereRiderId($request->user()->rider->id)
    					->whereNotNull('accepted_at')
    					->whereAcceptedByRiderId($request->user()->rider->id)
    					->whereDate('submitted_at', Carbon::today())
	    	 			->orderby('submitted_at','desc')
	    	 			->with('cart')
						->get();
							

		foreach($orders as $order) {
			
			$order->job_order_format = "JO " . $order->cart->order_no;
			$order->summary = $order->cart->cartItemSummary();
			$order->cart->address;
			$order->cart->payment;
			$order->cart->partnerlocation;
			$product_items = $order->cart->cartItemList();    
			$order->cart_total = $order->cart->cartItemTotal();
			
			foreach($product_items as $list) {
			    $list->variance_content = unserialize($list->variance_content);

			    if ($list->item) {
			        $list->price = number_format($list->item->getPrice() + number_format($list->variance_total,2),2);
			    }
			}

			$order->status;  
			$order->submitted_at_ = date("d-m-Y h:ia", strtotime($order->submitted_at));
			$order->formated_submitted_at_ = date("D, d M h:ia", strtotime($order->submitted_at));

			$order->logs = $order->getActionLogs();
			$order->option = 1;

			array_push($dataContainer, $order);
		}

		// Getting the bookings 
		$bookings = Bookings::whereRiderId($request->user()->rider->id)
						->whereNotNull('accepted_at')
						->whereAcceptedByRiderId($request->user()->rider->id)
						->orderBy('created_at', 'desc')
                        ->get();

        foreach($bookings as $booking) {
            
			$booking->job_order_format = "JO " . $booking->job_order;
			$booking->created_at_format = date("D, d M h:ia", strtotime($booking->created_at));

            $booking->booking_date_and_time_format = date('F d, Y', strtotime($booking->booking_date)) . " @ " .  date('h:ia', strtotime($booking->booking_time));
            $booking->delivery_rate_format = number_format($booking->delivery_rate, 2);
            $booking->dropoff;
            $booking->pickup;
            $booking->status;
            $booking->logs = $booking->getActionLogs();
			$booking->option = 2;

            array_push($dataContainer, $booking);
            
        }

		// array_push($dataContainer, array('booking'=>'YES'));
		$data['data'] = $dataContainer;

    	return response()->json($data, 200);
    }

    public function getAcceptedBookingByDate(Request $request) {

    	$data = array();
     	$dataContainer = array();

    	if ($request->input('day_date')=="") {
    		$day = date('Y-m-d');
    	}
    	else {
    		$day = date('Y-m-d', strtotime($request->input('day_date')));
    	}

    	$orders = Orders::whereRiderId($request->user()->rider->id)
    					->whereNotNull('accepted_at')
    					->whereAcceptedByRiderId($request->user()->rider->id)
    					->whereDate('submitted_at', $day)
	    	 			->orderby('submitted_at','desc')
	    	 			->with('cart')
						->paginate(10);
						
		foreach($orders as $order) {
			$order->job_order_format = "JO " . $order->cart->order_no;
			$order->summary = $order->cart->cartItemSummary();
			$order->cart->address;
			$order->cart->payment;
			$order->cart->partnerlocation;
			$product_items = $order->cart->cartItemList();    
			$order->cart_total = $order->cart->cartItemTotal();
			
			foreach($product_items as $list) {
			    $list->variance_content = unserialize($list->variance_content);

			    if ($list->item) {
			        $list->price = number_format($list->item->getPrice() + number_format($list->variance_total,2),2);
			    }
			}

			$order->status;  
			$order->submitted_at_ = date("d-m-Y h:ia", strtotime($order->submitted_at));
			$order->formated_submitted_at_ = date("D, d M h:ia", strtotime($order->submitted_at));

			$order->logs = $order->getActionLogs();
			$order->option = 1;

			array_push($dataContainer, $order);
		}


    	$bookings = Bookings::whereRiderId($request->user()->rider->id)
						->whereNotNull('accepted_at')
						->whereAcceptedByRiderId($request->user()->rider->id)
						->whereDate('created_at', $day)
						->orderBy('created_at', 'desc')
                        ->get();

        foreach($bookings as $booking) {
            
			$booking->job_order_format = "JO " . $booking->job_order;
			$booking->created_at_format = date("D, d M h:ia", strtotime($booking->created_at));

            $booking->booking_date_and_time_format = date('F d, Y', strtotime($booking->booking_date)) . " @ " .  date('h:ia', strtotime($booking->booking_time));
            $booking->delivery_rate_format = number_format($booking->delivery_rate, 2);
            $booking->dropoff;
            $booking->pickup;
            $booking->status;
            $booking->logs = $booking->getActionLogs();
			$booking->option = 2;

            array_push($dataContainer, $booking);
            
        }

		// array_push($dataContainer, array('booking'=>'YES'));
		$data['data'] = $dataContainer;

    	return response()->json($data, 200);
    }

	// merchant accept the booking 
	// this will also assign offer to the rider and then deduct commission from the rider wallet.
	// 
    public function acceptBooking(Orders $order, $action, Request $request) {
		
		$data = array();

		if ($order) {

			$user = $request->user();

            if ($action == "accept") {

                abort_unless(DB::table('rider_api_deliveries')
                    ->join('rider_api_offers', 'rider_api_offers.delivery_id', '=', 'rider_api_deliveries.id')
                    ->where('rider_api_deliveries.legacy_order_id', $order->id)
                    ->where('rider_api_offers.rider_id', $user->rider->id)
                    ->where('rider_api_offers.status', 'pending')
                    ->where('rider_api_offers.expires_at', '>', now())
                    ->exists(), 403, 'This order was not offered to this rider.');

				// Check if the rider has already accepted this order
                $delivery = $this->prepareOrderDelivery($order, $user->rider->id);
				// Check if the rider has sufficient wallet balance
                $this->riderCommissions->ensureSufficientWallet($user->rider->id, $delivery);
				
				$order->accepted_by_rider_id = $user->rider->id;
				$order->booking_status_id = BookingStatus::STATUS_BOOKING_PLACED;
				$order->order_status_id = LibraryStatus::STATUS_ORDER_ACCEPTED;
				$order->accepted_at = now();

				$status = $order->save();

                $this->assignDelivery($delivery, $user->rider->id);

				$data['status'] = 1;


			} else if ($action == "decline") {

				DB::transaction(function () use ($user, $order) {
					$decline = RiderDeclineOrder::query()->firstOrCreate([
						'rider_id' => $user->rider->id,
						'order_id' => $order->id,
					]);

					if ($decline->wasRecentlyCreated) {
						DB::table('rider_api_activity_logs')->insert([
							'rider_id' => $user->rider->id,
							'order_id' => $order->id,
							'type' => 'booking_declined',
							'recorded_at' => now(),
							'created_at' => now(),
							'updated_at' => now(),
						]);
					}
				});
				$data['status'] = 1;
				$data['message'] = 'Order declined.';

			} else if ($action == "pickup") {

				$order->booking_status_id = BookingStatus::STATUS_BOOKING_RIDER_PICKED_UP;
				$order->order_status_id = LibraryStatus::STATUS_RIDER_ON_THE_WAY_TO_CUSTOMER;

				$order->save();

				OrderProcess::updateOrCreate([
                    'status_id' => LibraryStatus::STATUS_RIDER_ON_THE_WAY_TO_CUSTOMER,
                    'order_id' => $order->id,
                    'user_id' => $user->id,
                ]);

                PushNotification::sendPushOrder($order);

                $data['status'] = 1;

			}
			else if ($action == "delivered") {

                $order = DB::transaction(function () use ($order, $user) {
                    $order = Orders::whereKey($order->id)->lockForUpdate()->firstOrFail();
                    QuickPayCheckout::assertOrderDeliveryUnlocked($order->id);
                    $delivery = $this->prepareOrderDelivery($order, $user->rider->id);
                    $this->assignDelivery($delivery, $user->rider->id, 'delivered');

                    $order->booking_status_id = BookingStatus::STATUS_BOOKING_DELIVERED;
                    $order->order_status_id = LibraryStatus::STATUS_DELIVERED;
                    $order->save();

                    OrderProcess::updateOrCreate([
                        'status_id' => LibraryStatus::STATUS_DELIVERED,
                        'order_id' => $order->id,
                        'user_id' => $user->id,
                    ]);
                    $this->riderCommissions->deductForCompletedDelivery(
                        DB::table('rider_api_deliveries')->where('id', $delivery->id)->first()
                    );

                    return $order;
                }, 3);
                PushNotification::sendPushOrder($order);

                $data['status'] = 1;
			}


		}
		else {

			$data['status'] = 0;
			$data['message'] = "Unable to find booking. Please try again";
		}

        return response()->json($data, 200);

    }

    public function acceptJobBooking(Bookings $booking, $action, Request $request) {

    	$data = array();

		if ($booking) {

			$user = $request->user();

			if ($action == "accept") {

                $delivery = $this->prepareBookingDelivery($booking, $user->rider->id);
                $this->riderCommissions->ensureSufficientWallet($user->rider->id, $delivery);

				$booking->accepted_by_rider_id = $user->rider->id;
				$booking->accepted_at = now();
				$status = $booking->save();

                $this->assignDelivery($delivery, $user->rider->id);

				BookingOrderProcess::updateOrCreate([
                    'status_id' => 2, // item pickup  
                    'booking_id' => $booking->id,
                    'user_id' => $user->id,
                ]);

                BookingOrderProcess::updateOrCreate([
                    'status_id' => 3, // item pickup  
                    'booking_id' => $booking->id,
                    'user_id' => $user->id,
                ]);

                PushNotification::sendPushOrder($booking,1);
                $data['status'] = 1;

			} else if ($action == "pickup") {

				$booking->status_id = 4;
				$booking->save();
				BookingOrderProcess::updateOrCreate([
                    'status_id' => 4, // Item Pickup   
                    'booking_id' => $booking->id,
                    'user_id' => $user->id,
                ]);

                PushNotification::sendPushOrder($booking,1);
                $data['status'] = 1;

			}
			else if ($action == "delivered") {

                $delivery = $this->prepareBookingDelivery($booking, $user->rider->id);
                $this->assignDelivery($delivery, $user->rider->id, 'delivered');

				// Item Pickup 
				$booking->status_id = 6;
				$booking->save();

				BookingOrderProcess::updateOrCreate([
                    'status_id' => 5, // Item Pickup   
                    'booking_id' => $booking->id,
                    'user_id' => $user->id,
                ]);

				BookingOrderProcess::updateOrCreate([
                    'status_id' => 6, // item pickup  
                    'booking_id' => $booking->id,
                    'user_id' => $user->id,
                ]);

				// Item Delivered 
                $booking->status_id = 6;
				$booking->save();

                PushNotification::sendPushOrder($booking,1);
                $this->riderCommissions->deductForCompletedDelivery(
                    DB::table('rider_api_deliveries')->where('id', $delivery->id)->first()
                );
                $data['status'] = 1;
			}


		}
		else {

			$data['status'] = 0;
			$data['message'] = "Unable to find booking. Please try again";
		}

        return response()->json($data, 200);

    }

    private function prepareOrderDelivery(Orders $order, int $riderId): object
    {
        $reference = $this->offerDispatcher->dispatchOrder($order);
        abort_if(! $reference, 409, 'The rider delivery could not be prepared.');

        $delivery = DB::table('rider_api_deliveries')->where('reference', $reference)->first();
        abort_if(! $delivery, 409, 'The rider delivery could not be prepared.');
        abort_if($delivery->rider_id && (int) $delivery->rider_id !== $riderId, 409, 'This booking was accepted by another rider.');

        return $delivery;
    }

    private function prepareBookingDelivery(Bookings $booking, int $riderId): object
    {
        $delivery = DB::table('rider_api_deliveries')
            ->where('legacy_booking_id', $booking->id)
            ->first();

        if (! $delivery) {
            $earningsCentavos = max(0, (int) round((float) $booking->delivery_rate * 100));
            $percentage = (float) config('rider.pahatud_commission_percentage', 20);
            $id = DB::table('rider_api_deliveries')->insertGetId([
                'reference' => (string) Str::uuid(),
                'legacy_booking_id' => $booking->id,
                'current_state' => 'offered',
                'merchant_name' => 'Pahatud booking',
                'earnings_centavos' => $earningsCentavos,
                'commission_percentage' => $percentage,
                'commission_centavos' => max(0, (int) round($earningsCentavos * ($percentage / 100))),
                'cod_centavos' => 0,
                'order_count' => 1,
                'is_batched' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $delivery = DB::table('rider_api_deliveries')->where('id', $id)->first();
        }

        abort_if($delivery->rider_id && (int) $delivery->rider_id !== $riderId, 409, 'This booking was accepted by another rider.');

        return $delivery;
    }

    private function assignDelivery(object $delivery, int $riderId, string $state = 'accepted'): void
    {
        $updates = [
            'rider_id' => $riderId,
            'current_state' => $state,
            'accepted_at' => $delivery->accepted_at ?? now(),
            'updated_at' => now(),
        ];
        if ($state === 'delivered') {
            $updates['completed_at'] = now();
        }

        DB::table('rider_api_deliveries')->where('id', $delivery->id)->update($updates);
    }

     public function saveTokenDevice(Request $request) {
        	
        if ($request->input('token')!="") {
        	$user = $request->user();
	        $user->device_token = $request->input('token');
	        $user->device_id = $request->input('device');
	        $user->save();
			return response()->json(['token saved successfully.']);
        }
        else {
        	return response()->json(['Token is empty']);
        }

    }

    public function saveTokenDeviceFood(Request $request) {
        $validated = $request->validate([
            'platform' => ['sometimes', 'required', 'in:ios,android,web'],
        ]);

        if ($request->input('token')!="") {
			$user = $request->user();
			$user->device = $request->input('token');
            $user->device_token_food = $user->device;
	        $user->device_token = $request->input('device');
	        if (array_key_exists('platform', $validated)) {
	            $user->device_platform = $validated['platform'];
	        }
	        $user->save();

	        return response()->json(['token saved successfully.']);
        }
        else {
        	return response()->json(['Token is empty']);
        }
    }

    public function saveTokenDeviceStore(Request $request) {
        
    	if ($request->input('token')!="") {
			$user = $request->user();
	        $user->device_token_store = $request->input('token');
	        $user->device_id = $request->input('device');
	        $user->save();
	        return response()->json(['token saved successfully.']);
        }
        else {
        	return response()->json(['Token is empty']);
        }

    }

}
