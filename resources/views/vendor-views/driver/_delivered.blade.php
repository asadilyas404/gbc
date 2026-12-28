@forelse ($delivered as $order)
    <div class="driver-order" data-order-id="{{ $order->id }}">
        @include('vendor-views.driver._order', ['order' => $order, 'history' => true, 'canAct' => false])
    </div>
@empty
    <p class="mb-0 text-muted">{{ translate('No delivered orders for this branch date.') }}</p>
@endforelse
