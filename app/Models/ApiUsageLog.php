<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ApiUsageLog extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'user_id', 'method', 'route', 'status_code', 'request_id'];
}
