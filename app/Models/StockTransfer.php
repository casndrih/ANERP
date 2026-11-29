<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class StockTransfer extends Model {
    protected $guarded = [];
    protected function casts(): array { return ['quantity'=>'decimal:3','unit_cost'=>'decimal:4','received_quantity'=>'decimal:3','dispatched_at'=>'datetime','received_at'=>'datetime']; }
    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function fromWarehouse(): BelongsTo { return $this->belongsTo(Warehouse::class,'from_warehouse_id'); }
    public function toWarehouse(): BelongsTo { return $this->belongsTo(Warehouse::class,'to_warehouse_id'); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }\n    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }\n    public function dispatcher(): BelongsTo { return $this->belongsTo(User::class, 'dispatched_by'); }\n    public function receiver(): BelongsTo { return $this->belongsTo(User::class, 'received_by'); }
}
