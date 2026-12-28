<?php

namespace App\Services;

use App\CentralLogics\Helpers;
use App\Models\CallCenterSetting;
use App\Models\Order;
use App\Models\OrderRequest;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class CallCenter
{
    public static function enabled(): bool
    {
        return (bool) config('callcenter.enabled');
    }

    public static function notifyBranch(int $restaurantId): void
    {
        if ($restaurantId < 1) {
            return;
        }

        try {
            event(new \App\Events\myevent('call_request', $restaurantId, null, null, null, null, null, 'call_request'));
        } catch (\Exception $exception) {
            info('Call request event error: ' . $exception->getMessage());
        }
    }

    /**
     * Request-only POS mode for vendor employees with the call_center module.
     * The restaurant owner login is never treated as a call-center agent.
     */
    public static function isAgent(): bool
    {
        if (!self::enabled() || !auth('vendor_employee')->check()) {
            return false;
        }

        return Helpers::employee_module_permission_check('call_center');
    }

    public static function branchSyncsToLive(): bool
    {
        return trim((string) config('services.live_server.url')) !== '';
    }

    public static function canSeeBranchInbox(): bool
    {
        if (!self::enabled() || self::isAgent()) {
            return false;
        }

        return Helpers::employee_module_permission_check('kitchen_orders')
            || Helpers::employee_module_permission_check('order');
    }

    public static function preparationMinutes(): int
    {
        return self::minutes('preparation_minutes', (int) config('callcenter.preparation_minutes', 20));
    }

    public static function handoverMinutes(): int
    {
        return self::minutes('handover_minutes', (int) config('callcenter.handover_minutes', 5));
    }

    public static function dayStartTime(): string
    {
        return self::clock('day_start_time', '00:00');
    }

    public static function dayEndTime(): string
    {
        return self::clock('day_end_time', '00:00');
    }

    public static function acceptedWindow(): array
    {
        $now = now();
        $start = self::dayStartTime();
        $end = self::dayEndTime();
        $startToday = self::atClock($now, $start);
        $endToday = self::atClock($now, $end);

        if ($start === '00:00' && $end === '00:00') {
            $from = $now->copy()->startOfDay();

            return [$from, $from->copy()->addDay()];
        }

        if ($endToday->lte($startToday)) {
            if ($now->gte($startToday)) {
                return [$startToday, $endToday->copy()->addDay()];
            }
            if ($now->lt($endToday)) {
                return [$startToday->copy()->subDay(), $endToday];
            }

            return [$startToday, $endToday->copy()->addDay()];
        }

        return [$startToday, $endToday];
    }

    public static function isValidPosPhone(?string $phone): bool
    {
        $value = preg_replace('/[^\d+]/', '', (string) $phone);
        $value = preg_replace('/(?!^)\+/', '', (string) $value);

        return (bool) preg_match('/^(?:(?:\+?968)?[79]\d{7}|00[1-9]\d{7,14})$/', (string) $value);
    }

    public static function whatsappDigits(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }
        if (preg_match('/^[79]\d{7}$/', $digits)) {
            return '968' . $digits;
        }

        return $digits;
    }

    public static function deliveryStatus(Order $order): string
    {
        if ($order->order_type !== 'delivery') {
            return '—';
        }
        if ($order->driver_handed_at) {
            return 'Handed over';
        }
        if ($order->driver_picked_at) {
            return 'Picked up';
        }
        if ($order->driver_employee_id) {
            return 'Assigned';
        }

        return 'Not assigned';
    }

    public static function deliveryStamp(Order $order): string
    {
        return ((int) $order->driver_employee_id) . '|' . (string) $order->driver_picked_at . '|' . (string) $order->driver_handed_at;
    }

    public static function pushBranchDay(int $branchId, string $ordersDate): bool
    {
        if (!self::branchSyncsToLive()) {
            return true;
        }

        try {
            $response = Http::timeout(config('services.live_server.timeout', 60))
                ->withToken(config('services.live_server.token'))
                ->acceptJson()
                ->withoutVerifying()
                ->retry(3, 1000)
                ->post(rtrim(config('services.live_server.url'), '/') . '/branch-day/close', [
                    'branch_id' => $branchId,
                    'orders_date' => $ordersDate,
                ]);
        } catch (\Throwable $exception) {
            return false;
        }

        $body = $response->json();

        return $response->successful() && is_array($body) && ($body['success'] ?? false) === true;
    }

    public static function rememberPendingDayClose(string $ordersDate): void
    {
        try {
            DB::table('call_center_settings')->updateOrInsert(
                ['setting_key' => 'pending_day_close'],
                ['setting_value' => $ordersDate, 'updated_at' => now()]
            );
        } catch (\Throwable $exception) {
        }
    }

    public static function pendingDayClose(): ?string
    {
        try {
            $value = DB::table('call_center_settings')->where('setting_key', 'pending_day_close')->value('setting_value');
        } catch (\Throwable $exception) {
            return null;
        }

        return $value ? (string) $value : null;
    }

    public static function clearPendingDayClose(): void
    {
        try {
            DB::table('call_center_settings')->where('setting_key', 'pending_day_close')->delete();
        } catch (\Throwable $exception) {
        }
    }

    public static function branchDayClosedOn(int $branchId): ?string
    {
        try {
            $value = DB::table('call_center_settings')->where('setting_key', 'branch_day_closed_' . $branchId)->value('setting_value');
        } catch (\Throwable $exception) {
            return null;
        }

        return $value ? (string) $value : null;
    }

    public static function rememberBranchDayClosed(int $branchId, string $ordersDate): void
    {
        try {
            DB::table('call_center_settings')->updateOrInsert(
                ['setting_key' => 'branch_day_closed_' . $branchId],
                ['setting_value' => $ordersDate, 'updated_at' => now()]
            );
        } catch (\Throwable $exception) {
        }
    }

    /**
     * Open kitchen work at a branch: orders waiting or cooking on the branch
     * business date, plus an accepted call request that has no kitchen order yet.
     * An accepted request that already created an order is counted once, as that order.
     * A delivery also carries its drive minutes so the driver queue can be timed.
     */
    public static function queueJobs(int $restaurantId): array
    {
        $jobs = [];
        $orderDate = DB::table('tbl_soft_branch')->where('branch_id', $restaurantId)->value('orders_date');
        if ($orderDate) {
            $orders = Order::query()
                ->where('restaurant_id', $restaurantId)
                ->where('order_date', $orderDate)
                ->whereIn('kitchen_status', ['pending', 'cooking'])
                ->orderBy('created_at')
                ->get(['id', 'order_type', 'created_at']);
            $orderIds = $orders->pluck('id')->filter()->all();
            $requests = $orderIds
                ? OrderRequest::query()->whereIn('order_id', $orderIds)->get(['order_id', 'zone_id', 'zone_delivery_minutes'])
                : collect();
            $byOrder = [];
            foreach ($requests as $request) {
                $byOrder[(string) $request->order_id] = $request;
            }
            foreach ($orders as $order) {
                $request = $byOrder[(string) $order->id] ?? null;
                $jobs[] = [
                    'at' => optional($order->created_at)->timestamp ?? 0,
                    'delivery' => $order->order_type === 'delivery',
                    'drive' => max(0, (int) ($request->zone_delivery_minutes ?? 0)),
                    'zone' => $request && $request->zone_id ? (string) $request->zone_id : null,
                    'cooked' => false,
                ];
            }

            $waiting = OrderRequest::query()
                ->where('restaurant_id', $restaurantId)
                ->where('status', 'accepted')
                ->where('delivery_type', 'delivery')
                ->whereNotNull('ready_at')
                ->whereNull('driver_picked_at')
                ->whereHas('order', function ($query) use ($orderDate) {
                    $query->where('order_date', $orderDate)->whereNull('driver_picked_at');
                })
                ->orderBy('ready_at')
                ->get(['zone_id', 'zone_delivery_minutes', 'ready_at']);
            foreach ($waiting as $request) {
                $jobs[] = [
                    'at' => optional($request->ready_at)->timestamp ?? 0,
                    'delivery' => true,
                    'drive' => max(0, (int) $request->zone_delivery_minutes),
                    'zone' => $request->zone_id ? (string) $request->zone_id : null,
                    'cooked' => true,
                ];
            }
        }

        $accepted = OrderRequest::query()
            ->where('restaurant_id', $restaurantId)
            ->where('status', 'accepted')
            ->whereNull('ready_at')
            ->whereNull('order_id')
            ->get(['delivery_type', 'zone_id', 'zone_delivery_minutes', 'accepted_at']);
        foreach ($accepted as $request) {
            $jobs[] = [
                'at' => optional($request->accepted_at)->timestamp ?? 0,
                'delivery' => $request->delivery_type === 'delivery',
                'drive' => max(0, (int) $request->zone_delivery_minutes),
                'zone' => $request->zone_id ? (string) $request->zone_id : null,
                'cooked' => false,
            ];
        }

        usort($jobs, function (array $left, array $right) {
            return $left['at'] <=> $right['at'];
        });

        return array_map(function (array $job) {
            return [
                'delivery' => $job['delivery'],
                'drive' => $job['drive'],
                'zone' => $job['zone'],
                'cooked' => !empty($job['cooked']),
            ];
        }, $jobs);
    }

    public static function driverFleet(int $restaurantId): array
    {
        return DriverDesk::fleet($restaurantId);
    }

    public static function queueSlots(int $restaurantId): int
    {
        return count(array_filter(self::queueJobs($restaurantId), function (array $job) {
            return empty($job['cooked']);
        }));
    }

    /**
     * Time told to the customer before a driver is assigned.
     * The kitchen prepares one order at a time. The quote uses the on-duty
     * driver who can deliver this order soonest. Same-zone orders still at
     * the branch share one trip. The drive back is not added to this customer.
     */
    public static function quote(int $zoneDeliveryMinutes, ?int $restaurantId = null, ?string $deliveryType = 'delivery', ?int $zoneId = null): array
    {
        $preparation = self::preparationMinutes();
        $handover = self::handoverMinutes();
        $zoneDeliveryMinutes = max(0, $zoneDeliveryMinutes);
        $delivery = ($deliveryType ?: 'delivery') === 'delivery';
        $jobs = $restaurantId ? self::queueJobs($restaurantId) : [];
        $fleet = $restaurantId ? self::driverFleet($restaurantId) : ['free_at' => [], 'on_duty' => 0];
        $plan = self::deliveryPlan($jobs, $preparation, $handover, $delivery, $zoneDeliveryMinutes, $zoneId ? (string) $zoneId : null, $fleet['free_at']);

        return [
            'preparation_minutes' => $preparation,
            'queue_slots' => count(array_filter($jobs, function (array $job) {
                return empty($job['cooked']);
            })),
            'delivery_ahead' => $plan['delivery_ahead'],
            'kitchen_minutes' => $plan['kitchen_minutes'],
            'driver_wait_minutes' => $plan['driver_wait_minutes'],
            'shared_orders' => $plan['shared_orders'],
            'zone_delivery_minutes' => $zoneDeliveryMinutes,
            'handover_minutes' => $delivery ? $handover : 0,
            'customer_eta_minutes' => $plan['customer_eta_minutes'],
            'driver_return_minutes' => $delivery ? $zoneDeliveryMinutes : 0,
            'drivers_on_duty' => (int) ($fleet['on_duty'] ?? 0),
        ];
    }

    private static function deliveryPlan(array $jobs, int $preparation, int $handover, bool $delivery, int $drive, ?string $zone, array $driverFreeAt = []): array
    {
        $kitchenMinutes = 0;
        $drops = [];
        foreach ($jobs as $index => $job) {
            $cooked = !empty($job['cooked']);
            if (!$cooked) {
                $kitchenMinutes += $preparation;
            }
            if (!$job['delivery']) {
                continue;
            }
            $drops[] = [
                'zone' => $job['zone'] ?: ('order-' . $index),
                'drive' => (int) $job['drive'],
                'ready' => $cooked ? 0 : $kitchenMinutes,
                'quote' => false,
            ];
        }

        $kitchenMinutes += $preparation;
        if ($delivery) {
            $drops[] = [
                'zone' => $zone ?: 'quote',
                'drive' => $drive,
                'ready' => $kitchenMinutes,
                'quote' => true,
            ];
        }

        $batches = [];
        foreach ($drops as $index => $drop) {
            $key = $drop['zone'];
            if (!isset($batches[$key])) {
                $batches[$key] = [
                    'drive' => $drop['drive'],
                    'ready' => $drop['ready'],
                    'drops' => [],
                ];
            }
            $batches[$key]['drive'] = max($batches[$key]['drive'], $drop['drive']);
            $batches[$key]['ready'] = max($batches[$key]['ready'], $drop['ready']);
            $batches[$key]['drops'][] = $drop;
            $batches[$key]['order'] = $batches[$key]['order'] ?? $index;
        }

        $batchList = array_values($batches);
        usort($batchList, function (array $left, array $right) {
            if ($left['ready'] === $right['ready']) {
                return $left['order'] <=> $right['order'];
            }
            return $left['ready'] <=> $right['ready'];
        });

        $noDriver = $driverFreeAt === [];
        $drivers = $noDriver ? [] : array_map('intval', $driverFreeAt);
        $customerEta = $kitchenMinutes;
        $driverWait = 0;
        $sharedOrders = 0;
        foreach ($batchList as $batch) {
            if ($noDriver) {
                $driverFree = 0;
                $depart = $batch['ready'];
            } else {
                $driverIndex = 0;
                foreach ($drivers as $index => $freeAt) {
                    if ($freeAt < $drivers[$driverIndex]) {
                        $driverIndex = $index;
                    }
                }
                $driverFree = $drivers[$driverIndex];
                $depart = max($driverFree, $batch['ready']);
                $drivers[$driverIndex] = $depart + ($batch['drive'] * 2) + ($handover * count($batch['drops']));
            }
            $count = count($batch['drops']);
            foreach ($batch['drops'] as $position => $drop) {
                if (!$drop['quote']) {
                    continue;
                }
                $sharedOrders = $count - 1;
                $driverWait = max(0, $driverFree - $kitchenMinutes);
                $customerEta = $depart + $batch['drive'] + ($handover * ($position + 1));
            }
        }

        return [
            'delivery_ahead' => count(array_filter($jobs, function (array $job) {
                return $job['delivery'];
            })),
            'kitchen_minutes' => $kitchenMinutes,
            'driver_wait_minutes' => $delivery ? $driverWait : 0,
            'shared_orders' => $delivery ? $sharedOrders : 0,
            'customer_eta_minutes' => $delivery ? $customerEta : $kitchenMinutes,
        ];
    }

    private static function minutes(string $key, int $default): int
    {
        $stored = CallCenterSetting::query()->where('setting_key', $key)->value('setting_value');
        if ($stored === null || $stored === '') {
            return $default;
        }

        return max(0, (int) $stored);
    }

    private static function clock(string $key, string $default): string
    {
        try {
            $stored = CallCenterSetting::query()->where('setting_key', $key)->value('setting_value');
        } catch (\Throwable $exception) {
            return $default;
        }
        if (!is_string($stored) || !preg_match('/^\d{2}:\d{2}$/', $stored)) {
            return $default;
        }

        return $stored;
    }

    private static function atClock(Carbon $now, string $clock): Carbon
    {
        $parts = explode(':', $clock);

        return $now->copy()->setTime((int) $parts[0], (int) ($parts[1] ?? 0), 0);
    }
}
