@php
    $zoneOptions = $callCenterZones->map(function ($zone) {
        return [
            'id' => $zone->id,
            'restaurant_id' => $zone->restaurant_id,
            'name' => $zone->name,
            'minutes' => (int) $zone->delivery_minutes,
        ];
    })->values();
@endphp

@if (!$callCenterInstalled)
    <div class="alert alert-warning m-2">
        {{ translate('Call center tables are not installed yet. Run php artisan call-center:install, then reload.') }}
    </div>
@else
    @php($callOpen = old('customer_phone') || old('customer_name') || old('address') || old('restaurant_id'))
    <div class="modal fade" id="this-call-modal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable" style="max-height: calc(100vh - 2rem);">
            <div class="modal-content d-flex flex-column" style="max-height: calc(100vh - 2rem); overflow: hidden;">
                <div class="modal-header bg-light py-3">
                    <h4 class="modal-title">{{ translate('This call') }}</h4>
                    <button type="button" class="close" data-dismiss="modal" aria-label="{{ translate('Close') }}">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
    <form action="{{ route('vendor.call-center.store') }}" method="post" id="request-form" class="d-flex flex-column" style="flex: 1 1 auto; min-height: 0; overflow: hidden;">
        @csrf
        <div class="modal-body" style="overflow-y: auto; flex: 1 1 auto;">
            <div class="form-group">
                <label for="cc_customer_phone">{{ translate('phone') }}</label>
                <input type="text" name="customer_phone" id="cc_customer_phone" class="form-control" maxlength="30" required
                    value="{{ old('customer_phone') }}" placeholder="{{ translate('Filled from the customer search') }}" autocomplete="off">
                <div class="invalid-feedback">
                    Enter a valid Oman or international mobile number, such as 91234567 or 00923312345678.
                </div>
            </div>
            <div class="form-group">
                <label for="cc_customer_name">{{ translate('Customer Name') }}</label>
                <input type="text" name="customer_name" id="cc_customer_name" class="form-control" maxlength="191" value="{{ old('customer_name') }}">
            </div>
            <div class="form-group">
                <label>{{ translate('Order type') }}</label>
                <div class="row">
                    <div class="col-md-4 mb-1">
                        <label for="cc_delivery_type_take_away" class="form-group bg-light d-flex align-items-center gap-2 m-0 delivery_type-selection-box payment-selection-box">
                            <input type="radio" id="cc_delivery_type_take_away" name="delivery_type" value="take_away" required {{ old('delivery_type') === 'take_away' ? 'checked' : '' }}>
                            <span class="input-label m-0">{{ translate('Take Away') }} <br /> {{ translate('سفري') }}</span>
                        </label>
                    </div>
                    <div class="col-md-4 mb-1">
                        <label for="cc_delivery_type_dine_in" class="form-group bg-light d-flex align-items-center gap-2 m-0 delivery_type-selection-box payment-selection-box">
                            <input type="radio" id="cc_delivery_type_dine_in" name="delivery_type" value="dine_in" {{ old('delivery_type') === 'dine_in' ? 'checked' : '' }}>
                            <span class="input-label m-0">{{ translate('Dine In') }} <br /> {{ translate('تناول في المطعم') }}</span>
                        </label>
                    </div>
                    <div class="col-md-4 mb-1">
                        <label for="cc_delivery_type_delivery" class="form-group bg-light d-flex align-items-center gap-2 m-0 delivery_type-selection-box payment-selection-box">
                            <input type="radio" id="cc_delivery_type_delivery" name="delivery_type" value="delivery" {{ !old('delivery_type') || old('delivery_type') === 'delivery' ? 'checked' : '' }}>
                            <span class="input-label m-0">{{ translate('Delivery') }} <br /> {{ translate('توصيل') }}</span>
                        </label>
                    </div>
                </div>
            </div>
            <div class="form-group">
                <label for="restaurant_id">{{ translate('Branch') }}</label>
                <select name="restaurant_id" id="restaurant_id" class="form-control" required>
                    <option value="">{{ translate('Select branch') }}</option>
                    @foreach ($callCenterBranches as $branch)
                        <option value="{{ $branch->branch_id }}" {{ (string) old('restaurant_id') === (string) $branch->branch_id ? 'selected' : '' }}>
                            {{ $branch->branch_name }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="alert alert-soft-info" id="customer-eta">{{ translate('Choose a branch to see the time.') }}</div>
            @php($showDeliveryFields = !old('delivery_type') || old('delivery_type') === 'delivery')
            <div id="delivery-fields" style="{{ $showDeliveryFields ? '' : 'display:none' }}">
                @include('vendor-views.pos._location_request')
                <div class="form-group">
                    <label for="cc_address">{{ translate('messages.address') }}</label>
                    @if ($callCenterMapKey)
                        <small class="text-muted d-block mb-1">{{ translate('Optional. Drop a pin on the map to fill this in.') }}</small>
                    @endif
                    <textarea name="address" id="cc_address" class="form-control" rows="2" maxlength="500">{{ old('address') }}</textarea>
                </div>
                @if ($callCenterMapKey)
                    <div class="form-group">
                        <label for="pac-input">{{ translate('Location') }}</label>
                        <div id="call-center-map" style="height: 180px;" class="rounded border"></div>
                        <input id="pac-input" class="form-control mt-1" type="text" placeholder="{{ translate('messages.search_here') }}">
                    </div>
                @endif
                <input type="hidden" name="latitude" id="cc_latitude" value="{{ old('latitude') }}">
                <input type="hidden" name="longitude" id="cc_longitude" value="{{ old('longitude') }}">
                <div class="form-group">
                    <label for="zone_id">{{ translate('Zone') }}</label>
                    <select name="zone_id" id="zone_id" class="form-control" data-selected="{{ old('zone_id') }}" {{ $showDeliveryFields ? 'required' : '' }}>
                        <option value="">{{ translate('Select a branch first') }}</option>
                    </select>
                </div>
                <div class="form-group mb-2">
                    <label for="cc_delivery_fee">{{ translate('messages.delivery_fee') }} ({{ \App\CentralLogics\Helpers::currency_symbol() }})</label>
                    <input type="number" name="delivery_fee" id="cc_delivery_fee" class="form-control" min="0" max="999" step="0.001" {{ $showDeliveryFields ? 'required' : '' }} value="{{ old('delivery_fee', number_format(0, (int) (config('round_up_to_digit') ?: 3), '.', '')) }}">
                </div>
            </div>
        </div>
        <div class="modal-footer flex-shrink-0">
            <button type="button" class="btn btn-outline-secondary" id="clear-customer">{{ translate('Clear') }}</button>
            <button type="submit" class="btn btn--primary" id="save-request">{{ translate('Save request') }}</button>
        </div>
    </form>
            </div>
        </div>
    </div>
@endif

@push('script_2')
@if ($callCenterInstalled)
<script>
    (function () {
        const ZONES = @json($zoneOptions);
        const PREP = {{ (int) $callCenterPreparationMinutes }};
        const HANDOVER = {{ (int) $callCenterHandoverMinutes }};
        let JOBS = @json($callCenterQueueJobs ?? []);
        let DRIVER_FLEET = @json($callCenterDriverFleet ?? []);
        const QUOTE_URL = @json(route('vendor.call-center.quote'));
        const WAITING_URL = @json(route('vendor.call-center.waiting'));
        const I18N = {
            selectBranchFirst: @json(translate('Select a branch first')),
            noZones: @json(translate('No zones for this branch')),
            selectZone: @json(translate('Select zone')),
            minDrive: @json(translate('min drive')),
            chooseBranch: @json(translate('Choose a branch to see the time.')),
            chooseZone: @json(translate('Choose a zone to see the time.')),
            tellCustomer: @json(translate('Tell the customer:')),
            minutes: @json(translate('minutes')),
            kitchen: @json(translate('minutes in the kitchen')),
            orderAhead: @json(translate('order')),
            ordersAhead: @json(translate('orders')),
            ahead: @json(translate('ahead')),
            sharedOne: @json(translate('The driver takes this with 1 other order in the same zone')),
            sharedMany: @json(translate('The driver takes this with :count other orders in the same zone')),
            driverWait: @json(translate('minutes until the driver is free')),
            driveZone: @json(translate('minutes to the zone')),
            handOver: @json(translate('minutes to hand over')),
            noDriver: @json(translate('No driver is on duty')),
            addPhoneBranch: @json(translate('Add phone and branch')),
            addItem: @json(translate('Add at least one item.')),
            invalidPhone: 'Enter a valid Oman or international mobile number, such as 91234567 or 00923312345678.',
            loading: @json(translate('Loading requests…')),
            loadFailed: @json(translate('The requests could not be loaded.')),
            chooseZoneBranch: @json(translate('Choose a zone for that branch.')),
            sendRequest: @json(translate('Send this request to the selected branch? Tell the customer :minutes minutes.')),
            cancelRequest: @json(translate('Cancel this request? The branch will not receive it.'))
        };
        const quoteLoads = {};

        function refreshQuote(branchId, done) {
            if (!branchId) {
                if (done) done();
                return;
            }
            const key = String(branchId);
            const request = $.get(QUOTE_URL, { branch_id: branchId });
            quoteLoads[key] = request;
            request.done(function (data) {
                if (quoteLoads[key] !== request) return;
                JOBS[key] = data.jobs || [];
                DRIVER_FLEET[key] = data.fleet || { free_at: [], on_duty: 0 };
                if (done) done();
            }).fail(function () {
                if (quoteLoads[key] !== request) return;
                if (done) done();
            });
        }

        function fillZones(select, branchId, selected) {
            if (!select) return;
            if (!branchId) {
                select.innerHTML = '<option value="">' + I18N.selectBranchFirst + '</option>';
                return;
            }
            const zones = ZONES.filter(function (zone) {
                return String(zone.restaurant_id) === String(branchId);
            });
            select.innerHTML = '';
            if (!zones.length) {
                select.innerHTML = '<option value="">' + I18N.noZones + '</option>';
                return;
            }
            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = I18N.selectZone;
            select.appendChild(placeholder);
            zones.forEach(function (zone) {
                const option = document.createElement('option');
                option.value = zone.id;
                option.textContent = zone.name + ' (' + zone.minutes + ' ' + I18N.minDrive + ')';
                option.dataset.minutes = zone.minutes;
                if (String(selected) === String(zone.id)) {
                    option.selected = true;
                }
                select.appendChild(option);
            });
        }

        function quoteFor(branchId, drive, type, zoneId) {
            const jobs = JOBS[String(branchId)] || [];
            const delivery = type === 'delivery';
            let kitchen = 0;
            const drops = [];
            jobs.forEach(function (job, index) {
                if (!job.cooked) kitchen += PREP;
                if (!job.delivery) return;
                drops.push({
                    zone: job.zone ? String(job.zone) : ('order-' + index),
                    drive: Number(job.drive) || 0,
                    ready: job.cooked ? 0 : kitchen,
                    quote: false,
                });
            });
            kitchen += PREP;
            if (delivery) {
                drops.push({
                    zone: zoneId ? String(zoneId) : 'quote',
                    drive: Number(drive) || 0,
                    ready: kitchen,
                    quote: true,
                });
            }
            const batches = {};
            drops.forEach(function (drop, index) {
                if (!batches[drop.zone]) {
                    batches[drop.zone] = { drive: drop.drive, ready: drop.ready, drops: [], order: index };
                }
                batches[drop.zone].drive = Math.max(batches[drop.zone].drive, drop.drive);
                batches[drop.zone].ready = Math.max(batches[drop.zone].ready, drop.ready);
                batches[drop.zone].drops.push(drop);
            });
            const batchList = Object.keys(batches).map(function (key) { return batches[key]; });
            batchList.sort(function (left, right) {
                if (left.ready === right.ready) return left.order - right.order;
                return left.ready - right.ready;
            });
            const fleet = DRIVER_FLEET[String(branchId)] || { free_at: [], on_duty: 0 };
            const onDuty = Number(fleet.on_duty) || 0;
            let drivers = onDuty ? (fleet.free_at || []).map(function (minutes) { return Number(minutes) || 0; }) : null;
            if (drivers && !drivers.length) drivers = [0];
            let eta = kitchen;
            let driverWait = 0;
            let shared = 0;
            let handovers = delivery ? 1 : 0;
            batchList.forEach(function (batch) {
                let driverFreeAt = 0;
                let depart = batch.ready;
                if (drivers) {
                    let driverIndex = 0;
                    drivers.forEach(function (freeAt, index) {
                        if (freeAt < drivers[driverIndex]) driverIndex = index;
                    });
                    driverFreeAt = drivers[driverIndex];
                    depart = Math.max(driverFreeAt, batch.ready);
                    drivers[driverIndex] = depart + (batch.drive * 2) + (HANDOVER * batch.drops.length);
                }
                batch.drops.forEach(function (drop, position) {
                    if (!drop.quote) return;
                    shared = batch.drops.length - 1;
                    driverWait = Math.max(0, driverFreeAt - kitchen);
                    handovers = position + 1;
                    eta = depart + batch.drive + (HANDOVER * handovers);
                });
            });
            return {
                eta: delivery ? eta : kitchen,
                kitchen: kitchen,
                ahead: jobs.filter(function (job) { return !job.cooked; }).length,
                driverWait: delivery ? driverWait : 0,
                shared: delivery ? shared : 0,
                drive: Number(drive) || 0,
                handovers: handovers,
                onDuty: Number(fleet.on_duty) || 0,
            };
        }

        function orderType(form) {
            if (!form) return 'delivery';
            const typeField = form.querySelector('input[name="delivery_type"]:checked');
            if (typeField) return typeField.value;
            if (form.id === 'request-form') return '';
            return form.dataset.deliveryType || 'delivery';
        }

        function showEta(select, target) {
            if (!target) return null;
            const form = select ? select.form : document.getElementById('request-form');
            const type = orderType(form);
            const branchField = form ? form.querySelector('[name="restaurant_id"]') : null;
            if (!branchField || !branchField.value) {
                target.textContent = I18N.chooseBranch;
                return null;
            }
            if (type !== 'delivery') {
                const quote = quoteFor(branchField.value, 0, type, '');
                let text = I18N.tellCustomer + ' ' + quote.eta + ' ' + I18N.minutes + '. ' + quote.kitchen + ' ' + I18N.kitchen;
                if (quote.ahead > 0) {
                    text += ' (' + quote.ahead + ' ' + (quote.ahead === 1 ? I18N.orderAhead : I18N.ordersAhead) + ' ' + I18N.ahead + ')';
                }
                text += '.';
                target.textContent = text;
                return quote.eta;
            }
            if (!select) return null;
            const minutes = select.options[select.selectedIndex] ? select.options[select.selectedIndex].dataset.minutes : '';
            if (minutes === undefined || minutes === '') {
                target.textContent = I18N.chooseZone;
                return null;
            }
            const quote = quoteFor(branchField.value, Number(minutes || 0), type, select.value);
            let text = I18N.tellCustomer + ' ' + quote.eta + ' ' + I18N.minutes + '. ' + quote.kitchen + ' ' + I18N.kitchen;
            if (quote.ahead > 0) {
                text += ' (' + quote.ahead + ' ' + (quote.ahead === 1 ? I18N.orderAhead : I18N.ordersAhead) + ' ' + I18N.ahead + ')';
            }
            if (quote.shared > 0) {
                text += '. ' + (quote.shared === 1 ? I18N.sharedOne : I18N.sharedMany.replace(':count', quote.shared));
            }
            if (quote.driverWait > 0) {
                text += ', ' + quote.driverWait + ' ' + I18N.driverWait;
            }
            text += ', ' + quote.drive + ' ' + I18N.driveZone + ', ' + (HANDOVER * quote.handovers) + ' ' + I18N.handOver;
            if (!quote.onDuty) {
                text += '. ' + I18N.noDriver;
            }
            text += '.';
            target.textContent = text;
            return quote.eta;
        }

        function syncDeliveryFields() {
            const delivery = orderType(document.getElementById('request-form')) === 'delivery';
            const box = document.getElementById('delivery-fields');
            if (box) box.style.display = delivery ? '' : 'none';
            ['zone_id', 'cc_delivery_fee'].forEach(function (id) {
                const field = document.getElementById(id);
                if (field) field.required = delivery;
            });
            const addressField = document.getElementById('cc_address');
            if (addressField) addressField.required = false;
            showEta(document.getElementById('zone_id'), document.getElementById('customer-eta'));
        }

        const DELIVERY_FEE_URL = @json(route('vendor.pos.delivery-fee'));
        let deliveryFeeTimer = null;

        function currentCallDeliveryFee() {
            if (orderType(document.getElementById('request-form')) !== 'delivery') {
                return 0;
            }
            const field = document.getElementById('cc_delivery_fee');
            const value = field ? parseFloat(field.value) : 0;
            return isNaN(value) || value < 0 ? 0 : value;
        }

        function syncCallDeliveryFeeToCart() {
            $.ajax({
                url: DELIVERY_FEE_URL,
                type: 'POST',
                data: {
                    _token: '{{ csrf_token() }}',
                    delivery_fee: currentCallDeliveryFee()
                },
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).done(function () {
                if (typeof updateCart === 'function') {
                    updateCart();
                }
            });
        }

        function scheduleCallDeliveryFeeSync() {
            clearTimeout(deliveryFeeTimer);
            deliveryFeeTimer = setTimeout(syncCallDeliveryFeeToCart, 350);
        }

        function saveDraft() {
            const draft = {};
            ['cc_customer_name', 'cc_customer_phone', 'cc_address', 'restaurant_id', 'zone_id', 'cc_delivery_fee', 'cc_latitude', 'cc_longitude'].forEach(function (id) {
                const field = document.getElementById(id);
                if (field) draft[id] = field.value;
            });
            const orderType = document.querySelector('#request-form input[name="delivery_type"]:checked');
            draft.delivery_type = orderType ? orderType.value : '';
            sessionStorage.setItem('call-center-draft', JSON.stringify(draft));
        }
        window.saveCallCenterDraft = saveDraft;

        function clearCustomer() {
            ['cc_customer_name', 'cc_customer_phone', 'cc_address', 'cc_latitude', 'cc_longitude'].forEach(function (id) {
                const field = document.getElementById(id);
                if (field) field.value = '';
            });
            const mapSearch = document.getElementById('pac-input');
            if (mapSearch) mapSearch.value = '';
            updateCallSummary();
            if (window.callCenterMarker) {
                window.callCenterMarker.setVisible(false);
            }
            if ($('#customer').length) {
                $('#customer').val(null).trigger('change');
                localStorage.removeItem('posSelectedCustomer');
            }
            saveDraft();
        }

        function readDraft() {
            @if (session('call_center_saved'))
                sessionStorage.removeItem('call-center-draft');
                return {};
            @endif
            try {
                return JSON.parse(sessionStorage.getItem('call-center-draft') || '{}');
            } catch (error) {
                return {};
            }
        }

        function restoreDraft(draft) {
            if (draft.delivery_type) {
                const radio = document.querySelector('#request-form input[name="delivery_type"][value="' + draft.delivery_type + '"]');
                if (radio) radio.checked = true;
            }
            Object.keys(draft).forEach(function (id) {
                if (id === 'zone_id' || id === 'delivery_type') return;
                const field = document.getElementById(id);
                if (field && !field.value && draft[id]) {
                    field.value = draft[id];
                }
            });
        }

        function prepareMoves(root) {
            const pending = {};
            root.querySelectorAll('.cc-move').forEach(function (form) {
                const branch = form.querySelector('.cc-move-branch');
                const zone = form.querySelector('.cc-move-zone');
                if (zone) {
                    fillZones(zone, branch.value, zone.getAttribute('data-selected'));
                }
                if (!branch || !branch.value) {
                    showEta(zone || branch, form.querySelector('.cc-move-eta'));
                    return;
                }
                const key = String(branch.value);
                if (!pending[key]) pending[key] = [];
                pending[key].push(form);
            });
            Object.keys(pending).forEach(function (branchId) {
                refreshQuote(branchId, function () {
                    pending[branchId].forEach(function (form) {
                        const zone = form.querySelector('.cc-move-zone');
                        const branch = form.querySelector('.cc-move-branch');
                        showEta(zone || branch, form.querySelector('.cc-move-eta'));
                    });
                });
            });
        }

        function updateCallSummary() {
            const phone = ($('#cc_customer_phone').val() || '').trim();
            const name = ($('#cc_customer_name').val() || '').trim();
            const branch = $('#restaurant_id').val() ? $('#restaurant_id option:selected').text().trim() : '';
            const zone = $('#zone_id').val() ? $('#zone_id option:selected').text().trim() : '';
            const parts = [];
            if (name) parts.push(name);
            if (phone) parts.push(phone);
            if (branch) parts.push(branch);
            if (zone) parts.push(zone);
            $('#this-call-summary').text(parts.length ? parts.join(' · ') : I18N.addPhoneBranch);
        }

        window.applyCustomerLocation = function (location) {
            if (!location || typeof window.setCallCenterPin !== 'function') {
                return;
            }
            window.setCallCenterPin(
                parseFloat(location.latitude),
                parseFloat(location.longitude),
                location.address || location.label || ''
            );
            updateCallSummary();
        };

        window.fillCallFromPosCustomer = function (customer) {
            if (!customer) return;
            if (customer.phone) $('#cc_customer_phone').val(customer.phone);
            if (customer.name && String(customer.name) !== String(customer.phone || '')) {
                $('#cc_customer_name').val(customer.name);
            } else if (!customer.name || String(customer.name) === String(customer.phone || '')) {
                $('#cc_customer_name').val('');
            }
            if (customer.address) $('#cc_address').val(customer.address);
            if (customer.latitude && customer.longitude && typeof window.setCallCenterPin === 'function') {
                window.setCallCenterPin(parseFloat(customer.latitude), parseFloat(customer.longitude), customer.address || '');
            }
            updateCallSummary();
            saveDraft();
            if (typeof window.refreshLocationRequestAddresses === 'function') {
                window.refreshLocationRequestAddresses();
            }
        };

        function resizeCallMap() {
            if (!window.callCenterMap || typeof google === 'undefined') return;
            google.maps.event.trigger(window.callCenterMap, 'resize');
            const lat = parseFloat($('#cc_latitude').val());
            const lng = parseFloat($('#cc_longitude').val());
            if (!isNaN(lat) && !isNaN(lng)) {
                window.callCenterMap.setCenter({ lat: lat, lng: lng });
            }
        }

        const draft = readDraft();
        restoreDraft(draft);
        fillZones(document.getElementById('zone_id'), $('#restaurant_id').val(), $('#zone_id').data('selected') || draft.zone_id || '');
        syncDeliveryFields();
        updateCallSummary();
        $(function () {
            syncCallDeliveryFeeToCart();
        });

        @if ($callOpen)
        $('#this-call-modal').modal('show');
        @endif

        function refreshRequestEta(branchId) {
            refreshQuote(branchId, function () {
                showEta(document.getElementById('zone_id'), document.getElementById('customer-eta'));
            });
        }

        $('#restaurant_id').on('change', function () {
            fillZones(document.getElementById('zone_id'), this.value, '');
            refreshRequestEta(this.value);
            saveDraft();
        });
        $('#restaurant_id').on('focus', function () {
            refreshRequestEta(this.value);
        });
        $('#zone_id').on('change', function () {
            showEta(this, document.getElementById('customer-eta'));
            saveDraft();
        });
        $('#request-form').on('change', 'input[name="delivery_type"]', function () {
            syncDeliveryFields();
            saveDraft();
            syncCallDeliveryFeeToCart();
        });
        $('#cc_delivery_fee').on('input', scheduleCallDeliveryFeeSync);
        $('#cc_delivery_fee').on('change blur', syncCallDeliveryFeeToCart);
        $('#request-form').on('keydown', 'input', function (event) {
            if (event.key === 'Enter') event.preventDefault();
        });
        $('#clear-customer').on('click', clearCustomer);
        $('#request-form').on('input change', 'input, textarea, select', function () {
            saveDraft();
            updateCallSummary();
        });

        $('#request-form').on('submit', function (event) {
            const hasItems = $('#cart .product-title1, #cart .media').length > 0 || $('#cart table tbody tr').length > 0;
            const emptyMsg = $('#cart .search--no-found, #cart .text-center.text-muted').length > 0;
            if (!hasItems || emptyMsg) {
                // Fall back to checking cart rows more loosely via proceed buttons disabled state
            }
            const cartHasProduct = $('#cart').find('[data-key], .remove-From-Cart, .update-Quantity').length > 0;
            if (!cartHasProduct) {
                event.preventDefault();
                toastr.error(I18N.addItem);
                return;
            }
            const phoneField = document.getElementById('cc_customer_phone');
            if (phoneField && typeof window.isValidPosPhone === 'function' && !window.isValidPosPhone(phoneField.value)) {
                event.preventDefault();
                phoneField.classList.add('is-invalid');
                phoneField.focus();
                toastr.error(I18N.invalidPhone);
            }
        });

        $('#cc_customer_phone').on('keyup blur input', function () {
            if (typeof window.isValidPosPhone !== 'function') {
                return;
            }
            const value = String(this.value || '').trim();
            const invalid = value !== '' && !window.isValidPosPhone(value);
            this.classList.toggle('is-invalid', invalid);
            this.classList.toggle('is-valid', value !== '' && !invalid);
        });

        let requestStatus = 'pending';
        let requestQuery = '';
        let requestTimer = null;

        function loadRequests(options) {
            options = options || {};
            if (options.status) requestStatus = options.status;
            if (options.q !== undefined) requestQuery = options.q;
            const page = options.page || 1;
            $('#requests-body').css('opacity', '0.6');
            return $.get(WAITING_URL, { status: requestStatus, q: requestQuery, page: page }).done(function (data) {
                $('#requests-body').html(data.html);
                $('#requests-count').text(data.pending);
                prepareMoves(document.getElementById('requests-body'));
                if (options.focus) {
                    const input = document.getElementById('cc-request-search');
                    if (input) {
                        input.focus();
                        const end = input.value.length;
                        input.setSelectionRange(end, end);
                    }
                }
            }).fail(function () {
                $('#requests-body').html('<p class="text-danger mb-0 p-3">' + I18N.loadFailed + '</p>');
            }).always(function () {
                $('#requests-body').css('opacity', '1');
            });
        }

        $(document).on('click', '.cc-request-tab', function (event) {
            event.preventDefault();
            loadRequests({ status: String($(this).data('status')), page: 1, focus: true });
        });
        $(document).on('input', '#cc-request-search', function () {
            const value = this.value;
            clearTimeout(requestTimer);
            requestTimer = setTimeout(function () {
                loadRequests({ q: value, page: 1, focus: true });
            }, 250);
        });
        $(document).on('click', '.cc-request-page', function () {
            if (this.disabled) return;
            loadRequests({ page: Number($(this).data('page')) || 1 });
        });
        $(document).on('click', '.cc-request-row', function () {
            const id = $(this).data('id');
            $('#cc-request-browser').addClass('d-none');
            $('.cc-request-detail').addClass('d-none');
            $('.cc-request-detail[data-id="' + id + '"]').removeClass('d-none');
        });
        $(document).on('click', '.cc-request-back', function () {
            $('.cc-request-detail').addClass('d-none');
            $('#cc-request-browser').removeClass('d-none');
        });

        $('#open-requests').on('click', function () {
            requestStatus = 'pending';
            requestQuery = '';
            $('#requests-body').html('<p class="text-muted mb-0 p-3">' + I18N.loading + '</p>');
            $('#requests-modal').modal('show');
            loadRequests({ status: 'pending', q: '', page: 1 });
        });

        $(document).on('change', '.cc-move-branch', function () {
            const form = this.form;
            const zone = form.querySelector('.cc-move-zone');
            const target = form.querySelector('.cc-move-eta');
            if (zone) fillZones(zone, this.value, '');
            refreshQuote(this.value, function () {
                showEta(zone || form.querySelector('.cc-move-branch'), target);
            });
        });
        $(document).on('change', '.cc-move-zone', function () {
            showEta(this, this.form.querySelector('.cc-move-eta'));
        });
        $(document).on('submit', '.cc-move', function (event) {
            const zone = this.querySelector('.cc-move-zone');
            const told = showEta(zone || this.querySelector('.cc-move-branch'), this.querySelector('.cc-move-eta'));
            if (zone && !told && told !== 0) {
                event.preventDefault();
                toastr.error(I18N.chooseZoneBranch);
                return;
            }
            if (!confirm(I18N.sendRequest.replace(':minutes', told))) {
                event.preventDefault();
            }
        });
        $(document).on('submit', '.cc-cancel', function (event) {
            if (!confirm(I18N.cancelRequest)) {
                event.preventDefault();
            }
        });

        @if ($callCenterMapKey)
        window.initCallCenterMap = function () {
            const start = { lat: {{ (float) $callCenterMapLat }}, lng: {{ (float) $callCenterMapLng }} };
            const savedLat = parseFloat($('#cc_latitude').val());
            const savedLng = parseFloat($('#cc_longitude').val());
            const center = !isNaN(savedLat) && !isNaN(savedLng) ? { lat: savedLat, lng: savedLng } : start;
            const map = new google.maps.Map(document.getElementById('call-center-map'), { zoom: 13, center: center });
            const marker = new google.maps.Marker({ map: map, position: !isNaN(savedLat) ? center : null });
            window.callCenterMap = map;
            window.callCenterMarker = marker;
            const input = document.getElementById('pac-input');
            const searchBox = new google.maps.places.SearchBox(input);
            map.controls[google.maps.ControlPosition.TOP_LEFT].push(input);
            map.addListener('bounds_changed', function () {
                searchBox.setBounds(map.getBounds());
            });
            searchBox.addListener('places_changed', function () {
                const places = searchBox.getPlaces();
                if (!places || !places.length || !places[0].geometry) return;
                const place = places[0];
                marker.setVisible(true);
                marker.setPosition(place.geometry.location);
                map.setCenter(place.geometry.location);
                map.setZoom(15);
                window.setCallCenterPin(place.geometry.location.lat(), place.geometry.location.lng(), place.formatted_address || input.value);
            });
            map.addListener('click', function (event) {
                marker.setVisible(true);
                marker.setPosition(event.latLng);
                const geocoder = new google.maps.Geocoder();
                geocoder.geocode({ location: event.latLng }, function (results, status) {
                    const address = status === 'OK' && results[0] ? results[0].formatted_address : '';
                    window.setCallCenterPin(event.latLng.lat(), event.latLng.lng(), address);
                });
            });
        };
        window.setCallCenterPin = function (lat, lng, address) {
            $('#cc_latitude').val(lat);
            $('#cc_longitude').val(lng);
            if (address) $('#cc_address').val(address);
            if (window.callCenterMap && window.callCenterMarker && !isNaN(lat) && !isNaN(lng)) {
                const position = { lat: Number(lat), lng: Number(lng) };
                window.callCenterMarker.setVisible(true);
                window.callCenterMarker.setPosition(position);
                window.callCenterMap.setCenter(position);
                window.callCenterMap.setZoom(15);
            }
            saveDraft();
        };

        function ensureCallCenterMap() {
            const box = document.getElementById('call-center-map');
            if (!box || typeof google === 'undefined' || !google.maps) return false;
            if (!window.callCenterMap) {
                window.initCallCenterMap();
            }
            resizeCallMap();
            setTimeout(resizeCallMap, 300);
            return true;
        }

        $('#this-call-modal').on('shown.bs.modal', function () {
            const branch = document.getElementById('restaurant_id');
            if (branch && branch.value) refreshRequestEta(branch.value);
            if (ensureCallCenterMap()) return;
            const wait = setInterval(function () {
                if (ensureCallCenterMap()) clearInterval(wait);
            }, 200);
            setTimeout(function () { clearInterval(wait); }, 10000);
        });
        @endif
    })();
</script>
@endif
@endpush
