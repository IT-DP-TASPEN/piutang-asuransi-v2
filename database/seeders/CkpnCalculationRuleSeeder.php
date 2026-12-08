<?php

namespace Database\Seeders;

use App\Models\CkpnCalculationRule;
use App\Services\Ckpn\Strategies\SumCappedThreeFactorsStrategy;
use Illuminate\Database\Seeder;

class CkpnCalculationRuleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $rule = [
            'code' => 'sum_capped_three_factors',
            'name' => 'Sum of Three Factors (capped at 100%)',
            'strategy_class' => SumCappedThreeFactorsStrategy::class,
            'description' => 'Manual Book 7.3: min(insurer SLA weight + claim status weight + age weight, 100%) × remaining balance.',
            'is_active' => true,
        ];

        // Each model is deleted on its own so the parameter audit log records it.
        CkpnCalculationRule::query()->where('code', '!=', $rule['code'])->get()->each->delete();

        CkpnCalculationRule::query()->updateOrCreate(['code' => $rule['code']], $rule);
    }
}
