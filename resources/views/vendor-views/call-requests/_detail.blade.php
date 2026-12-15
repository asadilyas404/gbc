@php
    $collect = $item->details->sum(function ($detail) {
        return $detail->lineAmount();
    }) + (float) $item->delivery_fee;
    $embedded = $embedded ?? false;
@endphp
<div class="modal-header">
    <div>
        <h5 class="modal-title mb-1">#{{ $item->id }} · {{ $item->customer_name }}</h5>
        <div class="cr-phone">{{ $item->customer_phone }}</div>
    </div>
    <div class="d-flex align-items-start">
        @if ($item->status === 'pending')
            <span class="badge badge-soft-info mr-2">Pending</span>
        @elseif ($item->status === 'accepted')
            <span class="badge badge-soft-success mr-2">Accepted</span>
        @elseif ($item->status === 'rejected')
            <span class="badge badge-soft-danger mr-2">Rejected</span>
        @endif
        @unless ($embedded)
            <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
        @endunless
    </div>
</div>
<div class="modal-body">
    @if ($item->status === 'rejected' && $item->reject_reason)
        <div class="alert alert-soft-danger">Reject reason: {{ $item->reject_reason }}</div>
    @endif

    <div class="row mb-3">
        <div class="col-md-6 mb-3 mb-md-0">
            <div class="cr-panel">
                <div class="cr-label">Order details</div>
                <div class="cr-value mb-2">
                    @if ($item->delivery_type === 'take_away')
                        {{ translate('Take Away') }}
                    @elseif ($item->delivery_type === 'dine_in')
                        {{ translate('Dine In') }}
                    @elseif ($item->delivery_type === 'delivery')
                        {{ translate('Delivery') }}
                    @endif
                </div>
                @if ($item->delivery_type === 'delivery')
                    <div class="cr-secondary">{{ $item->address }}</div>
                    @if ($item->latitude && $item->longitude)
                        <div class="cr-meta mt-1">Map pin: {{ $item->latitude }}, {{ $item->longitude }}</div>
                    @endif
                @endif
                <div class="cr-secondary mt-2">{{ optional($item->branch)->branch_name }}</div>
                @if ($item->delivery_type === 'delivery')
                    <div class="cr-meta">Zone: {{ $item->zone_name }}</div>
                @endif
                <div class="cr-eta">Quoted time: <span>{{ (int) $item->customer_eta_minutes }} minutes</span></div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="cr-panel">
                <div class="cr-label">Payment</div>
                @if ($item->delivery_type === 'delivery')
                    <div class="d-flex justify-content-between cr-amount-row">
                        <span>{{ translate('messages.delivery_fee') }}</span>
                        <span>{{ \App\CentralLogics\Helpers::format_currency($item->delivery_fee) }}</span>
                    </div>
                @endif
                <div class="d-flex justify-content-between mt-2 cr-amount-total">
                    <span>Amount to collect</span>
                    <span>{{ \App\CentralLogics\Helpers::format_currency($collect) }}</span>
                </div>
                @if ($item->accepted_at)
                    <div class="cr-meta mt-3">Accepted at {{ $item->accepted_at->format('Y-m-d H:i') }}</div>
                @endif
                @if ($item->order_id)
                    <div class="cr-meta mt-1">
                        <a href="{{ route('vendor.order.details', ['id' => $item->order_id]) }}" class="call-request-order-link">Order #{{ optional($item->order)->order_serial ?: $item->order_id }}</a>
                    </div>
                @endif
                @if ($item->ready_at)
                    <div class="cr-meta mt-1">Ready at {{ $item->ready_at->format('Y-m-d H:i') }}</div>
                @endif
                @if ($item->rejected_at)
                    <div class="cr-meta mt-3">Rejected at {{ $item->rejected_at->format('Y-m-d H:i') }}</div>
                @endif
            </div>
        </div>
    </div>

    <div class="cr-items mb-3">
        <div class="cr-items-head">Items</div>
        @forelse ($item->details as $detail)
            <div class="cr-item">
                <div>
                    <div class="cr-item-name">{{ $detail->food_name }} × {{ (int) $detail->quantity }}</div>
                    @if ($detail->summaryText())
                        <div class="cr-item-extra">{{ $detail->summaryText() }}</div>
                    @endif
                    @if ($detail->notes)
                        <div class="cr-item-extra">{{ $detail->notes }}</div>
                    @endif
                </div>
                <div class="cr-item-price">{{ \App\CentralLogics\Helpers::format_currency($detail->lineAmount()) }}</div>
            </div>
        @empty
            <p class="cr-meta mb-0 p-3">No items.</p>
        @endforelse
    </div>

    @if ($item->status === 'pending')
        <div class="call-request-accept-box d-none" id="accept-box-{{ $item->id }}">
            <div class="cr-value mb-2">Accept this request?</div>
            <p class="cr-secondary mb-3">This will create an unpaid order and send it to the kitchen.</p>
            <div class="text-right">
                <button type="button" class="btn btn-white call-request-accept-cancel" data-id="{{ $item->id }}">Cancel</button>
                <form action="{{ route('vendor.call-requests.accept', $item->id) }}" method="post" class="d-inline call-request-action">
                    @csrf
                    @if ($embedded)
                        <input type="hidden" name="embedded" value="1">
                    @endif
                    <button type="submit" class="btn btn--primary">Confirm accept</button>
                </form>
            </div>
        </div>

        <div class="call-request-reject-box d-none" id="reject-box-{{ $item->id }}">
            <form action="{{ route('vendor.call-requests.reject', $item->id) }}" method="post" class="call-request-action">
                @csrf
                @if ($embedded)
                    <input type="hidden" name="embedded" value="1">
                @endif
                <input type="hidden" name="open_id" value="{{ $item->id }}">
                <label class="cr-value" for="reject_reason_{{ $item->id }}">Reject reason</label>
                <textarea name="reject_reason" id="reject_reason_{{ $item->id }}" class="form-control" rows="3" maxlength="500" required>{{ (string) old('open_id') === (string) $item->id ? old('reject_reason') : '' }}</textarea>
                @if ($errors->has('reject_reason') && (string) old('open_id') === (string) $item->id)
                    <div class="text-danger small mt-1">{{ $errors->first('reject_reason') }}</div>
                @endif
                <div class="mt-2 text-right">
                    <button type="button" class="btn btn-white call-request-reject-cancel" data-id="{{ $item->id }}">Cancel</button>
                    <button type="submit" class="btn btn-danger">Reject</button>
                </div>
            </form>
        </div>
    @endif
</div>
@if ($item->status === 'pending')
    <div class="modal-footer call-request-actions" id="actions-{{ $item->id }}">
        <button type="button" class="btn btn-outline-danger call-request-reject-open" data-id="{{ $item->id }}">Reject</button>
        <button type="button" class="btn btn--primary call-request-accept-open" data-id="{{ $item->id }}">Accept</button>
    </div>
@endif
