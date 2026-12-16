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
    <audio id="driver-delivery-sound" preload="auto">
        <source src="{{ asset('sounds/notification.wav') }}" type="audio/wav">
    </audio>
    <div id="driver-sound-bar" style="display:none;position:fixed;top:0;left:0;right:0;z-index:9999;background:#f57c00;color:#fff;text-align:center;padding:12px 20px;font-weight:600;cursor:pointer;">
        Click here to enable delivery sounds
    </div>
    <style>
        .driver-order-new { background: #fff7ed; border-radius: 0.5rem; }
    </style>
@endsection

@push('script_2')
<script>
    (function () {
        const feedUrl = @json(route('vendor.driver.feed'));
        const canAct = @json($canAct);
        const box = document.getElementById('driver-orders');
        const sound = document.getElementById('driver-delivery-sound');
        const soundBar = document.getElementById('driver-sound-bar');
        let stamp = box.getAttribute('data-stamp') || '';
        let loading = false;
        let audioUnlocked = false;
        let pendingRing = false;

        function soundSaved() {
            try {
                const pref = JSON.parse(localStorage.getItem('restaurantOrderSoundPermission') || 'null');
                return !!(pref && pref.enabled === true && pref.expiresAt > Date.now());
            } catch (error) {
                return false;
            }
        }

        function saveSound() {
            try {
                localStorage.setItem('restaurantOrderSoundPermission', JSON.stringify({
                    enabled: true,
                    expiresAt: Date.now() + (30 * 24 * 60 * 60 * 1000)
                }));
            } catch (error) {}
        }

        function showSoundBar() {
            if (soundBar) soundBar.style.display = 'block';
        }

        function hideSoundBar() {
            if (soundBar) soundBar.style.display = 'none';
        }

        function ring() {
            if (!sound) return;
            if (!audioUnlocked && !soundSaved()) {
                pendingRing = true;
                showSoundBar();
                return;
            }
            sound.muted = false;
            sound.volume = 1;
            try { sound.currentTime = 0; } catch (error) {}
            const played = sound.play();
            if (played && typeof played.then === 'function') {
                played.then(function () {
                    audioUnlocked = true;
                    pendingRing = false;
                    hideSoundBar();
                }).catch(function () {
                    pendingRing = true;
                    showSoundBar();
                });
            }
        }

        function unlockSound() {
            if (audioUnlocked) return;
            audioUnlocked = true;
            saveSound();
            hideSoundBar();
            ring();
        }

        if (soundBar) soundBar.addEventListener('click', unlockSound);
        document.addEventListener('pointerdown', function () {
            if (pendingRing) unlockSound();
        }, true);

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
                const nextStamp = data.stamp || '';
                if (nextStamp === stamp) {
                    applyDuty(data);
                    return;
                }
                const previous = {};
                const next = {};
                stamp.split(',').filter(Boolean).forEach(function (part) {
                    previous[part.split('|')[0]] = part;
                });
                nextStamp.split(',').filter(Boolean).forEach(function (part) {
                    next[part.split('|')[0]] = part;
                });
                box.innerHTML = data.html || '';
                let shouldRing = false;
                Object.keys(next).forEach(function (id) {
                    if (previous[id] !== next[id]) {
                        shouldRing = true;
                        const row = box.querySelector('[data-order-id="' + id + '"]');
                        if (row) row.classList.add('driver-order-new');
                    }
                });
                Object.keys(previous).forEach(function (id) {
                    if (!next[id]) shouldRing = true;
                });
                if (shouldRing) ring();
                stamp = nextStamp;
                box.setAttribute('data-stamp', stamp);
                box.setAttribute('data-ids', (data.ids || []).join(','));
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
