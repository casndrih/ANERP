<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class WarehouseBin extends Model
{
    protected $guarded = [];

    protected function casts(): array { return ['is_active' => 'boolean']; }

    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
}
