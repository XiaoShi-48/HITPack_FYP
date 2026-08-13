<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $table = 'products';
    
    protected $fillable = ['code', 'name', 'slug', 'category', 'price', 'pcs_per_ctn', 'stock_quantity', 'image', 'description', 'embedding'];
}
