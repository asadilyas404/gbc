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
@endphp
<div class="d-flex justify-content-between align-items-start border-bottom py-3">
    <div>
        <div>
            <strong>{{ $name ?: 'Customer' }}</strong>
            @if ($phone)
                · <a href="tel:{{ $phone }}">{{ $phone }}</a>
            @endif
            @if ($whatsapp)
                · <a class="btn btn-sm btn-success py-0 px-2" href="https://wa.me/{{ $whatsapp }}" target="_blank" rel="noopener">WhatsApp</a>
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
            · Collect {{ \App\CentralLogics\Helpers::format_currency($collect) }}
            @if ($lat && $lng)
                · <a href="https://www.google.com/maps?q={{ $lat }},{{ $lng }}" target="_blank" rel="noopener">Map</a>
            @endif
        </div>
        @if ($request)
            @foreach ($request->details as $detail)
                <div class="small">{{ (int) $detail->quantity }} × {{ $detail->food_name }}</div>
            @endforeach
        @endif
    </div>
    <div class="text-right ml-3">
        @if (!($canAct ?? true))
            @if ($order->driver_handed_at)
                <span class="badge badge-soft-success">Handed over</span>
            @elseif ($order->driver_picked_at)
                <span class="badge badge-soft-warning">Picked up</span>
            @elseif ($order->kitchen_status === 'ready' || $order->order_status === 'ready')
                <span class="badge badge-soft-info">Ready</span>
            @else
                <span class="badge badge-soft-warning">Cooking</span>
            @endif
        @elseif (!$order->driver_picked_at)
            @if ($order->kitchen_status === 'ready' || $order->order_status === 'ready')
                <form id="driver-pickup-{{ $order->id }}" method="post" action="{{ route('vendor.driver.pick-up', $order->id) }}">
                    @csrf
                    <button type="button" class="btn btn--primary form-alert" data-id="driver-pickup-{{ $order->id }}" data-message="Pick up this order?">Picked up</button>
                </form>
            @else
                <span class="badge badge-soft-warning">Cooking</span>
            @endif
        @elseif (!$order->driver_handed_at)
            <form id="driver-handover-{{ $order->id }}" method="post" action="{{ route('vendor.driver.hand-over', $order->id) }}">
                @csrf
                <button type="button" class="btn btn-outline-success form-alert" data-id="driver-handover-{{ $order->id }}" data-message="Hand this order to the customer?">Handed over</button>
            </form>
        @else
            <span class="badge badge-soft-success">Handed over</span>
        @endif
    </div>
</div>
