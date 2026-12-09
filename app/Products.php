<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Builder;

use URL;

class Products extends Model
{	
	use SoftDeletes;

    protected $table = 'products';
	protected $fillable = array('user_id', 'title', 'short_description', 'description', 'slug', 'price', 'active','category_id', 'price_comm', 'markdown_price_comm');
	public $timestamps = true; 
    // protected $visible = ['id','title', 'description', 'slug', 'price', 'markdown_price', 'tags', 'imgname', 'variants'];


	/**
	 * Get merchant Information 
	 * @return User Object 
	 */
	public function user()
    {
        return $this->hasOne('App\User','id', 'user_id');
    }

    public function variants() 
    {
         return $this->hasMany('App\ProductItemHeader','product_id','id')
            ->with('product_details')->orderBy('sorting', 'asc');
    }
    /**
	 * Get merchant Information 
	 * @return User Object 
	 */
	public function category()
    {
        return $this->hasOne('App\Category','id','category_id');
    }

    public function locationAvailability()
    {
        return $this->hasMany(ProductLocationAvailability::class, 'product_id');
    }

    public function locationChannelAvailability()
    {
        return $this->hasMany(ProductLocationChannelAvailability::class, 'product_id');
    }

    public function scopeAvailableAtLocation(Builder $query, int $locationId, ?string $channel = null): Builder
    {
        if ($channel !== null) {
            $query->whereDoesntHave('locationChannelAvailability', function (Builder $availability) use ($locationId, $channel) {
                $availability->where('partner_location_id', $locationId)
                    ->where('channel', $channel)
                    ->where('active', false);
            });
        }

        return $query->where(function (Builder $availabilityQuery) use ($locationId) {
            $availabilityQuery
                ->whereHas('locationAvailability', function (Builder $availability) use ($locationId) {
                    $availability->where('partner_location_id', $locationId)
                        ->where('active', true);
                })
                ->orWhere(function (Builder $defaultQuery) use ($locationId) {
                    $defaultQuery->where('active', true)
                        ->whereDoesntHave('locationAvailability', function (Builder $availability) use ($locationId) {
                            $availability->where('partner_location_id', $locationId);
                        });
                });
        });
    }

    public function isAvailableAtLocation(int $locationId, ?string $channel = null): bool
    {
        $availability = $this->relationLoaded('locationAvailability')
            ? $this->locationAvailability->firstWhere('partner_location_id', $locationId)
            : $this->locationAvailability()->where('partner_location_id', $locationId)->first();

        $active = $availability ? (bool) $availability->active : (bool) $this->active;
        if (! $active || $channel === null) {
            return $active;
        }

        return ! $this->locationChannelAvailability
            ->where('partner_location_id', $locationId)
            ->where('channel', $channel)
            ->contains('active', false);
    }

    public static function scopeProductByActive($query) 
    {   
        return  $query->whereStatus(true)
                        ->whereDeleteAt(null)
                        ->orderBy('created_at','asc');
    }
    public static function scopeProductById($query) 
    {   
        return  $query->whereStatus(true)
                        ->whereDeleteAt(null)
                        ->with('variants')
                        ->orderBy('created_at','asc');
    }

    public static function productImageCheck($product, $size = 1) {

        if ($product->img !="") {
            if (!$size) {
                $product->imgname = URL::to('imager?name='.$product->id."/".$product->img);
            }
            else {
                $product->imgname = URL::to('imager?name='.$product->id."/".$product->img);
            }
        }
        else {
            $product->imgname = URL::to('imager?name=no-img.png');
        }
        return $product;
        
    }

    public function getProductImage()
    {
        $image = !empty($this->img)
            ? $this->id . '/' . $this->img
            : 'no-img.png';

        return URL::to('imager?name=' . $image);
    }

    public static function amountConvertion($product) {

        $product->price = str_replace(",", "", $product->price);
        $display_price =  "₱" .number_format($product->price,2);

        if ($product->markdown_price) {
            $product->markdown_price = str_replace(",", "", $product->markdown_price);
            $product->markdown_price =  "₱" .number_format($product->markdown_price,2);    
        }
        $product->price = $display_price;

        return $product;
    }

    public function getPriceDisplay($saveDb = false) {
        $basePrice = (float) ($this->getRawOriginal('price') ?? $this->price);
        $baseMarkdownPrice = $this->getRawOriginal('markdown_price');

        if ($baseMarkdownPrice === null && ! $this->exists) {
            $baseMarkdownPrice = $this->markdown_price;
        }

        if ($this->user->merchant->addup) {
            $this->price = number_format($basePrice + (float) $this->price_comm, 2);
        }
        else {
            $this->price = number_format($basePrice, 2);
        }
        
        if ($baseMarkdownPrice !== null && $baseMarkdownPrice !== '') {
             if ($this->user->merchant->addup) {
                $this->markdown_price = number_format((float) $baseMarkdownPrice + (float) $this->markdown_price_comm, 2);
            }
            else {
                $this->markdown_price = number_format((float) $baseMarkdownPrice, 2);
            }
        }
        
        // CHeck if has some pahatud discount over
        if ($this->user->merchant->pahatud_comm_discount) {

            // echo $this->price ;
            // echo "<br>";
            // echo $this->price_comm;

            // die();

            // $this->markdown_price = number_format((float)$this->price - $this->price_comm,2);   
            $price = str_replace(',', '', $this->price);
            $this->markdown_price = number_format($price - $this->price_comm,2);
        }
        else if ($this->user->merchant->pahatud_discount!="") {
            $this->markdown_price = number_format((float)$this->price - $this->user->merchant->pahatud_discount,2);   
        }

        return $this->price;

    }


    public function getPrice($saveDb = false) {

        if ($this->user->merchant->addup) {
            $price = number_format((float)$this->price + $this->price_comm,2);        
        }
        else {
            $price = number_format((float)$this->price ,2);
        }
        
        if ($this->markdown_price!="") {
             if ($this->user->merchant->addup) {
                $price = number_format((float)$this->markdown_price + (float)$this->markdown_price_comm,2);    
            }
            else {
                $price = number_format((float)$this->markdown_price ,2);
            }
        }
        
        // Check if has some pahatud discount over
        // if ($this->user->merchant->pahatud_comm_discount) {
        //     $price = number_format($price - $this->price_comm,2);   
        // }
        // else if ($this->user->merchant->pahatud_discount!="") {
        //     $price = number_format($price - $this->user->merchant->pahatud_discount,2);   
        // }


        if ($saveDb) {
           $price = str_replace(",","", $price);
        }
        
        return $price;
    }

    public function getPriceComm() {

        $price = number_format((float)$this->price_comm,2);
        
        if ($this->markdown_price!="") {
            $price = number_format((float)$this->markdown_price_comm,2);    
        }

         // CHeck if has some pahatud discount over
        if ($this->user->merchant->pahatud_comm_discount) {
            $price = 0;
        }
        else if ($this->user->merchant->pahatud_discount!="") {
            
        }

        return $price;
    }

    public function getDiscountAmount() {

        $price = 0;
        
        // Check if has some pahatud discount over
        if ($this->user->merchant->pahatud_comm_discount) {
            $price = number_format($this->price_comm,2);   
        }
        else if ($this->user->merchant->pahatud_discount!="") {
            $price = number_format($this->user->merchant->pahatud_discount,2);   
        }

        return $price;

    }

    
}
