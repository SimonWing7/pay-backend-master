<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class XeroContact extends Model
{
    protected $fillable = ['merchant_id', 'tenant_id', 'lookup_key', 'xero_contact_id'];
}
