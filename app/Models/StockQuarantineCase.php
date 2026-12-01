<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockQuarantineCase extends Model
{
    protected $table = 'stock_quarantine_cases';
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'resolved_at' => 'datetime',
        ];
    }

    public function sourceBin(): BelongsTo { return $this->belongsTo(WarehouseBin::class, 'source_bin_id'); }
    public function quarantineBin(): BelongsTo { return $this->belongsTo(WarehouseBin::class, 'quarantine_bin_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function resolver(): BelongsTo { return $this->belongsTo(User::class, 'resolved_by'); }
}
