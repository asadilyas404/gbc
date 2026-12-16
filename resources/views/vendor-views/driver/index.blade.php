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
                        <span id="driver-duty-badge" class="badge badge-soft-warning mr-2">Busy</span>
                    @elseif ($available)
                        <span id="driver-duty-badge" class="badge badge-soft-success mr-2">Available</span>
                    @else
                        <span id="driver-duty-badge" class="badge badge-soft-secondary mr-2">Off duty</span>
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

        @if ($canAct)
            <div id="driver-return" class="{{ $canReturn ? '' : 'd-none' }}">
                <form id="driver-back" method="post" action="{{ route('vendor.driver.back') }}" class="mb-3">
                    @csrf
                    <button type="button" class="btn btn-outline-primary form-alert" data-id="driver-back" data-message="Mark yourself back at the branch?">Back at branch</button>
                </form>
            </div>
        @endif

        <div class="card">
            <div class="card-body" id="driver-orders" data-stamp="{{ $stamp }}" data-ids="{{ $orders->pluck('id')->implode(',') }}">
                @include('vendor-views.driver._orders')
            </div>
        </div>
    </div>
    <style>
        .driver-order-new { background: #fff7ed; border-radius: 0.5rem; }
    </style>
@endsection

@push('script_2')
<script>
    (function () {
        const feedUrl = @json(route('vendor.driver.feed'));
        const soundUrl = @json(asset('sounds/notification.wav'));
        const canAct = @json($canAct);
        const box = document.getElementById('driver-orders');
        const sound = new Audio(soundUrl);
        let stamp = box.getAttribute('data-stamp') || '';
        let ids = (box.getAttribute('data-ids') || '').split(',').filter(Boolean);
        let loading = false;

        document.addEventListener('click', function unlock() {
            sound.play().then(function () {
                sound.pause();
                sound.currentTime = 0;
            }).catch(function () {});
            document.removeEventListener('click', unlock);
        }, { once: true });

        function ring() {
            sound.currentTime = 0;
            const played = sound.play();
            if (played && typeof played.catch === 'function') {
                played.catch(function () {});
            }
        }

        function applyDuty(data) {
            const badge = document.getElementById('driver-duty-badge');
            if (badge) {
                badge.className = 'badge mr-2 ' + (data.busy ? 'badge-soft-warning' : (data.available ? 'badge-soft-success' : 'badge-soft-secondary'));
                badge.textContent = data.busy ? 'Busy' : (data.available ? 'Available' : 'Off duty');
            }
            const back = document.getElementById('driver-return');
            if (back && canAct) {
                back.classList.toggle('d-none', !data.can_return);
            }
            const count = document.getElementById('driver-delivery-count');
            if (count) {
                count.textContent = String(data.count || 0);
            }
        }

        function refreshDeliveries() {
            if (loading) return;
            loading = true;
            $.get(feedUrl).done(function (data) {
                const nextIds = (data.ids || []).map(String);
                if ((data.stamp || '') === stamp) {
                    applyDuty(data);
                    return;
                }
                const known = {};
                ids.forEach(function (id) { known[id] = true; });
                const arrived = nextIds.filter(function (id) { return !known[id]; });
                box.innerHTML = data.html || '';
                arrived.forEach(function (id) {
                    const row = box.querySelector('[data-order-id="' + id + '"]');
                    if (row) row.classList.add('driver-order-new');
                });
                if (arrived.length) ring();
                stamp = data.stamp || '';
                ids = nextIds;
                box.setAttribute('data-stamp', stamp);
                box.setAttribute('data-ids', ids.join(','));
                applyDuty(data);
            }).always(function () {
                loading = false;
            });
        }

        setInterval(refreshDeliveries, 15000);

        if (typeof Pusher !== 'undefined') {
            try {
                const socket = new Pusher(@json(env('PUSHER_APP_KEY', 'app-key')), {
                    cluster: 'mt1',
                    wsHost: window.location.hostname,
                    wsPort: parseInt(@json(env('PUSHER_PORT', 6001)), 10) || 6001,
                    forceTLS: false,
                    disableStats: true,
                    enabledTransports: ['ws']
                });
                socket.subscribe('my-channel').bind('my-event', function (data) {
                    if (data && data.event_type === 'driver_delivery') {
                        refreshDeliveries();
                    }
                });
            } catch (error) {}
        }
    })();
</script>
@endpush
