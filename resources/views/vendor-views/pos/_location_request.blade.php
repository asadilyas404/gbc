<div id="pos-location-request-panel" class="mb-2 p-2 border rounded bg-light"
    data-create-url="{{ route('vendor.pos.location-request.store') }}"
    data-status-url-template="{{ route('vendor.pos.location-request.status', ['locationRequestId' => '__LOCATION_REQUEST_ID__']) }}"
    data-addresses-url="{{ route('vendor.pos.location-request.addresses') }}"
    data-category-url="{{ route('vendor.pos.location-request.category') }}"
    data-draft-order-id="{{ isset($editingOrder) ? $editingOrder->id : '' }}">
    <div class="d-flex align-items-center justify-content-between flex-wrap">
        <div>
            <strong>{{ translate('Delivery Location') }}</strong>
            <span id="pos-location-request-status" class="badge badge-secondary ml-1">{{ translate('Not Requested') }}</span>
        </div>
        <button type="button" id="request-location-whatsapp" class="btn btn-sm btn-success mt-1 mt-md-0">
            <i class="tio-location-outlined mr-1"></i> {{ translate('Request Location via WhatsApp') }}
        </button>
    </div>
    <div id="pos-location-request-details" class="small text-muted mt-2 d-none"></div>
    <div id="pos-location-saved-list" class="mt-2 d-none">
        <div class="small text-muted mb-1">{{ translate('Saved locations') }}</div>
        <div id="pos-location-saved-items" class="list-group list-group-flush"></div>
    </div>
</div>

@once
@push('script_2')
<script>
    (function initializeWhatsappLocationRequest() {
        const $panel = $('#pos-location-request-panel');
        const $button = $('#request-location-whatsapp');
        const $status = $('#pos-location-request-status');
        const $details = $('#pos-location-request-details');
        const $savedList = $('#pos-location-saved-list');
        const $savedItems = $('#pos-location-saved-items');

        if (!$panel.length || !$button.length) {
            return;
        }

        const createUrl = $panel.data('create-url');
        const statusUrlTemplate = $panel.data('status-url-template');
        const addressesUrl = $panel.data('addresses-url');
        const categoryUrl = $panel.data('category-url');
        const categories = ['Home', 'Office', 'Other'];
        const categoryLabels = {
            Home: @json(translate('Home')),
            Office: @json(translate('Office')),
            Other: @json(translate('Other'))
        };
        const savedLocationLabel = @json(translate('Saved location'));
        const draftStorageKey = 'pos-location-draft-context:' + window.location.pathname;
        let draftContextId = sessionStorage.getItem(draftStorageKey);
        let activeRequestId = null;
        let pollTimer = null;

        if (!draftContextId) {
            draftContextId = (window.crypto && typeof window.crypto.randomUUID === 'function')
                ? window.crypto.randomUUID()
                : 'pos-' + Date.now() + '-' + Math.random().toString(36).slice(2);
            sessionStorage.setItem(draftStorageKey, draftContextId);
        }

        const statusLabels = {
            not_requested: @json(translate('Not Requested')),
            pending: @json(translate('Pending')),
            received: @json(translate('Received')),
            failed: @json(translate('Failed')),
            expired: @json(translate('Expired')),
            superseded: @json(translate('Superseded'))
        };

        function applyLocation(location) {
            if (!location) {
                return;
            }
            if (typeof window.applyCustomerLocation === 'function') {
                window.applyCustomerLocation(location);
            }
        }

        function renderStatus(status, location) {
            const label = statusLabels[status] || status;
            $status.text(label).removeClass('badge-secondary badge-warning badge-success badge-danger badge-dark');

            if (status === 'pending') {
                $status.addClass('badge-warning');
            } else if (status === 'received') {
                $status.addClass('badge-success');
            } else if (status === 'failed') {
                $status.addClass('badge-danger');
            } else if (status === 'expired' || status === 'superseded') {
                $status.addClass('badge-dark');
            } else {
                $status.addClass('badge-secondary');
            }

            if (status === 'received' && location) {
                const coordinates = [location.latitude, location.longitude].filter(Boolean).join(', ');
                $details
                    .text([location.label, location.address, coordinates].filter(Boolean).join(' | '))
                    .removeClass('d-none');
                applyLocation(location);
            } else if (status !== 'received') {
                $details.text('').addClass('d-none');
            }
        }

        function stopPolling() {
            if (pollTimer) {
                window.clearTimeout(pollTimer);
                pollTimer = null;
            }
        }

        function renderSavedAddresses(locations) {
            $savedItems.empty();
            if (!locations || !locations.length) {
                $savedList.addClass('d-none');
                return;
            }

            locations.forEach(function (location) {
                const category = categories.indexOf(location.category) !== -1 ? location.category : 'Other';
                const label = [categoryLabels[category] || category, location.label, location.address].filter(Boolean).join(' · ') || savedLocationLabel;
                const $row = $('<div class="d-flex align-items-center border-bottom py-1"></div>');
                const $item = $('<button type="button" class="list-group-item list-group-item-action py-2 px-0 border-0 flex-grow-1"></button>');
                const $category = $('<select class="form-control form-control-sm ml-2" style="width: 7rem;"></select>');
                categories.forEach(function (option) {
                    $category.append($('<option></option>').val(option).text(categoryLabels[option] || option));
                });
                $category.val(category);
                $item.text(label);
                $item.on('click', function () {
                    const coordinates = [location.latitude, location.longitude].filter(Boolean).join(', ');
                    $details
                        .text([categoryLabels[category] || category, location.label, location.address, coordinates].filter(Boolean).join(' | '))
                        .removeClass('d-none');
                    applyLocation(location);
                });
                $category.on('click', function (event) {
                    event.stopPropagation();
                });
                $category.on('change', function () {
                    const next = $category.val();
                    if (!categoryUrl || !location.id) {
                        return;
                    }
                    $.post(categoryUrl, {
                        _token: '{{ csrf_token() }}',
                        id: location.id,
                        category: next
                    }).done(function () {
                        location.category = next;
                        $item.text([categoryLabels[next] || next, location.label, location.address].filter(Boolean).join(' · ') || savedLocationLabel);
                    }).fail(function () {
                        $category.val(location.category || category);
                        toastr.error(@json(translate('The address category could not be saved.')));
                    });
                });
                $row.append($item).append($category);
                $savedItems.append($row);
            });
            $savedList.removeClass('d-none');
        }

        function loadSavedAddresses() {
            if (!addressesUrl) {
                return;
            }
            const customer = typeof getCurrentCustomerData === 'function' ? getCurrentCustomerData() : null;
            const phone = customer && customer.phone
                ? customer.phone
                : ($('#cc_customer_phone').val() || '').trim();

            if (!phone) {
                renderSavedAddresses([]);
                return;
            }

            $.get(addressesUrl, { phone: phone })
                .done(function (data) {
                    renderSavedAddresses(data.locations || []);
                })
                .fail(function () {
                    renderSavedAddresses([]);
                });
        }

        window.refreshLocationRequestAddresses = loadSavedAddresses;

        function pollStatus(requestId) {
            if (!requestId) {
                return;
            }

            const statusUrl = statusUrlTemplate.replace('__LOCATION_REQUEST_ID__', requestId);
            $.get(statusUrl)
                .done(function(data) {
                    renderStatus(data.status, data.location);
                    if (['pending'].indexOf(data.status) !== -1) {
                        pollTimer = window.setTimeout(function() {
                            pollStatus(requestId);
                        }, 5000);
                    } else {
                        stopPolling();
                        $button.prop('disabled', false);
                        if (data.status === 'received') {
                            loadSavedAddresses();
                        }
                    }
                })
                .fail(function() {
                    pollTimer = window.setTimeout(function() {
                        pollStatus(requestId);
                    }, 10000);
                });
        }

        $button.on('click', function() {
            const customer = typeof getCurrentCustomerData === 'function' ? getCurrentCustomerData() : null;

            if (!customer || !customer.id || !customer.phone) {
                toastr.error(@json(translate('Please select a customer with a valid phone number first.')));
                return;
            }

            stopPolling();
            $button.prop('disabled', true);
            renderStatus('pending');

            $.post(createUrl, {
                _token: '{{ csrf_token() }}',
                customer_id: String(customer.id),
                phone: customer.phone,
                draft_context_id: draftContextId,
                locale: (document.documentElement.lang || 'en').toLowerCase().indexOf('ar') === 0 ? 'ar' : 'en'
            })
                .done(function(data) {
                    activeRequestId = data.request_id;
                    renderStatus(data.status || 'pending');
                    pollStatus(activeRequestId);
                    toastr.success(@json(translate('Location request sent on WhatsApp.')));
                })
                .fail(function(xhr) {
                    const message = xhr.responseJSON && xhr.responseJSON.message
                        ? xhr.responseJSON.message
                        : @json(translate('WhatsApp location request failed.'));
                    renderStatus('failed');
                    $button.prop('disabled', false);
                    toastr.error(message);
                });
        });

        $(document).on('change', '#customer', loadSavedAddresses);
        $(document).on('change blur', '#cc_customer_phone', loadSavedAddresses);
        loadSavedAddresses();
    })();
</script>
@endpush
@endonce
