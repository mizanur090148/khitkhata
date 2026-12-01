<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\FactoryAttendance;
use App\Models\FactoryMachine;
use App\Models\Production;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class EmployeeController extends Controller
{
    protected const TYPE_PREFIXES = [
        'operator' => ['OP', 101],
        'helper' => ['HLP', 201],
        'supervisor' => ['SUP', 301],
        'master' => ['MST', 401],
        'qc' => ['QC', 501],
        'staff' => ['STF', 601],
    ];

    protected const TYPE_LABELS_BN = [
        'operator' => 'অপারেটর',
        'helper' => 'হেল্পার',
        'supervisor' => 'সুপারভাইজার',
        'master' => 'নিটিং মাস্টার',
        'qc' => 'কিউসি ইন্সপেক্টর',
        'staff' => 'অফিস স্টাফ',
    ];

    protected const TYPE_LABELS_EN = [
        'operator' => 'Operator',
        'helper' => 'Helper',
        'supervisor' => 'Supervisor',
        'master' => 'Knitting Master',
        'qc' => 'QC Inspector',
        'staff' => 'Office Staff',
    ];

    /**
     * Generate next sequential employee ID code for a factory & type
     */
    protected function nextIdNo(int $factoryId, string $type): string
    {
        [$prefix, $start] = self::TYPE_PREFIXES[$type] ?? ['EMP', 701];

        $existing = Employee::withTrashed()
            ->where('factory_id', $factoryId)
            ->pluck('id_no')
            ->filter()
            ->map(fn ($v) => strtoupper((string) $v))
            ->flip()
            ->all();

        $num = $start;
        while (true) {
            $candidate = "{$prefix}-{$num}";
            if (!isset($existing[$candidate])) {
                return $candidate;
            }
            $num++;
        }
    }

    /**
     * Format employee payload consistently
     */
    protected function formatEmployee(Employee $e, array $prodStats = [], ?array $machineInfo = null): array
    {
        $type = strtolower($e->employee_type ?: 'operator');
        $dailyWage = (float) ($e->daily_wage ?: 0);
        $basicSalary = (float) ($e->basic_salary ?: 0);
        $monthlyEstimate = $basicSalary > 0 ? round($basicSalary, 0) : round($dailyWage * 26, 0);

        return [
            'id' => $e->id,
            'factory_id' => $e->factory_id,
            'id_no' => $e->id_no ?? '',
            'name' => $e->name,
            'employee_type' => $type,
            'type_label_bn' => self::TYPE_LABELS_BN[$type] ?? 'কর্মচারী',
            'type_label_en' => self::TYPE_LABELS_EN[$type] ?? ucfirst($type),
            'mobile' => $e->mobile ?? '',
            'address' => $e->address ?? '',
            'designation' => $e->designation ?? (self::TYPE_LABELS_BN[$type] ?? ''),
            'shift' => $e->shift ?: 'A',
            'machine_assigned' => $e->machine_assigned ?? '',
            'machine_info' => $machineInfo,
            'daily_wage' => $dailyWage,
            'basic_salary' => $basicSalary,
            'monthly_estimate_tk' => $monthlyEstimate,
            'joining_date' => $e->joining_date ? $e->joining_date->format('Y-m-d') : null,
            'status' => $e->status ?: 'active',
            'notes' => $e->notes ?? '',
            'productions_count' => (int) ($prodStats['count'] ?? 0),
            'total_produced_kg' => round((float) ($prodStats['kg'] ?? 0), 1),
            'created_at' => $e->created_at ? $e->created_at->toIso8601String() : null,
        ];
    }

    /**
     * GET /api/v1/portal/employees
     * Supports SQL-level search, filters, and server-side pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:120'],
            'employee_type' => ['nullable', 'string', 'max:30'],
            'shift' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', 'string', 'max:20'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 9);
        $page = (int) ($validated['page'] ?? 1);

        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->success([
                'employees' => [],
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'from' => 0,
                    'to' => 0,
                ],
                'summary' => [
                    'total' => 0,
                    'active' => 0,
                    'inactive' => 0,
                    'on_leave' => 0,
                    'operators' => 0,
                    'helpers' => 0,
                    'supervisors' => 0,
                    'others' => 0,
                    'total_daily_wage' => 0,
                    'total_basic_salary' => 0,
                    'est_monthly_payroll' => 0,
                ],
                'machines' => [],
                'next_ids' => [
                    'operator' => 'OP-101',
                    'helper' => 'HLP-201',
                    'supervisor' => 'SUP-301',
                    'master' => 'MST-401',
                    'qc' => 'QC-501',
                    'staff' => 'STF-601',
                ],
            ], 'কর্মচারী তালিকা খালি');
        }

        // 1. SQL-level filtered query with server-side pagination
        $query = Employee::where('factory_id', $factory->id);

        if (!empty($validated['search'])) {
            $term = trim($validated['search']);
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('id_no', 'like', "%{$term}%")
                    ->orWhere('mobile', 'like', "%{$term}%")
                    ->orWhere('designation', 'like', "%{$term}%")
                    ->orWhere('machine_assigned', 'like', "%{$term}%")
                    ->orWhere('address', 'like', "%{$term}%");
            });
        }

        if (!empty($validated['employee_type']) && $validated['employee_type'] !== 'all') {
            $query->where('employee_type', $validated['employee_type']);
        }

        if (!empty($validated['shift']) && $validated['shift'] !== 'all') {
            $query->where('shift', $validated['shift']);
        }

        if (!empty($validated['status']) && $validated['status'] !== 'all') {
            $query->where('status', $validated['status']);
        }

        $paginator = $query->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
        $pageRows = collect($paginator->items());

        // 2. Production aggregates ONLY for the current page's employees
        $pageEmpIds = $pageRows->pluck('id');
        $prodAgg = $pageEmpIds->isNotEmpty()
            ? Production::whereIn('employee_id', $pageEmpIds)
                ->selectRaw('employee_id, COUNT(*) as cnt, COALESCE(SUM(qty_kg), 0) as total_kg')
                ->groupBy('employee_id')
                ->get()
                ->keyBy('employee_id')
            : collect();

        // 3. Factory machines for assignment dropdown & lookup
        $factoryMachines = FactoryMachine::where('factory_id', $factory->id)
            ->orderBy('code')
            ->get();
        $machineLookup = $factoryMachines->keyBy('code');

        $employees = $pageRows->map(function (Employee $e) use ($prodAgg, $machineLookup) {
            $agg = $prodAgg->get($e->id);
            $m = $e->machine_assigned ? $machineLookup->get($e->machine_assigned) : null;
            return $this->formatEmployee(
                $e,
                [
                    'count' => $agg?->cnt ?? 0,
                    'kg' => $agg?->total_kg ?? 0,
                ],
                $m ? [
                    'code' => $m->code,
                    'spec_label' => $m->spec_label,
                    'brand' => $m->brand,
                ] : null
            );
        })->values();

        // 4. Overall factory summary KPIs (independent of current page)
        $hasBasicSalary = Schema::hasColumn('employees', 'basic_salary');
        $salarySelectSql = $hasBasicSalary
            ? "COALESCE(SUM(CASE WHEN status = 'active' THEN basic_salary ELSE 0 END), 0) as active_basic_salary,
               COALESCE(SUM(CASE WHEN status = 'active' THEN (CASE WHEN basic_salary > 0 THEN basic_salary ELSE daily_wage * 26 END) ELSE 0 END), 0) as active_est_monthly"
            : "0 as active_basic_salary,
               COALESCE(SUM(CASE WHEN status = 'active' THEN daily_wage * 26 ELSE 0 END), 0) as active_est_monthly";

        $allStats = Employee::where('factory_id', $factory->id)
            ->selectRaw("
                COUNT(*) as total,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_cnt,
                SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) as inactive_cnt,
                SUM(CASE WHEN status = 'on_leave' THEN 1 ELSE 0 END) as on_leave_cnt,
                SUM(CASE WHEN employee_type = 'operator' THEN 1 ELSE 0 END) as operators_cnt,
                SUM(CASE WHEN employee_type = 'helper' THEN 1 ELSE 0 END) as helpers_cnt,
                SUM(CASE WHEN employee_type IN ('supervisor', 'master') THEN 1 ELSE 0 END) as supervisors_cnt,
                SUM(CASE WHEN employee_type IN ('qc', 'staff') THEN 1 ELSE 0 END) as others_cnt,
                COALESCE(SUM(CASE WHEN status = 'active' THEN daily_wage ELSE 0 END), 0) as active_daily_wage,
                {$salarySelectSql}
            ")
            ->first();

        $totalDailyWage = (float) ($allStats->active_daily_wage ?? 0);
        $totalBasicSalary = (float) ($allStats->active_basic_salary ?? 0);
        $estMonthlyPayroll = (float) ($allStats->active_est_monthly ?? 0);

        $nextIds = [];
        foreach (array_keys(self::TYPE_PREFIXES) as $tKey) {
            $nextIds[$tKey] = $this->nextIdNo($factory->id, $tKey);
        }

        return $this->success([
            'employees' => $employees,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
            'summary' => [
                'total' => (int) ($allStats->total ?? 0),
                'active' => (int) ($allStats->active_cnt ?? 0),
                'inactive' => (int) ($allStats->inactive_cnt ?? 0),
                'on_leave' => (int) ($allStats->on_leave_cnt ?? 0),
                'operators' => (int) ($allStats->operators_cnt ?? 0),
                'helpers' => (int) ($allStats->helpers_cnt ?? 0),
                'supervisors' => (int) ($allStats->supervisors_cnt ?? 0),
                'others' => (int) ($allStats->others_cnt ?? 0),
                'total_daily_wage' => round($totalDailyWage, 2),
                'total_basic_salary' => round($totalBasicSalary, 2),
                'est_monthly_payroll' => round($estMonthlyPayroll, 0),
            ],
            'machines' => $factoryMachines->map(fn (FactoryMachine $m) => [
                'code' => $m->code,
                'spec_label' => $m->spec_label,
                'brand' => $m->brand,
                'knit_type' => $m->knit_type,
            ])->values(),
            'next_ids' => $nextIds,
        ], 'কর্মচারী তালিকা সফলভাবে লোড হয়েছে');
    }

    /**
     * GET /api/v1/portal/employees/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->error('অনুগ্রহ করে প্রথমে লগইন করুন।', 401);
        }

        $employee = Employee::where('factory_id', $factory->id)->findOrFail($id);

        $prodAgg = Production::where('employee_id', $employee->id)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(qty_kg), 0) as total_kg')
            ->first();

        $machine = $employee->machine_assigned
            ? FactoryMachine::where('factory_id', $factory->id)->where('code', $employee->machine_assigned)->first()
            : null;

        $attendanceCount = FactoryAttendance::where('factory_id', $factory->id)
            ->where('worker_name', $employee->name)
            ->where('status', 'present')
            ->count();

        $data = $this->formatEmployee(
            $employee,
            [
                'count' => $prodAgg?->cnt ?? 0,
                'kg' => $prodAgg?->total_kg ?? 0,
            ],
            $machine ? [
                'code' => $machine->code,
                'spec_label' => $machine->spec_label,
                'brand' => $machine->brand,
            ] : null
        );
        $data['present_days_count'] = $attendanceCount;

        return $this->success($data, 'কর্মচারীর বিস্তারিত তথ্য');
    }

    /**
     * POST /api/v1/portal/employees
     */
    public function store(Request $request): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->error('অনুগ্রহ করে প্রথমে ফ্যাক্টরি অ্যাকাউন্টে লগইন করুন।', 401);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'employee_type' => ['required', 'string', 'in:operator,helper,supervisor,master,qc,staff'],
            'id_no' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'designation' => ['nullable', 'string', 'max:80'],
            'shift' => ['required', 'string', 'in:A,B,C,Day,Night'],
            'machine_assigned' => ['nullable', 'string', 'max:50'],
            'daily_wage' => ['nullable', 'numeric', 'min:0', 'max:50000'],
            'basic_salary' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'joining_date' => ['nullable', 'date'],
            'status' => ['nullable', 'string', 'in:active,on_leave,inactive'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $type = $validated['employee_type'];
        $idNo = !empty($validated['id_no'])
            ? strtoupper(trim($validated['id_no']))
            : $this->nextIdNo($factory->id, $type);

        if (Employee::where('factory_id', $factory->id)->where('id_no', $idNo)->exists()) {
            return $this->error("'{$idNo}' আইডি নম্বরটি আগেই ব্যবহৃত হয়েছে। অন্য আইডি দিন।", 422);
        }

        $createData = [
            'factory_id' => $factory->id,
            'employee_type' => $type,
            'id_no' => $idNo,
            'name' => trim($validated['name']),
            'mobile' => !empty($validated['mobile']) ? trim($validated['mobile']) : null,
            'address' => !empty($validated['address']) ? trim($validated['address']) : null,
            'designation' => !empty($validated['designation'])
                ? trim($validated['designation'])
                : (self::TYPE_LABELS_BN[$type] ?? 'কর্মচারী'),
            'shift' => $validated['shift'],
            'machine_assigned' => !empty($validated['machine_assigned']) ? trim($validated['machine_assigned']) : null,
            'daily_wage' => (float) ($validated['daily_wage'] ?? 0),
            'joining_date' => $validated['joining_date'] ?? now()->toDateString(),
            'status' => $validated['status'] ?? 'active',
            'notes' => !empty($validated['notes']) ? trim($validated['notes']) : null,
        ];

        if (Schema::hasColumn('employees', 'basic_salary')) {
            $createData['basic_salary'] = (float) ($validated['basic_salary'] ?? 0);
        }

        $employee = Employee::create($createData);

        return $this->success(
            $this->formatEmployee($employee),
            "{$employee->name} ({$employee->id_no}) সফলভাবে কর্মচারী তালিকায় যুক্ত হয়েছেন।",
            201
        );
    }

    /**
     * PUT /api/v1/portal/employees/{id}
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->error('অনুগ্রহ করে প্রথমে ফ্যাক্টরি অ্যাকাউন্টে লগইন করুন।', 401);
        }

        $employee = Employee::where('factory_id', $factory->id)->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'employee_type' => ['sometimes', 'required', 'string', 'in:operator,helper,supervisor,master,qc,staff'],
            'id_no' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'designation' => ['nullable', 'string', 'max:80'],
            'shift' => ['sometimes', 'required', 'string', 'in:A,B,C,Day,Night'],
            'machine_assigned' => ['nullable', 'string', 'max:50'],
            'daily_wage' => ['nullable', 'numeric', 'min:0', 'max:50000'],
            'basic_salary' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'joining_date' => ['nullable', 'date'],
            'status' => ['sometimes', 'required', 'string', 'in:active,on_leave,inactive'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (!empty($validated['id_no'])) {
            $newIdNo = strtoupper(trim($validated['id_no']));
            if (
                $newIdNo !== $employee->id_no &&
                Employee::where('factory_id', $factory->id)->where('id_no', $newIdNo)->where('id', '!=', $employee->id)->exists()
            ) {
                return $this->error("'{$newIdNo}' আইডি নম্বরটি আগেই ব্যবহৃত হয়েছে।", 422);
            }
            $validated['id_no'] = $newIdNo;
        }

        foreach (['name', 'mobile', 'address', 'designation', 'machine_assigned', 'notes'] as $strField) {
            if (array_key_exists($strField, $validated)) {
                $val = $validated[$strField];
                $validated[$strField] = ($val !== null && trim((string) $val) !== '') ? trim((string) $val) : null;
            }
        }

        if (array_key_exists('daily_wage', $validated)) {
            $validated['daily_wage'] = (float) ($validated['daily_wage'] ?? 0);
        }
        if (array_key_exists('basic_salary', $validated)) {
            if (Schema::hasColumn('employees', 'basic_salary')) {
                $validated['basic_salary'] = (float) ($validated['basic_salary'] ?? 0);
            } else {
                unset($validated['basic_salary']);
            }
        }

        $employee->update($validated);

        return $this->success(
            $this->formatEmployee($employee->fresh()),
            "{$employee->name} এর তথ্য সফলভাবে আপডেট হয়েছে।"
        );
    }

    /**
     * DELETE /api/v1/portal/employees/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->error('অনুগ্রহ করে প্রথমে ফ্যাক্টরি অ্যাকাউন্টে লগইন করুন।', 401);
        }

        $employee = Employee::where('factory_id', $factory->id)->findOrFail($id);
        $name = $employee->name;
        $employee->delete();

        return $this->success(null, "{$name} কর্মচারী তালিকা থেকে মুছে ফেলা হয়েছে।");
    }
}
