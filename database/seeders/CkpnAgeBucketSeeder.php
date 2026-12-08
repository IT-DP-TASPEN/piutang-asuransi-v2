<?php

namespace Database\Seeders;

use App\Models\CkpnAgeBucket;
use Illuminate\Database\Seeder;

class CkpnAgeBucketSeeder extends Seeder
{
    /**
     * Manual Book 7.3 age buckets, in whole months since the formation date.
     */
    public function run(): void
    {
        $buckets = [
            ['name' => '1 - 6 bulan', 'min_months' => 0, 'max_months' => 6, 'ckpn_weight' => '0.1'],
            ['name' => '7 - 12 bulan', 'min_months' => 7, 'max_months' => 12, 'ckpn_weight' => '0.5'],
            ['name' => '13 - 18 bulan', 'min_months' => 13, 'max_months' => 18, 'ckpn_weight' => '100'],
            ['name' => '19 - 24 bulan', 'min_months' => 19, 'max_months' => 24, 'ckpn_weight' => '100'],
            ['name' => '> 24 bulan', 'min_months' => 25, 'max_months' => null, 'ckpn_weight' => '100'],
        ];

        // Each model is deleted on its own so the parameter audit log records it.
        CkpnAgeBucket::query()
            ->whereNotIn('name', array_column($buckets, 'name'))
            ->get()
            ->each->delete();

        foreach ($buckets as $bucket) {
            $ageBucket = CkpnAgeBucket::query()->firstOrNew(['name' => $bucket['name']]);
            $weight = $bucket['ckpn_weight'];
            unset($bucket['ckpn_weight']);
            $ageBucket->fill([...$bucket, 'is_active' => true]);

            // The weight is a governed CKPN parameter: seed it once, never reset an admin's change.
            if (! $ageBucket->exists) {
                $ageBucket->ckpn_weight = $weight;
            }

            $ageBucket->save();
        }
    }
}
