<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $query
 * @property array $offers
 * @property array $leads
 */
class ProductOfferSearch extends Model
{
    protected $fillable = ['user_id', 'query', 'offers', 'leads'];

    protected $casts = ['offers' => 'array', 'leads' => 'array'];
}
