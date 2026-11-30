<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesDeliveryRunStop extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['arrived_at' => 'datetime', 'departed_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function run(): BelongsTo { return $this->belongsTo(SalesDeliveryRun::class, 'sales_delivery_run_id'); }
    public function dispatch(): BelongsTo { return $this->belongsTo(SalesDispatch::class, 'sales_dispatch_id'); }
}
