<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\MorphPivot;

class ProductTag extends MorphPivot
{
    protected $table = 'taggables';

    protected $guarded = [];
}
