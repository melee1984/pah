@extends('dashboard.template.main2')

@section('content')
<div class="content-wrapper admin-content-wrapper">
    <section class="content-header admin-page-header">
        <div class="container-fluid">
            <div class="admin-page-heading">
                <div><span class="admin-eyebrow">Rider finance</span><h1>Rider wallets</h1><p>Review credit balances, approve top-ups, and audit every wallet adjustment.</p></div>
                <div class="admin-dashboard-actions"><a class="btn admin-btn-secondary" href="{{ route('dashboard.rider') }}"><i class="fas fa-users mr-2"></i>Riders</a><a class="btn admin-btn-primary" href="{{ route('dashboard.report.riders') }}"><i class="fas fa-chart-line mr-2"></i>Commission report</a></div>
            </div>
        </div>
    </section>

    <section class="content"><div class="container-fluid rider-wallet-page">
        @if (session('success'))<div class="alert admin-alert-success"><i class="fas fa-check-circle mr-2"></i>{{ session('success') }}</div>@endif
        @if ($errors->any())<div class="alert admin-alert-error"><i class="fas fa-exclamation-circle mr-2"></i>{{ $errors->first() }}</div>@endif

        <div class="admin-stat-grid">
            <article class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-wallet"></i></span><div><small>Active wallets</small><strong>{{ number_format($metrics['wallets']) }}</strong></div></article>
            <article class="admin-stat-card admin-stat-card-red"><span class="admin-stat-icon"><i class="fas fa-coins"></i></span><div><small>Total rider credits</small><strong>₱{{ number_format($metrics['credits'], 2) }}</strong></div></article>
            <article class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-hourglass-half"></i></span><div><small>Pending top-ups</small><strong>{{ number_format($metrics['pending_top_ups']) }}</strong></div></article>
            <article class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-receipt"></i></span><div><small>Pending value</small><strong>₱{{ number_format($metrics['pending_amount'] / 100, 2) }}</strong></div></article>
        </div>

        <div class="card admin-card mb-4">
            <div class="admin-card-header">
                <div><h2>Wallet balances</h2><p>Open a rider's wallet to add or deduct credits with a required audit reason.</p></div>
                <form class="admin-search" method="GET" action="{{ route('dashboard.rider-wallets') }}"><i class="fas fa-search"></i><input name="search" value="{{ $search }}" placeholder="Search name or mobile" aria-label="Search rider wallets">@if($search !== '' || $selectedRiderId)<a href="{{ route('dashboard.rider-wallets') }}" aria-label="Clear wallet filter">&times;</a>@endif</form>
            </div>
            @if($riders->isEmpty())
                <div class="admin-empty-state"><span><i class="fas fa-wallet"></i></span><h3>No rider wallets found</h3><p>Try another search or return to the full wallet list.</p></div>
            @else
                <div class="table-responsive"><table class="table admin-table wallet-balance-table"><thead><tr><th>Rider</th><th>Contact</th><th>City</th><th>Approval</th><th>Balance</th><th>Last updated</th><th>Action</th></tr></thead><tbody>
                    @foreach($riders as $rider)
                        <tr>
                            <td><div class="admin-agent-cell"><span>{{ mb_strtoupper(mb_substr($rider->name ?: 'R', 0, 1)) }}</span><div><strong>{{ $rider->name ?: 'Unnamed rider' }}</strong><small>Rider #{{ $rider->id }}</small></div></div></td>
                            <td><strong>{{ $rider->mobile ?: 'No mobile number' }}</strong></td>
                            <td>{{ $rider->city ?: 'Not assigned' }}</td>
                            <td><span class="admin-status {{ $rider->active ? 'admin-status-active' : 'admin-status-pending' }}">{{ $rider->active ? 'Approved' : 'Pending' }}</span></td>
                            <td><strong class="admin-money">₱{{ number_format((float) ($rider->wallet?->credit_amount ?? 0), 2) }}</strong><small>{{ $rider->wallet ? 'Wallet active' : 'Created on first adjustment' }}</small></td>
                            <td>{{ $rider->wallet?->updated_at?->format('M d, Y') ?? 'No activity' }}<small>{{ $rider->wallet?->updated_at?->format('g:i A') }}</small></td>
                            <td><button class="btn admin-btn-primary btn-sm" type="button" data-toggle="modal" data-target="#creditModal{{ $rider->id }}"><i class="fas fa-sliders-h mr-1"></i>Adjust credits</button></td>
                        </tr>
                    @endforeach
                </tbody></table></div>
                <div class="admin-pagination">{{ $riders->links('pagination::bootstrap-4') }}</div>
            @endif
        </div>

        <div class="card admin-card mb-4">
            <div class="admin-card-header"><div><h2>Top-ups awaiting approval</h2><p>Confirm the payment reference and proof before crediting the rider.</p></div><span class="admin-number-pill">{{ number_format($pendingTopUps->total()) }}</span></div>
            @if($pendingTopUps->isEmpty())
                <div class="admin-empty-state"><span><i class="fas fa-check-circle"></i></span><h3>Top-up queue is clear</h3><p>New rider top-up submissions will appear here.</p></div>
            @else
                <div class="table-responsive"><table class="table admin-table"><thead><tr><th>Rider</th><th>Amount</th><th>Payment</th><th>Submitted</th><th>Proof</th><th>Action</th></tr></thead><tbody>
                    @foreach($pendingTopUps as $topUp)
                        <tr><td><strong>{{ $topUp->rider_name ?: 'Rider #'.$topUp->rider_id }}</strong><small>Rider #{{ $topUp->rider_id }}</small></td><td><strong class="admin-money">₱{{ number_format($topUp->amount_centavos / 100, 2) }}</strong></td><td><strong>{{ Str::headline($topUp->payment_method) }}</strong><small>{{ $topUp->payment_reference }}</small></td><td>{{ \Carbon\Carbon::parse($topUp->created_at)->format('M d, Y') }}<small>{{ \Carbon\Carbon::parse($topUp->created_at)->format('g:i A') }}</small></td><td><a class="dashboard-inline-link" href="{{ route('dashboard.rider-top-ups.proof', $topUp->reference) }}" target="_blank" rel="noopener"><i class="fas fa-external-link-alt mr-1"></i>{{ $topUp->proof_original_name }}</a></td><td><form method="POST" action="{{ route('dashboard.rider-top-ups.approve', $topUp->reference) }}" onsubmit="return confirm('Approve this top-up and credit the rider wallet?')">@csrf<button class="btn admin-btn-primary btn-sm" type="submit"><i class="fas fa-check mr-1"></i>Approve</button></form></td></tr>
                    @endforeach
                </tbody></table></div>
                <div class="admin-pagination">{{ $pendingTopUps->links('pagination::bootstrap-4') }}</div>
            @endif
        </div>

        <div class="card admin-card">
            <div class="admin-card-header"><div><h2>Wallet activity</h2><p>{{ $selectedRiderId ? 'Showing the selected rider’s complete audit trail.' : 'Most recent credit changes across all riders.' }}</p></div>@if($selectedRiderId)<a class="btn admin-btn-secondary btn-sm" href="{{ route('dashboard.rider-wallets') }}">All wallets</a>@endif</div>
            @if($transactions->isEmpty())
                <div class="admin-empty-state"><span><i class="fas fa-history"></i></span><h3>No wallet activity yet</h3><p>Approved top-ups and manual credit adjustments will be recorded here.</p></div>
            @else
                <div class="table-responsive"><table class="table admin-table wallet-activity-table"><thead><tr><th>When</th><th>Rider</th><th>Activity</th><th>Reason</th><th>Change</th><th>Balance after</th></tr></thead><tbody>
                    @foreach($transactions as $transaction)
                        <tr><td>{{ \Carbon\Carbon::parse($transaction->occurred_at)->format('M d, Y') }}<small>{{ \Carbon\Carbon::parse($transaction->occurred_at)->format('g:i A') }}</small></td><td><strong>{{ $transaction->rider_name ?: 'Rider #'.$transaction->rider_id }}</strong><small>Rider #{{ $transaction->rider_id }}</small></td><td><span class="dashboard-status-pill {{ $transaction->amount_centavos >= 0 ? 'is-success' : 'is-danger' }}">{{ Str::headline($transaction->type) }}</span></td><td>{{ $transaction->description }}</td><td><strong class="wallet-change {{ $transaction->amount_centavos >= 0 ? 'is-credit' : 'is-debit' }}">{{ $transaction->amount_centavos >= 0 ? '+' : '−' }}₱{{ number_format(abs($transaction->amount_centavos) / 100, 2) }}</strong></td><td><strong class="admin-money">₱{{ number_format($transaction->balance_after_centavos / 100, 2) }}</strong></td></tr>
                    @endforeach
                </tbody></table></div>
                <div class="admin-pagination">{{ $transactions->links('pagination::bootstrap-4') }}</div>
            @endif
        </div>
    </div></section>
</div>

@foreach($riders as $rider)
<div class="modal fade" id="creditModal{{ $rider->id }}" tabindex="-1" role="dialog" aria-labelledby="creditModalTitle{{ $rider->id }}" aria-hidden="true"><div class="modal-dialog modal-dialog-centered" role="document"><div class="modal-content admin-modal">
    <div class="modal-header"><div><span class="admin-eyebrow">Wallet adjustment</span><h2 id="creditModalTitle{{ $rider->id }}">{{ $rider->name ?: 'Rider #'.$rider->id }}</h2></div><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
    <form method="POST" action="{{ route('dashboard.riders.credits', $rider) }}">@csrf<input type="hidden" name="rider_id" value="{{ $rider->id }}"><div class="modal-body">
        <div class="admin-form-note"><i class="fas fa-history"></i><span>Current balance: <strong>₱{{ number_format((float) ($rider->wallet?->credit_amount ?? 0), 2) }}</strong>. This change will be permanently recorded in the wallet audit trail.</span></div>
        <div class="form-group"><label for="creditAction{{ $rider->id }}">Adjustment</label><select class="form-control" id="creditAction{{ $rider->id }}" name="action" required><option value="add" @selected(old('rider_id') == $rider->id && old('action') === 'add')>Add credits</option><option value="deduct" @selected(old('rider_id') == $rider->id && old('action') === 'deduct')>Deduct credits</option></select></div>
        <div class="form-group"><label for="creditAmount{{ $rider->id }}">Amount</label><div class="input-group"><div class="input-group-prepend"><span class="input-group-text">₱</span></div><input class="form-control" id="creditAmount{{ $rider->id }}" name="amount" type="number" min="0.01" max="1000000" step="0.01" value="{{ old('rider_id') == $rider->id ? old('amount') : '' }}" required></div></div>
        <div class="form-group mb-0"><label for="creditReason{{ $rider->id }}">Audit reason</label><textarea class="form-control" id="creditReason{{ $rider->id }}" name="reason" rows="3" maxlength="500" placeholder="Why is this adjustment being made?" required>{{ old('rider_id') == $rider->id ? old('reason') : '' }}</textarea></div>
    </div><div class="modal-footer"><button type="button" class="btn admin-btn-secondary" data-dismiss="modal">Cancel</button><button type="submit" class="btn admin-btn-primary"><i class="fas fa-save mr-2"></i>Save adjustment</button></div></form>
</div></div></div>
@endforeach

@if($errors->any() && old('rider_id'))<script>document.addEventListener('DOMContentLoaded', function () { $('#creditModal{{ (int) old('rider_id') }}').modal('show'); });</script>@endif
@endsection
