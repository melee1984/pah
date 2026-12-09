<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use App\Products;
use App\ProductItemHeader;
use App\PartnerLocation;
use App\ProductLocationAvailability;
use App\ProductLocationChannelAvailability;
use App\User;
use Auth;
use Str;

use Image;

class ItemController extends Controller
{	
	public function __construct()
    {
       
    }
	/**
	 * [index description]
	 * @return [type] [description]
	 */
    public function index() {
        return Article::all();
    }
 	
 	/**
 	 * [show description]
 	 * @param  [type] $id [description]
 	 * @return [type]     [description]
 	 */
    public function show($id) {
        return Article::find($id);
    }
    public function fetchData(Request $request) {
    	
    	$data = array();

		$products = Products::whereUserId(Auth::User()->id)
						->with('locationAvailability')
    					->orderby('title','asc')
    					->paginate(50);

		$location = $this->merchantLocation($request->integer('location_id'));

    	foreach($products as $product) {
    		$product =  Products::productImageCheck($product);
			$product->location_active = $location
				? $product->isAvailableAtLocation($location->id)
				: (bool) $product->active;
    	}

		$categories = Auth::User()->categories;

		$data['merchant'] = Auth::User()->merchant;
    	$data['products'] = $products;
    	$data['categories'] = $categories;
		$data['locations'] = Auth::User()->merchant->locations()->where('active', true)->get();
		$data['selected_location_id'] = $location?->id;

    	return response()->json($data, 200);
    }
    public function fetchDataByCategory(Request $request) {

    	$data = array();
    	
		$products = Products::whereUserId(Auth::User()->id)->whereCategoryId($request->input('category_id'))
						->with('locationAvailability')
    					->orderby('title','asc')
    					->paginate(50);
		$location = $this->merchantLocation($request->integer('location_id'));
    	foreach($products as $product) {
    		$product =  Products::productImageCheck($product);
			$product->location_active = $location
				? $product->isAvailableAtLocation($location->id)
				: (bool) $product->active;
    	}

    	$data['products'] = $products;

    	return response()->json($data, 200);
    }
    /**
     * [store description]
     * @param  Request $request [description]
     * @return [type]           [description]
     */
    public function store(Request $request)
    {		
    	$validatedData = $request->validate([
			'title' => 'required|max:75',
			'description'	=> 'required',
			'category_id'	=> 'required',
	        'price' => 'required|numeric',
	    ]);

    	$percentage = .15;

		if (Auth()->User()->merchant->percentage == 15) {
			$percentage = .15;
		} else if (Auth()->User()->merchant->percentage == 10) {
			$percentage = .10;
		}

		$product = Products::create([
			'user_id'	=> Auth::User()->id,
	    	'title' => $request->input('title'),
	    	'description' => $request->input('description'),
	    	'location_id' => $request->input('location_id'),
	    	'slug'		=> Str::slug($request->input('title')),
	    	'category_id' => $request->input('category_id'),
	    	'price' => $request->input('price'),
	    	'markdown_price' => $request->input('markdown_price'),
	    	'price_comm' => $request->input('price') * $percentage,
	    	'markdown_price_comm' => $request->input('markdown_price') * $percentage,
	    	'active'	=> $request->input('active'),
		]);
	   
		if ($product) {
			$data['message'] = "Successfully added new item";
			$data['status'] = 1;
		}
		else {
			$data['message'] = "We've encounter some issue during process. Please refresh your page and try again. Thank you.";
			$data['status'] = 0;	
		}
		
		// $status = Mail::to($contactus->email)
		// 				->send(new ContactUsMail($contactus));	
	
		return response()->json($data, 200);
    }

    /**
     * [update description]
     * @param  Request $request [description]
     * @param  [type]  $id      [description]
     * @return [type]           [description]
     */
    public function update(Request $request, Products $product)
    {
       $validatedData = $request->validate([
			'title' => 'required|max:75',
			'description'	=> 'required',
			'category_id'	=> 'required',
	        'price' => 'required|numeric',
	    ]);

		$product->user_id = Auth::User()->id;
		$product->title  = $request->input('title');
		$product->description = $request->input('description');
		$product->category_id = $request->input('category_id');
		$product->slug =  Str::slug($request->input('title'));
		$product->price = $request->input('price');
		$product->markdown_price = $request->input('markdown_price');
		$product->active = $request->input('active');

		$percentage = .15;

		if (Auth()->User()->merchant->percentage == 15) {
			$percentage = .15;
		} else if (Auth()->User()->merchant->percentage == 10) {
			$percentage = .10;
		}

		$product->price_comm = $request->input('price') * $percentage;
		$product->markdown_price_comm =$request->input('markdown_price') * $percentage;
	
		$status = $product->save();
		
		if ($status) {
			$data['message'] = "Successfully updated item";
			$data['status'] = 1;
		}
		else {
			$data['message'] = "We've encounter some issue during process. Please refresh your page and try again. Thank you.";
			$data['status'] = 0;	
		}
		
		// $status = Mail::to($contactus->email)
		// 				->send(new ContactUsMail($contactus));	
	
		return response()->json($data, 200);
    }	

    public function status(Request $request, Products $product)
    {
       	$validatedData = $request->validate([
			'active' => 'required',
	    ]);
		
		$request->input('active')?$product->active=0:$product->active=1;
		$status = $product->save();

		if ($status) {
			$data['message'] = "Successfully updated status";
			$data['status'] = 1;
		}
		else {
			$data['message'] = "We've encounter some issue during process. Please refresh your page and try again. Thank you.";
			$data['status'] = 0;	
		}
		
		// $status = Mail::to($contactus->email)
		// 				->send(new ContactUsMail($contactus));	
	
		return response()->json($data, 200);
    }

    public function locationStatus(Request $request, Products $product, PartnerLocation $partnerLocation)
    {
        $request->validate(['active' => ['required', 'boolean']]);

        abort_unless((int) $product->user_id === (int) Auth::id(), 404);
        abort_unless(
            (int) $partnerLocation->partner_id === (int) Auth::user()->merchant->id,
            404
        );

        ProductLocationAvailability::query()->updateOrCreate(
            [
                'product_id' => $product->id,
                'partner_location_id' => $partnerLocation->id,
            ],
            ['active' => $request->boolean('active')]
        );

        return response()->json([
            'status' => 1,
            'message' => 'Branch product availability updated successfully.',
            'location_active' => $request->boolean('active'),
        ]);
    }

    public function locationChannelStatus(Request $request, Products $product, PartnerLocation $partnerLocation, string $channel)
    {
        abort_unless(in_array($channel, [ProductLocationChannelAvailability::POS, ProductLocationChannelAvailability::QR], true), 404);
        abort_unless((int) $product->user_id === (int) Auth::id(), 404);
        abort_unless((int) $partnerLocation->partner_id === (int) Auth::user()->merchant?->id, 404);

        $request->validate(['active' => ['required', 'boolean']]);
        $active = $request->boolean('active');

        ProductLocationChannelAvailability::query()->upsert([[
            'product_id' => $product->id,
            'partner_location_id' => $partnerLocation->id,
            'channel' => $channel,
            'active' => $active,
        ]], ['product_id', 'partner_location_id', 'channel'], ['active']);

        return response()->json(['active' => $active]);
    }

    private function merchantLocation(int $locationId): ?PartnerLocation
    {
        if (! $locationId) {
            return Auth::user()->merchant->locations()
                ->where('active', true)
                ->orderBy('id')
                ->first();
        }

        return Auth::user()->merchant->locations()->whereKey($locationId)->firstOrFail();
    }

    /**
     * [delete description]
     * @param  Request $request [description]
     * @param  [type]  $id      [description]
     * @return [type]           [description]
     */
    public function destroy(Request $request, Products $product)
    {	
    	$data = array();

		if ($product) {
			$this->unlinkImage($product);
			$product->delete();
			$data['message'] = "Successfully deleted item";
			$data['status'] = 1;
		}
		else {
			$data['message'] = "We've encounter some issue during process. Please refresh your page and try again. Thank you.";
			$data['status'] = 0;	
		}

		return response()->json($data, 200);
    }

    public function requirementList() {
    	
    	$categories = Auth::User()->categories;
    	$locations = Auth::User()->merchant->locations;

		return response()->json(compact('categories', 'locations'), 200);

    }

    public function uploadImage(Request $request, Products $product) {

    	request()->validate([
			'file' => 'required|image|mimes:jpeg,png,jpg|max:1023',
        ]);

    	$data = array();
    	$image = $request->file('file');
        $filename   = now()->toDateString()."-".$image->getClientOriginalName();
       
       	try {

       		$this->unlinkImage($product);
			
       		$originalDirectory = public_path().'/uploads/'.$product->id;
       		// $originalDirectoryThumb = public_path().'/uploads/'.$product->id ."/thumb";

    		try {
    			
    			if (!file_exists($originalDirectory)) {
		            mkdir($originalDirectory, 0755, true);
		        }

    		} catch (Exception $e) {
    			
    			\Log('Error when uploading image ');

				$data['message'] = "Uploading image failed";
				$data['status'] = 0;
				return response()->json($data, 200);

    		}

	        // if (!file_exists($originalDirectoryThumb)) {
	        //     mkdir($originalDirectoryThumb, 0755, true);
	        // }
	        
	       	$image->move($originalDirectory."/",$filename);

			// $image_resize = Image::make($originalDirectory."/".$filename);

			// $image_resize->resize(200, 200, function ($constraint) {
			//     $constraint->aspectRatio();
			//     $constraint->upsize();
			// });

			// $image_resize->save($originalDirectoryThumb."/".$filename);
	   			
			$product->img = $filename;
			$status = $product->save();

			$productUpdate = Products::productImageCheck($product);

			if ($status) {
				$data['img'] = $productUpdate->imgname;
				$data['message'] = "Successfully uploaded new image";
				$data['status'] = 1;
			}
			else {
				$data['message'] = "Unable to upload image. Please refresh the page and try again. Thank you.";
				$data['status'] = 0;
			}

       	} catch (Exception $e) {
       		$data['message'] = "An error occur:" . $e;
			$data['status'] = 0;
       	}

		return response()->json($data, 200);

	}

	public function unlinkImage(Products $product) {

			$originalDirectory = public_path().'/uploads/'.$product->id;
       		// $originalDirectoryThumb = public_path().'/uploads/'.$product->id ."/thumb";

       		// Removing existing image from here 
       		if ($product->img !="") {
				$deleteFile = $originalDirectory."/".$product->img;
				// $deleteFileThumbnail = $originalDirectory."/thumb/".$product->img;
    			\File::delete($deleteFile);
    			// \File::delete($deleteFileThumbnail);
	       	}

	}

    public function updateVariantStatus(ProductItemHeader $productItemHeader, Request $request)
    {
        abort_unless($productItemHeader->product()->where('user_id', $request->user()->id)->exists(), 404);

        DB::transaction(function () use ($productItemHeader, $request) {
            $header = ProductItemHeader::query()->lockForUpdate()->findOrFail($productItemHeader->id);
            $wasMultiple = (bool) $header->is_multiple;

            switch ((int) $request->input('option')) {
                case 1:
                    $header->active = ! $header->active;
                    break;
                case 2:
                    $header->is_required = ! $header->is_required;
                    $header->is_multiple = false;
                    break;
                case 3:
                    $header->is_required = false;
                    $header->is_multiple = ! $wasMultiple;
                    break;
            }
            $header->save();

            if ($wasMultiple && ! $header->is_multiple) {
                $default = $header->product_details()->where('is_default', true)->where('active', true)->first();
                if ($default) {
                    $header->product_details()->reorder()->whereKeyNot($default->id)
                        ->where('is_default', true)->update(['is_default' => false]);
                }
            }
        });

        return response()->json(['status' => 1, 'message' => 'Successfully updated field']);
    }

}
