@forelse ($orders as $order)
    <div class="driver-order" data-order-id="{{ $order->id }}">
        @include('vendor-views.driver._order', ['order' => $order, 'history' => false])
    </div>
@empty
    <p class="mb-0 text-muted">{{ translate('No delivery is assigned to you.') }}</p>
@endforelse
