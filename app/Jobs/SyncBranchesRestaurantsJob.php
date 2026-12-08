<?php

namespace App\Jobs;

use App\CentralLogics\Helpers;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncBranchesRestaurantsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const SYNC_ENTITY_TYPES = [
        'branches',
        'restaurants',
        'partners',
        'banks',
        'vendors',
        'pos_discount_types',
        'business_settings',
    ];

    public function handle()
    {
        set_time_limit(300);
        Log::info('SyncBranchesRestaurantsJob started (API-based)');
        Log::info('SyncBranchesRestaurantsJob configuration', [
            'live_server_url' => config('services.live_server.url'),
            'timeout' => config('services.live_server.timeout', 60),
        ]);
        try {
            $branchId = config('constants.branch_id');
            
            if (empty($branchId)) {
                Log::warning('SyncBranchesRestaurantsJob halted: branch/restaurant context missing');
                return;
            }
            
            $response = Http::timeout(config('services.live_server.timeout', 60))
                ->withToken(config('services.live_server.token'))
                ->withoutVerifying() // disables SSL certificate verification
                ->retry(3, 1000, function ($exception) {
                    return $exception instanceof \Illuminate\Http\Client\ConnectionException;
                })
                ->get(config('services.live_server.url') . '/branches-restaurants/get-data', [
                    'branch_id' => $branchId,
                    'snapshot' => false,
                ]);

            if (!$response->successful()) {
                Log::error('Failed to get branch/restaurant data from live server', [
                    'status' => $response->status(),
                    'response' => $response->body()
                ]);
                return;
            }

            $result = $response->json();
            if (
                !is_array($result)
                || ($result['success'] ?? false) !== true
                || !is_array($result['data'] ?? null)
            ) {
                Log::error('Invalid branch/restaurant data response from live server', [
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);
                return;
            }

            $data = $result['data'];
            foreach (array_merge(self::SYNC_ENTITY_TYPES, ['unpaid_orders']) as $entity) {
                if (!array_key_exists($entity, $data) || !is_array($data[$entity])) {
                    Log::error('Invalid entity payload in branch/restaurant response from live server', [
                        'entity' => $entity,
                        'status' => $response->status(),
                        'response' => $response->body(),
                    ]);
                    return;
                }
            }
            
            Log::info('Received branch/restaurant data from live server', [
                'branches' => count($data['branches'] ?? []),
                'restaurants' => count($data['restaurants'] ?? []),
                'partners' => count($data['partners'] ?? []),
                'banks' => count($data['banks'] ?? []),
                'vendors' => count($data['vendors'] ?? []),
                'pos_discount_types' => count($data['pos_discount_types'] ?? []),
                'unpaid_orders' => count($data['unpaid_orders'] ?? []),
                'business_settings' => count($data['business_settings'] ?? []),
            ]);

            $syncedBranchIds = [];
            $syncedRestaurantIds = [];
            $syncPartnerIds = [];
            $syncBankIds = [];
            $syncVendorIds = [];
            $syncPosDiscountTypeIds = [];
            $latestSyncedTimestamps = array_fill_keys(self::SYNC_ENTITY_TYPES, null);
            $unpaidOrderIds=[];
            $syncedBusinessSettingIds = [];

            foreach ($data['branches'] ?? [] as $branch) {
                try {
                    unset(
                        $branch['orders_date'],
                        $branch['bill_printer'],
                        $branch['kitchen_printer']
                    );

                    DB::connection('oracle')
                        ->table('tbl_soft_branch')
                        ->updateOrInsert(
                            ['branch_id' => $branch['branch_id']],
                            $branch
                        );

                    $syncedBranchIds[] = $branch['branch_id'];
                    $latestSyncedTimestamps['branches'] = $this->pickLatestTimestamp(
                        $latestSyncedTimestamps['branches'],
                        $branch['updated_at'] ?? null
                    );
                    Log::info("Branch ID {$branch['branch_id']} synced successfully.");

                } catch (\Exception $e) {
                    Log::error("Failed syncing branch ID {$branch['branch_id']}", [
                        'error' => $e->getMessage()
                    ]);
                }
            }

            foreach ($data['restaurants'] ?? [] as $restaurantData) {
                DB::connection('oracle')->beginTransaction();

                try {
                    $restaurant = $restaurantData['restaurant'];

                    DB::connection('oracle')
                        ->table('restaurants')
                        ->updateOrInsert(
                            ['id' => $restaurant['id']],
                            $restaurant
                        );

                    if (!empty($restaurant['logo'])) {
                        $this->copyImageFromStorage($restaurant['logo'], 'restaurant/');
                    }

                    if (!empty($restaurant['cover_photo'])) {
                        $this->copyImageFromStorage($restaurant['cover_photo'], 'restaurant/cover/');
                    }

                    foreach ($restaurantData['translations'] ?? [] as $translation) {
                        // Translation IDs are generated independently on each database.
                        unset($translation['id']);

                        DB::connection('oracle')
                            ->table('translations')
                            ->updateOrInsert(
                                [
                                    'translationable_type' => $translation['translationable_type'],
                                    'translationable_id' => $translation['translationable_id'],
                                    'locale' => $translation['locale'],
                                    'key' => $translation['key'],
                                ],
                                $translation
                            );
                    }

                    DB::connection('oracle')->commit();
                    $syncedRestaurantIds[] = $restaurant['id'];
                    $latestSyncedTimestamps['restaurants'] = $this->pickLatestTimestamp(
                        $latestSyncedTimestamps['restaurants'],
                        $restaurant['updated_at'] ?? null
                    );
                    Log::info("Restaurant ID {$restaurant['id']} ({$restaurant['name']}) synced successfully.");

                } catch (\Exception $e) {
                    DB::connection('oracle')->rollBack();
                    Log::error("Failed syncing restaurant ID {$restaurantData['restaurant']['id']}", [
                        'error' => $e->getMessage()
                    ]);
                }
            }

            foreach ($data['partners'] ?? [] as $partner) {
                try {
                    DB::connection('oracle')
                        ->table('tbl_sale_order_partners')
                        ->updateOrInsert(
                            ['partner_id' => $partner['partner_id']],
                            $partner
                        );

                    $syncPartnerIds[] = $partner['partner_id'];
                    $latestSyncedTimestamps['partners'] = $this->pickLatestTimestamp(
                        $latestSyncedTimestamps['partners'],
                        $partner['updated_at'] ?? null
                    );
                    Log::info("Partner ID {$partner['partner_id']} synced successfully.");

                } catch (\Exception $e) {
                    Log::error("Failed syncing partner ID {$partner['partner_id']}", [
                        'error' => $e->getMessage()
                    ]);
                }
            }

            foreach ($data['banks'] ?? [] as $bank) {

                DB::connection('oracle')->beginTransaction();

                try {
                    DB::connection('oracle')
                        ->table('tbl_defi_bank')
                        ->updateOrInsert(
                            ['bank_id' => $bank['bank_id']],
                            $bank
                        );

                    $syncBankIds[] = $bank['bank_id'];
                    DB::connection('oracle')->commit();
                    $latestSyncedTimestamps['banks'] = $this->pickLatestTimestamp(
                        $latestSyncedTimestamps['banks'],
                        $bank['updated_at'] ?? null
                    );
                    Log::info("Bank ID {$bank['bank_id']} synced successfully.");

                } catch (\Exception $e) {
                    DB::connection('oracle')->rollBack();
                    Log::error("Failed syncing bank ID {$bank['bank_id']}", [
                        'error' => $e->getMessage()
                    ]);
                }
            }

            foreach ($data['vendors'] ?? [] as $vendor) {

                DB::connection('oracle')->beginTransaction();

                try {
                    DB::connection('oracle')
                        ->table('vendors')
                        ->updateOrInsert(
                            ['id' => $vendor['id']],
                            $vendor
                        );
                    
                    $syncVendorIds[] = $vendor['id'];

                    DB::connection('oracle')->commit();
                    $latestSyncedTimestamps['vendors'] = $this->pickLatestTimestamp(
                        $latestSyncedTimestamps['vendors'],
                        $vendor['updated_at'] ?? null
                    );
                    Log::info("Vendor ID {$vendor['id']}) synced successfully.");
                } catch (\Exception $e) {
                    DB::connection('oracle')->rollBack();
                    Log::error("Failed syncing vendor ID {$vendor['id']}", [
                        'error' => $e->getMessage()
                    ]);
                }
            }

            foreach ($data['pos_discount_types'] ?? [] as $posDiscountType) {
                try {
                    DB::connection('oracle')
                        ->table('tbl_pos_discount_types')
                        ->updateOrInsert(
                            ['id' => $posDiscountType['id']],
                            $posDiscountType
                        );

                    $syncPosDiscountTypeIds[] = $posDiscountType['id'];
                    $latestSyncedTimestamps['pos_discount_types'] = $this->pickLatestTimestamp(
                        $latestSyncedTimestamps['pos_discount_types'],
                        $posDiscountType['updated_at'] ?? null
                    );
                    Log::info("POS Discount Type ID {$posDiscountType['id']} synced successfully.");

                } catch (\Exception $e) {
                    Log::error("Failed syncing POS Discount Type ID {$posDiscountType['id']}", [
                        'error' => $e->getMessage()
                    ]);
                }
            }
            
            foreach ($data['unpaid_orders'] ?? [] as $unPaidOrder) {
                try {
                    DB::connection('oracle')
                    ->table('orders')
                    ->where('id', $unPaidOrder['id'])
                    ->update([
                        'is_pushed' => 'N'
                    ]);

                    $unpaidOrderIds[] = $unPaidOrder['id'];
                    Log::info("POS Unpaid Order ID {$unPaidOrder['id']} synced successfully.");

                } catch (\Exception $e) {
                    Log::error('Failed syncing POS Unpaid Order', [
                        'order_id' => $unPaidOrder['id'] ?? null,
                        'error' => $e->getMessage()
                    ]);
                }
            }

            foreach ($data['business_settings'] ?? [] as $setting) {
                try {
                    DB::connection('oracle')
                        ->table('business_settings')
                        ->updateOrInsert(
                            ['id' => $setting['id']],
                            $setting
                        );

                    $syncedBusinessSettingIds[] = $setting['id'];
                    // $latestSyncedTimestamps['business_settings'] = $this->pickLatestTimestamp(
                    //     $latestSyncedTimestamps['business_settings'],
                    //     $setting['updated_at'] ?? null
                    // );
                    Log::info("Business Setting ID {$setting['id']} synced successfully.");

                } catch (\Exception $e) {
                    Log::error('Failed syncing Business Setting', [
                        'setting_id' => $setting['id'] ?? null,
                        'error' => $e->getMessage()
                    ]);
                }
            }

            Artisan::call('config:cache');
            Artisan::call('queue:restart');

            $this->sendSyncStateUpdate((int) $branchId, $latestSyncedTimestamps);

            Log::info('SyncBranchesRestaurantsJob completed successfully', [
                'synced_branches' => count($syncedBranchIds),
                'synced_restaurants' => count($syncedRestaurantIds),
                'synced_partners' => count($syncPartnerIds),
                'synced_banks' => count($syncBankIds),
                'synced_vendors' => count($syncVendorIds),
                'synced_pos_discount_types' => count($syncPosDiscountTypeIds),
                'unpaid_orders' => count($unpaidOrderIds),
                'synced_business_settings' => count($syncedBusinessSettingIds)
            ]);

        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::error('Connection error while syncing branches/restaurants/banks', [
                'error' => $e->getMessage()
            ]);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            Log::error('Live server rejected branch/restaurant sync data request', [
                'status' => $e->response->status(),
                'response' => substr($e->response->body(), 0, 2000),
                'error' => $e->getMessage(),
            ]);
        } catch (\Exception $e) {
            Log::error('SyncBranchesRestaurantsJob failed', [
                'line'  => $e->getLine(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    private function copyImageFromStorage($filename, $folder = 'restaurant/')
    {
        $imageSourceBase = config('constants.image_source_base');
        $imageSourceBase = rtrim($imageSourceBase, '/') . '/';
        $relativePath = $folder . $filename;

        $sourceUrl = $imageSourceBase . $relativePath;
        $destinationPath = public_path('storage/' . $relativePath);

        try {
            if (!file_exists(dirname($destinationPath))) {
                mkdir(dirname($destinationPath), 0755, true);
            }

            $imageData = @file_get_contents($sourceUrl);
            if ($imageData === false) {
                Log::warning("Image not found or failed to fetch: {$sourceUrl}");
                return;
            }

            file_put_contents($destinationPath, $imageData);
            Log::info("Image copied to: " . $destinationPath);

        } catch (\Exception $e) {
            Log::error("Image copy failed for {$relativePath}: " . $e->getMessage());
        }
    }

    private function pickLatestTimestamp(?string $current, ?string $candidate): ?string
    {
        if (empty($candidate)) {
            return $current;
        }

        try {
            $candidateCarbon = Carbon::parse($candidate);
        } catch (\Exception $e) {
            Log::warning('Invalid candidate timestamp received during branch sync', [
                'value' => $candidate,
                'error' => $e->getMessage(),
            ]);

            return $current;
        }

        if (empty($current)) {
            return $candidateCarbon->toIso8601String();
        }

        try {
            $currentCarbon = Carbon::parse($current);
        } catch (\Exception $e) {
            Log::warning('Invalid stored timestamp during branch sync, overriding', [
                'value' => $current,
                'error' => $e->getMessage(),
            ]);

            return $candidateCarbon->toIso8601String();
        }

        return $candidateCarbon->greaterThan($currentCarbon)
            ? $candidateCarbon->toIso8601String()
            : $currentCarbon->toIso8601String();
    }

    private function sendSyncStateUpdate(int $branchId, array $latestSyncedTimestamps): void
    {
        $payload = [
            'branch_id' => $branchId,
        ];

        foreach (self::SYNC_ENTITY_TYPES as $entity) {
            if (empty($latestSyncedTimestamps[$entity])) {
                continue;
            }

            try {
                $payload[$entity . '_last_synced_at'] = Carbon::parse($latestSyncedTimestamps[$entity])->toIso8601String();
            } catch (\Exception $e) {
                Log::warning('Invalid timestamp while preparing branch sync update', [
                    'entity' => $entity,
                    'timestamp' => $latestSyncedTimestamps[$entity],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (count($payload) === 1) {
            return;
        }

        try {
            $response = Http::timeout(30)
                ->withToken(config('services.live_server.token'))
                ->withoutVerifying()
                ->post(config('services.live_server.url') . '/branches-restaurants/update-sync-state', $payload);

            if ($response->successful()) {
                Log::info('Branch sync state updated on live server (branches/restaurants)', [
                    'branch_id' => $branchId,
                    'entities' => array_keys(array_diff_key($payload, ['branch_id' => null])),
                ]);
            } else {
                Log::warning('Failed to update branch sync state on live server (branches/restaurants)', [
                    'branch_id' => $branchId,
                    'status' => $response->status(),
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Exception while updating branch sync state (branches/restaurants)', [
                'branch_id' => $branchId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
