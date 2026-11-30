<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SalesDispatch extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['dispatched_at' => 'datetime', 'delivered_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function order(): BelongsTo { return $this->belongsTo(SalesOrder::class, 'sales_order_id'); }
    public function lines(): HasMany { return $this->hasMany(SalesDispatchLine::class); }
    public function podAttachments(): HasMany { return $this->hasMany(SalesDispatchPodAttachment::class); }
    public function variances(): HasMany { return $this->hasMany(SalesDispatchVariance::class, 'sales_dispatch_id'); }
    public function deliveryRunStop(): HasOne { return $this->hasOne(SalesDeliveryRunStop::class, 'sales_dispatch_id'); }
}
