<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_items', function (Blueprint $table) {
            $table->unsignedBigInteger('factory_id')->nullable()->after('id')->index();
            $table->dropUnique(['item_code']);
            $table->unique(['factory_id', 'item_code']);
        });

        Schema::table('store_issue_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('factory_id')->nullable()->after('id')->index();
        });

        // The store used to be shared; existing stock goes to the original factory.
        $owner = DB::table('factories')->where('code', 'f1')->value('id')
            ?? DB::table('factories')->orderBy('id')->value('id');

        if ($owner) {
            DB::table('store_items')->update(['factory_id' => $owner]);
            DB::table('store_issue_logs')->update(['factory_id' => $owner]);
        }

        // Bills and challans were always saved under 'f1'; recover the real factory from the order.
        $codeForOrder = fn (?string $orderNo) => $orderNo ? DB::table('subcontract_orders')
            ->join('factories', 'factories.id', '=', 'subcontract_orders.factory_id')
            ->where('subcontract_orders.order_no', $orderNo)
            ->value('factories.code') : null;

        foreach (DB::table('delivery_challans')->get(['id', 'order_no']) as $row) {
            if ($code = $codeForOrder($row->order_no)) {
                DB::table('delivery_challans')->where('id', $row->id)->update(['factory_code' => $code]);
            }
        }

        foreach (DB::table('bills')->get(['id', 'lines_json']) as $row) {
            $lines = json_decode($row->lines_json ?? '[]', true) ?: [];
            if ($code = $codeForOrder($lines[0]['o'] ?? null)) {
                DB::table('bills')->where('id', $row->id)->update(['factory_code' => $code]);
            }
        }

        foreach (DB::table('factories')->whereNotNull('owner_id')->pluck('owner_id') as $userId) {
            DB::table('users')->where('id', $userId)->update(['is_owner' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('store_items', function (Blueprint $table) {
            $table->dropUnique(['factory_id', 'item_code']);
            $table->dropIndex(['factory_id']);
            $table->dropColumn('factory_id');
            $table->unique('item_code');
        });

        Schema::table('store_issue_logs', function (Blueprint $table) {
            $table->dropIndex(['factory_id']);
            $table->dropColumn('factory_id');
        });
    }
};
