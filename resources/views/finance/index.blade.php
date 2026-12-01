<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Finance · ANERP</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="min-h-screen bg-slate-100 p-4 text-slate-900 md:p-7">
<main class="mx-auto max-w-7xl space-y-6">
<header class="flex items-center justify-between"><div><p class="text-sm text-slate-500">General ledger and finance operations · {{ $assignedBranchId ? 'Assigned branch' : 'Company-wide access' }}</p><h1 class="text-2xl font-bold">Finance & accounting</h1></div><div class="flex gap-2"><a href="{{ route('finance.customer-reminders.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Reminder history</a><a href="{{ route('finance.debit-notes.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Debit notes</a><a href="{{ route('finance.fx-rates.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">FX rates</a><a href="{{ route('finance.gst-summary') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">GST summary</a><a href="{{ route('finance.gst-returns.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">GST returns</a><a href="{{ route('finance.gst-withholding.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Section 65A certificates</a><a href="{{ route('finance.supplier-credit-notes.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Supplier credit notes</a><a href="{{ route('finance.payments.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Supplier payments</a><a href="{{ route('finance.section65a.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Section 65A</a><a href="{{ route('finance.credit-notes.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Credit notes</a><a href="{{ route('finance.refunds.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Customer refunds</a><a href="{{ route('finance.receipts.index') }}" class="rounded-full bg-blue-600 px-4 py-2 text-white shadow-sm">Customer receipts</a><a href="{{ route('sales.orders.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Sales orders</a><a href="{{ route('finance.eftpos-reconciliation.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">EFTPOS reconciliation</a><a href="{{ route('sales.pos.index') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">POS tills</a><a href="{{ route('dashboard') }}" class="rounded-full bg-white px-4 py-2 shadow-sm">Dashboard</a></div></header>
<div class="rounded-xl bg-blue-50 p-3 text-sm text-blue-800">{{ session('status') }}</div>
<div class="rounded-xl bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</div>
<div class="rounded-2xl bg-white p-5 shadow-sm"><div class="mb-3"><h2 class="font-semibold">PNG GST registration</h2><p class="text-sm text-slate-500">Set the company registration status before charging output GST or claiming input credits.</p></div><form method="POST" action="{{ route('finance.tax-settings') }}" class="flex flex-wrap items-end gap-3">@csrf<input type="hidden" name="gst_registered" value="0"><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="gst_registered" value="1" @checked($company->gst_registered)> Company is GST registered</label><label class="min-w-64 flex-1 text-sm">IRC GST registration number<input name="gst_registration_number" value="{{ $company->gst_registration_number }}" maxlength="80" placeholder="GST registration number" class="mt-1 w-full rounded-xl bg-slate-100 p-3"></label>
<div class="w-full border-t pt-3"><p class="mb-2 text-sm font-semibold">IRC GST import-deferral scheme</p><p class="mb-3 text-xs text-slate-500">Enable only after receiving written IRC approval. ANERP will block G1 line 7 outside the approved effective period or when the approval reference does not match.</p><input type="hidden" name="gst_deferral_approved" value="0"><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="gst_deferral_approved" value="1" @checked($company->gst_deferral_approved)> Company has current IRC import GST deferral approval</label><div class="mt-2 grid gap-3 md:grid-cols-3"><label class="text-sm">IRC approval reference<input name="gst_deferral_approval_reference" value="{{ $company->gst_deferral_approval_reference }}" maxlength="120" class="mt-1 w-full rounded-xl bg-slate-100 p-3"></label><label class="text-sm">Approval effective from<input type="date" name="gst_deferral_effective_from" value="{{ $company->gst_deferral_effective_from }}" class="mt-1 w-full rounded-xl bg-slate-100 p-3"></label><label class="text-sm">Approval effective to<input type="date" name="gst_deferral_effective_to" value="{{ $company->gst_deferral_effective_to }}" class="mt-1 w-full rounded-xl bg-slate-100 p-3"></label></div></div><button class="rounded-full bg-blue-600 px-5 py-3 text-white">Save GST settings</button></form></div>

<section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
@foreach([['Accounts',$accounts->count()],['Draft journals',$journals->where('status','draft')->count()],['Posted journals',$journals->where('status','posted')->count()],['Bank accounts',$bankAccounts->count()]] as $metric)
<div class="rounded-2xl bg-white p-5 shadow-sm"><p class="text-sm text-slate-500">{{ $metric[0] }}</p><p class="mt-2 text-2xl font-bold">{{ $metric[1] }}</p></div>
@endforeach
</section>

<section class="grid gap-5 xl:grid-cols-2">
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Chart of accounts</h2><div class="max-h-80 overflow-auto"><table class="w-full text-sm"><thead class="sticky top-0 bg-slate-50 text-left text-slate-500"><tr><th class="p-2">Code</th><th class="p-2">Account</th><th class="p-2">Type</th><th class="p-2">Normal</th></tr></thead><tbody>
@foreach($accounts as $a)
<tr class="border-t"><td class="p-2">{{ $a->account_code }}</td><td class="p-2">{{ $a->name }}</td><td class="p-2 capitalize">{{ $a->account_type }}</td><td class="p-2 capitalize">{{ $a->normal_balance }}</td></tr>
@endforeach
</tbody></table></div></div>
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Create balanced journal</h2><form method="POST" action="{{ route('finance.journals.store') }}" class="space-y-3">@csrf
<input name="journal_date" type="date" required value="{{ now()->toDateString() }}" class="w-full rounded-xl bg-slate-100 p-3">
<select name="branch_id" class="w-full rounded-xl bg-slate-100 p-3"><option value="">Company-wide record</option>
@foreach($branches as $branch)<option value="{{ $branch->id }}" {{ $assignedBranchId === $branch->id ? 'selected' : '' }}>{{ $branch->name }}</option>@endforeach
</select>
<input name="description" required placeholder="Journal description" class="w-full rounded-xl bg-slate-100 p-3">
<div class="grid grid-cols-2 gap-2">
<select name="lines[0][account_id]" required class="rounded-xl bg-slate-100 p-3">@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->account_code }} · {{ $a->name }}</option>@endforeach</select>
<input name="lines[0][debit]" type="number" min="0" step="0.01" value="0" placeholder="Debit line 1" class="rounded-xl bg-slate-100 p-3">
<input name="lines[0][credit]" type="number" min="0" step="0.01" value="0" placeholder="Credit line 1" class="rounded-xl bg-slate-100 p-3">
<select name="lines[1][account_id]" required class="rounded-xl bg-slate-100 p-3">@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->account_code }} · {{ $a->name }}</option>@endforeach</select>
<input name="lines[1][debit]" type="number" min="0" step="0.01" value="0" placeholder="Debit line 2" class="rounded-xl bg-slate-100 p-3">
<input name="lines[1][credit]" type="number" min="0" step="0.01" value="0" placeholder="Credit line 2" class="rounded-xl bg-slate-100 p-3">
</div><button class="rounded-full bg-blue-600 px-5 py-3 text-white">Save draft journal</button><p class="text-xs text-slate-500">The journal must balance. A different finance user must post it.</p></form></div>
</section>

<section class="grid gap-5 xl:grid-cols-2">
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Customers</h2><form method="POST" action="{{ route('finance.customers.store') }}" class="grid grid-cols-2 gap-2">@csrf
<input name="code" required placeholder="Customer code" class="rounded-xl bg-slate-100 p-3"><input name="name" required placeholder="Customer name" class="rounded-xl bg-slate-100 p-3"><input name="tin" placeholder="TIN" class="rounded-xl bg-slate-100 p-3"><input name="email" type="email" placeholder="Email" class="rounded-xl bg-slate-100 p-3"><button class="col-span-2 rounded-full bg-slate-900 p-3 text-white">Add customer</button></form><div class="mt-3 text-sm text-slate-500">{{ $customers->count() }} customers</div>
<div class="mt-4 max-h-64 space-y-2 overflow-auto">
@foreach($customers as $customer)
<div class="flex items-center justify-between gap-3 rounded-xl bg-slate-50 p-3">
<div class="min-w-0"><p class="truncate font-medium">{{ $customer->name }}</p><p class="text-xs text-slate-500">{{ $customer->code }}</p></div>
<div class="flex shrink-0 flex-wrap items-center gap-2">
<form method="POST" action="{{ route('finance.customers.reminders.update', $customer) }}" class="flex items-center gap-2">@csrf @method('PATCH')
<input type="hidden" name="statement_reminders_enabled" value="0">
<label class="flex items-center gap-1 text-xs text-slate-600"><input type="checkbox" name="statement_reminders_enabled" value="1" @checked($customer->statement_reminders_enabled)> Reminders</label>
<select name="statement_reminder_interval_days" class="rounded-lg bg-white p-2 text-xs shadow-sm"><option value="3" @selected($customer->statement_reminder_interval_days == 3)>3 days</option><option value="7" @selected($customer->statement_reminder_interval_days == 7)>7 days</option><option value="14" @selected($customer->statement_reminder_interval_days == 14)>14 days</option><option value="30" @selected($customer->statement_reminder_interval_days == 30)>30 days</option></select>
<button class="rounded-full bg-slate-900 px-3 py-2 text-xs text-white">Save</button></form>
<div class="flex flex-wrap gap-2"><a href="{{ route('finance.customers.statement', $customer) }}" class="rounded-full bg-white px-3 py-2 text-xs shadow-sm">CSV</a><a href="{{ route('finance.customers.statement.pdf', $customer) }}" class="rounded-full bg-white px-3 py-2 text-xs shadow-sm">PDF</a><a href="{{ route('finance.customers.statement.history', $customer) }}" class="rounded-full bg-white px-3 py-2 text-xs shadow-sm">Delivery history</a><form method="POST" action="{{ route('finance.customers.statement.email', $customer) }}" class="flex flex-wrap gap-1">@csrf<input type="email" name="recipient_email" value="{{ $customer->email }}" required placeholder="Recipient email" class="w-44 rounded-lg bg-white p-2 text-xs shadow-sm"><button class="rounded-full bg-blue-600 px-3 py-2 text-xs text-white">Email statement</button></form></div>
</div>
</div>
@endforeach
</div></div>
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Create customer invoice</h2><form method="POST" action="{{ route('finance.invoices.store') }}" class="grid grid-cols-2 gap-2">@csrf
<select name="branch_id" class="rounded-xl bg-slate-100 p-3"><option value="">Company-wide record</option>@foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select>
<select name="customer_id" required class="rounded-xl bg-slate-100 p-3"><option value="">Customer</option>@foreach($customers as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>
<select name="revenue_account_id" required class="rounded-xl bg-slate-100 p-3">@foreach($accounts->where('account_type','income') as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
<input name="invoice_number" required placeholder="Invoice number" class="rounded-xl bg-slate-100 p-3"><input name="amount" required type="number" min="0.01" step="0.01" placeholder="Net amount before GST" class="rounded-xl bg-slate-100 p-3"><select name="currency" required class="rounded-xl bg-slate-100 p-3"><option value="PGK">PGK · Papua New Guinea kina</option>@foreach($approvedFxRates as $fx)<option value="{{ $fx->quote_currency }}">{{ $fx->quote_currency }} · approved rate {{ number_format((float)$fx->rate, 6) }} PGK</option>@endforeach</select><select name="gst_treatment" class="rounded-xl bg-slate-100 p-3"><option value="out_of_scope">Out of scope</option><option value="standard">Standard 10%</option><option value="zero_rated">Zero-rated</option><option value="exempt">Exempt</option></select><input name="invoice_date" required type="date" value="{{ now()->toDateString() }}" class="rounded-xl bg-slate-100 p-3"><input name="due_date" type="date" class="rounded-xl bg-slate-100 p-3"><input name="description" required placeholder="Description" class="col-span-2 rounded-xl bg-slate-100 p-3"><button class="col-span-2 rounded-full bg-blue-600 p-3 text-white">Save invoice draft</button></form></div>
</section>

<section class="grid gap-5 xl:grid-cols-2">
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Create supplier bill</h2><form method="POST" action="{{ route('finance.bills.store') }}" class="grid grid-cols-2 gap-2">@csrf
<select name="branch_id" class="rounded-xl bg-slate-100 p-3"><option value="">Company-wide record</option>@foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select>
<select name="supplier_id" required class="rounded-xl bg-slate-100 p-3"><option value="">Supplier</option>@foreach($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select>
<select name="expense_account_id" required class="rounded-xl bg-slate-100 p-3">@foreach($accounts->where('account_type','expense') as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
<input name="bill_number" required placeholder="Supplier invoice number" class="rounded-xl bg-slate-100 p-3"><input name="amount" required type="number" min="0.01" step="0.01" placeholder="Net amount before GST (K)" class="rounded-xl bg-slate-100 p-3"><select name="gst_treatment" class="rounded-xl bg-slate-100 p-3"><option value="out_of_scope">Out of scope</option><option value="standard">Standard 10%</option><option value="zero_rated">Zero-rated</option><option value="exempt">Exempt</option></select><label class="flex items-center gap-2 rounded-xl bg-slate-100 p-3 text-sm"><input type="checkbox" name="supplier_gst_registered" value="1"> Supplier GST registered</label><input name="supplier_gst_registration_number" placeholder="Supplier GST registration number" class="rounded-xl bg-slate-100 p-3"><input name="tax_invoice_reference" placeholder="Supplier tax invoice reference" class="rounded-xl bg-slate-100 p-3"><input name="supply_province" maxlength="100" placeholder="Province where supply was made" class="rounded-xl bg-slate-100 p-3"><input name="bill_date" required type="date" value="{{ now()->toDateString() }}" class="rounded-xl bg-slate-100 p-3"><input name="due_date" type="date" class="rounded-xl bg-slate-100 p-3"><input name="description" required placeholder="Description" class="col-span-2 rounded-xl bg-slate-100 p-3"><button class="col-span-2 rounded-full bg-blue-600 p-3 text-white">Save bill draft</button></form></div>
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Bank account</h2><form method="POST" action="{{ route('finance.bank-accounts.store') }}" class="grid grid-cols-2 gap-2">@csrf
<input name="code" required placeholder="Code" class="rounded-xl bg-slate-100 p-3"><input name="name" required placeholder="Account name" class="rounded-xl bg-slate-100 p-3"><select name="branch_id" class="rounded-xl bg-slate-100 p-3"><option value="">Company-wide record</option>@foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select>
<input name="bank_name" placeholder="Bank" class="rounded-xl bg-slate-100 p-3"><input name="account_number" placeholder="Account number" class="rounded-xl bg-slate-100 p-3"><select name="account_id" required class="col-span-2 rounded-xl bg-slate-100 p-3">@foreach($accounts->where('account_type','asset') as $a)<option value="{{ $a->id }}">{{ $a->account_code }} · {{ $a->name }}</option>@endforeach</select><button class="col-span-2 rounded-full bg-slate-900 p-3 text-white">Link bank account</button></form></div>
</section>

<section class="grid gap-5 xl:grid-cols-2">
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Journal register</h2><div class="space-y-3">
@foreach($journals as $j)
<div class="rounded-xl bg-slate-50 p-3"><div class="flex items-center justify-between gap-2"><b>{{ $j->journal_number }}</b><span class="text-xs capitalize">{{ $j->status }}</span></div><p class="text-xs text-slate-500">{{ $j->journal_date?->format('d M Y') }} · {{ $j->description }}</p><p class="text-xs">Dr K {{ number_format((float)$j->lines->sum('debit'),2) }} / Cr K {{ number_format((float)$j->lines->sum('credit'),2) }}</p>
<?php if ($j->status === 'draft'): ?><form method="POST" action="{{ route('finance.journals.post',$j->id) }}" class="mt-2">@csrf<button class="rounded-full bg-blue-600 px-3 py-1 text-xs text-white">Post journal</button></form><?php endif; ?>
</div>
@endforeach
</div></div>
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Supplier bills & customer invoices</h2><div class="space-y-2">
@foreach($bills as $b)
<div class="flex justify-between gap-2 rounded-xl bg-slate-50 p-3 text-sm"><span>{{ $b->bill_number }} · {{ $b->supplier?->name }}<small class="block text-slate-500">Supplier bill · {{ $b->status }} · K {{ number_format((float)$b->amount,2) }}</small></span>
<?php if ($b->status === 'draft'): ?><form method="POST" action="{{ route('finance.bills.post',$b->id) }}">@csrf<button class="rounded-full bg-blue-600 px-3 py-1 text-xs text-white">Post</button></form><?php endif; ?>
</div>
@endforeach
@foreach($invoices as $i)
<div class="flex justify-between gap-2 rounded-xl bg-slate-50 p-3 text-sm"><span>{{ $i->invoice_number }} · {{ $i->customer?->name }}<small class="block text-slate-500">Customer invoice · {{ $i->status }} · K {{ number_format((float)$i->amount,2) }}</small></span>
<?php if ($i->status === 'draft'): ?><form method="POST" action="{{ route('finance.invoices.post',$i->id) }}">@csrf<button class="rounded-full bg-blue-600 px-3 py-1 text-xs text-white">Post</button></form><?php endif; ?>
</div>
@endforeach
</div></div>
</section>

<section class="grid gap-5 xl:grid-cols-2">
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Record bank transaction</h2><form method="POST" action="{{ route('finance.bank-transactions.store') }}" class="grid grid-cols-2 gap-2">@csrf
<select name="bank_account_id" required class="rounded-xl bg-slate-100 p-3"><option value="">Bank account</option>@foreach($bankAccounts as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select><select name="direction" class="rounded-xl bg-slate-100 p-3"><option value="in">Money in</option><option value="out">Money out</option></select><input name="transaction_date" required type="date" value="{{ now()->toDateString() }}" class="rounded-xl bg-slate-100 p-3"><input name="reference" placeholder="Reference" class="rounded-xl bg-slate-100 p-3"><input name="amount" required type="number" min="0.01" step="0.01" placeholder="Amount PGK" class="rounded-xl bg-slate-100 p-3"><select name="offset_account_id" required class="rounded-xl bg-slate-100 p-3">@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->account_code }} · {{ $a->name }}</option>@endforeach</select><input name="description" required placeholder="Description" class="col-span-2 rounded-xl bg-slate-100 p-3"><button class="col-span-2 rounded-full bg-blue-600 p-3 text-white">Record draft bank transaction</button></form></div>
<div class="rounded-2xl bg-white p-5 shadow-sm"><h2 class="mb-3 font-semibold">Bank reconciliation</h2>
@foreach($bankAccounts as $b)
<form method="POST" action="{{ route('finance.bank-accounts.reconcile',$b->id) }}" class="mb-4 space-y-2 rounded-xl bg-slate-50 p-3">@csrf<b>{{ $b->name }}</b><div class="grid grid-cols-2 gap-2"><input name="statement_start" type="date" required class="rounded-lg bg-white p-2"><input name="statement_end" type="date" required class="rounded-lg bg-white p-2"><input name="opening_balance" type="number" step="0.01" required placeholder="Opening balance" class="rounded-lg bg-white p-2"><input name="closing_balance" type="number" step="0.01" required placeholder="Closing balance" class="rounded-lg bg-white p-2"></div><div class="max-h-36 overflow-auto space-y-1">
@foreach($b->transactions->where('is_reconciled',false) as $tx)
<label class="flex items-center gap-2 text-xs"><input type="checkbox" name="transaction_ids[]" value="{{ $tx->id }}">{{ $tx->transaction_date }} · {{ $tx->direction }} K{{ number_format((float)$tx->amount,2) }} · {{ $tx->description }}</label>
@endforeach
</div><button class="rounded-full bg-slate-900 px-4 py-2 text-xs text-white">Reconcile selected</button></form>
@endforeach
</div>
</section>
</main></body></html>
