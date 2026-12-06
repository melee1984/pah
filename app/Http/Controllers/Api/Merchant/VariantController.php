<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use App\ProductItemHeader;
use App\ProductItemDetails;
use App\Products;
use User;
use Auth;

class VariantController extends Controller
{	

	public function getList(Products $product) {

		$data = array();

		$product = Products::find($product->id);
		$product->productImageCheck($product);

		if ($product->variants()->exists()) {
			foreach($product->variants as $variant) {
			    $variant->imgCheck($variant);
			}
		}

		$data['product'] = $product;

		return response()->json($data, 200);

	}
    //
    public function store(Request $request, Products $product) {

    	$validatedData = $request->validate([
			'title' => 'required|max:75',
	    ]);
		$status = ProductItemHeader::create([
			'product_id'	=> $request->input('product_id'),
	    	'title' => $request->input('title'),
	    	'active' => $request->input('active'),
	    	'is_required' => $request->input('required'),
	    	'sorting'	=> $request->input('sorting'),
	    	'is_multiple'	=> $request->input('is_multiple'),
	    ]);
	   	
	   	if ($status) {
			$data['message'] = "Successfully added new variant";
			$data['status'] = 1;
		}
		else {
			$data['message'] = "We've encounter some issue during process. Please refresh your page and try again. Thank you.";
			$data['status'] = 0;	
		}
		
		return response()->json($data, 200);
    }

    public function storeDetails(Request $request, ProductItemHeader $productItemHeader)
    {
        return $this->saveChoice($request, $productItemHeader);
    }

    public function updateDetails(Request $request, ProductItemHeader $productItemHeader)
    {
        $request->validate(['id' => 'required|integer']);

        return $this->saveChoice($request, $productItemHeader, (int) $request->input('id'));
    }

    private function saveChoice(Request $request, ProductItemHeader $header, ?int $choiceId = null)
    {
        abort_unless($header->product()->where('user_id', $request->user()->id)->exists(), 404);

        $data = $request->validate([
            'title' => 'required|string|max:75',
            'price' => 'required|numeric|min:0',
            'active' => 'sometimes|boolean',
            'is_default' => 'sometimes|boolean',
        ]);

        DB::transaction(function () use ($request, $header, $choiceId, $data) {
            $header = ProductItemHeader::query()->lockForUpdate()->findOrFail($header->id);
            $choice = $choiceId === null
                ? $header->product_details()->make(['markdown_price' => $request->input('markdown_price')])
                : $header->product_details()->findOrFail($choiceId);
            $active = (bool) ($data['active'] ?? $choice->active ?? true);
            $isDefault = $active && (bool) ($data['is_default'] ?? $choice->is_default);

            $choice->fill([
                'title' => $data['title'],
                'price' => $data['price'],
                'price_comm' => $data['price'] * .15,
                'active' => $active,
                'is_default' => $isDefault,
            ])->save();

            if ($isDefault && ! $header->is_multiple) {
                $header->product_details()->reorder()->whereKeyNot($choice->id)
                    ->where('is_default', true)->update(['is_default' => false]);
            }
        });

        return response()->json(['status' => 1, 'message' => 'Choice saved successfully.']);
    }

    public function getVariantDetails(ProductItemHeader $productItemHeader) {

    	$data = array();
    	$data['product_details'] = $productItemHeader->product_details;

    	return response()->json($data, 200);
    }

	public function destroy(ProductItemHeader $productItemHeader) {

		$data = array();
		$obj = ProductItemHeader::find($productItemHeader->id);
		$status = $obj->delete();

		if ($status) {
			$data['message'] = "Successfully deleted Variant Header";
			$data['status'] = 1;
		}
		else {
			$data['message'] = "We've encounter some issue during process. Please refresh your page and try again. Thank you.";
			$data['status'] = 0;	
		}

		return response()->json($data, 200);
	}
	/**
	 * [deleteDetails description]
	 * @param  ProductItemDetails $productItemDetails [description]
	 * @return [type]                                 [description]
	 */
	public function deleteDetails(ProductItemDetails $productItemDetails) {

		$data = array();
		$obj = ProductItemDetails::find($productItemDetails->id);
		$status = $obj->delete();

		if ($status) {
			$data['message'] = "Successfully deleted";
			$data['status'] = 1;
		}
		else {
			$data['message'] = "We've encounter some issue during process. Please refresh your page and try again. Thank you.";
			$data['status'] = 0;	
		}

		return response()->json($data, 200);
	}
	
}
