<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\CustomerAddress;
use App\Models\CustomerLocationRequest;
use App\Models\Restaurant;
use App\Models\WhatsappWebhookMessage;
use App\Services\WhatsappService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WhatsappWebhookController extends Controller
{
    public function verify(Request $request)
    {
        // PHP normalizes dotted query keys to underscores in some server
        // configurations, so accept both Meta's dotted names and normalized
        // equivalents.
        $mode = $request->query('hub.mode') ?: $request->query('hub_mode');
        $verifyToken = $request->query('hub.verify_token') ?: $request->query('hub_verify_token');
        $challenge = $request->query('hub.challenge') ?: $request->query('hub_challenge');

        if ($mode === 'subscribe'
            && hash_equals((string) config('whatsapp.verify_token'), (string) $verifyToken)) {
            return response($challenge, 200);
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $request, WhatsappService $whatsapp)
    {
        if (!$this->hasValidSignature($request)) {
            Log::warning('WhatsApp webhook signature rejected');
            return response()->json(['message' => 'Invalid webhook signature.'], 403);
        }

        Log::info('WhatsApp webhook received', [
            'entry_count' => count($request->input('entry', [])),
        ]);

        foreach ($request->input('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                foreach (data_get($change, 'value.messages', []) as $message) {
                    $this->processMessage($message, $whatsapp);
                }
            }
        }

        return response()->json(['received' => true]);
    }

    private function processMessage(array $message, WhatsappService $whatsapp): void
    {
        $providerMessageId = (string) ($message['id'] ?? '');
        if ($providerMessageId === '') {
            Log::warning('WhatsApp webhook message has no provider ID');
            return;
        }

        $messageType = (string) ($message['type'] ?? 'unknown');
        $contextId = (string) data_get($message, 'context.id', '');
        Log::info('WhatsApp inbound message received', [
            'provider_message_id' => $providerMessageId,
            'message_type' => $messageType,
            'has_context' => $contextId !== '',
        ]);

        $webhookMessage = WhatsappWebhookMessage::firstOrCreate(
            ['provider_message_id' => $providerMessageId],
            [
                'id' => (string) Str::uuid(),
                'phone_e164' => $message['from'] ?? null,
                'message_type' => $message['type'] ?? null,
                'payload' => json_encode($message),
                'status' => 'received',
            ]
        );

        if ($webhookMessage->wasRecentlyCreated === false && $webhookMessage->status === 'processed') {
            return;
        }

        try {
            if (!$contextId) {
                Log::warning('WhatsApp inbound message has no context ID', [
                    'provider_message_id' => $providerMessageId,
                    'message_type' => $messageType,
                ]);
                $this->markProcessed($webhookMessage);
                return;
            }

            $locationRequest = CustomerLocationRequest::where('outbound_message_id', $contextId)
                ->where('status', 'pending')
                ->first();

            if (!$locationRequest) {
                $pendingRequests = CustomerLocationRequest::whereIn(
                    'phone_e164',
                    $this->phoneVariants((string) ($message['from'] ?? ''))
                )
                    ->where('status', 'pending')
                    ->where(function ($query) {
                        $query->whereNull('expires_at')
                            ->orWhere('expires_at', '>', Carbon::now());
                    })
                    ->get();

                if ($pendingRequests->count() === 1) {
                    $locationRequest = $pendingRequests->first();
                    Log::warning('WhatsApp location request matched by phone fallback', [
                        'provider_message_id' => $providerMessageId,
                        'context_id' => $contextId,
                        'location_request_id' => (string) $locationRequest->id,
                    ]);
                }
            }

            if (!$locationRequest) {
                Log::warning('WhatsApp location request not matched', [
                    'provider_message_id' => $providerMessageId,
                    'context_id' => $contextId,
                    'pending_request_count' => isset($pendingRequests) ? $pendingRequests->count() : 0,
                ]);
                $this->markProcessed($webhookMessage);
                return;
            }

            if ($locationRequest->expires_at && $locationRequest->expires_at->isPast()) {
                $locationRequest->update(['status' => 'expired']);
                $this->markProcessed($webhookMessage);
                return;
            }

            $action = $this->resolveAction($message);
            Log::info('WhatsApp location action resolved', [
                'provider_message_id' => $providerMessageId,
                'context_id' => $contextId,
                'location_request_id' => (string) $locationRequest->id,
                'action' => $action,
            ]);
            if ($action === 'saved_locations') {
                $locations = CustomerAddress::whereIn('contact_person_number', $this->phoneVariants($locationRequest->phone_e164))
                    ->latest()
                    ->limit(9)
                    ->get();

                if ($locations->isEmpty()) {
                    $response = $whatsapp->sendNativeLocationRequestMessage($locationRequest->phone_e164, $locationRequest->locale);
                } else {
                    $response = $whatsapp->sendSavedLocationsListMessage($locationRequest->phone_e164, $locations, $locationRequest->locale);
                }

                $this->setOutboundMessageId($locationRequest, $response);
            } elseif ($action === 'select_on_map') {
                $response = $whatsapp->sendNativeLocationRequestMessage($locationRequest->phone_e164, $locationRequest->locale);
                $this->setOutboundMessageId($locationRequest, $response);
            } elseif (strpos($action, 'saved_location:') === 0) {
                $savedLocationId = substr($action, strlen('saved_location:'));
                $savedLocation = CustomerAddress::where('id', $savedLocationId)
                    ->whereIn('contact_person_number', $this->phoneVariants($locationRequest->phone_e164))
                    ->first();

                if ($savedLocation) {
                    $this->applySavedLocation($locationRequest, $savedLocation, $providerMessageId, $whatsapp);
                }
            } elseif ($message['type'] === 'location' && isset($message['location']['latitude'], $message['location']['longitude'])) {
                $this->applyIncomingLocation($locationRequest, $message['location'], $providerMessageId, $whatsapp);
            }

            $this->markProcessed($webhookMessage);
            Log::info('WhatsApp inbound message processed', [
                'provider_message_id' => $providerMessageId,
                'location_request_id' => (string) $locationRequest->id,
                'action' => $action,
            ]);
        } catch (\Throwable $exception) {
            Log::error('WhatsApp inbound message processing failed', [
                'provider_message_id' => $providerMessageId,
                'error' => $exception->getMessage(),
            ]);
            $webhookMessage->update([
                'status' => 'failed',
                'failure_reason' => $exception->getMessage(),
            ]);
            report($exception);
        }
    }

    private function resolveAction(array $message): string
    {
        if ($message['type'] === 'location') {
            return 'location';
        }

        if ($message['type'] === 'button') {
            $action = trim((string) ($message['button']['payload'] ?? $message['button']['text'] ?? ''));
            $normalized = strtolower($action);

            return [
                'saved locations' => 'saved_locations',
                'saved_location' => 'saved_locations',
                'saved' => 'saved_locations',
                'محفوظ' => 'saved_locations',
                'saved / محفوظ' => 'saved_locations',
                'select on map' => 'select_on_map',
                'select_on_map' => 'select_on_map',
                'map' => 'select_on_map',
                'الخريطة' => 'select_on_map',
                'map / الخريطة' => 'select_on_map',
            ][$normalized] ?? $action;
        }

        if ($message['type'] === 'interactive') {
            return (string) (
                data_get($message, 'interactive.button_reply.id')
                ?: data_get($message, 'interactive.list_reply.id')
                ?: ''
            );
        }

        return '';
    }

    private function applySavedLocation(
        CustomerLocationRequest $request,
        CustomerAddress $location,
        string $messageId,
        WhatsappService $whatsapp
    ): void
    {
        DB::transaction(function () use ($request, $location, $messageId) {
            $request->refresh();
            if ($request->status !== 'pending'
                || ($request->expires_at && $request->expires_at->isPast())) {
                if ($request->status === 'pending' && $request->expires_at && $request->expires_at->isPast()) {
                    $request->update(['status' => 'expired']);
                }
                return;
            }

            $request->update([
                'status' => 'received',
                'selected_location_id' => $location->id,
                'received_latitude' => $location->latitude,
                'received_longitude' => $location->longitude,
                'received_address' => $location->address,
                'received_label' => $location->label,
                'last_inbound_message_id' => $messageId,
            ]);

            $this->syncLocationToOrder($request, [
                'address' => $location->address,
                'longitude' => (string) $location->longitude,
                'latitude' => (string) $location->latitude,
                'location_label' => $location->label,
            ]);
        });

        $this->sendLocationConfirmation($request, $whatsapp);
    }

    private function applyIncomingLocation(
        CustomerLocationRequest $request,
        array $location,
        string $messageId,
        WhatsappService $whatsapp
    ): void
    {
        DB::transaction(function () use ($request, $location, $messageId) {
            $request->refresh();
            if ($request->status !== 'pending'
                || ($request->expires_at && $request->expires_at->isPast())) {
                if ($request->status === 'pending' && $request->expires_at && $request->expires_at->isPast()) {
                    $request->update(['status' => 'expired']);
                }
                return;
            }

            $savedLocation = $this->saveIncomingCustomerLocation($request, $location);
            $locationLabel = $savedLocation->label ?: 'Other';

            $request->update([
                'status' => 'received',
                'selected_location_id' => $savedLocation->id,
                'received_latitude' => (float) $location['latitude'],
                'received_longitude' => (float) $location['longitude'],
                'received_address' => $location['address'] ?? null,
                'received_label' => $locationLabel,
                'last_inbound_message_id' => $messageId,
            ]);

            $this->syncLocationToOrder($request, [
                'address' => $location['address'] ?? null,
                'longitude' => (string) $location['longitude'],
                'latitude' => (string) $location['latitude'],
                'location_label' => $locationLabel,
            ]);
        });

        $this->sendLocationConfirmation($request, $whatsapp);
    }

    private function sendLocationConfirmation(CustomerLocationRequest $request, WhatsappService $whatsapp): void
    {
        try {
            $whatsapp->sendLocationReceivedConfirmationMessage($request->phone_e164);
        } catch (\Throwable $exception) {
            Log::warning('WhatsApp location confirmation could not be sent', [
                'location_request_id' => (string) $request->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function saveIncomingCustomerLocation(CustomerLocationRequest $request, array $location): CustomerAddress
    {
        $latitude = (string) $location['latitude'];
        $longitude = (string) $location['longitude'];
        $phoneVariants = $this->phoneVariants($request->phone_e164);

        $existing = CustomerAddress::whereIn('contact_person_number', $phoneVariants)
            ->where('latitude', $latitude)
            ->where('longitude', $longitude)
            ->first();

        if ($existing) {
            return $existing;
        }

        $order = $request->order;
        $zoneId = $order ? $order->zone_id : Restaurant::where('id', $request->branch_id)->value('zone_id');
        if (!$zoneId) {
            throw new \RuntimeException('Cannot save WhatsApp location because no zone is available.');
        }

        $savedLocation = new CustomerAddress();
        $savedLocation->address_type = trim((string) ($location['name'] ?? '')) ?: 'Other';
        $savedLocation->contact_person_number = $request->phone_e164;
        $savedLocation->address = $location['address'] ?? null;
        $savedLocation->latitude = $latitude;
        $savedLocation->longitude = $longitude;
        $savedLocation->zone_id = $zoneId;
        $savedLocation->save();

        return $savedLocation;
    }

    private function syncLocationToOrder(CustomerLocationRequest $request, array $location): void
    {
        if (!$request->order_id) {
            return;
        }

        $order = $request->order;
        if (!$order) {
            return;
        }

        $existing = $order->delivery_address ? json_decode($order->delivery_address, true) : [];
        $order->delivery_address = json_encode(array_merge(is_array($existing) ? $existing : [], $location));
        $order->save();
    }

    private function setOutboundMessageId(CustomerLocationRequest $request, array $response): void
    {
        $messageId = data_get($response, 'messages.0.id');
        if ($messageId) {
            $request->update(['outbound_message_id' => $messageId]);
        }
    }

    private function markProcessed(WhatsappWebhookMessage $message): void
    {
        $message->update([
            'status' => 'processed',
            'processed_at' => Carbon::now(),
        ]);
    }

    private function hasValidSignature(Request $request): bool
    {
        $appSecret = (string) config('whatsapp.webhook_app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');

        if ($appSecret === '' || strpos($signature, 'sha256=') !== 0) {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret);
        return hash_equals($expected, $signature);
    }

    private function phoneVariants(string $phone): array
    {
        $digits = preg_replace('/\D+/', '', $phone);
        $variants = array_filter([$phone, $digits]);

        if (strpos($digits, '968') === 0 && strlen($digits) > 3) {
            $variants[] = substr($digits, 3);
        } elseif (preg_match('/^[79]\d{7}$/', $digits)) {
            $variants[] = '968' . $digits;
            $variants[] = '+968' . $digits;
        }

        return array_values(array_unique($variants));
    }
}
