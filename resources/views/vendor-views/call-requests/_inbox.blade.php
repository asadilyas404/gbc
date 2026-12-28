@php
    $embedded = $embedded ?? false;
@endphp
<style>
    .call-requests-inbox .nav-tabs .nav-link { background: transparent; cursor: pointer; }
    .call-requests-inbox .nav-tabs .nav-link.active { background: #fff; }
    .call-requests-table { color: #1e2022; }
    .call-requests-table thead th { color: #677788; font-weight: 600; border-bottom: 1px solid #e7eaf3; }
    .call-requests-table tbody td { color: #1e2022; vertical-align: middle; border-top: 1px solid #edf2f9; }
    .call-requests-table tbody tr:hover td { background: #f8fafc; }
    a.call-request-order-link { color: #377dff; font-weight: 700; text-decoration: underline; }
    a.call-request-order-link:hover { color: #1d4ed8; }
    .call-request-modal .modal-content { color: #1e2022; }
    .call-request-modal .modal-title { color: #132144; font-weight: 700; }
    .call-request-modal .cr-phone { color: #334155; font-size: 0.95rem; }
    .call-request-modal .cr-panel { border: 1px solid #e2e8f0; border-radius: 0.5rem; background: #fff; padding: 1rem; height: 100%; }
    .call-request-modal .cr-label { color: #64748b; font-size: 0.75rem; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; margin-bottom: 0.5rem; }
    .call-request-modal .cr-value { color: #0f172a; font-weight: 600; }
    .call-request-modal .cr-secondary { color: #334155; }
    .call-request-modal .cr-meta { color: #64748b; font-size: 0.875rem; }
    .call-request-modal .cr-eta { margin-top: 0.75rem; padding-top: 0.75rem; border-top: 1px solid #e2e8f0; color: #0f172a; font-weight: 700; }
    .call-request-modal .cr-eta span { color: #2563eb; }
    .call-request-modal .cr-amount-row { color: #334155; }
    .call-request-modal .cr-amount-total { color: #0f172a; font-weight: 700; font-size: 1.05rem; }
    .call-request-modal .cr-items { border: 1px solid #e2e8f0; border-radius: 0.5rem; overflow: hidden; }
    .call-request-modal .cr-items-head { background: #f8fafc; color: #64748b; font-size: 0.75rem; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; padding: 0.65rem 1rem; border-bottom: 1px solid #e2e8f0; }
    .call-request-modal .cr-item { display: flex; justify-content: space-between; gap: 1rem; padding: 0.85rem 1rem; color: #0f172a; border-bottom: 1px solid #edf2f9; }
    .call-request-modal .cr-item:last-child { border-bottom: 0; }
    .call-request-modal .cr-item-name { font-weight: 600; }
    .call-request-modal .cr-item-extra { color: #64748b; font-size: 0.875rem; margin-top: 0.15rem; }
    .call-request-modal .cr-item-price { font-weight: 700; white-space: nowrap; }
    .call-request-modal .modal-footer { border-top: 1px solid #e2e8f0; }
</style>
<div class="call-requests-inbox">
    <div class="cr-list-wrap">
        <ul class="nav nav-tabs mb-3">
            @foreach (['pending' => translate('Pending'), 'accepted' => translate('Accepted'), 'rejected' => translate('Rejected')] as $tab => $label)
                <li class="nav-item">
                    @if ($embedded)
                        <button type="button" class="nav-link {{ $status === $tab ? 'active' : '' }}" data-cr-status="{{ $tab }}">
                            {{ $label }}
                            @if ($tab !== 'pending')
                                <span class="text-muted small font-weight-normal">{{ translate('today') }}</span>
                            @endif
                            <span class="badge badge-soft-{{ $tab === 'accepted' ? 'success' : ($tab === 'rejected' ? 'danger' : 'info') }} badge-pill ml-1">{{ $counts[$tab] }}</span>
                        </button>
                    @else
                        <a class="nav-link {{ $status === $tab ? 'active' : '' }}" href="{{ route('vendor.call-requests.index', ['status' => $tab]) }}">
                            {{ $label }}
                            @if ($tab !== 'pending')
                                <span class="text-muted small font-weight-normal">{{ translate('today') }}</span>
                            @endif
                            <span class="badge badge-soft-{{ $tab === 'accepted' ? 'success' : ($tab === 'rejected' ? 'danger' : 'info') }} badge-pill ml-1">{{ $counts[$tab] }}</span>
                        </a>
                    @endif
                </li>
            @endforeach
        </ul>

        <div class="card">
            <div class="card-body p-0">
                @if ($requests->isEmpty())
                    <p class="mb-0 p-4" style="color:#334155;">{{ translate('No :status requests for this branch.', ['status' => translate(ucfirst($status))]) }}</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-hover table-borderless mb-0 call-requests-table">
                            <thead>
                                <tr class="small">
                                    <th>#</th>
                                    @if ($status === 'accepted')
                                        <th>{{ translate('Order') }}</th>
                                        <th>{{ translate('Kitchen') }}</th>
                                    @endif
                                    <th>{{ translate('Time') }}</th>
                                    <th>{{ translate('Customer') }}</th>
                                    <th>{{ translate('phone') }}</th>
                                    <th>{{ translate('Order type') }}</th>
                                    <th>{{ translate('Zone') }}</th>
                                    <th>{{ translate('Quoted time') }}</th>
                                    <th class="text-right">{{ translate('messages.delivery_fee') }}</th>
                                    <th class="text-right">{{ translate('Items') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($requests as $item)
                                    <tr style="cursor:pointer"
                                        @if ($embedded) data-cr-open="{{ $item->id }}" @else data-toggle="modal" data-target="#call-request-modal-{{ $item->id }}" @endif>
                                        <td>{{ $item->id }}</td>
                                        @if ($status === 'accepted')
                                            <td onclick="event.stopPropagation();">
                                                @if ($item->order_id)
                                                    <a href="{{ route('vendor.order.details', ['id' => $item->order_id]) }}" class="call-request-order-link">#{{ optional($item->order)->order_serial ?: $item->order_id }}</a>
                                                @endif
                                            </td>
                                            <td>{{ $item->ready_at ? translate('Ready') : translate('Cooking') }}</td>
                                        @endif
                                        <td>{{ optional($item->created_at)->format('H:i') }}</td>
                                        <td class="font-weight-bold">{{ $item->customer_name }}</td>
                                        <td>{{ $item->customer_phone }}</td>
                                        <td>
                                            @if ($item->delivery_type === 'take_away')
                                                {{ translate('Take Away') }}
                                            @elseif ($item->delivery_type === 'dine_in')
                                                {{ translate('Dine In') }}
                                            @elseif ($item->delivery_type === 'delivery')
                                                {{ translate('Delivery') }}
                                            @endif
                                        </td>
                                        <td>{{ $item->delivery_type === 'delivery' ? $item->zone_name : '—' }}</td>
                                        <td>{{ (int) $item->customer_eta_minutes }} {{ translate('min') }}</td>
                                        <td class="text-right">{{ $item->delivery_type === 'delivery' ? \App\CentralLogics\Helpers::format_currency($item->delivery_fee) : '—' }}</td>
                                        <td class="text-right">{{ $item->details->count() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>

    @foreach ($requests as $item)
        @if ($embedded)
            <div class="cr-detail d-none call-request-modal" id="cr-detail-{{ $item->id }}">
                <button type="button" class="btn btn-white btn-sm mb-3 cr-back">{{ translate('Back to list') }}</button>
                <div class="modal-content border">
                    @include('vendor-views.call-requests._detail', ['item' => $item, 'embedded' => true])
                </div>
            </div>
        @else
            <div class="modal fade call-request-modal" id="call-request-modal-{{ $item->id }}" tabindex="-1" role="dialog" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
                    <div class="modal-content">
                        @include('vendor-views.call-requests._detail', ['item' => $item, 'embedded' => false])
                    </div>
                </div>
            </div>
        @endif
    @endforeach
</div>
<script>
    if (!window.callRequestInboxBound) {
        window.callRequestInboxBound = true;

        function showCallRequestActionBox(id, box) {
            $('#actions-' + id).addClass('d-none');
            $('#accept-box-' + id).addClass('d-none');
            $('#reject-box-' + id).addClass('d-none');
            $('#' + box + '-' + id).removeClass('d-none');
        }

        function showCallRequestActions(id) {
            $('#accept-box-' + id).addClass('d-none');
            $('#reject-box-' + id).addClass('d-none');
            $('#actions-' + id).removeClass('d-none');
        }

        $(document).on('click', '.call-request-accept-open', function () {
            showCallRequestActionBox($(this).data('id'), 'accept-box');
        });
        $(document).on('click', '.call-request-accept-cancel', function () {
            showCallRequestActions($(this).data('id'));
        });
        $(document).on('click', '.call-request-reject-open', function () {
            showCallRequestActionBox($(this).data('id'), 'reject-box');
        });
        $(document).on('click', '.call-request-reject-cancel', function () {
            showCallRequestActions($(this).data('id'));
        });
        $(document).on('click', '[data-cr-status]', function () {
            if (typeof loadCallRequestDialog === 'function') {
                loadCallRequestDialog($(this).data('cr-status'));
            }
        });
        $(document).on('click', 'tr[data-cr-open]', function (event) {
            if ($(event.target).closest('a, button').length) {
                return;
            }
            var root = $(this).closest('.call-requests-inbox');
            root.find('.cr-list-wrap').addClass('d-none');
            root.find('.cr-detail').addClass('d-none');
            root.find('#cr-detail-' + $(this).data('cr-open')).removeClass('d-none');
        });
        $(document).on('click', '.cr-back', function () {
            var root = $(this).closest('.call-requests-inbox');
            root.find('.cr-detail').addClass('d-none');
            root.find('.cr-list-wrap').removeClass('d-none');
        });
        $(document).on('submit', 'form.call-request-action', function (event) {
            if (!$(this).find('[name="embedded"]').length) {
                return;
            }
            event.preventDefault();
            var form = $(this);
            var button = form.find('[type="submit"]');
            button.prop('disabled', true);
            $.ajax({
                url: form.attr('action'),
                method: 'POST',
                data: form.serialize(),
                dataType: 'json',
                headers: { 'Accept': 'application/json' }
            }).done(function (data) {
                if (window.toastr) {
                    toastr.success(data.message || @json(translate('Saved.')));
                }
                if (typeof loadCallRequestDialog === 'function') {
                    loadCallRequestDialog((data && data.status) || 'pending');
                }
                if (typeof syncOrderList === 'function') {
                    syncOrderList();
                }
            }).fail(function (xhr) {
                button.prop('disabled', false);
                var message = (xhr.responseJSON && (xhr.responseJSON.message || (xhr.responseJSON.errors && Object.values(xhr.responseJSON.errors)[0][0]))) || @json(translate('The request could not be completed.'));
                if (window.toastr) {
                    toastr.error(message);
                }
            });
        });
    }
</script>
@if (!$embedded && $errors->has('reject_reason') && old('open_id'))
    <script>
        $(function () {
            var openId = @json((string) old('open_id'));
            $('#call-request-modal-' + openId).modal('show');
            $('#actions-' + openId).addClass('d-none');
            $('#reject-box-' + openId).removeClass('d-none');
        });
    </script>
@elseif (!$embedded && request()->query('open'))
    <script>
        $(function () {
            $('#call-request-modal-{{ request()->query('open') }}').modal('show');
        });
    </script>
@endif
