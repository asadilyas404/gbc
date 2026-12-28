<?php

namespace App\Jobs;

use App\Services\CallCenter;
use App\Services\CallCenterSchema;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncCallCenterJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle()
    {
        if (!CallCenter::branchSyncsToLive()) {
            return;
        }

        $branchId = (int) config('constants.branch_id');
        if ($branchId < 1) {
            Log::warning('SyncCallCenterJob halted: branch id missing');

            return;
        }

        $this->pushBranchDay($branchId);
        $this->pullRequests($branchId);
        $this->pushOutcomes($branchId);
        $this->pullDriverStatus($branchId);
        $this->pushAssignmentLogs($branchId);
    }

    private function pushBranchDay(int $branchId): void
    {
        $pending = CallCenter::pendingDayClose();
        $current = DB::connection('oracle')->table('tbl_soft_branch')->where('branch_id', $branchId)->value('orders_date');
        $ordersDate = $pending ?: ($current ? \Carbon\Carbon::parse($current)->toDateString() : null);
        if (!$ordersDate) {
            return;
        }
        if (CallCenter::pushBranchDay($branchId, $ordersDate)) {
            CallCenter::clearPendingDayClose();
        } elseif (!$pending) {
            CallCenter::rememberPendingDayClose($ordersDate);
        }
    }

    private function applyDayWindow(array $response): void
    {
        foreach (['day_start_time', 'day_end_time'] as $key) {
            $value = substr((string) ($response[$key] ?? ''), 0, 5);
            if (!preg_match('/^\d{2}:\d{2}$/', $value)) {
                continue;
            }
            DB::connection('oracle')->table('call_center_settings')->updateOrInsert(
                ['setting_key' => $key],
                ['setting_value' => $value, 'updated_at' => now()]
            );
        }
    }

    private function pullRequests(int $branchId): void
    {
        $pendingIds = DB::connection('oracle')->table('order_requests')
            ->where('restaurant_id', $branchId)
            ->where('status', 'pending')
            ->pluck('id')
            ->implode(',');

        $response = $this->send('get', '/call-requests/get-data', [
            'branch_id' => $branchId,
            'pending_ids' => $pendingIds,
        ]);
        if (!$response) {
            return;
        }

        $this->applyDayWindow($response);
        $requests = $response['requests'] ?? [];
        $details = [];
        foreach ($response['details'] ?? [] as $detail) {
            $details[(string) $detail['order_request_id']][] = $detail;
        }

        $receivedNewRequest = false;
        foreach ($requests as $request) {
            $receivedNewRequest = $this->applyRequest(
                $request,
                $details[(string) $request['id']] ?? [],
                $branchId
            ) || $receivedNewRequest;
        }

        if ($receivedNewRequest) {
            CallCenter::notifyBranch($branchId);
        }

        if (!empty($response['cursor'])) {
            $this->send('post', '/call-requests/update-sync-state', [
                'branch_id' => $branchId,
                'order_requests_last_synced_at' => $response['cursor'],
            ]);
        }
    }

    private function applyRequest(array $request, array $details, int $branchId): bool
    {
        $local = DB::connection('oracle')->table('order_requests')->where('id', $request['id'])->first();
        if ($local && in_array(trim((string) $local->status), ['accepted', 'rejected'], true)) {
            if ($this->sameMoment($local->created_at, $request['created_at'] ?? null)) {
                return false;
            }
            $this->moveAside($local);
            $local = null;
        }

        $isNewRequest = $local === null;

        if ((int) $request['restaurant_id'] !== $branchId) {
            if ($local && $local->status === 'pending') {
                DB::connection('oracle')->table('order_request_details')->where('order_request_id', $request['id'])->delete();
                DB::connection('oracle')->table('order_requests')->where('id', $request['id'])->delete();
            }

            return false;
        }

        $row = $this->only($request, [
            'id', 'customer_name', 'customer_phone', 'address', 'latitude', 'longitude', 'restaurant_id',
            'zone_id', 'zone_name', 'preparation_minutes', 'zone_delivery_minutes', 'handover_minutes',
            'customer_eta_minutes', 'driver_return_minutes', 'delivery_fee', 'delivery_type', 'status',
            'reject_reason', 'agent_user_id', 'customer_id', 'order_id', 'accepted_at', 'rejected_at',
            'ready_at', 'created_at', 'updated_at',
        ]);
        $row['is_pushed'] = 'Y';

        if ($local) {
            $id = $row['id'];
            unset($row['id']);
            DB::connection('oracle')->table('order_requests')->where('id', $id)->update($row);
            DB::connection('oracle')->table('order_request_details')->where('order_request_id', $id)->delete();
        } else {
            DB::connection('oracle')->table('order_requests')->insert($row);
        }

        foreach ($details as $detail) {
            $detailRow = $this->only($detail, [
                'id', 'order_request_id', 'food_id', 'food_name', 'quantity', 'price', 'variation',
                'add_ons', 'notes', 'created_at', 'updated_at',
            ]);
            if (empty($detailRow['id'])) {
                continue;
            }
            $existing = DB::connection('oracle')->table('order_request_details')->where('id', $detailRow['id'])->first();
            if ($existing && (string) $existing->order_request_id !== (string) $request['id']) {
                DB::connection('oracle')->table('order_request_details')->where('id', $existing->id)->update([
                    'id' => CallCenterSchema::nextId('order_req_details_seq'),
                ]);
                $existing = null;
            }
            if ($existing) {
                continue;
            }
            DB::connection('oracle')->table('order_request_details')->insert($detailRow);
        }

        return $isNewRequest;
    }

    private function pushOutcomes(int $branchId): void
    {
        $rows = DB::connection('oracle')->table('order_requests')
            ->where('restaurant_id', $branchId)
            ->whereIn('status', ['accepted', 'rejected', 'cancelled'])
            ->where(function ($query) {
                $query->where('is_pushed', '!=', 'Y')->orWhereNull('is_pushed');
            })
            ->limit(100)
            ->get();
        if ($rows->isEmpty()) {
            return;
        }

        $payload = $rows->map(function ($row) {
            return [
                'id' => $row->id,
                'status' => $row->status,
                'order_id' => $row->order_id,
                'accepted_at' => $this->stamp($row->accepted_at),
                'rejected_at' => $this->stamp($row->rejected_at),
                'reject_reason' => $row->reject_reason,
            ];
        })->all();

        $response = $this->send('post', '/call-requests/push-outcome', ['requests' => $payload]);
        if (!$response) {
            return;
        }

        $applied = $response['applied'] ?? [];
        if ($applied) {
            DB::connection('oracle')->table('order_requests')->whereIn('id', $applied)->update(['is_pushed' => 'Y']);
        }

        foreach ($response['conflicts'] ?? [] as $conflict) {
            $this->applyConflict($conflict);
        }
    }

    private function applyConflict(array $live): void
    {
        if (!empty($live['missing']) || empty($live['id'])) {
            if (!empty($live['id'])) {
                DB::connection('oracle')->table('order_requests')->where('id', $live['id'])->update(['is_pushed' => 'Y']);
            }

            return;
        }

        $local = DB::connection('oracle')->table('order_requests')->where('id', $live['id'])->first();
        if (!$local) {
            return;
        }

        if ($local->order_id) {
            $order = DB::connection('oracle')->table('orders')->where('id', $local->order_id)->first();
            if ($order && empty($order->driver_picked_at)) {
                DB::connection('oracle')->table('orders')->where('id', $local->order_id)->update([
                    'order_status' => 'canceled',
                    'kitchen_status' => 'canceled',
                    'is_pushed' => 'N',
                    'updated_at' => now(),
                ]);
            } else {
                Log::warning('Call center sync left a local order in place after a live conflict', [
                    'request_id' => $live['id'],
                    'order_id' => $local->order_id,
                ]);
            }
        }

        DB::connection('oracle')->table('order_requests')->where('id', $live['id'])->update([
            'status' => $live['status'] ?? $local->status,
            'restaurant_id' => $live['restaurant_id'] ?? $local->restaurant_id,
            'order_id' => $live['order_id'] ?? null,
            'accepted_at' => $live['accepted_at'] ?? null,
            'rejected_at' => $live['rejected_at'] ?? null,
            'reject_reason' => $live['reject_reason'] ?? null,
            'is_pushed' => 'Y',
            'updated_at' => now(),
        ]);
    }

    private function pullDriverStatus(int $branchId): void
    {
        $response = $this->send('get', '/driver-status/get-data', ['branch_id' => $branchId]);
        if (!$response) {
            return;
        }

        foreach ($response['availability'] ?? [] as $row) {
            $values = $this->only($row, ['user_id', 'restaurant_id', 'available', 'last_back_at', 'updated_at']);
            if (empty($values['user_id'])) {
                continue;
            }
            $exists = DB::connection('oracle')->table('driver_availability')->where('user_id', $values['user_id'])->exists();
            if ($exists) {
                $userId = $values['user_id'];
                unset($values['user_id']);
                DB::connection('oracle')->table('driver_availability')->where('user_id', $userId)->update($values);
            } else {
                DB::connection('oracle')->table('driver_availability')->insert($values);
            }
        }

        foreach ($response['orders'] ?? [] as $row) {
            DB::connection('oracle')->table('orders')->where('id', $row['id'])->update([
                'driver_picked_at' => $row['driver_picked_at'] ?? null,
                'driver_handed_at' => $row['driver_handed_at'] ?? null,
            ]);
        }

        foreach ($response['order_logs'] ?? [] as $log) {
            $this->insertLog('driver_order_logs', $log, ['id', 'order_id', 'restaurant_id', 'driver_employee_id', 'previous_driver_employee_id', 'actor_id', 'action', 'created_at']);
        }
        foreach ($response['availability_logs'] ?? [] as $log) {
            $this->insertLog('driver_availability_logs', $log, ['id', 'user_id', 'restaurant_id', 'available', 'created_at']);
        }

        if (!empty($response['cursor'])) {
            $this->send('post', '/driver-status/update-sync-state', [
                'branch_id' => $branchId,
                'driver_status_last_synced_at' => $response['cursor'],
            ]);
        }
    }

    private function pushAssignmentLogs(int $branchId): void
    {
        $logs = DB::connection('oracle')->table('driver_order_logs')
            ->where('restaurant_id', $branchId)
            ->whereIn('action', ['assigned', 'reassigned'])
            ->where(function ($query) {
                $query->where('is_pushed', '!=', 'Y')->orWhereNull('is_pushed');
            })
            ->limit(100)
            ->get();
        if ($logs->isEmpty()) {
            return;
        }

        $payload = $logs->map(function ($log) {
            return [
                'id' => $log->id,
                'order_id' => $log->order_id,
                'restaurant_id' => $log->restaurant_id,
                'driver_employee_id' => $log->driver_employee_id,
                'previous_driver_employee_id' => $log->previous_driver_employee_id,
                'actor_id' => $log->actor_id,
                'action' => $log->action,
                'created_at' => $this->stamp($log->created_at),
            ];
        })->all();
        $response = $this->send('post', '/driver-logs/push', ['logs' => $payload]);
        if (!$response || empty($response['applied'])) {
            return;
        }

        DB::connection('oracle')->table('driver_order_logs')->whereIn('id', $response['applied'])->update(['is_pushed' => 'Y']);
    }

    private function insertLog(string $table, array $log, array $keys): void
    {
        $row = $this->only($log, $keys);
        if (empty($row['id']) || DB::connection('oracle')->table($table)->where('id', $row['id'])->exists()) {
            return;
        }
        if ($table === 'driver_order_logs') {
            $row['is_pushed'] = 'Y';
        }
        DB::connection('oracle')->table($table)->insert($row);
    }

    private function send(string $method, string $path, array $payload): ?array
    {
        try {
            $pending = Http::timeout(config('services.live_server.timeout', 60))
                ->withToken(config('services.live_server.token'))
                ->withoutVerifying()
                ->retry(3, 1000);
            $url = rtrim(config('services.live_server.url'), '/') . $path;
            $response = $method === 'get' ? $pending->get($url, $payload) : $pending->post($url, $payload);
        } catch (\Throwable $exception) {
            Log::error('Call center sync request failed', ['path' => $path, 'error' => $exception->getMessage()]);

            return null;
        }

        $body = $response->json();
        if (!$response->successful() || !is_array($body) || ($body['success'] ?? false) !== true) {
            Log::error('Call center sync rejected', ['path' => $path, 'status' => $response->status(), 'body' => $response->body()]);

            return null;
        }

        return $body;
    }

    private function sameMoment($local, $incoming): bool
    {
        $left = $this->stamp($local);
        $right = $this->stamp($incoming);
        if (!$left || !$right) {
            return true;
        }

        return $left === $right;
    }

    private function moveAside($local): void
    {
        $newId = CallCenterSchema::nextId('order_requests_seq');
        DB::connection('oracle')->table('order_request_details')->where('order_request_id', $local->id)->update([
            'order_request_id' => $newId,
        ]);
        DB::connection('oracle')->table('order_requests')->where('id', $local->id)->update([
            'id' => $newId,
        ]);
    }

    private function stamp($value): ?string
    {
        if (!$value) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return (string) $value;
    }

    private function only(array $row, array $keys): array
    {
        $row = array_change_key_case($row, CASE_LOWER);

        return array_intersect_key($row, array_flip($keys));
    }
}
