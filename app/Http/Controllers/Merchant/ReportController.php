<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Services\StatementPayments;
use App\StatementAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ReportController extends Controller
{
    /**
    * View 
    * @return [type] [description]
    */
    public function today() 
    {	
		return view('merchant.pages.reports.today');        
    }

    /*
    * View 
    * @return [type] [description]
    */
    public function salesReport() 
    {	
		return view('merchant.pages.reports.salesReport');        
    }
    /*
    * View 
    * @return [type] [description]
    */
    public function soa()
    {
        $merchant = Auth::user()->ownedMerchant()->firstOrFail();
        $statements = StatementAccount::query()
            ->where('partner_id', $merchant->id)
            ->whereIn('status', [StatementAccount::STATUS_PUBLISHED, StatementAccount::STATUS_ISSUED_LEGACY])
            ->latest('issued_at')
            ->paginate(20);

        return view('merchant.pages.reports.soa', compact('statements'));
    }

    public function statement(StatementAccount $statement, Request $request, StatementPayments $statementPayments)
    {
        $merchant = Auth::user()->ownedMerchant()->firstOrFail();
        abort_unless((int) $statement->partner_id === (int) $merchant->id, 404);
        abort_unless($statement->isPublished(), 404);
        $statement->load(['partner', 'items']);
        $payments = $statementPayments->forStatement($statement);

        $view = $request->boolean('print')
            ? 'merchant.pages.reports.statement-print'
            : 'merchant.pages.reports.statement';

        return view($view, compact('statement', 'payments'));
    }
}
