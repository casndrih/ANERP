<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>FX rates · ANERP</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="min-h-screen bg-slate-100 p-4 text-slate-900 md:p-7">
<main class="mx-auto max-w-6xl space-y-5">
<header class="flex flex-wrap items-center justify-between gap-3"><div><p class="text-sm text-slate-500">Finance controls · Company base currency PGK</p><h1 class="text-2xl font-bold">Foreign exchange rates</h1></div><a href="{{ route('finance.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Back to finance</a></header>
@if(session('status'))<div class="rounded-xl bg-blue-50 p-3 text-sm text-blue-800">{{ session('status') }}</div>@endif
@if($errors->any())<div class="rounded-xl bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif
<section class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="font-semibold">Submit exchange rate</h2><p class="mb-4 text-sm text-slate-500">Enter how many Papua New Guinea kina equal one unit of foreign currency. Rates are immutable after submission and require approval by a different user.</p>
<form method="POST" action="{{ route('finance.fx-rates.store') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">@csrf
<label class="text-sm">Foreign currency<input name="quote_currency" maxlength="3" minlength="3" required placeholder="USD" class="mt-1 w-full rounded-xl bg-slate-100 p-3 uppercase"></label>
<label class="text-sm">PGK per 1 unit<input name="rate" type="number" min="0.0000000001" step="0.0000000001" required placeholder="3.8500000000" class="mt-1 w-full rounded-xl bg-slate-100 p-3"></label>
<label class="text-sm">Effective date<input name="effective_date" type="date" required value="{{ now()->toDateString() }}" class="mt-1 w-full rounded-xl bg-slate-100 p-3"></label>
<label class="text-sm">Rate source<input name="source" maxlength="160" required placeholder="Bank quote / published source" class="mt-1 w-full rounded-xl bg-slate-100 p-3"></label>
<button class="rounded-full bg-blue-600 px-5 py-3 text-white sm:col-span-2 lg:col-span-4">Submit for approval</button></form></section>
<section class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Rate register</h2><div class="overflow-x-auto"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-slate-500"><tr><th class="p-3">Currency</th><th class="p-3">PGK rate</th><th class="p-3">Effective</th><th class="p-3">Source</th><th class="p-3">Status</th><th class="p-3">Action</th></tr></thead><tbody>
@forelse($rates as $rate)<tr class="border-t"><td class="p-3 font-semibold">{{ $rate->quote_currency }}</td><td class="p-3 tabular-nums">{{ number_format((float)$rate->rate, 10) }}</td><td class="p-3">{{ $rate->effective_date }}</td><td class="p-3">{{ $rate->source }}</td><td class="p-3 capitalize">{{ $rate->status }}</td><td class="p-3">@if($rate->status === 'pending')<form method="POST" action="{{ route('finance.fx-rates.approve', $rate->id) }}">@csrf<button class="rounded-full bg-slate-900 px-3 py-2 text-xs text-white">Approve</button></form>@else<span class="text-slate-400">—</span>@endif</td></tr>@empty<tr><td colspan="6" class="p-4 text-slate-500">No exchange rates have been submitted.</td></tr>@endforelse
</tbody></table></div></section>
</main></body></html>
