<?php

namespace Tests\Feature\Api;

use App\Models\Bill;
use App\Models\DeliveryChallan;
use App\Models\Factory;
use App\Models\Party;
use App\Models\QcInspection;
use App\Models\SubcontractOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    private Factory $zxy;
    private Factory $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zxy = Factory::create(['code' => 'zxy', 'name' => 'ZXY Knitting Limited']);
        $this->other = Factory::create(['code' => 'oth', 'name' => 'Other Knitting']);

        $this->seedLedger($this->zxy, 'def', 'DEF Knit Composite', '01705-184748', 'SC-DEF', 'QC-0101', 'DC-0901');
        $this->seedLedger($this->zxy, 'abc', 'ABC Knit Composite', '01711000222', 'SC-ABC', 'QC-0102', 'DC-0902');
        $this->seedLedger($this->other, 'zzz', 'Hidden Buyer', '01711000333', 'SC-OTH', 'QC-0103', 'DC-0903');
    }

    private function seedLedger(Factory $factory, string $code, string $name, string $phone, string $orderNo, string $qcNo, string $challanNo): void
    {
        $party = Party::create(['factory_id' => $factory->id, 'code' => $code, 'name' => $name, 'type' => 'ven', 'phone' => $phone]);
        SubcontractOrder::create([
            'factory_id' => $factory->id, 'party_id' => $party->id, 'party_code' => $code, 'order_no' => $orderNo,
            'fabric_summary' => 'Single Jersey', 'total_qty_kg' => 100, 'status' => 'run',
        ]);
        QcInspection::create([
            'qc_no' => $qcNo, 'order_no' => $orderNo, 'date_label' => '01 Dec', 'roll_no' => 'M-01/001', 'issue_description' => 'OK',
            'factory_sign_json' => ['v' => 'ok', 'by' => 'QC', 'at' => 'now', 'note' => ''],
        ]);
        DeliveryChallan::create([
            'challan_no' => $challanNo, 'factory_code' => $factory->code, 'party_code' => $code, 'order_no' => $orderNo,
            'date_label' => '01 Dec', 'rolls_json' => ['M-01/001'], 'vehicle_no' => 'DHK-1',
        ]);
        Bill::create([
            'bill_no' => 'BL-' . $code, 'factory_code' => $factory->code, 'party_code' => $code,
            'bill_date' => '2026-12-01', 'jv_no' => 'JV-' . $code, 'lines_json' => [['o' => $orderNo, 'kg' => 10, 'rate' => 10]],
        ]);
    }

    private function vendor(string $phone = '01705184748'): User
    {
        $user = User::create(['name' => 'Anamul', 'phone' => $phone, 'password' => 'password123', 'role' => 'ven', 'is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_vendor_sees_only_ledgers_linked_by_mobile_number(): void
    {
        $this->vendor();

        $data = $this->getJson('/api/v1/bootstrap')->assertOk()->json('data');

        $this->assertSame(['SC-DEF'], array_column($data['orders'], 'id'));
        $this->assertSame(['DEF Knit Composite'], array_column($data['parties'], 'name'));
        $this->assertSame(['QC-0101'], array_column($data['qcLogs'], 'id'));
        $this->assertSame(['DC-0901'], array_column($data['challans'], 'no'));
        $this->assertSame(['BL-def'], array_column($data['bills'], 'no'));
        $this->assertSame('ZXY Knitting Limited', $data['factory']['name']);
        $this->assertSame([], $data['employees']);
        $this->assertSame([], $data['store']);

        $this->assertSame(['SC-DEF'], array_column($this->getJson('/api/v1/portal/orders')->json('data'), 'id'));
        $this->assertSame(['QC-0101'], array_column($this->getJson('/api/v1/portal/qc')->json('data'), 'id'));
        $this->assertCount(1, $this->getJson('/api/v1/portal/challans')->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/portal/bills')->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/portal/parties')->json('data'));
    }

    public function test_factory_qc_pass_can_be_confirmed_by_its_vendor_only(): void
    {
        $this->vendor();
        $sign = ['side' => 'ven', 'verdict' => 'ok', 'signed_by' => 'Anamul'];

        $this->postJson('/api/v1/portal/qc/QC-0101/sign', $sign)->assertOk()->assertJsonPath('data.ven.v', 'ok');
        $this->postJson('/api/v1/portal/qc/QC-0102/sign', $sign)->assertNotFound();
        $this->postJson('/api/v1/portal/qc/QC-0101/sign', ['side' => 'fac'] + $sign)->assertForbidden();
        $this->postJson('/api/v1/portal/orders', [])->assertForbidden();
        $this->getJson('/api/v1/portal/employees')->assertForbidden();
    }

    public function test_factory_cannot_touch_another_factory(): void
    {
        $this->actingAsFactory($this->other);

        $this->assertSame(['SC-OTH'], array_column($this->getJson('/api/v1/portal/orders')->json('data'), 'id'));
        $this->assertCount(1, $this->getJson('/api/v1/portal/bills')->json('data'));
        $this->assertCount(0, $this->getJson('/api/v1/portal/rolls')->json('data'));
        $this->postJson('/api/v1/portal/bills/BL-def/pay', ['amount' => 5, 'mode' => 'cash'])->assertNotFound();
        $this->postJson('/api/v1/portal/yarn/receive', ['order_no' => 'SC-DEF', 'count' => '30/1', 'kg' => 5])->assertNotFound();
    }

    public function test_job_card_and_challan_are_saved_for_the_signed_in_factory(): void
    {
        $this->actingAsFactory($this->zxy);

        $this->postJson('/api/v1/portal/jobcard/save', [
            'order_no' => 'SC-DEF', 'machine_code' => 'M-01', 'rolls' => [['jc' => 1, 'kg' => 20]],
        ])->assertOk()->assertJsonPath('data.0.no', 'M-01/001');

        $this->postJson('/api/v1/portal/challans', [
            'party_code' => 'def', 'order_no' => 'SC-DEF', 'rolls' => ['M-01/001'], 'vehicle_no' => 'DHK-2',
        ])->assertCreated()->assertJsonPath('data.f', 'zxy');
    }

    public function test_guests_cannot_reach_the_portal_or_private_data(): void
    {
        $this->getJson('/api/v1/portal/orders')->assertUnauthorized();
        $this->getJson('/api/v1/portal/bills')->assertUnauthorized();
        $this->putJson('/api/v1/auth/profile', ['name' => 'x'])->assertUnauthorized();
        $this->postJson('/api/v1/portal/users/1/toggle')->assertUnauthorized();

        $data = $this->getJson('/api/v1/bootstrap')->assertOk()->json('data');
        foreach (['orders', 'bills', 'challans', 'parties', 'store', 'users', 'supplierRfqs'] as $key) {
            $this->assertSame([], $data[$key], $key);
        }
        $this->assertNull($data['partner']);
    }

    public function test_fixed_otp_and_demo_accounts_no_longer_work_by_default(): void
    {
        config(['services.otp.demo_code' => null]);
        $this->vendor();

        foreach (['123456', '111111'] as $code) {
            $this->postJson('/api/v1/auth/reset-password', ['identifier' => '01705184748', 'code' => $code, 'password' => 'hacked123'])
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['identifier' => 'demo', 'password' => 'demo1234'])->assertStatus(401);
        $this->postJson('/api/v1/auth/register', ['name' => 'X', 'phone' => '01799999999', 'password' => 'secret123', 'role' => 'ven'])
            ->assertStatus(422);
    }
}
