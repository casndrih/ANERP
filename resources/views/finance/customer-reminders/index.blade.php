<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Customer reminder history · ANERP</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="min-h-screen bg-slate-100 p-4 text-slate-900 md:p-7">
<main class="mx-auto max-w-7xl space-y-5">
<header class="flex flex-wrap items-center justify-between gap-3"><div><p class="text-sm text-slate-500">Receivables communication audit</p><h1 class="text-2xl font-bold">Overdue reminder history</h1></div><a href="{{ route('finance.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Back to finance</a></header>
<form method="GET" class="flex flex-wrap items-end gap-3 rounded-2xl bg-white p-4 shadow-sm">
<label class="text-sm">Status<select name="status" class="mt-1 block rounded-xl bg-slate-100 p-2"><option value="">All statuses</option>@foreach(['pending','sent','failed'] as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '')===$status)>{{ ucfirst($status) }}</option>@endforeach</select></label>
<label class="text-sm">From<input type="date" name="from" value="{{ $filters['from'] ?? '' }}" class="mt-1 block rounded-xl bg-slate-100 p-2"></label>
<label class="text-sm">To<input type="date" name="to" value="{{ $filters['to'] ?? '' }}" class="mt-1 block rounded-xl bg-slate-100 p-2"></label>
<label class="text-sm">Customer ID<input type="number" min="1" name="customer" value="{{ $filters['customer'] ?? '' }}" class="mt-1 block w-32 rounded-xl bg-slate-100 p-2"></label>
<button class="rounded-full bg-blue-600 px-5 py-2 text-white">Filter</button><a href="{{ route('finance.customer-reminders.index') }}" class="rounded-full bg-slate-100 px-4 py-2">Reset</a>
</form>
<div class="overflow-x-auto rounded-2xl bg-white shadow-sm"><table class="w-full text-left text-sm"><thead class="bg-slate-50 text-slate-500"><tr><th class="p-3">Date</th><th class="p-3">Customer</th><th class="p-3">Recipient</th><th class="p-3">Overdue invoices</th><th class="p-3">Overdue amount</th><th class="p-3">Status</th><th class="p-3">Sent at / failure</th></tr></thead><tbody>
@forelse($reminders as $reminder)<tr class="border-t border-slate-100 align-top"><td class="p-3">{{ $reminder->reminder_date }}</td><td class="p-3"><strong>{{ $reminder->customer_code }}</strong><br>{{ $reminder->customer_name }}</td><td class="p-3">{{ $reminder->recipient_email }}</td><td class="p-3">{{ $reminder->overdue_invoice_count }}</td><td class="p-3 tabular-nums">PGK {{ number_format((float)$reminder->overdue_amount,2) }}</td><td class="p-3"><span class="rounded-full px-3 py-1 text-xs {{ $reminder->status==='sent'?'bg-emerald-100 text-emerald-700':($reminder->status==='failed'?'bg-rose-100 text-rose-700':'bg-amber-100 text-amber-700') }}">{{ ucfirst($reminder->status) }}</span></td><td class="max-w-sm p-3 text-xs text-slate-600">{{ $reminder->sent_at ?? '—' }}@if($reminder->failure_reason)<p class="mt-1 whitespace-pre-wrap text-rose-700">{{ $reminder->failure_reason }}</p>@endif</td></tr>
@empty<tr><td colspan="7" class="p-8 text-center text-slate-500">No reminder history matches these filters.</td></tr>@endforelse
</tbody></table></div>
<div>{{ $reminders->links() }}</div>
</main></body></html>
