<?php

namespace App\Http\Controllers;

use App\Support\CompanyAuthorizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ForeignExchangeRateController extends Controller
{
    public function index(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.view');
        $companyId = CompanyAuthorizer::activeCompanyId($request);

        return view('finance.fx-rates.index', [
            'rates' => DB::table('foreign_exchange_rates')
                ->where('company_id', $companyId)
                ->orderByDesc('effective_date')->orderBy('quote_currency')->limit(150)->get(),
        ]);
    }

    public function store(Request $request)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.fx.manage');
        $companyId = CompanyAuthorizer::activeCompanyId($request);
        $data = $request->validate([
            'quote_currency' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'rate' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'effective_date' => ['required', 'date'],
            'source' => ['required', 'string', 'max:160'],
        ]);
        $currency = strtoupper($data['quote_currency']);
        if ($currency === 'PGK') {
            throw ValidationException::withMessages(['quote_currency' => 'PGK is the company base currency and does not need an exchange rate.']);
        }

        DB::table('foreign_exchange_rates')->insert([
            'company_id' => $companyId,
            'base_currency' => 'PGK',
            'quote_currency' => $currency,
            'rate' => $data['rate'],
            'effective_date' => $data['effective_date'],
            'source' => trim($data['source']),
            'status' => 'pending',
            'created_by' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('status', 'Exchange rate submitted for independent approval. Rate means PGK per 1 unit of foreign currency.');
    }

    public function approve(Request $request, int $rate)
    {
        CompanyAuthorizer::requirePermission($request, 'finance.fx.approve');
        $companyId = CompanyAuthorizer::activeCompanyId($request);

        DB::transaction(function () use ($request, $companyId, $rate) {
            $document = DB::table('foreign_exchange_rates')
                ->where('company_id', $companyId)->lockForUpdate()->find($rate);
            abort_unless($document, 404);
            abort_unless($document->status === 'pending', 409, 'Only pending exchange rates can be approved.');
            abort_if((int) $document->created_by === (int) $request->user()->id, 403, 'The rate creator cannot approve their own exchange rate.');

            $alreadyApproved = DB::table('foreign_exchange_rates')
                ->where('company_id', $companyId)->where('base_currency', $document->base_currency)
                ->where('quote_currency', $document->quote_currency)->whereDate('effective_date', $document->effective_date)
                ->where('status', 'approved')->exists();
            if ($alreadyApproved) {
                throw ValidationException::withMessages(['rate' => 'An approved rate already exists for this currency and effective date.']);
            }

            DB::table('foreign_exchange_rates')->where('id', $document->id)->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return back()->with('status', 'Exchange rate approved and available for future dated accounting documents.');
    }
}
