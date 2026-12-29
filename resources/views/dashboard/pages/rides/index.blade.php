@extends('dashboard.template.main2')

@section('content')
<div class="content-wrapper admin-content-wrapper">
    <section class="content-header admin-page-header">
        <div class="container-fluid admin-page-heading">
            <div>
                <h1>Ride requests</h1>
                <p>Track customer bookings and the offers sent to riders.</p>
            </div>
            <a class="btn admin-btn-secondary" href="{{ route('dashboard.taxi-rides', ['status' => $filter]) }}">Refresh</a>
        </div>
    </section>

    <section class="content">
        <div class="container-fluid">
            <div class="card admin-card">
                <div class="admin-card-header">
                    <div><h2>Available ride drivers</h2><p>{{ $riders->count() }} online and ready for ride offers</p></div>
                </div>
                @if ($riders->isEmpty())
                    <div class="admin-empty-state"><p>No ride drivers are available right now.</p></div>
                @else
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead><tr><th scope="col">Rider</th><th scope="col">Vehicle</th><th scope="col">Service area</th></tr></thead>
                            <tbody>
                                @foreach ($riders as $rider)
                                    <tr><td>{{ $rider->name ?: 'Rider #'.$rider->id }}</td><td>{{ $rider->vehicle }}</td><td>{{ implode(', ', $rider->areas) ?: 'Default service area' }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div class="card admin-card">
                <div class="admin-card-header">
                    <h2>{{ $filters[$filter] }}</h2>
                    <nav class="d-flex flex-wrap" aria-label="Filter ride requests">
                        @foreach ($filters as $key => $label)
                            <a class="btn btn-sm {{ $filter === $key ? 'admin-btn-primary' : 'admin-btn-secondary' }} mr-2 mb-1"
                               href="{{ route('dashboard.taxi-rides', ['status' => $key]) }}"
                               @if ($filter === $key) aria-current="page" @endif>{{ $label }}</a>
                        @endforeach
                    </nav>
                </div>
                @if ($rides->isEmpty())
                    <div class="admin-empty-state"><p>No ride requests in this view.</p></div>
                @else
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead><tr><th scope="col">Request</th><th scope="col">Route</th><th scope="col">Fare</th><th scope="col">Status</th><th scope="col">Rider offers</th></tr></thead>
                            <tbody>
                                @foreach ($rides as $ride)
                                    @php
                                        $route = json_decode($ride->route, true) ?? [];
                                        $deadline = \Illuminate\Support\Carbon::parse($ride->search_deadline);
                                        $expired = $ride->status === 'searching' && $deadline->lte($now);
                                        $status = $expired ? 'Expired' : match ($ride->status) {
                                            'searching' => 'Waiting for a rider',
                                            'assigned' => 'Rider assigned',
                                            'arrived' => 'Rider arrived',
                                            'in_progress' => 'In progress',
                                            'no_driver' => 'No rider found',
                                            default => ucfirst($ride->status),
                                        };
                                    @endphp
                                    <tr>
                                        <td><strong>{{ ($route['vehicle_type'] ?? 'motorcycle') === 'car' ? 'Car' : 'Motorcycle' }}</strong><br><small>{{ \Illuminate\Support\Carbon::parse($ride->created_at)->format('M j, Y · g:i A') }}</small><br><small class="text-break">{{ $ride->id }}</small></td>
                                        <td><strong>Pickup</strong> {{ $route['pickup']['label'] ?? 'Unavailable' }}<br><strong>Destination</strong> {{ $route['destination']['label'] ?? 'Unavailable' }}<br><small>{{ $areas[$route['service_area'] ?? '']['name'] ?? 'Default service area' }}</small></td>
                                        <td>₱{{ number_format($ride->fare_centavos / 100, 2) }}</td>
                                        <td>{{ $status }}
                                            @if ($filter === 'waiting')<br><small>Open until {{ $deadline->format('g:i:s A') }}</small>@endif
                                            @if ($ride->rider_name)<br><small>{{ $ride->rider_name }}</small>@endif
                                        </td>
                                        <td>
                                            @forelse ($offers->get($ride->id, []) as $offer)
                                                <div>{{ $offer->name ?: 'Rider #'.$offer->rider_id }} <small>· {{ ucfirst($expired && $offer->status === 'pending' ? 'expired' : $offer->status) }}</small></div>
                                            @empty
                                                No offers yet
                                            @endforelse
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="px-3">{{ $rides->links() }}</div>
                @endif
            </div>
        </div>
    </section>
</div>
@endsection
