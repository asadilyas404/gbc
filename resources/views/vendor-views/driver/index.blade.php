@extends('layouts.vendor.app')

@section('title', 'My deliveries')

@section('content')
    <div class="content container-fluid">
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-sm mb-2 mb-sm-0">
                    <h1 class="page-header-title">My deliveries</h1>
                </div>
                <div class="col-sm-auto d-flex align-items-center">
                    @if ($busy)
                        <span class="badge badge-soft-warning mr-2">Busy</span>
                    @elseif ($available)
                        <span class="badge badge-soft-success mr-2">Available</span>
                    @else
                        <span class="badge badge-soft-secondary mr-2">Off duty</span>
                    @endif
                    @if ($canAct)
                        <form method="post" action="{{ route('vendor.driver.availability') }}">
                            @csrf
                            <input type="hidden" name="available" value="{{ $available ? 0 : 1 }}">
                            <button type="submit" class="btn {{ $available ? 'btn-outline-secondary' : 'btn--primary' }}">
                                {{ $available ? 'Go off duty' : 'I am available' }}
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </div>

        @if (!$canAct)
            <p class="text-muted">Driver updates are made on the live site. This branch shows the synced status.</p>
        @endif

        @if ($canAct && $canReturn)
            <form method="post" action="{{ route('vendor.driver.back') }}" class="mb-3" onsubmit="return confirm('Mark yourself back at the branch?')">
                @csrf
                <button type="submit" class="btn btn-outline-primary">Back at branch</button>
            </form>
        @endif

        <div class="card">
            <div class="card-body">
                @forelse ($orders as $order)
                    @include('vendor-views.driver._order', ['order' => $order])
                @empty
                    <p class="mb-0 text-muted">No delivery is assigned to you.</p>
                @endforelse
            </div>
        </div>
    </div>
@endsection
