<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;

class CustomerReminderSettingsController extends Controller
{
    public function update(Request $request, int $customer)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.create');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $data = $request->validate([
            'statement_reminders_enabled' => ['required', 'boolean'],
            'statement_reminder_interval_days' => ['required', 'integer', 'min:1', 'max:90'],
        ]);

        $account = Customer::query()->where('company_id', $companyId)
            ->when($branchId, fn ($query) => $query->whereExists(fn ($invoices) => $invoices->selectRaw('1')->from('customer_invoices')->whereColumn('customer_invoices.customer_id', 'customers.id')->where('customer_invoices.branch_id', $branchId)))
            ->findOrFail($customer);

        abort_if((bool) $data['statement_reminders_enabled'] && blank($account->email), 422,
            'Add a valid customer email address before enabling overdue reminders.');

        $account->update([
            'statement_reminders_enabled' => (bool) $data['statement_reminders_enabled'],
            'statement_reminder_interval_days' => (int) $data['statement_reminder_interval_days'],
        ]);

        return back()->with('status', 'Customer overdue reminder preferences updated.');
    }
}
