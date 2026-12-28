<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DriverDesk;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CallCenterSyncController extends Controller
{
    private const REQUEST_CURSOR = 'order_requests';

    private const DRIVER_CURSOR = 'driver_status';

    public function getRequests(Request $request)
    {
        $branchId = (int) $request->validate(['branch_id' => 'required|integer'])['branch_id'];
        $pendingIds = $this->idList($request->query('pending_ids'));
        $cursor = $this->cursor($branchId, self::REQUEST_CURSOR);

        $query = DB::connection('oracle')->table('order_requests')
            ->where(function ($inner) use ($branchId, $pendingIds, $cursor) {
                $inner->where(function ($pending) use ($branchId) {
                    $pending->where('restaurant_id', $branchId)->where('status', 'pending');
                });
                if ($pendingIds) {
                    $inner->orWhereIn('id', $pendingIds);
                }
                if ($cursor) {
                    $inner->orWhere(function ($changed) use ($branchId, $cursor) {
                        $changed->where('restaurant_id', $branchId)
                            ->where('updated_at', '>', $cursor->toDateTimeString());
                    });
                }
            });

        $requests = $query->orderBy('updated_at')->limit(200)->get()->map(function ($row) {
            return $this->record($row);
        })->all();
        $ids = array_column($requests, 'id');
        $details = $ids
            ? DB::connection('oracle')->table('order_request_details')->whereIn('order_request_id', $ids)->get()->map(function ($row) {
                return $this->record($row);
            })->all()
            : [];

        return response()->json([
            'success' => true,
            'requests' => $requests,
            'details' => $details,
            'day_start_time' => \App\Services\CallCenter::dayStartTime(),
            'day_end_time' => \App\Services\CallCenter::dayEndTime(),
            'cursor' => $this->latest($requests, 'updated_at'),
        ]);
    }

    public function updateRequestCursor(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'required|integer',
            'order_requests_last_synced_at' => 'required|string',
        ]);
        $this->storeCursor((int) $data['branch_id'], self::REQUEST_CURSOR, $data['order_requests_last_synced_at']);

        return response()->json(['success' => true]);
    }

    public function pushOutcome(Request $request)
    {
        $data = $request->validate([
            'requests' => 'required|array',
            'requests.*.id' => 'required',
            'requests.*.status' => 'required|in:accepted,rejected,cancelled',
        ]);

        $applied = [];
        $conflicts = [];
        foreach ($data['requests'] as $incoming) {
            $current = DB::connection('oracle')->table('order_requests')->where('id', $incoming['id'])->first();
            if (!$current) {
                $conflicts[] = ['id' => $incoming['id'], 'missing' => true];
                continue;
            }
            $currentRow = $this->record($current);
            if ($currentRow['status'] !== 'pending' && $currentRow['status'] !== $incoming['status']) {
                $conflicts[] = $currentRow;
                continue;
            }
            $fillOrder = $currentRow['status'] === $incoming['status'] && empty($currentRow['order_id']) && !empty($incoming['order_id']);
            if ($currentRow['status'] === 'pending' || $fillOrder) {
                DB::connection('oracle')->table('order_requests')->where('id', $incoming['id'])->update([
                    'status' => $incoming['status'],
                    'order_id' => $incoming['order_id'] ?? null,
                    'accepted_at' => $incoming['accepted_at'] ?? null,
                    'rejected_at' => $incoming['rejected_at'] ?? null,
                    'reject_reason' => $incoming['reject_reason'] ?? null,
                    'updated_at' => now(),
                ]);
            }
            $applied[] = $incoming['id'];
        }

        return response()->json([
            'success' => true,
            'applied' => $applied,
            'conflicts' => $conflicts,
        ]);
    }

    public function getDriverStatus(Request $request)
    {
        $branchId = (int) $request->validate(['branch_id' => 'required|integer'])['branch_id'];
        $cursor = $this->cursor($branchId, self::DRIVER_CURSOR);
        $since = $cursor ? $cursor->toDateTimeString() : Carbon::now()->subDays(2)->toDateTimeString();

        $availability = DB::connection('oracle')->table('driver_availability')
            ->where('restaurant_id', $branchId)
            ->when($cursor, function ($query) use ($since) {
                $query->where('updated_at', '>', $since);
            })
            ->get()->map(function ($row) {
                return $this->record($row);
            })->all();

        $orders = DB::connection('oracle')->table('orders')
            ->where('restaurant_id', $branchId)
            ->whereNotNull('driver_employee_id')
            ->where('updated_at', '>', $since)
            ->get(['id', 'driver_picked_at', 'driver_handed_at', 'updated_at'])
            ->map(function ($row) {
                return $this->record($row);
            })->all();

        $orderLogs = DB::connection('oracle')->table('driver_order_logs')
            ->where('restaurant_id', $branchId)
            ->whereIn('action', ['picked_up', 'handed_over', 'back_at_branch'])
            ->where('created_at', '>', $since)
            ->get()->map(function ($row) {
                return $this->record($row);
            })->all();

        $availabilityLogs = DB::connection('oracle')->table('driver_availability_logs')
            ->where('restaurant_id', $branchId)
            ->where('created_at', '>', $since)
            ->get()->map(function ($row) {
                return $this->record($row);
            })->all();

        $cursorValue = $this->latest(array_merge($availability, $orders), 'updated_at');
        $logCursor = $this->latest(array_merge($orderLogs, $availabilityLogs), 'created_at');
        if ($logCursor && (!$cursorValue || $logCursor > $cursorValue)) {
            $cursorValue = $logCursor;
        }

        return response()->json([
            'success' => true,
            'availability' => $availability,
            'orders' => $orders,
            'order_logs' => $orderLogs,
            'availability_logs' => $availabilityLogs,
            'cursor' => $cursorValue,
        ]);
    }

    public function updateDriverCursor(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'required|integer',
            'driver_status_last_synced_at' => 'required|string',
        ]);
        $this->storeCursor((int) $data['branch_id'], self::DRIVER_CURSOR, $data['driver_status_last_synced_at']);

        return response()->json(['success' => true]);
    }

    public function pushDriverLogs(Request $request)
    {
        $data = $request->validate([
            'logs' => 'required|array',
            'logs.*.id' => 'required',
        ]);
        $applied = [];
        foreach ($data['logs'] as $log) {
            $log = $this->only($log, ['id', 'order_id', 'restaurant_id', 'driver_employee_id', 'previous_driver_employee_id', 'actor_id', 'action', 'created_at']);
            $exists = DB::connection('oracle')->table('driver_order_logs')->where('id', $log['id'])->exists();
            if (!$exists) {
                $log['is_pushed'] = 'Y';
                DB::connection('oracle')->table('driver_order_logs')->insert($log);
            }
            $applied[] = $log['id'];
        }

        return response()->json(['success' => true, 'applied' => $applied]);
    }

    public function closeBranchDay(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'required|integer',
            'orders_date' => 'required|date',
        ]);
        $branchId = (int) $data['branch_id'];
        $newDate = Carbon::parse($data['orders_date'])->toDateString();
        $branch = DB::connection('oracle')->table('tbl_soft_branch')->where('branch_id', $branchId)->first();
        if (!$branch) {
            return response()->json(['success' => false, 'message' => 'Branch not found.'], 404);
        }

        $currentDate = $branch->orders_date ? Carbon::parse($branch->orders_date)->toDateString() : null;
        $dateChanged = $currentDate !== $newDate;
        if ($dateChanged) {
            DB::connection('oracle')->table('tbl_soft_branch')->where('branch_id', $branchId)->update([
                'orders_date' => Carbon::parse($newDate)->startOfDay(),
                'updated_at' => now(),
            ]);
        }
        if ($dateChanged || \App\Services\CallCenter::branchDayClosedOn($branchId) !== $newDate) {
            if (!DriverDesk::closeDay($branchId)) {
                return response()->json(['success' => false, 'message' => 'Drivers could not be closed.'], 500);
            }
            \App\Services\CallCenter::rememberBranchDayClosed($branchId, $newDate);
            if (\App\Services\CallCenter::branchDayClosedOn($branchId) !== $newDate) {
                return response()->json(['success' => false, 'message' => 'Drivers could not be closed.'], 500);
            }
        }

        return response()->json(['success' => true]);
    }

    private function idList($value): array
    {
        if (!$value) {
            return [];
        }
        $ids = array_filter(array_map('intval', explode(',', (string) $value)));

        return array_slice(array_values(array_unique($ids)), 0, 500);
    }

    private function cursor(int $branchId, string $entity): ?Carbon
    {
        $value = DB::connection('oracle')->table('branch_sync_state')
            ->where('restaurant_id', $branchId)
            ->where('entity_type', $entity)
            ->value('last_synced_at');
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Exception $exception) {
            Log::warning('Invalid call center sync cursor', ['entity' => $entity, 'value' => $value]);

            return null;
        }
    }

    private function storeCursor(int $branchId, string $entity, string $timestamp): void
    {
        $when = Carbon::parse($timestamp)->format('Y-m-d H:i:s');
        $query = DB::connection('oracle')->table('branch_sync_state')
            ->where('restaurant_id', $branchId)
            ->where('entity_type', $entity);
        $values = ['last_synced_at' => $when, 'updated_at' => now()];
        if ($query->exists()) {
            $query->update($values);

            return;
        }
        DB::connection('oracle')->table('branch_sync_state')->insert(array_merge($values, [
            'restaurant_id' => $branchId,
            'entity_type' => $entity,
            'created_at' => now(),
        ]));
    }

    private function latest(array $rows, string $column): ?string
    {
        $max = null;
        foreach ($rows as $row) {
            $value = $row[$column] ?? null;
            if (!$value) {
                continue;
            }
            if (!$max || $value > $max) {
                $max = $value;
            }
        }

        return $max;
    }

    private function record($row): array
    {
        $data = array_change_key_case((array) $row, CASE_LOWER);
        unset($data['rn']);
        foreach ($data as $key => $value) {
            if (is_resource($value)) {
                $data[$key] = stream_get_contents($value);
            } elseif ($value instanceof \DateTimeInterface) {
                $data[$key] = $value->format('Y-m-d H:i:s');
            }
        }

        return $data;
    }

    private function only(array $row, array $keys): array
    {
        $row = array_change_key_case($row, CASE_LOWER);

        return array_intersect_key($row, array_flip($keys));
    }
}
