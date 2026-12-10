<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Receiving yarn did not change the order status, so orders stayed "awaiting yarn"
     * even after their yarn arrived or knitting had started.
     */
    public function up(): void
    {
        DB::table('subcontract_orders')
            ->whereIn('status', ['wait', 'pending'])
            ->orderBy('id')
            ->each(function ($order) {
                $entries = json_decode($order->yarn_in_json ?? '[]', true) ?: [];
                $received = array_sum(array_map(fn ($y) => (float) ($y['kg'] ?? 0), $entries));

                if ($received <= 0 && (float) $order->done_kg <= 0) {
                    return;
                }

                DB::table('subcontract_orders')->where('id', $order->id)->update([
                    'status' => 'run',
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        // Data repair only; the previous statuses were wrong.
    }
};
