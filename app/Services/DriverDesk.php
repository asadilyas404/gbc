<?php

namespace App\Services;

use App\CentralLogics\Helpers;
use App\Models\EmployeeRole;
use App\Models\Order;
use App\Models\OrderRequest;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DriverDesk
{
    public static function isDriver(): bool
    {
        return auth('vendor_employee')->check()
            && Helpers::employee_module_permission_check('driver');
    }

    public static function setAvailability(int $userId, int $restaurantId, bool $available): void
    {
        $now = now();
        $flag = $available ? 'Y' : 'N';
        $existing = DB::table('driver_availability')->where('user_id', $userId)->first();
        if ($existing) {
            DB::table('driver_availability')->where('user_id', $userId)->update([
                'restaurant_id' => $restaurantId,
                'available' => $flag,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('driver_availability')->insert([
                'user_id' => $userId,
                'restaurant_id' => $restaurantId,
                'available' => $flag,
                'last_back_at' => null,
                'updated_at' => $now,
            ]);
        }

        DB::table('driver_availability_logs')->insert([
            'id' => CallCenterSchema::nextId('driver_avail_logs_seq'),
            'user_id' => $userId,
            'restaurant_id' => $restaurantId,
            'available' => $flag,
            'created_at' => $now,
        ]);
    }

    public static function closeDay(int $restaurantId): bool
    {
        try {
            $now = now();
            $ids = [];
            foreach (self::dutyRows($restaurantId) as $driver) {
                $ids[(string) $driver['id']] = $driver['id'];
            }
            foreach (DB::table('driver_availability')->where('restaurant_id', $restaurantId)->pluck('user_id') as $userId) {
                $ids[(string) $userId] = $userId;
            }
            foreach ($ids as $userId) {
                $existing = DB::table('driver_availability')->where('user_id', $userId)->first();
                if ($existing) {
                    DB::table('driver_availability')->where('user_id', $userId)->update([
                        'restaurant_id' => $restaurantId,
                        'available' => 'N',
                        'last_back_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    DB::table('driver_availability')->insert([
                        'user_id' => $userId,
                        'restaurant_id' => $restaurantId,
                        'available' => 'N',
                        'last_back_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
                DB::table('driver_availability_logs')->insert([
                    'id' => CallCenterSchema::nextId('driver_avail_logs_seq'),
                    'user_id' => $userId,
                    'restaurant_id' => $restaurantId,
                    'available' => 'N',
                    'created_at' => $now,
                ]);
            }

            return true;
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::error('Driver day close failed', [
                'restaurant_id' => $restaurantId,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    public static function onDuty(int $restaurantId): array
    {
        $drivers = self::dutyRows($restaurantId);
        $onDuty = array_values(array_filter($drivers, function (array $driver) {
            return $driver['available'];
        }));
        $ids = array_column($onDuty, 'id');
        $open = self::openOrders($restaurantId, $ids);
        $returnMinutes = self::returnMinutes($open);

        foreach ($onDuty as $index => $driver) {
            $mine = array_values(array_filter($open, function (array $order) use ($driver) {
                return $order['driver_id'] === $driver['id'] && self::inOpenTrip($order['picked_at'], $driver['last_back_at']);
            }));
            $waiting = 0;
            foreach ($mine as $order) {
                if (!$order['handed_at']) {
                    $waiting++;
                }
            }
            $onDuty[$index]['busy'] = $mine !== [];
            $onDuty[$index]['open_stops'] = $waiting;
            $onDuty[$index]['free_at'] = self::freeAtMinutes($mine, $returnMinutes);
        }

        usort($onDuty, function (array $left, array $right) {
            if ($left['busy'] === $right['busy']) {
                return strcmp($left['name'], $right['name']);
            }

            return $left['busy'] <=> $right['busy'];
        });

        return $onDuty;
    }

    public static function driverName(?int $userId): ?string
    {
        if (!$userId) {
            return null;
        }
        $name = DB::table('users')->where('id', $userId)->value('name');

        return $name ? trim((string) $name) : null;
    }

    public static function fleet(int $restaurantId): array
    {
        $drivers = self::onDuty($restaurantId);

        return [
            'free_at' => array_map(function (array $driver) {
                return (int) $driver['free_at'];
            }, $drivers),
            'on_duty' => count($drivers),
        ];
    }

    public static function fleetBranch(Order $order): int
    {
        $terminal = (int) config('constants.branch_id');
        if ($terminal > 0 && strtoupper(trim((string) $order->call_center_order)) === 'Y') {
            return $terminal;
        }

        return (int) $order->restaurant_id;
    }

    public static function assign(Order $order, int $driverId, int $actorId): string
    {
        $restaurantId = self::fleetBranch($order);
        $allowed = false;
        foreach (self::onDuty($restaurantId) as $driver) {
            if ($driver['id'] === $driverId) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            return 'That driver is not available.';
        }
        if ($order->order_type !== 'delivery' || in_array($order->order_status, ['canceled', 'failed', 'refunded'], true)) {
            return 'This order cannot be assigned.';
        }
        if ($order->driver_picked_at) {
            return 'This order has already been picked up.';
        }
        if ((int) $order->driver_employee_id === $driverId) {
            return 'This order is already assigned to that driver.';
        }

        $previous = $order->driver_employee_id ? (int) $order->driver_employee_id : null;
        $order->driver_employee_id = $driverId;
        $order->driver_assigned_at = now();
        $order->is_pushed = 'N';
        $order->save();
        self::logOrder($order->id, $restaurantId, $driverId, $previous, $actorId, $previous ? 'reassigned' : 'assigned');

        return '';
    }

    public static function pickUp(Order $order, int $actorId): string
    {
        if ((int) $order->driver_employee_id !== $actorId) {
            return 'This order is not assigned to you.';
        }
        if ($order->driver_picked_at) {
            return 'This order is already picked up.';
        }
        if ($order->kitchen_status !== 'ready' && $order->order_status !== 'ready') {
            return 'The kitchen has not marked this order ready.';
        }

        $order->driver_picked_at = now();
        $order->save();
        self::logOrder($order->id, (int) $order->restaurant_id, $actorId, null, $actorId, 'picked_up');

        return '';
    }

    public static function handOver(Order $order, int $actorId): string
    {
        if ((int) $order->driver_employee_id !== $actorId || !$order->driver_picked_at || $order->driver_handed_at) {
            return 'This order is not ready to hand over.';
        }

        $order->driver_handed_at = now();
        $order->save();
        self::logOrder($order->id, (int) $order->restaurant_id, $actorId, null, $actorId, 'handed_over');

        return '';
    }

    public static function back(int $userId, int $restaurantId): string
    {
        $row = DB::table('driver_availability')->where('user_id', $userId)->first();
        $lastBack = $row->last_back_at ?? null;
        $open = array_values(array_filter(self::openOrders($restaurantId, [$userId]), function (array $order) use ($lastBack) {
            return self::inOpenTrip($order['picked_at'], $lastBack);
        }));
        if ($open === []) {
            return 'You are already at the branch.';
        }
        foreach ($open as $order) {
            if (!$order['handed_at']) {
                return 'Hand over every stop before coming back.';
            }
        }

        $now = now();
        if ($row) {
            DB::table('driver_availability')->where('user_id', $userId)->update([
                'last_back_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('driver_availability')->insert([
                'user_id' => $userId,
                'restaurant_id' => $restaurantId,
                'available' => 'N',
                'last_back_at' => $now,
                'updated_at' => $now,
            ]);
        }
        self::logOrder(null, $restaurantId, $userId, null, $userId, 'back_at_branch');

        return '';
    }

    public static function branchOrderDate(int $restaurantId): ?string
    {
        $orderDate = DB::table('tbl_soft_branch')->where('branch_id', $restaurantId)->value('orders_date');
        if (!$orderDate) {
            return null;
        }

        return Carbon::parse($orderDate)->toDateString();
    }

    public static function myOrders(int $userId, int $restaurantId)
    {
        $orderDate = self::branchOrderDate($restaurantId);
        if (!$orderDate) {
            return collect();
        }

        $lastBack = DB::table('driver_availability')->where('user_id', $userId)->value('last_back_at');

        return Order::query()
            ->with(['callRequest.details', 'pos_details', 'customer'])
            ->where('restaurant_id', $restaurantId)
            ->where('driver_employee_id', $userId)
            ->where('order_type', 'delivery')
            ->whereDate('order_date', $orderDate)
            ->whereNotIn('order_status', ['canceled', 'failed', 'refunded'])
            ->orderBy('driver_picked_at')
            ->orderBy('id')
            ->get()
            ->filter(function (Order $order) use ($lastBack) {
                if (!$order->driver_picked_at) {
                    return true;
                }

                return self::inOpenTrip($order->driver_picked_at, $lastBack);
            })
            ->values();
    }

    public static function inOpenTrip($pickedAt, $lastBack): bool
    {
        if (!$pickedAt) {
            return false;
        }
        if (!$lastBack) {
            return true;
        }

        return Carbon::parse($pickedAt)->gt(Carbon::parse($lastBack));
    }

    private static function dutyRows(int $restaurantId): array
    {
        $roleIds = [];
        $roles = EmployeeRole::query()
            ->where(function ($query) use ($restaurantId) {
                $query->where('restaurant_id', $restaurantId)->orWhereNull('restaurant_id');
            })
            ->get(['id', 'modules']);
        foreach ($roles as $role) {
            $modules = json_decode((string) $role->modules, true);
            if (is_array($modules) && in_array('driver', $modules, true)) {
                $roleIds[] = $role->id;
            }
        }
        if ($roleIds === []) {
            return [];
        }

        $users = DB::table('users')
            ->where('restaurant_id', $restaurantId)
            ->where('status', 1)
            ->whereIn('employee_role_id', $roleIds)
            ->orderBy('name')
            ->get(['id', 'name']);
        if ($users->isEmpty()) {
            return [];
        }

        $availability = DB::table('driver_availability')
            ->whereIn('user_id', $users->pluck('id')->all())
            ->get()
            ->keyBy(function ($row) {
                return (string) $row->user_id;
            });

        $rows = [];
        foreach ($users as $user) {
            $duty = $availability[(string) $user->id] ?? null;
            $rows[] = [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'available' => $duty && strtoupper(trim((string) $duty->available)) === 'Y',
                'last_back_at' => $duty->last_back_at ?? null,
            ];
        }

        return $rows;
    }

    private static function openOrders(int $restaurantId, array $driverIds): array
    {
        if ($driverIds === []) {
            return [];
        }

        $orderDate = self::branchOrderDate($restaurantId);

        return Order::query()
            ->where('restaurant_id', $restaurantId)
            ->where('order_type', 'delivery')
            ->whereIn('driver_employee_id', $driverIds)
            ->whereNotNull('driver_picked_at')
            ->whereNotIn('order_status', ['canceled', 'failed', 'refunded'])
            ->when($orderDate, function ($query) use ($orderDate) {
                $query->whereDate('order_date', $orderDate);
            })
            ->get(['id', 'driver_employee_id', 'driver_picked_at', 'driver_handed_at'])
            ->map(function (Order $order) {
                return [
                    'id' => (int) $order->id,
                    'driver_id' => (int) $order->driver_employee_id,
                    'picked_at' => $order->driver_picked_at,
                    'handed_at' => $order->driver_handed_at,
                ];
            })
            ->all();
    }

    private static function returnMinutes(array $orders): array
    {
        $ids = array_column($orders, 'id');
        if ($ids === []) {
            return [];
        }

        $requests = OrderRequest::query()
            ->whereIn('order_id', $ids)
            ->get(['order_id', 'zone_id', 'driver_return_minutes', 'zone_delivery_minutes']);
        $minutes = [];
        foreach ($requests as $request) {
            $minutes[(string) $request->order_id] = [
                'zone' => $request->zone_id ? (string) $request->zone_id : ('order-' . $request->order_id),
                'drive' => max((int) $request->driver_return_minutes, (int) $request->zone_delivery_minutes),
            ];
        }

        return $minutes;
    }

    private static function freeAtMinutes(array $orders, array $returnMinutes): int
    {
        if ($orders === []) {
            return 0;
        }

        $returnDrive = 0;
        $zonesLeft = [];
        $stopsLeft = 0;
        foreach ($orders as $order) {
            $trip = $returnMinutes[(string) $order['id']] ?? ['zone' => 'order-' . $order['id'], 'drive' => 0];
            $drive = (int) $trip['drive'];
            $returnDrive = max($returnDrive, $drive);
            if ($order['handed_at']) {
                continue;
            }
            $stopsLeft++;
            $zone = (string) $trip['zone'];
            $zonesLeft[$zone] = max($zonesLeft[$zone] ?? 0, $drive);
        }

        return array_sum($zonesLeft) + ($stopsLeft * CallCenter::handoverMinutes()) + $returnDrive;
    }

    private static function logOrder($orderId, int $restaurantId, ?int $driverId, ?int $previousDriverId, ?int $actorId, string $action): void
    {
        DB::table('driver_order_logs')->insert([
            'id' => CallCenterSchema::nextId('driver_order_logs_seq'),
            'order_id' => $orderId,
            'restaurant_id' => $restaurantId,
            'driver_employee_id' => $driverId,
            'previous_driver_employee_id' => $previousDriverId,
            'actor_id' => $actorId,
            'action' => $action,
            'is_pushed' => in_array($action, ['assigned', 'reassigned'], true) ? 'N' : 'Y',
            'created_at' => now(),
        ]);
    }
}
