@extends('layouts.vendor.app')

@section('title', translate('My deliveries'))

@section('content')
    <div class="content container-fluid">
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-sm mb-2 mb-sm-0">
                    <h1 class="page-header-title">{{ translate('My deliveries') }}</h1>
                </div>
                <div class="col-sm-auto d-flex align-items-center flex-wrap">
                    <button type="button" class="btn call-request-alert-btn mr-2 mb-2" id="open-driver-delivered">
                        <span>{{ translate('Delivered orders') }}</span>
                        <span class="call-request-count" id="driver-delivered-count">{{ $delivered->count() }}</span>
                    </button>
                    @if ($busy)
                        <span id="driver-duty-badge" class="badge badge-soft-warning mr-2 mb-2">{{ translate('Busy') }}</span>
                    @elseif ($available)
                        <span id="driver-duty-badge" class="badge badge-soft-success mr-2 mb-2">{{ translate('Available') }}</span>
                    @else
                        <span id="driver-duty-badge" class="badge badge-soft-secondary mr-2 mb-2">{{ translate('Off duty') }}</span>
                    @endif
                    @if ($canAct)
                        <form method="post" action="{{ route('vendor.driver.availability') }}" class="mb-2">
                            @csrf
                            <input type="hidden" name="available" value="{{ $available ? 0 : 1 }}">
                            <button type="submit" class="btn {{ $available ? 'btn-outline-secondary' : 'btn--primary' }}">
                                {{ $available ? translate('Go off duty') : translate('I am available') }}
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </div>

        @if (!$canAct)
            <p class="text-muted">{{ translate('Driver updates are made on the live site. This branch shows the synced status.') }}</p>
        @endif

        @if ($canAct)
            <div id="driver-return" class="{{ $canReturn ? '' : 'd-none' }}">
                <form id="driver-back" method="post" action="{{ route('vendor.driver.back') }}" class="mb-3">
                    @csrf
                    <button type="button" class="btn btn-outline-primary form-alert" data-id="driver-back" data-message="{{ translate('Mark yourself back at the branch?') }}">{{ translate('Back at branch') }}</button>
                </form>
            </div>
        @endif

        <div class="card">
            <div class="card-body" id="driver-orders" data-stamp="{{ $stamp }}" data-ids="{{ $orders->pluck('id')->implode(',') }}">
                @include('vendor-views.driver._orders')
            </div>
        </div>
    </div>
    <div class="modal fade" id="driver-delivered-modal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title mb-0">{{ translate('Delivered orders') }}</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="{{ translate('Close') }}"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body" id="driver-delivered-body">
                    @include('vendor-views.driver._delivered')
                </div>
            </div>
        </div>
    </div>
    <audio id="driver-delivery-sound" preload="auto">
        <source src="{{ asset('sounds/notification.wav') }}" type="audio/wav">
    </audio>
    <div id="driver-sound-bar" style="display:none;position:fixed;top:0;left:0;right:0;z-index:9999;background:#f57c00;color:#fff;text-align:center;padding:12px 20px;font-weight:600;cursor:pointer;">
        {{ translate('Click here to enable delivery sounds') }}
    </div>
    <style>
        .driver-order-new { background: #fff7ed; border-radius: 0.5rem; }
        .driver-order-updated { cursor: pointer; }
        .call-request-alert-btn { display: inline-flex; align-items: center; gap: 0.5rem; border: 1px solid #d9e2ef; background: #fff; color: #1e2022; border-radius: 2rem; padding: 0.4rem 0.9rem; font-weight: 600; }
        .call-request-count { min-width: 1.4rem; height: 1.4rem; padding: 0 0.35rem; border-radius: 1rem; background: #e7eaf3; color: #1e2022; display: inline-flex; align-items: center; justify-content: center; font-size: 0.75rem; }
    </style>
@endsection

@push('script_2')
<script>
    (function () {
        const feedUrl = @json(route('vendor.driver.feed'));
        const canAct = @json($canAct);
        const box = document.getElementById('driver-orders');
        const deliveredBody = document.getElementById('driver-delivered-body');
        const sound = document.getElementById('driver-delivery-sound');
        const soundBar = document.getElementById('driver-sound-bar');
        const dutyLabels = {
            busy: @json(translate('Busy')),
            available: @json(translate('Available')),
            off: @json(translate('Off duty'))
        };
        let stamp = box.getAttribute('data-stamp') || '';
        let loading = false;
        let audioUnlocked = false;
        let pendingRing = false;
        const ackKey = 'driverUpdatedAck';

        function readAck() {
            try {
                return JSON.parse(localStorage.getItem(ackKey) || '{}') || {};
            } catch (error) {
                return {};
            }
        }

        function writeAck(ack) {
            try {
                localStorage.setItem(ackKey, JSON.stringify(ack));
            } catch (error) {}
        }

        function applyUpdatedBadges() {
            const ack = readAck();
            box.querySelectorAll('.driver-order').forEach(function (row) {
                const badge = row.querySelector('.driver-order-updated');
                if (!badge) return;
                const id = row.getAttribute('data-order-id');
                const orderStamp = row.getAttribute('data-order-stamp') || '';
                if (ack[id] && ack[id] === orderStamp) {
                    badge.classList.add('d-none');
                    row.classList.remove('driver-order-new');
                } else {
                    badge.classList.remove('d-none');
                    row.classList.add('driver-order-new');
                }
            });
        }

        function acknowledgeOrder(row) {
            if (!row) return;
            const id = row.getAttribute('data-order-id');
            const orderStamp = row.getAttribute('data-order-stamp') || '';
            const badge = row.querySelector('.driver-order-updated');
            if (!id || !badge || badge.classList.contains('d-none')) return;
            const ack = readAck();
            ack[id] = orderStamp;
            writeAck(ack);
            badge.classList.add('d-none');
            row.classList.remove('driver-order-new');
        }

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
                badge.className = 'badge mr-2 mb-2 ' + (data.busy ? 'badge-soft-warning' : (data.available ? 'badge-soft-success' : 'badge-soft-secondary'));
                badge.textContent = data.busy ? dutyLabels.busy : (data.available ? dutyLabels.available : dutyLabels.off);
            }
            const back = document.getElementById('driver-return');
            if (back && canAct) {
                back.classList.toggle('d-none', !data.can_return);
            }
            const count = document.getElementById('driver-delivery-count');
            if (count) {
                count.textContent = String(data.count || 0);
            }
            const deliveredCount = document.getElementById('driver-delivered-count');
            if (deliveredCount) {
                deliveredCount.textContent = String(data.delivered_count || 0);
            }
            if (deliveredBody && data.delivered_html) {
                deliveredBody.innerHTML = data.delivered_html;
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
                applyUpdatedBadges();
                applyDuty(data);
            }).always(function () {
                loading = false;
            });
        }

        $('#open-driver-delivered').on('click', function () {
            $('#driver-delivered-modal').modal('show');
        });

        box.addEventListener('click', function (event) {
            if (event.target.closest('a, button, form, input, textarea, select')) {
                return;
            }
            acknowledgeOrder(event.target.closest('.driver-order'));
        });

        applyUpdatedBadges();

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
