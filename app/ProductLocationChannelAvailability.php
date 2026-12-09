<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class ProductLocationChannelAvailability extends Model
{
    public const POS = 'pos';

    public const QR = 'qr';

    protected $table = 'product_location_channel_availability';

    protected $fillable = ['product_id', 'partner_location_id', 'channel', 'active'];

    protected $casts = ['active' => 'boolean'];
}
