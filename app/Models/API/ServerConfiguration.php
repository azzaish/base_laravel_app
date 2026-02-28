<?php

namespace App\Models\API;

use Illuminate\Database\Eloquent\Model;

class ServerConfiguration extends Model
{
    protected $fillable = [
        'mfa_active',
    ];

    protected $casts = [
        'mfa_active' => 'boolean',
    ];
}
