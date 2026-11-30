<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesDispatchVariance extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'original_line_quantity' => 'decimal:3',
            'revised_line_quantity' => 'decimal:3',
            'reviewed_at' => 'datetime',
        ];
    }

    public function dispatch(): BelongsTo { return $this->belongsTo(SalesDispatch::class, 'sales_dispatch_id'); }
    public function dispatchLine(): BelongsTo { return $this->belongsTo(SalesDispatchLine::class, 'sales_dispatch_line_id'); }
    public function orderLine(): BelongsTo { return $this->belongsTo(SalesOrderLine::class, 'sales_order_line_id'); }
    public function sourceBin(): BelongsTo { return $this->belongsTo(WarehouseBin::class, 'source_bin_id'); }
    public function quarantineBin(): BelongsTo { return $this->belongsTo(WarehouseBin::class, 'quarantine_bin_id'); }
    public function quarantineCase(): BelongsTo { return $this->belongsTo(StockQuarantineCase::class, 'stock_quarantine_case_id'); }
    public function customerCreditNote(): BelongsTo { return $this->belongsTo(CustomerCreditNote::class, 'customer_credit_note_id'); }
    public function reporter(): BelongsTo { return $this->belongsTo(User::class, 'reported_by'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
