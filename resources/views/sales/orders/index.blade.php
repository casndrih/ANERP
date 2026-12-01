<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sales orders · ANERP</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="min-h-screen bg-slate-100 p-4 text-slate-900 md:p-7"><main class="mx-auto max-w-7xl space-y-6">
<header class="flex flex-wrap items-center justify-between gap-3"><div><p class="text-sm text-slate-500">Sales · Order management</p><h1 class="text-2xl font-bold">Sales orders</h1><p class="text-sm text-slate-500">{{ $assignedBranchId ? 'Assigned branch' : 'Company-wide access' }} · PGK</p></div><div class="flex gap-2"><a href="{{ route('sales.orders.backorders.export') }}" class="rounded-full bg-blue-600 px-4 py-2 text-white shadow-sm">Export backorders CSV</a><a href="{{ route('sales.delivery-runs.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Delivery runs</a><a href="{{ route('finance.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Finance</a><a href="{{ route('finance.customer-credit.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Customer credit</a><a href="{{ route('sales.returns.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Sales returns</a><a href="{{ route('sales.pos.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">POS tills</a><a href="{{ route('dashboard') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Dashboard</a></div></header>
@if(session('status'))<p class="rounded-xl bg-blue-50 p-3 text-sm text-blue-800">{{ session('status') }}</p>@endif
@if($errors->any())<p class="rounded-xl bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</p>@endif
<section class="rounded-2xl bg-white p-5 shadow-sm"><div class="mb-4"><h2 class="font-semibold">Create sales order draft</h2><p class="text-sm text-slate-500">Enter prices exclusive of GST. Stock is reserved at approval and issued only at fulfilment.</p></div>
<form method="POST" action="{{ route('sales.orders.store') }}" class="space-y-4">@csrf
<div class="grid gap-3 md:grid-cols-3"><select name="customer_id" required class="rounded-xl bg-slate-100 p-3"><option value="">Customer</option>@foreach($customers as $customer)<option value="{{ $customer->id }}">{{ $customer->code }} · {{ $customer->name }}</option>@endforeach</select>
<select name="warehouse_id" required class="rounded-xl bg-slate-100 p-3"><option value="">Fulfil from warehouse</option>@foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach</select>
<input name="order_number" required maxlength="80" placeholder="Sales order number" class="rounded-xl bg-slate-100 p-3">
<input type="date" name="order_date" required value="{{ now()->toDateString() }}" class="rounded-xl bg-slate-100 p-3"><input type="date" name="due_date" class="rounded-xl bg-slate-100 p-3">
<select name="gst_treatment" required class="rounded-xl bg-slate-100 p-3"><option value="standard">Standard rated (10% if registered)</option><option value="zero_rated">Zero-rated</option><option value="exempt">Exempt</option><option value="out_of_scope">Out of scope</option></select></div>
<div class="flex items-center justify-between"><h3 class="font-semibold">Order lines</h3><button type="button" id="add-sales-line" class="rounded-full bg-slate-900 px-4 py-2 text-sm text-white">Add line</button></div>
<div id="sales-lines" class="space-y-2"><div class="sales-line grid gap-2 rounded-xl bg-slate-50 p-3 md:grid-cols-[2fr_1fr_1fr_1fr_auto]"><select name="lines[0][product_id]" required class="rounded-xl bg-white p-3"><option value="">Product</option>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->sku }} · {{ $product->name }}</option>@endforeach</select><input name="lines[0][quantity]" type="number" min="0.001" step="0.001" required placeholder="Quantity" class="rounded-xl bg-white p-3"><input name="lines[0][unit_price]" type="number" min="0" step="0.01" required placeholder="List / override price" class="rounded-xl bg-white p-3"><input name="lines[0][discount_percent]" type="number" min="0" max="100" step="0.01" value="0" placeholder="Discount %" class="rounded-xl bg-white p-3"><button type="button" class="remove-sales-line rounded-full bg-white px-3 py-2 text-sm text-red-700 shadow-sm" disabled>Remove</button></div></div>
<template id="sales-line-template"><div class="sales-line grid gap-2 rounded-xl bg-slate-50 p-3 md:grid-cols-[2fr_1fr_1fr_auto]"><select name="lines[__INDEX__][product_id]" required class="rounded-xl bg-white p-3"><option value="">Product</option>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->sku }} · {{ $product->name }}</option>@endforeach</select><input name="lines[__INDEX__][quantity]" type="number" min="0.001" step="0.001" required placeholder="Quantity" class="rounded-xl bg-white p-3"><input name="lines[__INDEX__][unit_price]" type="number" min="0" step="0.01" required placeholder="List / override price" class="rounded-xl bg-white p-3"><input name="lines[__INDEX__][discount_percent]" type="number" min="0" max="100" step="0.01" value="0" placeholder="Discount %" class="rounded-xl bg-white p-3"><button type="button" class="remove-sales-line rounded-full bg-white px-3 py-2 text-sm text-red-700 shadow-sm">Remove</button></div></template>
<textarea name="notes" rows="2" placeholder="Delivery notes / customer reference" class="w-full rounded-xl bg-slate-100 p-3"></textarea><button class="rounded-full bg-blue-600 px-6 py-3 font-semibold text-white">Save sales order</button></form>
<script>document.addEventListener('DOMContentLoaded',()=>{const list=document.getElementById('sales-lines'),tpl=document.getElementById('sales-line-template');let i=1;document.getElementById('add-sales-line').addEventListener('click',()=>list.insertAdjacentHTML('beforeend',tpl.innerHTML.replaceAll('__INDEX__',String(i++))));list.addEventListener('click',e=>{const b=e.target.closest('.remove-sales-line');if(b&&list.querySelectorAll('.sales-line').length>1)b.closest('.sales-line').remove();});});</script></section>
<section class="overflow-hidden rounded-2xl bg-white shadow-sm"><div class="flex flex-wrap items-center justify-between gap-2 p-5"><div><h2 class="font-semibold">Sales order register</h2><p class="text-sm text-slate-500">Approved orders reserve stock; each completed dispatch updates a draft invoice to shipped quantities. Later dispatches after invoice posting create linked debit-note drafts.</p></div><span class="rounded-full bg-slate-100 px-3 py-1 text-xs">{{ $orders->total() }} orders</span></div>
<div class="overflow-x-auto"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-slate-500"><tr><th class="p-3">Order</th><th class="p-3">Customer / warehouse</th><th class="p-3">Date</th><th class="p-3 text-right">Net / GST / Total</th><th class="p-3">Status & actions</th></tr></thead><tbody>
@forelse($orders as $order)<tr class="border-t align-top"><td class="p-3"><div class="font-semibold">{{ $order->order_number }}</div><div class="mt-1 text-xs text-slate-500">{{ $order->lines->count() }} lines</div></td><td class="p-3"><div>{{ $order->customer?->name }}</div><div class="text-xs text-slate-500">{{ $order->warehouse?->name }}</div></td><td class="p-3">{{ $order->order_date?->format('Y-m-d') }}</td><td class="p-3 text-right tabular-nums"><div>K {{ number_format((float)$order->net_amount,2) }}</div><div class="text-xs text-slate-500">GST K {{ number_format((float)$order->gst_amount,2) }}</div><div class="font-semibold">K {{ number_format((float)$order->total_amount,2) }}</div></td><td class="p-3"><div class="font-semibold capitalize">{{ $order->status }}</div>
<div class="mt-2 flex flex-wrap gap-2">@if($order->status==='draft')<form method="POST" action="{{ route('sales.orders.approve',$order->id) }}">@csrf<button class="rounded-full bg-blue-600 px-3 py-1.5 text-xs text-white">Approve</button></form>@elseif($order->status==='approved')<form method="POST" action="{{ route('sales.orders.fulfill',$order->id) }}">@csrf<button class="rounded-full bg-slate-900 px-3 py-1.5 text-xs text-white">Fulfil & create invoice</button></form>@endif
@if(in_array($order->status,['draft','approved']))<form method="POST" action="{{ route('sales.orders.cancel',$order->id) }}">@csrf<button class="rounded-full bg-white px-3 py-1.5 text-xs text-red-700 shadow-sm">Cancel</button></form>@endif</div>
@if($order->binAllocations->isNotEmpty())
<div class="mt-3 rounded-xl bg-slate-50 p-3">
<div class="mb-2 flex flex-wrap items-center justify-between gap-2"><strong class="text-xs">Warehouse bin allocations</strong><span class="text-[11px] text-slate-500">{{ $order->binAllocations->where('status','reserved')->count() }} active allocations</span></div>
<div class="space-y-1">
@foreach($order->binAllocations as $allocation)
<div class="flex flex-wrap items-center justify-between gap-2 text-xs">
<span>{{ $allocation->orderLine?->product?->sku }} · {{ $allocation->warehouseBin?->code }} ({{ $allocation->warehouseBin?->bin_type }}) · Barcode {{ $allocation->warehouseBin?->barcode }}</span>
<span class="tabular-nums">Reserved {{ number_format((float)$allocation->reserved_quantity,3) }} · Picked {{ number_format((float)$allocation->picked_quantity,3) }} · Remaining {{ number_format(max(0,(float)$allocation->reserved_quantity-(float)$allocation->picked_quantity),3) }}</span>
</div>
@endforeach
</div>
<p class="mt-2 text-[11px] text-slate-500">Allocated stock is protected from other order reservations, bin transfers and quarantine moves until picked or released.</p>
</div>
@endif
@if($order->status==='fulfilled')
<div class="mt-3 rounded-xl bg-blue-50 p-3">
<div class="font-semibold text-xs">Dispatch / partial delivery</div>
<form method="POST" action="{{ route('sales.dispatches.store',$order->id) }}" class="mt-2 space-y-2">@csrf
<input name="dispatch_number" required maxlength="80" placeholder="Dispatch manifest number" class="w-full rounded-lg bg-white p-2 text-xs">
<div class="grid grid-cols-2 gap-2"><input name="carrier_name" maxlength="160" placeholder="Carrier" class="rounded-lg bg-white p-2 text-xs"><input name="vehicle_reference" maxlength="100" placeholder="Vehicle / waybill" class="rounded-lg bg-white p-2 text-xs"></div>
@foreach($order->lines as $dispatchLine)
@php
$lineDispatched = (float) $order->dispatches->whereIn('status', ['dispatched','delivered'])->sum(fn ($manifest) => $manifest->lines->where('sales_order_line_id', $dispatchLine->id)->sum('quantity'));
$linePrepared = (float) $order->dispatches->where('status', 'prepared')->sum(fn ($manifest) => $manifest->lines->where('sales_order_line_id', $dispatchLine->id)->sum('quantity'));
$lineOpen = max(0, round((float) $dispatchLine->quantity - $lineDispatched - $linePrepared, 3));
@endphp
<label class="flex items-center justify-between gap-2 text-xs"><span>{{ $dispatchLine->product?->name }} · ordered {{ number_format((float)$dispatchLine->quantity,3) }} · dispatched {{ number_format($lineDispatched,3) }} · available {{ number_format($lineOpen,3) }}</span><input name="lines[{{ $loop->index }}][sales_order_line_id]" type="hidden" value="{{ $dispatchLine->id }}"><input name="lines[{{ $loop->index }}][quantity]" type="number" min="0" step="0.001" max="{{ $lineOpen }}" placeholder="Qty" class="w-24 rounded-lg bg-white p-2" @disabled($lineOpen <= 0.0005)></label>
@endforeach
<textarea name="dispatch_notes" rows="1" placeholder="Dispatch notes" class="w-full rounded-lg bg-white p-2 text-xs"></textarea>
<button class="rounded-full bg-blue-600 px-3 py-1.5 text-xs text-white">Prepare manifest</button></form>
</div>
@endif
@if($order->dispatches->isNotEmpty())
<div class="mt-3 space-y-2">
@foreach($order->dispatches as $manifest)
<div class="rounded-xl bg-slate-50 p-3 text-xs">
<div class="flex flex-wrap justify-between gap-2"><strong>{{ $manifest->dispatch_number }}</strong><span class="font-semibold capitalize">{{ $manifest->status }}</span></div>
@if($manifest->status==='prepared')
<a href="{{ route('sales.dispatches.pick-list.export',$manifest->id) }}" class="mt-2 inline-flex rounded-full bg-white px-3 py-1.5 text-xs text-blue-700 shadow-sm">Download pick list CSV</a>
@endif
<div class="text-slate-500">{{ $manifest->carrier_name }} {{ $manifest->vehicle_reference ? '· '.$manifest->vehicle_reference : '' }}</div>
@foreach($manifest->lines as $manifestLine)<div>{{ $manifestLine->orderLine?->product?->name }} · {{ number_format((float)$manifestLine->quantity,3) }}</div>@endforeach
@if($manifest->status==='prepared')
<div class="mt-2 space-y-1">@foreach($manifest->lines as $manifestLine)
<div class="rounded-lg bg-white p-2">
<div class="flex flex-wrap justify-between gap-2"><span>{{ $manifestLine->orderLine?->product?->sku }} · {{ $manifestLine->orderLine?->product?->name }}</span><strong>{{ number_format((float)$manifestLine->picked_quantity,3) }} / {{ number_format((float)$manifestLine->quantity,3) }} picked</strong></div>
<form method="POST" action="{{ route('sales.dispatches.variances.store',$manifest->id) }}" class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">@csrf
<input type="hidden" name="sales_dispatch_line_id" value="{{ $manifestLine->id }}">
<select name="variance_type" required class="rounded-lg bg-slate-100 p-2"><option value="short_pick">Short pick / missing stock</option><option value="damaged">Damaged stock</option></select>
<input name="quantity" type="number" min="0.001" step="0.001" required placeholder="Variance quantity" class="rounded-lg bg-slate-100 p-2">
<input name="source_bin_barcode" maxlength="120" placeholder="Source bin barcode (when bins configured)" class="rounded-lg bg-slate-100 p-2">
<input name="quarantine_bin_barcode" maxlength="120" placeholder="Quarantine bin barcode (damaged only)" class="rounded-lg bg-slate-100 p-2">
<input name="reason" required maxlength="1000" placeholder="Reason / condition observed" class="rounded-lg bg-slate-100 p-2 sm:col-span-2">
<button class="w-fit rounded-full bg-amber-600 px-3 py-1.5 text-white">Report short-pick / damage</button>
</form>
</div>
@endforeach</div>
@if($manifest->variances->where('status','pending')->isNotEmpty())
<div class="mt-2 rounded-xl bg-amber-50 p-3 text-xs text-amber-900">Picking is paused on lines with pending discrepancies until an independent reviewer decides each report.</div>
@endif
@if($manifest->variances->isNotEmpty())
<div class="mt-2 space-y-2">
<strong class="block text-xs">Discrepancy review history</strong>
@foreach($manifest->variances as $variance)
<div class="rounded-lg bg-white p-2">
<div class="flex flex-wrap justify-between gap-2"><strong>{{ str_replace('_',' ',$variance->variance_type) }} · {{ number_format((float)$variance->quantity,3) }}</strong><span class="font-semibold capitalize">{{ $variance->status }}</span></div>
<div class="text-slate-600">{{ $variance->reason }}</div>
<div class="text-[11px] text-slate-500">Reported by {{ $variance->reporter?->name }} @if($variance->reviewer) · Reviewed by {{ $variance->reviewer->name }} @endif</div>
@if($variance->stock_quarantine_case_id)<div class="text-[11px] text-slate-600">Quarantine case #{{ $variance->stock_quarantine_case_id }} awaits separate disposition.</div>@endif
@if($variance->status==='pending')
<div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
<form method="POST" action="{{ route('sales.dispatches.variances.approve',$variance->id) }}" class="space-y-1">@csrf
@if($order->invoice?->status==='posted')
<input name="credit_note_id" type="number" min="1" placeholder="Posted customer credit note ID" class="w-full rounded-lg bg-slate-100 p-2">
@endif
<input name="review_notes" required maxlength="1000" placeholder="Approval notes" class="w-full rounded-lg bg-slate-100 p-2">
<button class="rounded-full bg-blue-600 px-3 py-1.5 text-white">Approve discrepancy</button>
</form>
<form method="POST" action="{{ route('sales.dispatches.variances.reject',$variance->id) }}" class="space-y-1">@csrf
<input name="review_notes" required maxlength="1000" placeholder="Reason for rejection" class="w-full rounded-lg bg-slate-100 p-2">
<button class="rounded-full bg-white px-3 py-1.5 text-red-700 shadow-sm">Reject report</button>
</form>
</div>
@endif
@if($variance->review_notes)<div class="mt-1 text-[11px] text-slate-500">Review: {{ $variance->review_notes }}</div>@endif
</div>
@endforeach
</div>
@endif
<form method="POST" action="{{ route('sales.dispatches.scan',$manifest->id) }}" class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-[1fr_1fr_90px_auto]">@csrf
<input name="scan_code" required maxlength="120" autofocus placeholder="Scan SKU, GTIN or barcode alias" class="min-w-0 rounded-lg bg-white p-2">
<input name="bin_barcode" maxlength="120" placeholder="Bin barcode (required when bins configured)" class="min-w-0 rounded-lg bg-white p-2">
<input name="quantity" type="number" min="0.001" step="0.001" value="1" required class="w-full rounded-lg bg-white p-2">
<button class="rounded-full bg-blue-600 px-3 py-1.5 text-white">Record scan</button></form>
<form method="POST" action="{{ route('sales.dispatches.dispatch',$manifest->id) }}" class="mt-2">@csrf<button class="rounded-full bg-slate-900 px-3 py-1.5 text-white">Confirm picked & dispatch</button></form>
<form method="POST" action="{{ route('sales.dispatches.cancel',$manifest->id) }}" class="mt-2 flex flex-wrap gap-2">@csrf<input name="cancellation_reason" required maxlength="1000" placeholder="Reason for cancelling this prepared manifest" class="min-w-0 flex-1 rounded-lg bg-white p-2"><button class="rounded-full bg-red-600 px-3 py-1.5 text-white">Cancel & return picks</button></form>
@elseif($manifest->status==='dispatched')
<form method="POST" enctype="multipart/form-data" action="{{ route('sales.dispatches.pod',$manifest->id) }}" class="mt-2 space-y-2">@csrf
<input name="received_by" required maxlength="160" placeholder="Received by (customer/site representative)" class="w-full rounded-lg bg-white p-2">
<input name="pod_reference" maxlength="255" placeholder="POD / signed docket reference" class="w-full rounded-lg bg-white p-2">
<textarea name="pod_notes" rows="1" placeholder="Delivery condition / notes" class="w-full rounded-lg bg-white p-2"></textarea>
<label class="block text-xs text-slate-600">Receiver signature image <input type="file" name="signature_image" accept="image/png,image/jpeg" capture="environment" class="mt-1 block w-full rounded-lg bg-white p-2"></label>
<label class="block text-xs text-slate-600">Signed docket / delivery photos (up to 5 files) <input type="file" name="pod_files[]" accept="application/pdf,image/png,image/jpeg" multiple class="mt-1 block w-full rounded-lg bg-white p-2"></label>
<p class="text-[11px] text-slate-500">Evidence is stored privately and can only be retrieved by authorised users in this company / branch.</p>
<button class="rounded-full bg-blue-600 px-3 py-1.5 text-white">Record proof of delivery</button></form>
@elseif($manifest->status==='delivered')<div class="mt-1 text-slate-600">Received by {{ $manifest->received_by }} · {{ $manifest->delivered_at?->format('Y-m-d H:i') }} @if($manifest->pod_reference)· POD {{ $manifest->pod_reference }}@endif</div>@if($manifest->pod_notes)<div class="text-slate-500">{{ $manifest->pod_notes }}</div>@endif
@if($manifest->podAttachments->isNotEmpty())<div class="mt-2 space-y-1">@foreach($manifest->podAttachments as $evidence)<a class="block text-blue-700 underline" href="{{ route('sales.dispatches.pod-evidence',[$manifest->id,$evidence->id]) }}">{{ $evidence->evidence_type==='signature' ? 'Receiver signature' : 'POD document' }} · {{ $evidence->original_filename }} ({{ number_format($evidence->file_size/1024,1) }} KB)</a>@endforeach</div>@endif
@else<div class="mt-1 text-red-700">Cancelled · {{ $manifest->cancelled_at?->format('Y-m-d H:i') }} · {{ $manifest->cancellation_reason }}</div>@endif
</div>
@endforeach
</div>
@endif
@if($order->invoice)<div class="mt-2 rounded-lg bg-slate-50 p-2 text-xs"><div>Invoice {{ $order->invoice->invoice_number }} · {{ $order->invoice->status }} · billed K{{ number_format((float)$order->invoice->amount,2) }}</div><p class="mt-1 text-slate-500">Draft value tracks cumulative dispatched quantities; additional shipments after posting create dispatch-linked debit notes for finance review.</p>@if($order->invoice->status==='draft')<form method="POST" action="{{ route('finance.invoices.post',$order->invoice->id) }}" class="mt-2">@csrf<button class="rounded-full bg-blue-600 px-3 py-1.5 text-white">Post invoice</button></form>@endif</div>@endif
<div class="mt-2 space-y-1">@foreach($order->lines as $line)
@php
$shippedQuantity = (float) $order->dispatches->whereIn('status', ['dispatched','delivered'])->sum(fn ($manifest) => $manifest->lines->where('sales_order_line_id', $line->id)->sum('quantity'));
$preparedQuantity = (float) $order->dispatches->where('status', 'prepared')->sum(fn ($manifest) => $manifest->lines->where('sales_order_line_id', $line->id)->sum('quantity'));
$backorderQuantity = max(0, round((float) $line->quantity - $shippedQuantity - $preparedQuantity, 3));
@endphp
<div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
<span>{{ $line->product?->name }} · ordered {{ number_format((float)$line->quantity,3) }} × K{{ number_format((float)$line->unit_price,2) }}</span>
<span class="tabular-nums">Dispatched {{ number_format($shippedQuantity,3) }} · Preparing {{ number_format($preparedQuantity,3) }} · Backorder {{ number_format($backorderQuantity,3) }}</span>
</div>
@endforeach</div></td></tr>
@empty<tr><td colspan="5" class="p-8 text-center text-slate-500">No sales orders yet.</td></tr>@endforelse
</tbody></table></div><div class="p-4">{{ $orders->links() }}</div></section>
</main></body></html>
