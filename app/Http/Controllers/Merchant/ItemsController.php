<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use Auth;
use App\Products;
use App\ProductItemHeader;

class ItemsController extends Controller
{
    public function index() {	

    	$categories = Auth::User()->categories;
    	$products = Auth::User()->products;


    	// Filter Products 
		return view('merchant.pages.product.view', compact('categories', 'products' ));
    }
    /**
     * Product Addons 
     *
     * @return [type] [description]
     */
    public function productaddons() {

        return view('merchant.pages.product.addons', compact('product'));
    }

    public function edit(Products $product) {
        abort_unless((int) $product->user_id === (int) Auth::id(), 404);

        $product->load('locationChannelAvailability');
        $product->productImageCheck($product);

        if ($product->variants()->exists()) {
            foreach($product->variants as $variant) {
                $variant->imgCheck($variant);
            }
        }

        $product->user->merchant;
        $locations = $product->user->merchant->locations()
            ->where('active', true)
            ->orderBy('id')
            ->get(['id', 'address_1', 'city']);

        return view('merchant.pages.product.edit', compact('product', 'locations'));
    }

}
