<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

echo "=================================================\n";
echo "Starting Clean-up of Operational & Transactional Data\n";
echo "Preserving Users, Factories, Parties, Employees, Store Catalog\n";
echo "=================================================\n\n";

DB::statement('SET FOREIGN_KEY_CHECKS=0;');

$tablesToClear = [
    'subcontract_orders',
    'order_lines',
    'fabric_rolls',
    'productions',
    'qc_inspections',
    'delivery_challans',
    'bills',
    'factory_expenses',
    'factory_attendances',
    'store_issue_logs',
    'free_machine_requests',
    'quotations',
    'message_threads',
    'job_applications',
    'subcontract_posts',
    'supplier_rfqs',
    'advertisements',
    'auth_otps',
];

foreach ($tablesToClear as $table) {
    try {
        $countBefore = DB::table($table)->count();
        DB::table($table)->truncate();
        echo "[CLEARED] {$table}: {$countBefore} records removed.\n";
    } catch (\Exception $e) {
        echo "[ERROR] {$table}: " . $e->getMessage() . "\n";
    }
}

// Reset factory machines operational status
$machinesUpdated = DB::table('factory_machines')->update([
    'status' => 'idle',
    'current_order_no' => null,
    'broadcast_free' => 0,
    'free_from' => null,
]);
echo "\n[RESET] factory_machines: {$machinesUpdated} machines reset to 'idle' with no running order.\n";

DB::statement('SET FOREIGN_KEY_CHECKS=1;');

echo "\n=================================================\n";
echo "Preserved Master & Settings Data Counts:\n";
echo "-------------------------------------------------\n";
foreach (['users', 'factories', 'parties', 'employees', 'store_items', 'factory_machines', 'suppliers'] as $preservedTable) {
    $count = DB::table($preservedTable)->count();
    echo str_pad($preservedTable, 20) . ": {$count} records intact.\n";
}
echo "=================================================\n";
echo "Clean-up completed successfully!\n";
