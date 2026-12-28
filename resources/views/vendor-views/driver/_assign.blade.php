<div class="p-3">
    <h5 class="mb-3">{{ $order->order_serial }}</h5>
    @if ($order->driver_employee_id)
        <div class="border rounded p-3 mb-3">
            <div class="text-muted small">{{ translate('Assigned to') }}</div>
            <strong>{{ $assignedName ?: translate('Driver') }}</strong>
            @if ($order->driver_handed_at)
                <span class="badge badge-soft-success ml-1">{{ translate('Handed over') }}</span>
            @elseif ($order->driver_picked_at)
                <span class="badge badge-soft-warning ml-1">{{ translate('Picked up') }}</span>
            @endif
        </div>
    @endif
    @if (!$order->driver_picked_at)
    @forelse ($drivers as $driver)
        <div class="d-flex justify-content-between align-items-center border-bottom py-2">
            <div>
                <strong>{{ $driver['name'] }}</strong>
                @if ($driver['busy'])
                    <span class="badge badge-soft-warning ml-1">{{ translate('Busy') }}</span>
                    <span class="text-muted small">{{ $driver['open_stops'] }} {{ translate('still to hand over') }}</span>
                @else
                    <span class="badge badge-soft-success ml-1">{{ translate('Available') }}</span>
                @endif
            </div>
            @if ((int) $order->driver_employee_id === (int) $driver['id'])
                <button type="button" class="btn btn-sm btn-secondary" disabled>{{ translate('Assigned') }}</button>
            @else
                <form method="post" action="{{ route('vendor.driver.assign', $order->id) }}">
                    @csrf
                    <input type="hidden" name="driver_id" value="{{ $driver['id'] }}">
                    <button type="submit" class="btn btn-sm btn--primary">{{ translate('Assign') }}</button>
                </form>
            @endif
        </div>
    @empty
        <p class="mb-0 text-muted">{{ translate('No driver is available.') }}</p>
    @endforelse
    @endif
</div>
