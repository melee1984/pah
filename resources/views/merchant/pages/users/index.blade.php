@extends('merchant.template.main')

@section('content')
<div class="content-wrapper admin-content-wrapper">
  <section class="content-header"><div class="container-fluid">
    <div class="admin-page-heading">
      <div><span class="admin-eyebrow">Access management</span><h1>Merchant users</h1><p>Manage staff access across all {{ number_format($branches->count()) }} branches from one directory.</p></div>
      <ol class="breadcrumb"><li class="breadcrumb-item"><a href="{{ route('merchant.dashboard.index') }}">Dashboard</a></li><li class="breadcrumb-item active">Branch users</li></ol>
    </div>
  </div></section>

  <section class="content"><div class="container-fluid">
    @if (session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @include('includes.error')

    <div class="admin-stat-grid merchant-user-stats">
      <div class="admin-stat-card admin-stat-card-red"><span class="admin-stat-icon"><i class="fas fa-users"></i></span><div><small>Total users</small><strong>{{ number_format($userStats['total']) }}</strong></div></div>
      <div class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-user-check"></i></span><div><small>Active access</small><strong>{{ number_format($userStats['active']) }}</strong></div></div>
      <div class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-user-slash"></i></span><div><small>Disabled</small><strong>{{ number_format($userStats['disabled']) }}</strong></div></div>
      <div class="admin-stat-card"><span class="admin-stat-icon"><i class="fas fa-store"></i></span><div><small>Branches staffed</small><strong>{{ number_format($userStats['branches']) }} / {{ number_format($branches->count()) }}</strong></div></div>
    </div>

    <div class="merchant-user-layout align-items-start">
      <div class="card admin-card">
        <div class="admin-card-header"><div><span class="admin-eyebrow">New login</span><h2>Add branch user</h2></div></div>
        <div class="card-body">
          @if ($branches->isEmpty())
            <div class="admin-empty-state"><span><i class="fas fa-map-marker-alt"></i></span><h3>Add a branch first</h3><p>A user cannot be created without a designated branch.</p><a class="btn admin-btn-primary mt-3" href="{{ route('merchant.dashboard.location') }}">Manage branches</a></div>
          @else
            <form class="merchant-settings-form" method="POST" action="{{ route('merchant.dashboard.users.store') }}">
              @csrf
              <div class="merchant-form-grid">
                <div class="form-group"><label for="branch-user-firstname">First name</label><input id="branch-user-firstname" class="form-control" name="firstname" value="{{ old('firstname') }}" required></div>
                <div class="form-group"><label for="branch-user-lastname">Last name</label><input id="branch-user-lastname" class="form-control" name="lastname" value="{{ old('lastname') }}" required></div>
                <div class="form-group merchant-form-span"><label for="branch-user-email">Email address</label><input id="branch-user-email" class="form-control" type="email" name="email" value="{{ old('email') }}" required></div>
                <div class="form-group merchant-form-span"><label for="branch-user-mobile">Mobile number</label><input id="branch-user-mobile" class="form-control" name="mobile" value="{{ old('mobile') }}" required></div>
                <div class="form-group merchant-form-span"><label for="branch-user-location">Designated branch</label><select id="branch-user-location" class="form-control" name="partner_location_id" required><option value="">Select a branch</option>@foreach ($branches as $branch)<option value="{{ $branch->id }}" @selected((int) old('partner_location_id') === (int) $branch->id)>{{ $branch->address_1 }}{{ $branch->city ? ', '.$branch->city : '' }}</option>@endforeach</select><small class="form-text text-muted">This login is restricted to its designated branch and role.</small></div>
                <div class="form-group merchant-form-span"><label for="branch-user-role">Role</label><select id="branch-user-role" class="form-control" name="role" required><option value="">Select a role</option>@foreach (\App\Support\MerchantStaffRoles::LABELS as $value => $label)<option value="{{ $value }}" @selected(old('role') === $value)>{{ $label }}</option>@endforeach</select><small class="form-text text-muted">Kitchen: incoming branch orders and preparation. Cashier: branch tables, open bills, and payment recording.</small></div>
                <div class="form-group"><label for="branch-user-password">Temporary password</label><input id="branch-user-password" class="form-control" type="password" name="password" minlength="8" required><small class="form-text text-muted">The user will be asked to replace this after signing in.</small></div>
                <div class="form-group"><label for="branch-user-password-confirmation">Confirm password</label><input id="branch-user-password-confirmation" class="form-control" type="password" name="password_confirmation" minlength="8" required></div>
              </div>
              <div class="merchant-form-actions"><button class="btn admin-btn-primary" type="submit"><i class="fas fa-user-plus mr-2"></i>Create branch user</button></div>
            </form>
          @endif
        </div>
      </div>

      <div class="card admin-card merchant-user-directory">
        <div class="admin-card-header"><div><span class="admin-eyebrow">Existing access</span><h2>Assigned users</h2></div><span class="dashboard-soft-badge">{{ number_format($merchantUsers->total()) }} found</span></div>
        <form class="merchant-user-filters" method="GET" action="{{ route('merchant.dashboard.users.index') }}">
          <div class="form-group"><label for="merchant-user-search">Search</label><input id="merchant-user-search" class="form-control" type="search" name="search" value="{{ request('search') }}" placeholder="Name, email, or mobile"></div>
          <div class="form-group"><label for="merchant-user-branch">Branch</label><select id="merchant-user-branch" class="form-control" name="branch_id"><option value="">All branches</option>@foreach ($branches as $branch)<option value="{{ $branch->id }}" @selected((int) request('branch_id') === (int) $branch->id)>{{ $branch->address_1 }}{{ $branch->city ? ', '.$branch->city : '' }}</option>@endforeach</select></div>
          <div class="form-group"><label for="merchant-user-role-filter">Role</label><select id="merchant-user-role-filter" class="form-control" name="role"><option value="">All roles</option>@foreach (\App\Support\MerchantStaffRoles::LABELS as $value => $label)<option value="{{ $value }}" @selected(request('role') === $value)>{{ $label }}</option>@endforeach</select></div>
          <div class="form-group"><label for="merchant-user-status">Status</label><select id="merchant-user-status" class="form-control" name="status"><option value="">All statuses</option><option value="active" @selected(request('status') === 'active')>Active</option><option value="disabled" @selected(request('status') === 'disabled')>Disabled</option></select></div>
          <div class="merchant-user-filter-actions"><button class="btn admin-btn-primary" type="submit"><i class="fas fa-filter mr-1"></i>Filter</button>@if(request()->hasAny(['search', 'branch_id', 'role', 'status']))<a class="btn admin-btn-secondary" href="{{ route('merchant.dashboard.users.index') }}">Clear</a>@endif</div>
        </form>
        <div class="card-body p-0"><div class="table-responsive">
          <table class="table dashboard-data-table merchant-user-table mb-0">
            <thead><tr><th>User</th><th>Mobile</th><th>Branch</th><th>Role</th><th>Status</th><th class="text-right">Action</th></tr></thead>
            <tbody>
              @forelse ($merchantUsers as $assignment)
                <tr>
                  <td><strong>{{ trim($assignment->user->firstname.' '.$assignment->user->lastname) }}</strong><small class="d-block text-muted">{{ $assignment->user->email }}</small></td>
                  <td>{{ $assignment->user->mobile ?: '—' }}</td>
                  <td>{{ $assignment->branch?->address_1 ?: 'Unassigned' }}<small class="d-block text-muted">{{ $assignment->branch?->city }}</small></td>
                  <td>@php($staffRole = collect(\App\Support\MerchantStaffRoles::LABELS)->keys()->first(fn ($role) => $assignment->user->hasRole($role)))<span class="dashboard-soft-badge">{{ $staffRole ? \App\Support\MerchantStaffRoles::LABELS[$staffRole] : 'Branch operator' }}</span></td>
                  <td><span class="admin-status {{ $assignment->active ? 'admin-status-active' : 'admin-status-inactive' }}">{{ $assignment->active ? 'Active' : 'Disabled' }}</span></td>
                  <td class="text-right">
                    <button class="btn admin-btn-secondary btn-sm" type="button" data-toggle="collapse" data-target="#merchant-user-edit-{{ $assignment->id }}" aria-expanded="false" aria-controls="merchant-user-edit-{{ $assignment->id }}">Manage</button>
                  </td>
                </tr>
                <tr class="collapse merchant-user-edit-row" id="merchant-user-edit-{{ $assignment->id }}">
                  <td colspan="6">
                    <form class="merchant-user-edit-form" method="POST" action="{{ route('merchant.dashboard.users.update', $assignment) }}">
                      @csrf @method('PATCH')
                      <div class="form-group"><label>Designated branch</label><select class="form-control" name="partner_location_id" required>@foreach ($branches as $branch)<option value="{{ $branch->id }}" @selected((int) $assignment->partner_location_id === (int) $branch->id)>{{ $branch->address_1 }}{{ $branch->city ? ', '.$branch->city : '' }}</option>@endforeach</select></div>
                      <div class="form-group"><label>Role</label><select class="form-control" name="role" aria-label="Role for {{ $assignment->user->fullname }}">@if (! $assignment->user->isMerchantStaff())<option value="" selected>Existing branch operator (unchanged)</option>@endif @foreach (\App\Support\MerchantStaffRoles::LABELS as $value => $label)<option value="{{ $value }}" @selected($assignment->user->hasRole($value))>{{ $label }}</option>@endforeach</select></div>
                      <div class="form-group"><label>Status</label><select class="form-control" name="active" required><option value="1" @selected($assignment->active)>Active</option><option value="0" @selected(! $assignment->active)>Disabled</option></select></div>
                      <button class="btn admin-btn-primary" type="submit">Save changes</button>
                    </form>
                  </td>
                </tr>
              @empty
                <tr><td colspan="6" class="dashboard-table-empty">{{ request()->hasAny(['search', 'branch_id', 'role', 'status']) ? 'No users match these filters.' : 'No branch users have been created.' }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div></div>
        @if ($merchantUsers->hasPages())<div class="merchant-settings-pagination">{{ $merchantUsers->links() }}</div>@endif
      </div>
    </div>
  </div></section>
</div>
@endsection
