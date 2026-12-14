@extends('dashboard.template.main2')

@section('content')
<div class="content-wrapper admin-content-wrapper">
    <section class="content-header"><div class="container-fluid">
        <div class="admin-page-heading dashboard-operations-heading">
            <div><span class="admin-eyebrow">Delivery operations</span><h1>Deliveries</h1><p>Monitor delivery requests, rider assignments, progress, and completed drop-offs.</p></div>
            <div class="admin-dashboard-actions"><a href="{{ route('dashboard.riders.available') }}" class="btn admin-btn-secondary"><i class="fas fa-broadcast-tower mr-2"></i>Available riders</a><a href="{{ route('dashboard.booking.add') }}" class="btn admin-btn-primary"><i class="fas fa-plus mr-2"></i>New delivery</a></div>
        </div>
    </div></section>
    <section class="content"><div class="container-fluid">
        <div class="dashboard-page-note"><span><i class="fas fa-motorcycle"></i></span><div><strong>Live delivery queue</strong><p>Assign riders and keep every request moving from pickup through completion. The queue refreshes automatically.</p></div></div>
        <booking-listing-view></booking-listing-view>
    </div></section>
</div>
@endsection
