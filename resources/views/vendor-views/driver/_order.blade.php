@php
    $request = $order->callRequest;
    $address = $request->address ?? null;
    $phone = $request->customer_phone ?? null;
    $name = $request->customer_name ?? null;
    $lat = $request->latitude ?? null;
    $lng = $request->longitude ?? null;
    if (!$name && $order->pos_details) {
        $name = $order->pos_details->customer_name;
        $phone = $phone ?: $order->pos_details->phone;
    }
    if (!$name && $order->customer) {
        $name = $order->customer->customer_name;
        $phone = $phone ?: $order->customer->customer_mobile_no;
    }
    if (!$address && $order->delivery_address) {
        $decoded = json_decode($order->delivery_address, true);
        if (is_array($decoded)) {
            $address = $decoded['address'] ?? null;
            $name = $name ?: ($decoded['contact_person_name'] ?? null);
            $phone = $phone ?: ($decoded['contact_person_number'] ?? null);
            $lat = $lat ?: ($decoded['latitude'] ?? null);
            $lng = $lng ?: ($decoded['longitude'] ?? null);
        }
    }
    $collect = $order->payment_status === 'paid' ? 0 : (float) $order->order_amount;
    $whatsapp = \App\Services\CallCenter::whatsappDigits($phone);
    $lines = \App\Services\DriverDesk::driverLines($order);
    $orderNote = \App\Services\DriverDesk::orderNote($order);
    $ready = $order->kitchen_status === 'ready' || $order->order_status === 'ready';
    $history = $history ?? false;
    $needsRecheck = !$history && \App\Services\DriverDesk::orderNeedsRecheck($order);
@endphp
<div class="d-flex justify-content-between align-items-start border-bottom py-3">
    <div>
        <div>
            @if ($needsRecheck)
                <span class="badge badge-soft-danger driver-order-updated mr-1" title="{{ translate('This order was updated. Check the details.') }}">{{ translate('Updated') }}</span>
            @endif
            <strong>{{ $name ?: translate('Customer') }}</strong>
            @if ($phone)
                · <a href="tel:{{ $phone }}">{{ $phone }}</a>
            @endif
            @if ($whatsapp)
                · <a class="btn btn-sm btn-success py-0 px-2" href="https://wa.me/{{ $whatsapp }}" target="_blank" rel="noopener">{{ translate('WhatsApp') }}</a>
            @endif
        </div>
        @if ($address)
            <div class="text-muted">{{ $address }}</div>
        @endif
        <div class="small mt-1">
            <a href="{{ route('vendor.order.details', $order->id) }}">{{ $order->order_serial }}</a>
            @if ($request && $request->zone_name)
                · {{ $request->zone_name }}
            @endif
            · {{ translate('Collect') }} {{ \App\CentralLogics\Helpers::format_currency($collect) }}
            @if ($lat && $lng)
                · <a href="https://www.google.com/maps?q={{ $lat }},{{ $lng }}" target="_blank" rel="noopener">{{ translate('Map') }}</a>
            @endif
        </div>
        @foreach ($lines as $line)
            <div class="small">{{ $line['quantity'] }} × {{ $line['name'] }}</div>
            @if ($line['extra'] !== '')
                <div class="small text-muted">{{ $line['extra'] }}</div>
            @endif
            @if ($line['note'] !== '')
                <div class="small text-muted">{{ $line['note'] }}</div>
            @endif
        @endforeach
        @if ($orderNote !== '')
            <div class="small mt-1"><strong>{{ translate('Order Notes') }}:</strong> {{ $orderNote }}</div>
        @endif
    </div>
    <div class="text-right ml-3">
        @if ($order->driver_handed_at)
            <span class="badge badge-soft-success">{{ translate('Handed over') }}</span>
        @elseif ($order->driver_picked_at)
            <span class="badge badge-soft-warning">{{ translate('Picked up') }}</span>
        @elseif ($ready)
            <span class="badge badge-soft-info">{{ translate('Ready') }}</span>
        @else
            <span class="badge badge-soft-warning">{{ translate('Cooking') }}</span>
        @endif
        @if (!$history && ($canAct ?? true))
            @if (!$order->driver_picked_at && $ready)
                <form id="driver-pickup-{{ $order->id }}" method="post" action="{{ route('vendor.driver.pick-up', $order->id) }}" class="mt-2">
                    @csrf
                    <button type="button" class="btn btn--primary form-alert" data-id="driver-pickup-{{ $order->id }}" data-message="{{ translate('Pick up this order?') }}">{{ translate('Pick up') }}</button>
                </form>
            @elseif ($order->driver_picked_at && !$order->driver_handed_at)
                <form id="driver-handover-{{ $order->id }}" method="post" action="{{ route('vendor.driver.hand-over', $order->id) }}" class="mt-2">
                    @csrf
                    <button type="button" class="btn btn-outline-success form-alert" data-id="driver-handover-{{ $order->id }}" data-message="{{ translate('Hand this order to the customer?') }}">{{ translate('Hand over') }}</button>
                </form>
            @endif
        @endif
    </div>
</div>
