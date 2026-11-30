<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesOrderBinAllocation extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reserved_quantity' => 'decimal:3',
            'picked_quantity' => 'decimal:3',
            'allocated_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo { return $this->belongsTo(SalesOrder::class, 'sales_order_id'); }
    public function orderLine(): BelongsTo { return $this->belongsTo(SalesOrderLine::class, 'sales_order_line_id'); }
    public function warehouseBin(): BelongsTo { return $this->belongsTo(WarehouseBin::class, 'warehouse_bin_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
