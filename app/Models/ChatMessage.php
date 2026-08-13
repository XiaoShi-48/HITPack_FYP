<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatMessage extends Model
{
    protected $guarded = [];

    protected $casts = [
        'products' => 'array',
        'suggestions' => 'array',
        'cart_action' => 'array', 
    ];
}