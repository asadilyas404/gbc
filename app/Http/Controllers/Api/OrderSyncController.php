<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class OrderSyncController extends Controller
{
    /**
     * Sync multiple orders in bulk (all orders in one request)
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function syncBulk(Request $request)
    {
        $startedAt = microtime(true);
        $validator = Validator::make($request->all(), [
            'orders' => 'nullable|array',
            'orders.*.order' => 'required|array',
            'orders.*.order.id' => 'required',
            'shift_sessions' => 'nullable|array',
            'shift_sessions.*.session_id' => 'required'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $orders = $request->input('orders', []);
        $shiftSessions = $request->input('shift_sessions', []);
        $syncedCount = 0;
        $failedCount = 0;
        $orderIds = [];
        $driverEvents = [];
        $shiftSyncedCount = 0;
        $shiftFailedCount = 0;
        $shiftSessionIds = [];

        DB::connection('oracle')->beginTransaction();

        try {
            foreach ($orders as $data) {
                try {
                    $data['order'] = $this->withoutOraclePaginationColumn($data['order']);
                    // An accepted branch upload is already present on the
                    // destination. Do not let the live scheduler upload it
                    // back to the same endpoint as a pending source row.
                    $data['order']['is_pushed'] = 'Y';

                    DB::connection('oracle')->transaction(function () use ($data, &$orderIds, &$syncedCount, &$driverEvents) {
                        DB::connection('oracle')
                            ->table('orders')
                            ->updateOrInsert(
                                ['id' => $data['order']['id']],
                                $data['order']
                            );

                        if (array_key_exists('order_details', $data) && is_array($data['order_details'])) {
                            $this->syncOrderDetails($data['order']['id'], $data['order_details']);
                        }

                        if (!empty($data['additional_details'])) {
                            foreach ($data['additional_details'] as $detail) {
                                DB::connection('oracle')
                                    ->table('pos_order_additional_dtl')
                                    ->updateOrInsert(
                                        ['id' => $detail['id']],
                                        $detail
                                    );
                            }
                        }

                        if (!empty($data['kitchen_status'])) {
                            foreach ($data['kitchen_status'] as $status) {
                                $exists = DB::connection('oracle')
                                    ->table('kitchen_order_status_logs')
                                    ->where('id', $status['id'])
                                    ->exists();

                                if (!$exists) {
                                    DB::connection('oracle')
                                        ->table('kitchen_order_status_logs')
                                        ->insert($status);
                                }
                            }
                        }

                        $orderIds[] = $data['order']['id'];
                        $syncedCount++;
                        if (!empty($data['order']['driver_employee_id'])) {
                            $driverEvents[] = $data['order'];
                        }
                    });
                } catch (\Exception $e) {
                    $failedCount++;
                    Log::error("Failed syncing individual order in bulk", [
                        'order_id' => $data['order']['id'] ?? null,
                        'error' => $e->getMessage()
                    ]);
                }
            }

            if (!empty($shiftSessions)) {
                foreach ($shiftSessions as $session) {
                    try {
                        $session = $this->withoutOraclePaginationColumn($session);
                        $session['is_pushed'] = 'Y';

                        DB::connection('oracle')
                            ->table('shift_sessions')
                            ->updateOrInsert(
                                ['session_id' => $session['session_id']],
                                $session
                            );

                        $shiftSessionIds[] = $session['session_id'];
                        $shiftSyncedCount++;
                    } catch (\Exception $e) {
                        $shiftFailedCount++;
                        Log::error("Failed syncing shift session in bulk", [
                            'session_id' => $session['session_id'] ?? null,
                            'error' => $e->getMessage()
                        ]);
                    }
                }
            }

            DB::connection('oracle')->commit();

            foreach ($driverEvents as $order) {
                try {
                    event(new \App\Events\myevent(
                        'driver_delivery',
                        $order['restaurant_id'] ?? null,
                        $order['id'] ?? null,
                        null,
                        $order['order_status'] ?? null,
                        $order['payment_status'] ?? null,
                        $order['order_type'] ?? null,
                        'driver_delivery'
                    ));
                } catch (\Throwable $exception) {
                    Log::warning('Driver delivery event failed', ['error' => $exception->getMessage()]);
                }
            }

            Log::info("Bulk orders synced successfully via API", [
                'total' => count($orders),
                'synced' => $syncedCount,
                'failed' => $failedCount,
                'order_ids' => $orderIds,
                'shift_sessions_total' => count($shiftSessions),
                'shift_sessions_synced' => $shiftSyncedCount,
                'shift_sessions_failed' => $shiftFailedCount,
                'shift_session_ids' => $shiftSessionIds,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Orders synced successfully',
                'total' => count($orders),
                'synced' => $syncedCount,
                'failed' => $failedCount,
                'order_ids' => $orderIds,
                'shift_sessions_total' => count($shiftSessions),
                'shift_sessions_synced' => $shiftSyncedCount,
                'shift_sessions_failed' => $shiftFailedCount,
                'shift_session_ids' => $shiftSessionIds,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ], 200);

        } catch (\Exception $e) {
            DB::connection('oracle')->rollBack();

            Log::error("Failed syncing orders bulk via API", [
                'total_orders' => count($orders),
                'total_shift_sessions' => count($shiftSessions),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to sync orders',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Sync complete order data (single order - kept for backward compatibility)
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function syncComplete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order' => 'required|array',
            'order.id' => 'required',
            'order_details' => 'nullable|array',
            'additional_details' => 'nullable|array',
            'kitchen_status' => 'nullable|array',
            'shift_sessions' => 'nullable|array',
            'shift_sessions.*.session_id' => 'required'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $data = $request->all();
        $shiftSessions = $request->input('shift_sessions', []);

        DB::connection('oracle')->beginTransaction();

        try {
            $data['order'] = $this->withoutOraclePaginationColumn($data['order']);
            $data['order']['is_pushed'] = 'Y';

            DB::connection('oracle')
                ->table('orders')
                ->updateOrInsert(
                    ['id' => $data['order']['id']],
                    $data['order']
                );

            if (array_key_exists('order_details', $data) && is_array($data['order_details'])) {
                $this->syncOrderDetails($data['order']['id'], $data['order_details']);
            }

            if (!empty($data['additional_details'])) {
                foreach ($data['additional_details'] as $detail) {
                    DB::connection('oracle')
                        ->table('pos_order_additional_dtl')
                        ->updateOrInsert(
                            ['id' => $detail['id']],
                            $detail
                        );
                }
            }

            if (!empty($data['kitchen_status'])) {
                foreach ($data['kitchen_status'] as $status) {
                    $exists = DB::connection('oracle')
                        ->table('kitchen_order_status_logs')
                        ->where('id', $status['id'])
                        ->exists();

                    if (!$exists) {
                        DB::connection('oracle')
                            ->table('kitchen_order_status_logs')
                            ->insert($status);
                    }
                }
            }

            if (!empty($shiftSessions)) {
                foreach ($shiftSessions as $session) {
                    $session = $this->withoutOraclePaginationColumn($session);
                    $session['is_pushed'] = 'Y';

                    DB::connection('oracle')
                        ->table('shift_sessions')
                        ->updateOrInsert(
                            ['session_id' => $session['session_id']],
                            $session
                        );
                }
            }

            DB::connection('oracle')->commit();

            Log::info("Order synced successfully via API", [
                'order_id' => $data['order']['id']
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Order synced successfully',
                'order_id' => $data['order']['id']
            ], 200);

        } catch (\Exception $e) {
            DB::connection('oracle')->rollBack();

            Log::error("Failed syncing order via API", [
                'order_id' => $data['order']['id'] ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to sync order',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Yajra's Oracle pagination wrapper adds a temporary ROWNUM alias named
     * "rn". It is not a real column in the destination tables.
     */
    private function withoutOraclePaginationColumn(array $data): array
    {
        unset($data['rn'], $data['RN']);

        return $data;
    }

    /**
     * Replace the target detail set with the complete detail set from the source.
     *
     * The source now preserves detail IDs for existing lines, but this
     * reconciliation is still required for legacy orders, previously-created
     * duplicate rows, and lines explicitly removed from a complete source
     * payload. The caller must provide the complete authoritative detail set.
     */
    private function syncOrderDetails($orderId, array $details): void
    {
        $oracle = DB::connection('oracle');
        $detailIds = [];

        foreach ($details as $detail) {
            if (!array_key_exists('id', $detail)) {
                throw new \InvalidArgumentException('Every order detail must contain an id.');
            }

            $oracle
                ->table('order_details')
                ->updateOrInsert(
                    ['id' => $detail['id']],
                    $detail
                );

            $detailIds[] = (string) $detail['id'];
        }

        $staleDetails = $oracle
            ->table('order_details')
            ->where('order_id', $orderId);

        if ($detailIds) {
            $staleDetails->whereNotIn('id', $detailIds);
        }

        $staleDetails->delete();
    }
}
