<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesDispatchLine extends Model
{
    protected $guarded = [];

    protected function casts(): array { return ['quantity' => 'decimal:3', 'picked_quantity' => 'decimal:3']; }

    public function dispatch(): BelongsTo { return $this->belongsTo(SalesDispatch::class, 'sales_dispatch_id'); }
    public function orderLine(): BelongsTo { return $this->belongsTo(SalesOrderLine::class, 'sales_order_line_id'); }
    public function variances(): HasMany { return $this->hasMany(SalesDispatchVariance::class, 'sales_dispatch_line_id'); }
}
