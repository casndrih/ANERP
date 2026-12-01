<?php

namespace App\Http\Controllers;

use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerReminderHistoryController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $branchId = CompanyAuthorizer::activeBranchId($request);
        $filters = $request->validate([
            'status' => ['nullable','in:pending,sent,failed'],
            'from' => ['nullable','date'],
            'to' => ['nullable','date','after_or_equal:from'],
            'customer' => ['nullable','integer'],
        ]);

        $reminders = DB::table('customer_statement_reminders')
            ->join('customers','customers.id','=','customer_statement_reminders.customer_id')
            ->where('customer_statement_reminders.company_id',$companyId)
            ->where('customers.company_id',$companyId)
            ->when($branchId, fn($q)=>$q->whereExists(fn($sub)=>$sub->selectRaw('1')->from('customer_invoices')
                ->whereColumn('customer_invoices.customer_id','customers.id')
                ->where('customer_invoices.company_id',$companyId)->where('customer_invoices.branch_id',$branchId)))
            ->when($filters['status'] ?? null,fn($q,$status)=>$q->where('customer_statement_reminders.status',$status))
            ->when($filters['from'] ?? null,fn($q,$date)=>$q->whereDate('customer_statement_reminders.reminder_date','>=',$date))
            ->when($filters['to'] ?? null,fn($q,$date)=>$q->whereDate('customer_statement_reminders.reminder_date','<=',$date))
            ->when($filters['customer'] ?? null,fn($q,$customer)=>$q->where('customer_statement_reminders.customer_id',$customer))
            ->orderByDesc('customer_statement_reminders.reminder_date')
            ->orderByDesc('customer_statement_reminders.id')
            ->select([
                'customer_statement_reminders.*',
                'customers.code as customer_code',
                'customers.name as customer_name',
            ])->paginate(25)->withQueryString();

        return view('finance.customer-reminders.index', compact('reminders','filters','branchId'));
    }
}
