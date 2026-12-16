@forelse ($orders as $order)
    <div class="driver-order" data-order-id="{{ $order->id }}">
        @include('vendor-views.driver._order', ['order' => $order])
    </div>
@empty
    <p class="mb-0 text-muted">No delivery is assigned to you.</p>
@endforelse
