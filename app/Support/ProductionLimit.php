<?php

namespace App\Support;

use App\Models\OrderLine;
use App\Models\SubcontractOrder;

/**
 * Production can never exceed the ordered quantity, per order line and for the order as a whole.
 * Circular lines are measured in kg, flat knit lines in pieces.
 */
class ProductionLimit
{
    private const TOLERANCE = 0.005;

    /**
     * @param  SubcontractOrder  $order     Lock this row before calling, so parallel entries cannot both pass.
     * @param  array<int, float>  $additions  New production quantity keyed by placement index.
     * @return string|null  Error message when the entry would exceed the order, otherwise null.
     */
    public static function violation(SubcontractOrder $order, array $additions): ?string
    {
        $lines = $order->lines->values();
        $hasFlatLine = $lines->contains(fn (OrderLine $l) => self::isFlat($l));

        foreach ($additions as $index => $qty) {
            $line = $lines->get($index);
            if (!$line || $line->qty <= 0) {
                continue;
            }

            $done = (float) $line->done_qty;
            // Dashboard quick entries used to update only the order total.
            if ($lines->count() === 1 && !self::isFlat($line)) {
                $done = max($done, (float) $order->done_kg);
            }

            if ($qty > $line->qty - $done + self::TOLERANCE) {
                $unit = self::isFlat($line) ? 'পিস' : 'kg';

                return self::message("{$order->order_no} · {$line->placement}", (float) $line->qty, $done, $qty, $unit);
            }
        }

        // The order total is in kg, so it cannot be compared once flat knit pieces are mixed in.
        $total = (float) $order->total_qty_kg;
        if (!$hasFlatLine && $total > 0) {
            $qty = array_sum($additions);
            if ($qty > $total - (float) $order->done_kg + self::TOLERANCE) {
                return self::message($order->order_no, $total, (float) $order->done_kg, $qty, 'kg');
            }
        }

        return null;
    }

    public static function isFlat(OrderLine $line): bool
    {
        return $line->knit_type === 'f';
    }

    private static function message(string $label, float $ordered, float $done, float $entered, string $unit): string
    {
        $format = fn (float $n) => (string) round($n, 2);
        $remaining = max(0, $ordered - $done);

        return "{$label}: অর্ডার কোয়ান্টিটির বেশি প্রোডাকশন এন্ট্রি করা যাবে না। "
            . "অর্ডার {$format($ordered)} {$unit}, হয়েছে {$format($done)} {$unit}, বাকি {$format($remaining)} {$unit} — "
            . "আপনি লিখেছেন {$format($entered)} {$unit}।";
    }
}
