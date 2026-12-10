<?php

namespace Tests\Feature\Api;

use App\Models\Factory;
use App\Models\SubcontractOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionLimitAndYarnStatusTest extends TestCase
{
    use RefreshDatabase;

    private Factory $factory;
    private SubcontractOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = Factory::create(['code' => 'f1', 'name' => 'Rahman Knitting']);
        $this->actingAsFactory($this->factory);

        $this->order = SubcontractOrder::create([
            'factory_id' => $this->factory->id, 'party_code' => 'abc', 'order_no' => 'SC-1',
            'fabric_summary' => 'Single Jersey', 'total_qty_kg' => 100, 'status' => 'wait',
        ]);
        $this->order->lines()->create(['line_index' => 0, 'placement' => 'Body', 'fabrication' => 'S/J', 'qty' => 80]);
        $this->order->lines()->create(['line_index' => 1, 'placement' => 'Rib', 'fabrication' => 'Rib', 'qty' => 20]);
    }

    private function shift(array ...$rows)
    {
        return $this->postJson('/api/v1/portal/production/shift', [
            'order_no' => 'SC-1',
            'shift' => 'A',
            'rows' => array_map(fn ($r) => [
                'placement_index' => $r[0], 'machine_code' => 'M-01', 'qty_kg' => $r[1],
            ], $rows),
        ]);
    }

    public function test_shift_production_cannot_exceed_the_line_quantity(): void
    {
        $this->shift([0, 80.5])->assertStatus(422);
        $this->shift([0, 50], [0, 31])->assertStatus(422); // two machines on one line add up
        $this->assertDatabaseCount('productions', 0);
        $this->assertSame('wait', $this->order->fresh()->status);

        $this->shift([0, 60])->assertCreated();
        $this->shift([0, 21])->assertStatus(422);
        $this->shift([0, 20], [1, 20])->assertCreated(); // exactly the ordered quantity

        $this->assertSame(100.0, $this->order->fresh()->done_kg);
        $this->shift([1, 0.5])->assertStatus(422);
    }

    public function test_roll_weights_count_against_the_limit(): void
    {
        $this->postJson('/api/v1/portal/production/shift', [
            'order_no' => 'SC-1', 'shift' => 'A',
            'rows' => [['placement_index' => 1, 'machine_code' => 'M-01', 'qty_kg' => 1, 'rolls' => [['jc' => '1', 'kg' => 25]]]],
        ])->assertStatus(422);
    }

    public function test_single_entry_and_quick_entry_cannot_exceed_the_order(): void
    {
        $entry = ['order_no' => 'SC-1', 'placement_index' => 0, 'machine_code' => 'M-01', 'shift' => 'A'];
        $this->postJson('/api/v1/portal/production', $entry + ['qty_kg' => 81])->assertStatus(422);

        $quick = ['order_no' => 'SC-1', 'machine_code' => 'M-01', 'shift' => 'A', 'operator_name' => 'Jashim', 'rolls_count' => 1];
        $this->postJson('/api/v1/portal/dashboard/quick-production', $quick + ['net_kg' => 81])->assertStatus(422);
        $this->postJson('/api/v1/portal/dashboard/quick-production', $quick + ['net_kg' => 80])->assertOk();
        $this->postJson('/api/v1/portal/production', $entry + ['qty_kg' => 1])->assertStatus(422);
    }

    public function test_job_card_rolls_cannot_exceed_the_line_quantity(): void
    {
        $card = fn (float $kg) => $this->postJson('/api/v1/portal/jobcard/save', [
            'order_no' => 'SC-1', 'machine_code' => 'M-01', 'placement_index' => 1,
            'rolls' => [['seq' => '001', 'wt' => $kg]],
        ]);

        $card(21)->assertStatus(422);
        $card(20)->assertOk();
        $card(18)->assertOk();
    }

    public function test_receiving_yarn_ends_the_awaiting_status(): void
    {
        $this->postJson('/api/v1/portal/yarn/receive', ['order_no' => 'SC-1', 'count' => '30/1', 'kg' => 100])->assertOk();

        $this->assertSame('run', $this->order->fresh()->status);
    }

    public function test_repair_migration_starts_only_orders_that_have_yarn(): void
    {
        $this->order->update(['yarn_in_json' => [['count' => '30/1', 'kg' => 0], ['count' => '30/1', 'kg' => 100]]]);
        $empty = SubcontractOrder::create([
            'factory_id' => $this->factory->id, 'party_code' => 'abc', 'order_no' => 'SC-2',
            'fabric_summary' => 'Rib', 'total_qty_kg' => 50, 'status' => 'wait',
            'yarn_in_json' => [['count' => '30/1', 'kg' => 0]],
        ]);

        (require database_path('migrations/0001_01_01_000037_start_orders_that_already_received_yarn.php'))->up();

        $this->assertSame('run', $this->order->fresh()->status);
        $this->assertSame('wait', $empty->fresh()->status);
    }
}
