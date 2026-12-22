<?php

namespace App\Http\Controllers\Vendor;

use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Models\CustomerAddress;
use App\Models\CustomerLocationRequest;
use App\Models\SaleCustomer;
use App\Models\Order;
use App\Services\WhatsappService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LocationRequestController extends Controller
{
    public function store(Request $request, WhatsappService $whatsapp)
    {
        $data = $request->validate([
            'customer_id' => 'required|string|max:64',
            'phone' => 'required|string|max:40',
            'draft_context_id' => 'required|string|min:16|max:64',
            'locale' => 'nullable|string|in:en,ar,en_US',
        ]);

        $branchId = (int) (config('constants.branch_id') ?: Helpers::get_restaurant_id());
        $customer = SaleCustomer::where('customer_id', $data['customer_id'])->first();

        if (!$customer || trim((string) $customer->customer_mobile_no) !== trim($data['phone'])) {
            return response()->json([
                'message' => 'The selected customer and phone number do not match.',
            ], 422);
        }

        try {
            $phone = $whatsapp->formatPhoneNumber($data['phone']);
        } catch (\Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $editingOrderId = session('editing_order_id');
        if ($editingOrderId) {
            $orderExists = Order::where('id', $editingOrderId)
                ->where('restaurant_id', Helpers::get_restaurant_id())
                ->exists();

            if (!$orderExists) {
                return response()->json(['message' => 'The draft order is no longer available.'], 409);
            }
        }

        $now = Carbon::now();
        $expiresAt = $now->copy()->addMinutes(max(1, (int) config('whatsapp.location_request_expiry_minutes', 30)));

        DB::beginTransaction();
        try {
            CustomerLocationRequest::where('branch_id', $branchId)
                ->where('draft_context_id', $data['draft_context_id'])
                ->whereIn('status', ['pending'])
                ->update([
                    'status' => 'superseded',
                    'superseded_at' => $now,
                    'updated_at' => $now,
                ]);

            $locationRequest = CustomerLocationRequest::create([
                'id' => (string) Str::uuid(),
                'branch_id' => $branchId,
                'customer_id' => (string) $customer->customer_id,
                'phone_e164' => $phone,
                'order_id' => $editingOrderId ?: null,
                'draft_context_id' => $data['draft_context_id'],
                'status' => 'pending',
                'locale' => strtolower(substr($data['locale'] ?? 'en', 0, 2)) === 'ar' ? 'ar' : 'en',
                'expires_at' => $expiresAt,
                'attempt_count' => 1,
                'created_by' => (string) (auth('vendor')->id() ?? auth('vendor_employee')->id() ?? ''),
            ]);

            DB::commit();
            session()->put('pos_location_request_id', $locationRequest->id);
        } catch (\Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }

        try {
            $response = $whatsapp->sendLocationRequestMessage($phone, $locationRequest->locale);
            $messageId = data_get($response, 'messages.0.id');

            if (empty($messageId)) {
                throw new \RuntimeException('WhatsApp accepted the request without returning a message ID.');
            }

            $locationRequest->update([
                'outbound_message_id' => $messageId,
            ]);
        } catch (\Throwable $exception) {
            $locationRequest->update([
                'status' => 'failed',
                'failure_reason' => $exception->getMessage(),
            ]);

            Log::error('WhatsApp location request send failed', [
                'request_id' => $locationRequest->id,
                'branch_id' => $locationRequest->branch_id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'WhatsApp location request could not be sent.',
                'request_id' => $locationRequest->id,
                'status' => 'failed',
            ], 502);
        }

        return response()->json([
            'request_id' => $locationRequest->id,
            'status' => $locationRequest->status,
            'expires_at' => optional($locationRequest->expires_at)->toIso8601String(),
        ], 201);
    }

    public function status(string $locationRequestId)
    {
        $branchId = (int) (config('constants.branch_id') ?: Helpers::get_restaurant_id());
        $locationRequest = CustomerLocationRequest::where('id', $locationRequestId)
            ->where('branch_id', $branchId)
            ->firstOrFail();

        if ($locationRequest->status === 'pending'
            && $locationRequest->expires_at
            && $locationRequest->expires_at->isPast()) {
            $locationRequest->update(['status' => 'expired']);
            $locationRequest->refresh();
        }

        return response()->json([
            'request_id' => $locationRequest->id,
            'status' => $locationRequest->status,
            'expires_at' => optional($locationRequest->expires_at)->toIso8601String(),
            'location' => $locationRequest->status === 'received' ? [
                'label' => $locationRequest->received_label,
                'address' => $locationRequest->received_address,
                'latitude' => $locationRequest->received_latitude,
                'longitude' => $locationRequest->received_longitude,
            ] : null,
        ]);
    }

    public function addresses(Request $request)
    {
        $data = $request->validate([
            'phone' => 'required|string|max:40',
        ]);

        $locations = CustomerAddress::query()
            ->whereIn('contact_person_number', $this->phoneVariants($data['phone']))
            ->latest()
            ->limit(20)
            ->get()
            ->map(function (CustomerAddress $location) {
                $category = trim((string) ($location->address_category ?? ''));

                return [
                    'id' => (string) $location->id,
                    'label' => $location->label,
                    'address' => $location->address,
                    'latitude' => $location->latitude,
                    'longitude' => $location->longitude,
                    'category' => in_array($category, ['Home', 'Office', 'Other'], true) ? $category : 'Other',
                ];
            })
            ->values();

        return response()->json([
            'locations' => $locations,
        ]);
    }

    public function category(Request $request)
    {
        $data = $request->validate([
            'id' => 'required',
            'category' => 'required|in:Home,Office,Other',
        ]);

        $location = CustomerAddress::query()->find($data['id']);
        if (!$location) {
            return response()->json(['message' => 'Address not found.'], 404);
        }

        $location->address_category = $data['category'];
        $location->save();

        return response()->json([
            'id' => (string) $location->id,
            'category' => $location->address_category,
        ]);
    }

    private function phoneVariants(string $phone): array
    {
        $digits = preg_replace('/\D+/', '', $phone);
        $variants = array_filter([$phone, $digits]);

        if (strpos($digits, '968') === 0 && strlen($digits) > 3) {
            $variants[] = substr($digits, 3);
            $variants[] = '+' . $digits;
        } elseif (preg_match('/^[79]\d{7}$/', $digits)) {
            $variants[] = '968' . $digits;
            $variants[] = '+968' . $digits;
        }

        return array_values(array_unique($variants));
    }
}
