<?php

namespace App\Http\Controllers\Vendor;

use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderRequest;
use App\Services\CallCenter;
use App\Services\PosCartService;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CallRequestController extends Controller
{
    public function index(Request $request)
    {
        $this->assertBranchInbox();

        return view('vendor-views.call-requests.index', $this->inboxData($request->query('status', 'pending')));
    }

    public function feed(Request $request)
    {
        $this->assertBranchInbox();

        $status = $request->query('status', 'pending');
        $data = $this->inboxData($status);
        $data['embedded'] = true;

        return response()->json([
            'pending' => $data['counts']['pending'],
            'status' => $data['status'],
            'html' => view('vendor-views.call-requests._inbox', $data)->render(),
        ]);
    }

    public function show($id)
    {
        $this->assertBranchInbox();

        $orderRequest = $this->branchRequest($id);

        return redirect()->route('vendor.call-requests.index', [
            'status' => in_array($orderRequest->status, ['pending', 'accepted', 'rejected'], true)
                ? $orderRequest->status
                : 'pending',
            'open' => $orderRequest->id,
        ]);
    }

    public function accept($id)
    {
        $this->assertBranchInbox();

        $orderRequest = $this->branchRequest($id);
        $orderRequest->load('details');

        if ($orderRequest->status !== 'pending' || $orderRequest->order_id) {
            return $this->finishInbox(false, translate('This request can no longer be accepted.'), 'pending', $orderRequest->id);
        }

        try {
            [$cartItems, $partnerId] = $this->cartFromRequest($orderRequest);
        } catch (ValidationException $exception) {
            return $this->finishInbox(false, collect($exception->errors())->flatten()->first(), 'pending', $orderRequest->id);
        }

        if (count($cartItems) < 1) {
            return $this->finishInbox(false, translate('This request has no items.'), 'pending', $orderRequest->id);
        }

        $claimed = OrderRequest::query()
            ->whereKey($orderRequest->id)
            ->where('restaurant_id', $this->terminalBranchId())
            ->where('status', 'pending')
            ->whereNull('order_id')
            ->update([
                'status' => 'accepted',
                'accepted_at' => now(),
                'reject_reason' => null,
                'rejected_at' => null,
                'is_pushed' => 'Y',
                'updated_at' => now(),
            ]);

        if (!$claimed) {
            return $this->finishInbox(false, translate('This request can no longer be accepted.'), 'pending', $orderRequest->id);
        }

        $previousLastOrder = session('last_order');
        $savedCart = session()->get('cart');
        $savedAddress = session()->get('address');
        $savedEditing = session()->get('editing_order_id');
        $savedPartner = session()->get('current_partner_id');

        session()->forget('editing_order_id');
        session()->put('cart', collect($cartItems)->all());
        session()->put('address', [
            'contact_person_name' => $orderRequest->customer_name ?: $orderRequest->customer_phone,
            'contact_person_number' => $orderRequest->customer_phone,
            'address_type' => 'delivery',
            'address' => $orderRequest->address,
            'floor' => null,
            'road' => null,
            'house' => null,
            'delivery_fee' => (float) $orderRequest->delivery_fee,
            'distance' => 0,
            'longitude' => (string) ($orderRequest->longitude ?? ''),
            'latitude' => (string) ($orderRequest->latitude ?? ''),
            'customer_eta_minutes' => (int) $orderRequest->customer_eta_minutes,
        ]);
        if ($partnerId) {
            session()->put('current_partner_id', $partnerId);
        } else {
            session()->forget('current_partner_id');
        }

        // Reuse the live panel request/session so place_order runs exactly as POS does.
        $placeRequest = request();
        $placeRequest->merge([
            'order_draft' => 'draft',
            'delivery_type' => $orderRequest->delivery_type ?: 'delivery',
            'customer_name' => $orderRequest->customer_name ?: $orderRequest->customer_phone,
            'phone' => $orderRequest->customer_phone,
            'user_id' => $orderRequest->customer_id,
            'partner_id' => $partnerId,
            'order_notes' => 'Quoted time: ' . (int) $orderRequest->customer_eta_minutes . ' minutes',
        ]);

        app(POSController::class)->place_order($placeRequest);

        $orderId = session('last_order');
        $created = $orderId && (string) $orderId !== (string) $previousLastOrder;

        if (!$created) {
            OrderRequest::query()->whereKey($orderRequest->id)->update([
                'status' => 'pending',
                'accepted_at' => null,
                'order_id' => null,
                'is_pushed' => 'Y',
                'updated_at' => now(),
            ]);

            $this->restoreSessionCart($savedCart, $savedAddress, $savedEditing, $savedPartner);

            return $this->finishInbox(false, $this->placeOrderFailureMessage(), 'pending', $orderRequest->id);
        }

        $order = Order::query()->find($orderId);
        if ($order) {
            $order->call_center_order = 'Y';
            if ((int) $orderRequest->customer_eta_minutes > 0) {
                $order->processing_time = (int) $orderRequest->customer_eta_minutes;
            }
            $order->is_pushed = 'N';
            $order->save();
        }

        OrderRequest::query()->whereKey($orderRequest->id)->update([
            'status' => 'accepted',
            'accepted_at' => now(),
            'order_id' => $orderId,
            'reject_reason' => null,
            'rejected_at' => null,
            'is_pushed' => 'N',
            'updated_at' => now(),
        ]);

        $this->restoreSessionCart($savedCart, $savedAddress, $savedEditing, $savedPartner);

        CallCenter::notifyBranch($this->terminalBranchId());

        return $this->finishInbox(true, translate('Request accepted. Order sent to the kitchen.'), 'accepted');
    }

    public function reject(Request $request, $id)
    {
        $this->assertBranchInbox();

        $data = $request->validate([
            'reject_reason' => 'required|string|max:500',
        ]);

        $orderRequest = $this->branchRequest($id);
        if ($orderRequest->status !== 'pending') {
            return $this->finishInbox(false, translate('This request can no longer be rejected.'), 'pending', $orderRequest->id);
        }

        $orderRequest->update([
            'status' => 'rejected',
            'rejected_at' => now(),
            'reject_reason' => $data['reject_reason'],
            'accepted_at' => null,
            'is_pushed' => 'N',
        ]);

        CallCenter::notifyBranch($this->terminalBranchId());

        return $this->finishInbox(true, translate('Request rejected.'), 'rejected');
    }

    private function placeOrderFailureMessage(): string
    {
        $messages = session()->get('toastr::messages', []);
        if (is_array($messages)) {
            $last = end($messages);
            if (is_array($last) && !empty($last['message'])) {
                return $last['message'];
            }
        }

        return translate('Failed to place order.');
    }

    private function inboxData(string $status): array
    {
        if (!in_array($status, ['pending', 'accepted', 'rejected'], true)) {
            $status = 'pending';
        }

        $branchId = $this->terminalBranchId();
        [$dayStart, $dayEnd] = CallCenter::acceptedWindow();
        $requests = OrderRequest::query()
            ->with(['details', 'branch', 'order'])
            ->where('restaurant_id', $branchId)
            ->where('status', $status);
        $this->limitToDay($requests, $status, $dayStart, $dayEnd);
        $requests = $requests->orderBy('created_at', 'desc')->get();

        return [
            'requests' => $requests,
            'status' => $status,
            'embedded' => false,
            'counts' => [
                'pending' => OrderRequest::query()->where('restaurant_id', $branchId)->where('status', 'pending')->count(),
                'accepted' => $this->dayCount($branchId, 'accepted', $dayStart, $dayEnd),
                'rejected' => $this->dayCount($branchId, 'rejected', $dayStart, $dayEnd),
            ],
        ];
    }

    private function dayCount(int $branchId, string $status, $dayStart, $dayEnd): int
    {
        $query = OrderRequest::query()->where('restaurant_id', $branchId)->where('status', $status);
        $this->limitToDay($query, $status, $dayStart, $dayEnd);

        return $query->count();
    }

    private function limitToDay($query, string $status, $dayStart, $dayEnd): void
    {
        if ($status === 'accepted') {
            $query->where('accepted_at', '>=', $dayStart)->where('accepted_at', '<', $dayEnd);
        }
        if ($status === 'rejected') {
            $query->where('rejected_at', '>=', $dayStart)->where('rejected_at', '<', $dayEnd);
        }
    }

    private function finishInbox(bool $ok, string $message, string $status, $openId = null)
    {
        if (request()->expectsJson() || request()->boolean('embedded')) {
            return response()->json([
                'ok' => $ok,
                'message' => $message,
                'status' => $status,
                'open' => $openId,
            ], $ok ? 200 : 422);
        }

        if ($ok) {
            Toastr::success($message);
        } else {
            Toastr::error($message);
        }

        $params = ['status' => $status];
        if ($openId) {
            $params['open'] = $openId;
        }

        return redirect()->route('vendor.call-requests.index', $params);
    }

    private function terminalBranchId(): int
    {
        $branchId = (int) config('constants.branch_id');

        return $branchId > 0 ? $branchId : (int) Helpers::get_restaurant_id();
    }

    private function assertBranchInbox(): void
    {
        if (!CallCenter::canSeeBranchInbox()) {
            abort(403);
        }
    }

    private function branchRequest($id): OrderRequest
    {
        $orderRequest = OrderRequest::query()
            ->where('restaurant_id', $this->terminalBranchId())
            ->whereKey($id)
            ->first();

        if (!$orderRequest) {
            abort(404);
        }

        return $orderRequest;
    }

    /**
     * Rebuild a POS cart from the frozen request lines so place_order can run unchanged.
     *
     * @return array{0: array<int, array>, 1: mixed}
     */
    private function cartFromRequest(OrderRequest $orderRequest): array
    {
        $cartService = new PosCartService();
        $cartItems = [];
        $partnerId = null;

        foreach ($orderRequest->details as $detail) {
            $extras = $detail->extras();
            $variations = $this->decodeJson($detail->variation);
            $discount = (float) ($extras['discount'] ?? 0);
            $unitPrice = array_key_exists('unit_price', $extras)
                ? (float) $extras['unit_price']
                : ((float) $detail->price + $discount);

            $item = [
                'id' => $detail->food_id,
                'name' => $detail->food_name,
                'quantity' => max(1, (int) $detail->quantity),
                'price' => $unitPrice,
                'variation_price' => 0,
                'variant' => '',
                'variations' => $variations,
                'variation_option_ids' => $extras['variation_option_ids'] ?? '',
                'add_ons' => $extras['add_ons'] ?? [],
                'add_on_qtys' => $extras['add_on_qtys'] ?? [],
                'addon_price' => (float) ($extras['addon_price'] ?? 0),
                'discount' => $discount,
                'discountAmount' => $discount,
                'discountType' => 'amount',
                'discount_source' => $discount > 0 ? 'manual' : 'none',
                'details' => $detail->notes,
                'partner_id' => $extras['partner_id'] ?? null,
                'is_deleted' => 'N',
                'is_printed' => 0,
                'options_changed' => 0,
                'cancel_reason' => '',
                'cooking_status' => '',
                'cancel_text' => '',
                'payment_status' => 'unpaid',
                'pos_discount_type' => null,
            ];

            $cartItems[] = $cartService->prepareItem($item);

            if ($partnerId === null && !empty($extras['partner_id'])) {
                $partnerId = $extras['partner_id'];
            }
        }

        return [$cartItems, $partnerId];
    }

    private function decodeJson($raw): array
    {
        if (is_object($raw) && method_exists($raw, 'load')) {
            $raw = $raw->load();
        } elseif (is_resource($raw)) {
            $raw = stream_get_contents($raw);
        }

        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function restoreSessionCart($cart, $address, $editingOrderId, $partnerId): void
    {
        // place_order calls session_write_close() after a successful commit.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        if ($cart !== null) {
            session()->put('cart', $cart);
        } else {
            session()->forget('cart');
        }

        if ($address !== null) {
            session()->put('address', $address);
        } else {
            session()->forget('address');
        }

        if ($editingOrderId !== null) {
            session()->put('editing_order_id', $editingOrderId);
        } else {
            session()->forget('editing_order_id');
        }

        if ($partnerId !== null) {
            session()->put('current_partner_id', $partnerId);
        } else {
            session()->forget('current_partner_id');
        }
    }
}
