@extends('dashboard.template.main2')

@section('content')
<div class="content-wrapper admin-content-wrapper">
    <section class="content-header admin-page-header">
        <div class="container-fluid">
            <div class="admin-page-heading">
                <div>
                    <span class="admin-eyebrow">Rider management</span>
                    <h1>Riders</h1>
                    <p>Review applications, approve access, and manage rider account details.</p>
                </div>
                <div class="admin-dashboard-actions"><a class="btn admin-btn-secondary" href="{{ route('dashboard.rider-wallets') }}"><i class="fas fa-wallet mr-2"></i>Wallets</a><a class="btn admin-btn-primary" href="{{ route('dashboard.riders.available') }}"><i class="fas fa-broadcast-tower mr-2"></i>Available riders</a></div>
            </div>
        </div>
    </section>

    <section class="content">
        <div class="container-fluid">
            @if (session('success'))
                <div class="alert admin-alert-success"><i class="fas fa-check-circle mr-2"></i>{{ session('success') }}</div>
            @endif
            @if ($errors->any())
                <div class="alert admin-alert-error"><i class="fas fa-exclamation-circle mr-2"></i>{{ $errors->first() }}</div>
            @endif

            <div class="admin-stat-grid">
                <article class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-motorcycle"></i></span><div><small>Total riders</small><strong>{{ number_format($metrics['total']) }}</strong></div></article>
                <article class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-user-check"></i></span><div><small>Approved riders</small><strong>{{ number_format($metrics['approved']) }}</strong></div></article>
                <article class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-user-clock"></i></span><div><small>Awaiting approval</small><strong>{{ number_format($metrics['pending']) }}</strong></div></article>
                <article class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-check-circle"></i></span><div><small>Completed deliveries</small><strong>{{ number_format($metrics['completed_deliveries']) }}</strong></div></article>
                <article class="admin-stat-card admin-stat-card-red"><span class="admin-stat-icon"><i class="fas fa-wallet"></i></span><div><small>Total rider credits</small><strong>₱{{ number_format($metrics['credits'], 2) }}</strong></div></article>
            </div>

            <div class="card admin-card mb-4">
                <div class="admin-card-header">
                    <div><h2>Applications awaiting approval</h2><p>Review submitted rider details and documents before approving access.</p></div>
                    <span class="admin-number-pill">{{ number_format($applications->total()) }}</span>
                </div>
                @if ($applications->isEmpty())
                    <div class="admin-empty-state"><span><i class="fas fa-user-clock"></i></span><h3>No applications awaiting review</h3><p>Submitted rider applications will appear here.</p></div>
                @else
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead><tr><th>Applicant</th><th>Vehicle</th><th>Submitted</th><th>Documents</th><th>Action</th></tr></thead>
                            <tbody>
                            @foreach ($applications as $application)
                                <tr>
                                    <td><strong>{{ $application->full_name }}</strong><small>{{ $application->email }} · {{ $application->mobile }}</small><small>{{ $application->home_address }}</small></td>
                                    <td><strong>{{ $application->vehicle_type }} · {{ $application->vehicle_make_model }}</strong><small>{{ $application->vehicle_plate_number }} · {{ $application->vehicle_color }}</small></td>
                                    <td>{{ $application->submitted_at?->format('M d, Y · g:i A') ?? '—' }}</td>
                                    <td>
                                        @foreach ($application->documents as $document)
                                            <a class="dashboard-inline-link d-block" href="{{ route('dashboard.rider-applications.documents.show', [$application, $document]) }}" target="_blank" rel="noopener">{{ Str::headline($document->type) }}</a>
                                        @endforeach
                                        @if ($application->documents->isEmpty())<small>No documents uploaded</small>@endif
                                    </td>
                                    <td>
                                        <form method="POST" action="{{ route('dashboard.rider-applications.approve', $application) }}">
                                            @csrf
                                            <button class="btn admin-btn-primary btn-sm" type="submit"><i class="fas fa-check mr-1"></i>Approve application</button>
                                        </form>
                                        <form method="POST" action="{{ route('dashboard.rider-applications.decline', $application) }}" class="mt-2">
                                            @csrf
                                            <label class="sr-only" for="declineReason{{ $application->id }}">Reason for declining {{ $application->full_name }}</label>
                                            <textarea class="form-control form-control-sm mb-2" id="declineReason{{ $application->id }}" name="reason" rows="2" maxlength="2000" placeholder="Reason for declining" required></textarea>
                                            <button class="btn admin-btn-secondary btn-sm" type="submit" onclick="return confirm('Decline this rider application?')"><i class="fas fa-times mr-1"></i>Decline application</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="admin-pagination">{{ $applications->links('pagination::bootstrap-4') }}</div>
                @endif
            </div>

            <div class="card admin-card">
                <div class="admin-card-header">
                    <div><h2>{{ $view === 'archived' ? 'Archived riders' : 'Rider list' }}</h2><p>{{ number_format($riders->total()) }} {{ $view === 'archived' ? 'archived' : 'available' }} rider {{ Str::plural('account', $riders->total()) }}</p>
                        <a class="dashboard-inline-link mr-3" href="{{ route('dashboard.rider', ['view' => 'active']) }}">Active riders</a>
                        <a class="dashboard-inline-link" href="{{ route('dashboard.rider', ['view' => 'archived']) }}">Archived riders ({{ number_format($metrics['archived']) }})</a>
                    </div>
                    <form class="admin-search" method="GET" action="{{ route('dashboard.rider') }}">
                        <input type="hidden" name="view" value="{{ $view }}">
                        <i class="fas fa-search"></i>
                        <input name="search" value="{{ $search }}" placeholder="Search name or mobile" aria-label="Search riders">
                        @if ($search !== '')<a href="{{ route('dashboard.rider', ['view' => $view]) }}" aria-label="Clear search">&times;</a>@endif
                    </form>
                </div>

                @if ($riders->isEmpty())
                    <div class="admin-empty-state"><span><i class="fas fa-motorcycle"></i></span><h3>No riders found</h3><p>{{ $search !== '' ? 'Try another search term.' : ($view === 'archived' ? 'Archived riders will appear here.' : 'Registered riders will appear here.') }}</p></div>
                @else
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead><tr><th>Rider</th><th>Contact</th><th>City</th><th>Joined</th><th>Approval</th><th>Completed deliveries</th><th>Credits</th>@if (auth()->user()->hasAnyRole(['admin', 'super']))<th>Taxi pilot</th>@endif<th>Actions</th></tr></thead>
                            <tbody>
                            @foreach ($riders as $rider)
                                <tr>
                                    <td><div class="admin-agent-cell"><span>{{ mb_strtoupper(mb_substr($rider->name ?: 'R', 0, 1)) }}</span><div><strong>{{ $rider->name ?: 'Unnamed rider' }}</strong><small>Rider #{{ $rider->id }}</small></div></div></td>
                                    <td><strong>{{ $rider->mobile ?: 'No mobile number' }}</strong></td>
                                    <td><strong>{{ $rider->city ?: 'Not assigned' }}</strong></td>
                                    <td>{{ $rider->date_join?->format('M d, Y') ?? $rider->created_at?->format('M d, Y') ?? '—' }}</td>
                                    <td>
                                        @if ($rider->archived_at)
                                            <span class="admin-status admin-status-inactive">Archived</span>
                                            <small>{{ $rider->archived_at->format('M d, Y · g:i A') }}</small>
                                        @elseif ($rider->active)
                                            <span class="admin-status admin-status-active">Approved</span>
                                            <small>{{ $rider->approved_at?->format('M d, Y · g:i A') ?? 'Approval date unavailable' }}</small>
                                        @else
                                            <span class="admin-status admin-status-pending">Pending</span>
                                            <small>Awaiting admin approval</small>
                                        @endif
                                    </td>
                                    <td><strong>{{ number_format($rider->completed_deliveries_count) }}</strong><small>Delivered successfully</small></td>
                                    <td><strong class="admin-money">₱{{ number_format((float) ($rider->wallet?->credit_amount ?? 0), 2) }}</strong></td>
                                    @if (auth()->user()->hasAnyRole(['admin', 'super']))
                                        <td>
                                            @if ($rider->active && ! $rider->archived_at)
                                                @php($enrolledAreas = $rider->taxiServiceAreas())
                                                <form method="POST" action="{{ route('dashboard.riders.taxi-enrollment', $rider) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    @foreach ($taxiEnrollmentOptions as $area => $label)
                                                        <label class="d-block mb-1">
                                                            <input type="checkbox" name="taxi_service_areas[]" value="{{ $area }}" @checked(in_array($area, $enrolledAreas, true))>
                                                            {{ $label }}
                                                        </label>
                                                    @endforeach
                                                    <button class="btn admin-btn-secondary btn-sm" type="submit" aria-label="Save taxi access for {{ $rider->name }}">Save taxi access</button>
                                                </form>
                                            @else
                                                <small>Approval required</small>
                                            @endif
                                        </td>
                                    @endif
                                    <td>
                                        <div class="d-flex flex-wrap" style="gap: 7px">
                                            <a class="btn admin-btn-secondary btn-sm" href="{{ route('dashboard.riders.show', $rider) }}"><i class="fas fa-eye mr-1"></i>View information</a>
                                            @if (! $rider->archived_at && (! $rider->active || ! $rider->approved_at))
                                                <form method="POST" action="{{ route('dashboard.riders.approve', $rider) }}">
                                                    @csrf
                                                    <button class="btn admin-btn-primary btn-sm" type="submit"><i class="fas fa-check mr-1"></i>Approve</button>
                                                </form>
                                            @endif
                                            <a class="btn admin-btn-secondary btn-sm" href="{{ route('dashboard.rider-wallets', ['rider' => $rider->id]) }}"><i class="fas fa-wallet mr-1"></i>Open wallet</a>
                                            @if ($rider->archived_at)
                                                <form method="POST" action="{{ route('dashboard.riders.restore', $rider) }}">
                                                    @csrf
                                                    <button class="btn admin-btn-secondary btn-sm" type="submit"><i class="fas fa-undo mr-1"></i>Restore</button>
                                                </form>
                                            @else
                                                <form method="POST" action="{{ route('dashboard.riders.archive', $rider) }}">
                                                    @csrf
                                                    <button class="btn admin-btn-secondary btn-sm" type="submit" onclick="return confirm('Archive this rider?')"><i class="fas fa-archive mr-1"></i>Archive</button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="admin-pagination">{{ $riders->links('pagination::bootstrap-4') }}</div>
                @endif
            </div>

        </div>
    </section>
</div>
@endsection
