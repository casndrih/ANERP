<?php

namespace App\Services;

use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryCostingService
{
    public function apply(StockMovement $movement, ?array $fifoRestorations = null): void
    {
        $method = DB::table('inventory_valuation_settings')
            ->where('company_id', $movement->company_id)
            ->value('valuation_method') ?? 'weighted_average';

        if (!in_array($method, ['fifo', 'weighted_average'], true)) {
            throw ValidationException::withMessages(['inventory' => 'The company inventory valuation method is invalid.']);
        }

        if ($movement->movement_type === 'transfer_in' && $movement->reference_type === 'stock_transfer' && $movement->reference_id) {
            $outbound = StockMovement::where('company_id', $movement->company_id)
                ->where('reference_type', 'stock_transfer')
                ->where('reference_id', $movement->reference_id)
                ->where('movement_type', 'transfer_out')
                ->first();
            if ($outbound) {
                $movement->cost_value = $outbound->cost_value ?? ((float) $movement->quantity * (float) $outbound->unit_cost);
                $movement->unit_cost = round((float) $movement->cost_value / (float) $movement->quantity, 2);
                $movement->save();

                if ($method === 'fifo') {
                    $this->ensureFifoMovementProvenance(
                        (int) $outbound->company_id,
                        (int) $outbound->warehouse_id,
                        (int) $outbound->product_id
                    );
                    $fifoRestorations = DB::table('inventory_cost_layer_movements')
                        ->where('stock_movement_id', $outbound->id)
                        ->where('direction', 'out')
                        ->orderBy('allocation_sequence')
                        ->get()
                        ->map(fn ($row) => [
                            'source_stock_movement_id' => (int) $outbound->id,
                            'source_inventory_cost_layer_id' => (int) $row->inventory_cost_layer_id,
                            'quantity' => (float) $row->quantity,
                            'unit_cost' => (float) $row->unit_cost,
                            'cost_value' => (float) $row->cost_value,
                        ])->all();
                    $transferQuantity = array_sum(array_column($fifoRestorations, 'quantity'));
                    if (abs($transferQuantity - (float) $movement->quantity) > 0.0005 || empty($fifoRestorations)) {
                        throw ValidationException::withMessages([
                            'inventory' => 'The transfer-out FIFO layer provenance is incomplete; reconcile the source warehouse before receiving this transfer.',
                        ]);
                    }
                }
            }
        }

        $balance = DB::table('inventory_cost_balances')
            ->where('company_id', $movement->company_id)
            ->where('warehouse_id', $movement->warehouse_id)
            ->where('product_id', $movement->product_id)
            ->lockForUpdate()
            ->first();

        if (!$balance) {
            $id = DB::table('inventory_cost_balances')->insertGetId([
                'company_id' => $movement->company_id,
                'warehouse_id' => $movement->warehouse_id,
                'product_id' => $movement->product_id,
                'quantity_on_hand' => 0,
                'inventory_value' => 0,
                'average_unit_cost' => 0,
                'is_initialized' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $balance = DB::table('inventory_cost_balances')->where('id', $id)->lockForUpdate()->first();
        }

        if (!$balance->is_initialized) {
            $this->rebuildLegacyBalance($movement, $method);
            $balance = DB::table('inventory_cost_balances')->where('id', $balance->id)->lockForUpdate()->first();
        }

        $quantity = (float) $movement->quantity;
        $currentQty = (float) $balance->quantity_on_hand;
        $currentValue = (float) $balance->inventory_value;

        if ($this->isInbound($movement->movement_type)) {
            $unitCost = (float) $movement->unit_cost;
            $costValue = round((float) ($movement->cost_value ?? ($quantity * $unitCost)), 2);
            $layerUnitCost = $quantity > 0 ? round($costValue / $quantity, 4) : $unitCost;
            $movement->cost_value = $costValue;
            $movement->save();
            $newQty = round($currentQty + $quantity, 3);
            $newValue = round($currentValue + $costValue, 2);
            if ($method === 'fifo') {
                if (in_array($movement->movement_type, ['customer_return', 'transfer_in'], true) && $fifoRestorations !== null) {
                    $this->restoreFifoLayers($movement, $fifoRestorations, $quantity, $costValue);
                } else {
                    $layerId = DB::table('inventory_cost_layers')->insertGetId([
                        'company_id' => $movement->company_id,
                        'warehouse_id' => $movement->warehouse_id,
                        'product_id' => $movement->product_id,
                        'source_movement_id' => $movement->id,
                        'quantity_received' => $quantity,
                        'quantity_remaining' => $quantity,
                        'unit_cost' => $layerUnitCost,
                        'received_at' => $movement->occurred_at,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    DB::table('inventory_cost_layer_movements')->insert([
                        'company_id' => $movement->company_id,
                        'stock_movement_id' => $movement->id,
                        'inventory_cost_layer_id' => $layerId,
                        'direction' => 'in',
                        'allocation_sequence' => 1,
                        'quantity' => $quantity,
                        'unit_cost' => $layerUnitCost,
                        'cost_value' => $costValue,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        } elseif ($this->isOutbound($movement->movement_type)) {
            if ($quantity > $currentQty + 0.0005) {
                throw ValidationException::withMessages([
                    'quantity' => 'The valuation ledger has insufficient costed stock. Reconcile opening stock and historical movements before issuing inventory.',
                ]);
            }

            if ($method === 'fifo') {
                $costValue = $this->consumeFifo($movement, $quantity);
                $unitCost = round($costValue / $quantity, 2);
            } else {
                if ($currentQty <= 0) {
                    throw ValidationException::withMessages(['quantity' => 'No valued stock is available for this issue.']);
                }
                $costValue = round($quantity * ($currentValue / $currentQty), 2);
                $unitCost = round($costValue / $quantity, 2);
            }

            $movement->unit_cost = $unitCost;
            $movement->cost_value = $costValue;
            $movement->save();
            $newQty = round(max(0, $currentQty - $quantity), 3);
            $newValue = round(max(0, $currentValue - $costValue), 2);
        } else {
            return;
        }

        DB::table('inventory_cost_balances')->where('id', $balance->id)->update([
            'quantity_on_hand' => $newQty,
            'inventory_value' => $newValue,
            'average_unit_cost' => $newQty > 0 ? round($newValue / $newQty, 4) : 0,
            'is_initialized' => true,
            'updated_at' => now(),
        ]);
    }

    private function rebuildLegacyBalance(StockMovement $current, string $method): void
    {
        $history = StockMovement::where('company_id', $current->company_id)
            ->where('warehouse_id', $current->warehouse_id)
            ->where('product_id', $current->product_id)
            ->where(function ($query) use ($current) {
                $query->where('occurred_at', '<', $current->occurred_at)
                    ->orWhere(function ($sameTime) use ($current) {
                        $sameTime->where('occurred_at', $current->occurred_at)->where('id', '<', $current->id);
                    });
            })
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();

        $qty = 0.0;
        $value = 0.0;
        foreach ($history as $old) {
            $movementQty = (float) $old->quantity;
            $unitCost = (float) $old->unit_cost;
            if ($this->isInbound($old->movement_type)) {
                $qty += $movementQty;
                $historicalCost = (float) ($old->cost_value ?? ($movementQty * $unitCost));
                $value += $historicalCost;
                if ($method === 'fifo') {
                    DB::table('inventory_cost_layers')->updateOrInsert(
                        ['source_movement_id' => $old->id],
                        [
                            'company_id' => $old->company_id,
                            'warehouse_id' => $old->warehouse_id,
                            'product_id' => $old->product_id,
                            'quantity_received' => $movementQty,
                            'quantity_remaining' => $movementQty,
                            'unit_cost' => $movementQty > 0 ? round($historicalCost / $movementQty, 4) : $unitCost,
                            'received_at' => $old->occurred_at,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]
                    );
                }
            } elseif ($this->isOutbound($old->movement_type)) {
                if ($movementQty > $qty + 0.0005) {
                    throw ValidationException::withMessages([
                        'inventory' => 'Historical stock movements contain an uncosted or negative balance. Complete a stock valuation reconciliation before enabling automatic costing.',
                    ]);
                }
                if ($method === 'fifo') {
                    $value = max(0, $value - $this->consumeFifo($old, $movementQty));
                } else {
                    $average = $qty > 0 ? $value / $qty : 0;
                    $value = max(0, $value - ($movementQty * $average));
                }
                $qty = max(0, $qty - $movementQty);
            }
        }

        DB::table('inventory_cost_balances')
            ->where('company_id', $current->company_id)
            ->where('warehouse_id', $current->warehouse_id)
            ->where('product_id', $current->product_id)
            ->update([
                'quantity_on_hand' => round($qty, 3),
                'inventory_value' => round($value, 2),
                'average_unit_cost' => $qty > 0 ? round($value / $qty, 4) : 0,
                'is_initialized' => true,
                'updated_at' => now(),
            ]);
    }

    private function consumeFifo(StockMovement $movement, float $quantity): float
    {
        $layers = DB::table('inventory_cost_layers')
            ->where('company_id', $movement->company_id)
            ->where('warehouse_id', $movement->warehouse_id)
            ->where('product_id', $movement->product_id)
            ->where('quantity_remaining', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $remaining = $quantity;
        $cost = 0.0;
        $sequence = 0;
        foreach ($layers as $layer) {
            if ($remaining <= 0.0005) {
                break;
            }
            $take = min($remaining, (float) $layer->quantity_remaining);
            $layerCost = round($take * (float) $layer->unit_cost, 4);
            $cost += $layerCost;
            $remaining -= $take;
            $sequence++;

            DB::table('inventory_cost_layers')->where('id', $layer->id)->update([
                'quantity_remaining' => round((float) $layer->quantity_remaining - $take, 3),
                'updated_at' => now(),
            ]);
            DB::table('inventory_cost_layer_movements')->updateOrInsert(
                [
                    'stock_movement_id' => $movement->id,
                    'inventory_cost_layer_id' => $layer->id,
                    'direction' => 'out',
                ],
                [
                    'company_id' => $movement->company_id,
                    'allocation_sequence' => $sequence,
                    'quantity' => round($take, 3),
                    'unit_cost' => $layer->unit_cost,
                    'cost_value' => $layerCost,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }

        if ($remaining > 0.0005) {
            throw ValidationException::withMessages([
                'quantity' => 'FIFO cost layers do not cover the requested quantity. Reconcile opening stock before continuing.',
            ]);
        }

        return round($cost, 2);
    }

    /**
     * Reconstruct FIFO source-layer allocations for older movements that predate
     * the provenance ledger. Existing layer quantities received are replayed in
     * movement order; current layer balances are not mutated by this routine.
     */
    public function ensureFifoMovementProvenance(int $companyId, int $warehouseId, int $productId): void
    {
        $method = DB::table('inventory_valuation_settings')->where('company_id', $companyId)->value('valuation_method') ?? 'weighted_average';
        if ($method !== 'fifo') {
            return;
        }

        $movements = StockMovement::where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->orderBy('occurred_at')->orderBy('id')->lockForUpdate()->get();
        $outbound = $movements->filter(fn ($movement) => $this->isOutbound($movement->movement_type))->values();
        if ($outbound->isEmpty()) {
            return;
        }

        $existingTotals = DB::table('inventory_cost_layer_movements')
            ->whereIn('stock_movement_id', $outbound->pluck('id'))
            ->where('direction', 'out')
            ->select('stock_movement_id')->selectRaw('SUM(quantity) AS allocated_quantity')
            ->groupBy('stock_movement_id')->pluck('allocated_quantity', 'stock_movement_id');
        $complete = $outbound->every(fn ($movement) =>
            abs((float) ($existingTotals[$movement->id] ?? 0) - (float) $movement->quantity) <= 0.0005
        );
        if ($complete) {
            return;
        }

        $layers = DB::table('inventory_cost_layers')->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->orderBy('received_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $layersBySourceMovement = $layers->filter(fn ($layer) => $layer->source_movement_id !== null)
            ->groupBy('source_movement_id');
        $inboundEvents = DB::table('inventory_cost_layer_movements')
            ->where('direction', 'in')
            ->whereIn('stock_movement_id', $movements->pluck('id'))
            ->orderBy('allocation_sequence')->get()->groupBy('stock_movement_id');

        $available = [];
        $reconstructed = [];
        foreach ($movements as $movement) {
            if ($this->isInbound($movement->movement_type)) {
                $layerRows = collect($layersBySourceMovement->get($movement->id, collect()));
                foreach ($inboundEvents->get($movement->id, collect()) as $event) {
                    $layer = $layers->get($event->inventory_cost_layer_id);
                    if ($layer && !$layerRows->contains('id', $layer->id)) {
                        $layerRows->push($layer);
                    }
                }
                $layerRows = $layerRows->sortBy([['received_at', 'asc'], ['id', 'asc']])->values();
                foreach ($layerRows as $layer) {
                    $available[] = [
                        'layer' => $layer,
                        'remaining' => (float) $layer->quantity_received,
                    ];
                }
                usort($available, fn ($a, $b) =>
                    strcmp((string) $a['layer']->received_at, (string) $b['layer']->received_at)
                    ?: ((int) $a['layer']->id <=> (int) $b['layer']->id)
                );
                continue;
            }

            if (!$this->isOutbound($movement->movement_type)) {
                continue;
            }

            $remaining = (float) $movement->quantity;
            $sequence = 0;
            foreach ($available as &$entry) {
                if ($remaining <= 0.0005) {
                    break;
                }
                if ($entry['remaining'] <= 0.0005) {
                    continue;
                }
                if (strtotime((string) $entry['layer']->received_at) > strtotime((string) $movement->occurred_at)
                    || (strtotime((string) $entry['layer']->received_at) === strtotime((string) $movement->occurred_at)
                        && $entry['layer']->source_movement_id !== null
                        && (int) $entry['layer']->source_movement_id > (int) $movement->id)) {
                    continue;
                }

                $take = min($remaining, $entry['remaining']);
                $layerCost = round($take * (float) $entry['layer']->unit_cost, 4);
                $sequence++;
                $reconstructed[] = [
                    'company_id' => $companyId, 'stock_movement_id' => $movement->id,
                    'inventory_cost_layer_id' => $entry['layer']->id, 'direction' => 'out',
                    'allocation_sequence' => $sequence, 'quantity' => round($take, 3),
                    'unit_cost' => $entry['layer']->unit_cost, 'cost_value' => $layerCost,
                    'created_at' => now(), 'updated_at' => now(),
                ];
                $entry['remaining'] = round($entry['remaining'] - $take, 3);
                $remaining = round($remaining - $take, 3);
            }
            unset($entry);

            if ($remaining > 0.0005) {
                throw ValidationException::withMessages([
                    'inventory' => 'Exact FIFO layer history cannot be reconstructed for stock movement #'.$movement->id.'. Complete a controlled inventory valuation reconciliation before returning or transferring this stock.',
                ]);
            }
        }

        DB::table('inventory_cost_layer_movements')
            ->whereIn('stock_movement_id', $outbound->pluck('id'))->where('direction', 'out')->delete();
        foreach (array_chunk($reconstructed, 500) as $chunk) {
            DB::table('inventory_cost_layer_movements')->insert($chunk);
        }
    }

    private function restoreFifoLayers(StockMovement $movement, array $restorations, float $expectedQuantity, float $expectedCost): void
    {
        if (empty($restorations)) {
            throw ValidationException::withMessages(['inventory' => 'Exact source FIFO layers are required to receive this returned or transferred stock.']);
        }

        $totalQuantity = 0.0;
        $totalCost = 0.0;
        $sequence = 0;
        foreach ($restorations as $restoration) {
            $sourceMovementId = (int) ($restoration['source_stock_movement_id'] ?? 0);
            $sourceLayerId = (int) ($restoration['source_inventory_cost_layer_id'] ?? 0);
            $quantity = round((float) ($restoration['quantity'] ?? 0), 3);
            $unitCost = round((float) ($restoration['unit_cost'] ?? 0), 4);
            $costValue = round((float) ($restoration['cost_value'] ?? ($quantity * $unitCost)), 4);
            abort_unless($sourceMovementId > 0 && $sourceLayerId > 0 && $quantity > 0 && $unitCost >= 0,
                422, 'A FIFO restoration allocation is invalid.');

            $sourceMovement = StockMovement::where('company_id', $movement->company_id)
                ->where('product_id', $movement->product_id)->findOrFail($sourceMovementId);
            $sourceLayer = DB::table('inventory_cost_layers')->where('company_id', $movement->company_id)
                ->where('product_id', $movement->product_id)->where('id', $sourceLayerId)->first();
            abort_unless($sourceLayer, 404, 'The source FIFO cost layer no longer exists.');
            abort_unless(abs((float) $sourceLayer->unit_cost - $unitCost) < 0.0001, 409,
                'The source FIFO layer cost changed after the return was reserved.');

            $layerId = DB::table('inventory_cost_layers')->insertGetId([
                'company_id' => $movement->company_id, 'warehouse_id' => $movement->warehouse_id,
                'product_id' => $movement->product_id, 'source_movement_id' => null,
                'quantity_received' => $quantity, 'quantity_remaining' => $quantity,
                'unit_cost' => $unitCost, 'received_at' => $movement->occurred_at,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $sequence++;
            DB::table('inventory_cost_layer_movements')->insert([
                'company_id' => $movement->company_id, 'stock_movement_id' => $movement->id,
                'inventory_cost_layer_id' => $layerId, 'direction' => 'in',
                'allocation_sequence' => $sequence, 'quantity' => $quantity,
                'unit_cost' => $unitCost, 'cost_value' => $costValue,
                'source_stock_movement_id' => $sourceMovementId,
                'source_inventory_cost_layer_id' => $sourceLayerId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $totalQuantity += $quantity;
            $totalCost += $costValue;
        }

        if (abs($totalQuantity - $expectedQuantity) > 0.0005 || abs(round($totalCost, 2) - round($expectedCost, 2)) > 0.009) {
            throw ValidationException::withMessages([
                'inventory' => 'The restored FIFO layer quantity or value does not match the stock movement.',
            ]);
        }
    }

    private function isInbound(string $type): bool
    {
        return in_array($type, ['opening', 'purchase_receipt', 'transfer_in', 'adjustment_in', 'customer_return'], true);
    }

    private function isOutbound(string $type): bool
    {
        return in_array($type, ['issue', 'transfer_out', 'adjustment_out', 'supplier_return'], true);
    }
}
