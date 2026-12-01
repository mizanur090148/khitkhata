<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Factory;
use App\Models\FactoryMachine;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MachineController extends Controller
{
    public function __construct(
        protected SubscriptionService $subscriptionService
    ) {}

    /**
     * Format a FactoryMachine record consistently for frontend consumption
     */
    protected function formatMachine(FactoryMachine $m): array
    {
        $st = strtolower($m->status ?? 'idle');
        $normalized = str_starts_with($st, 'run')
            ? 'Running'
            : ($st === 'down' || $st === 'maint'
                ? 'Maint'
                : ($m->broadcast_free ? 'Free' : ($st === 'wait' ? 'Reserved' : 'Idle')));

        return [
            'db_id' => $m->id,
            'id' => $m->code,
            'code' => $m->code,
            'knit_type' => $m->knit_type === 'f' ? 'f' : 'c',
            'knit_type_label' => $m->knit_type === 'f' ? 'Flat Knitting' : 'Circular Knitting',
            'type' => $m->knit_type === 'f' ? 'Flat Collar / Cuff' : (($m->gauge ?? 24) >= 24 ? 'Single Jersey' : 'Rib / Interlock'),
            'dia' => $m->dia ? "{$m->dia}\"" : ($m->knit_type === 'f' ? 'Flat Bed' : '—'),
            'dia_num' => $m->dia,
            'gg' => $m->gauge ? "{$m->gauge}G" : ($m->knit_type === 'f' ? '14G' : '24G'),
            'gauge_num' => $m->gauge,
            'spec_label' => $m->spec_label ?: ($m->knit_type === 'f' ? "Flat Bed × {$m->gauge}G" : "{$m->dia}\" × {$m->gauge}G"),
            'brand' => $m->brand ?: '—',
            'status' => $normalized,
            'raw_status' => $m->status ?: 'idle',
            'order_no' => $m->current_order_no ?? '',
            'running_order' => $m->current_order_no ?? '',
            'broadcast_free' => (bool) $m->broadcast_free,
            'free_from' => $m->free_from ? $m->free_from->format('Y-m-d') : null,
            'daily_capacity_kg' => (int) ($m->daily_capacity_kg ?: 190),
            'target_kg' => (int) ($m->daily_capacity_kg ?: 190),
            'rate_label' => $m->rate_label ?? '',
            'supported_fabrics' => is_array($m->supported_fabrics_json) ? $m->supported_fabrics_json : [],
            'note' => $m->note ?? '',
        ];
    }

    /**
     * Build next sequential machine code for a factory (e.g. M-01, M-02 or F-01, F-02)
     */
    protected function nextCodeForFactory(int $factoryId, string $prefix): string
    {
        $existing = FactoryMachine::where('factory_id', $factoryId)
            ->pluck('code')
            ->map(fn ($c) => strtoupper((string) $c))
            ->flip()
            ->all();

        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefix) ?: 'M');
        $num = 1;
        while (true) {
            $candidate = $prefix . '-' . str_pad((string) $num, 2, '0', STR_PAD_LEFT);
            if (!isset($existing[$candidate])) {
                return $candidate;
            }
            $num++;
        }
    }

    /**
     * Sync factory's total_machines column with real machine rows
     */
    protected function syncFactoryMachineCount(Factory $factory): int
    {
        $count = FactoryMachine::where('factory_id', $factory->id)->count();
        $factory->update(['total_machines' => $count]);
        return $count;
    }

    /**
     * GET /api/v1/portal/machines
     */
    public function index(Request $request): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->success([
                'machines' => [],
                'summary' => [
                    'total' => 0,
                    'circular' => 0,
                    'flat' => 0,
                    'running' => 0,
                    'idle' => 0,
                    'free' => 0,
                    'maint' => 0,
                    'daily_capacity_kg' => 0,
                ],
                'plan' => null,
            ], 'মেশিন তালিকা খালি');
        }

        $rows = FactoryMachine::where('factory_id', $factory->id)
            ->orderBy('knit_type')
            ->orderBy('code')
            ->get();

        $machines = $rows->map(fn (FactoryMachine $m) => $this->formatMachine($m))->values();

        $planInfo = $this->subscriptionService->getPlan($factory->plan_code ?? 'g');

        return $this->success([
            'machines' => $machines,
            'summary' => [
                'total' => $rows->count(),
                'circular' => $rows->where('knit_type', 'c')->count(),
                'flat' => $rows->where('knit_type', 'f')->count(),
                'running' => $rows->filter(fn ($m) => str_starts_with(strtolower($m->status ?? ''), 'run'))->count(),
                'idle' => $rows->filter(fn ($m) => strtolower($m->status ?? 'idle') === 'idle' && !$m->broadcast_free)->count(),
                'free' => $rows->where('broadcast_free', true)->count(),
                'maint' => $rows->filter(fn ($m) => in_array(strtolower($m->status ?? ''), ['down', 'maint']))->count(),
                'daily_capacity_kg' => (int) $rows->sum('daily_capacity_kg'),
            ],
            'plan' => [
                'code' => $planInfo['code'] ?? 'g',
                'name' => $planInfo['name'] ?? 'গ্রোথ',
                'max_machines' => $planInfo['max_machines'] ?? 25,
                'can_add_more' => true,
            ],
            'next_codes' => [
                'c' => $this->nextCodeForFactory($factory->id, 'M'),
                'f' => $this->nextCodeForFactory($factory->id, 'F'),
            ],
        ], 'মেশিন তালিকা সফলভাবে লোড হয়েছে');
    }

    /**
     * POST /api/v1/portal/machines
     * Create a single machine for the authenticated factory
     */
    public function store(Request $request): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->error('অনুগ্রহ করে প্রথমে ফ্যাক্টরি অ্যাকাউন্টে লগইন করুন।', 401);
        }

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'knit_type' => ['required', 'string', 'in:c,f'],
            'dia' => ['nullable', 'integer', 'min:4', 'max:120'],
            'gauge' => ['nullable', 'integer', 'min:3', 'max:60'],
            'spec_label' => ['nullable', 'string', 'max:40'],
            'brand' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:idle,wait,down'],
            'broadcast_free' => ['nullable', 'boolean'],
            'free_from' => ['nullable', 'date'],
            'daily_capacity_kg' => ['nullable', 'integer', 'min:5', 'max:2000'],
            'rate_label' => ['nullable', 'string', 'max:60'],
            'supported_fabrics' => ['nullable', 'array'],
            'supported_fabrics.*' => ['string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $knitType = $validated['knit_type'];
        $prefix = $knitType === 'f' ? 'F' : 'M';
        $code = !empty($validated['code'])
            ? strtoupper(trim($validated['code']))
            : $this->nextCodeForFactory($factory->id, $prefix);

        if (FactoryMachine::where('factory_id', $factory->id)->where('code', $code)->exists()) {
            return $this->error("'{$code}' কোডের মেশিন আগেই যোগ করা আছে। অন্য কোড দিন।", 422);
        }

        $dia = $validated['dia'] ?? ($knitType === 'c' ? 30 : null);
        $gauge = (int) ($validated['gauge'] ?? ($knitType === 'f' ? 14 : 24));
        $specLabel = !empty($validated['spec_label'])
            ? trim($validated['spec_label'])
            : ($knitType === 'f'
                ? ($dia ? "{$dia}\" ফ্ল্যাট · {$gauge}G" : "ফ্ল্যাট · {$gauge}G")
                : "{$dia}\" × {$gauge}G");

        $broadcastFree = (bool) ($validated['broadcast_free'] ?? false);
        $freeFrom = $broadcastFree
            ? ($validated['free_from'] ?? now()->toDateString())
            : ($validated['free_from'] ?? null);

        $machine = FactoryMachine::create([
            'factory_id' => $factory->id,
            'code' => $code,
            'knit_type' => $knitType,
            'dia' => $dia,
            'gauge' => $gauge,
            'spec_label' => $specLabel,
            'brand' => $validated['brand'] ?? null,
            'status' => $broadcastFree ? 'idle' : ($validated['status'] ?? 'idle'),
            'broadcast_free' => $broadcastFree,
            'free_from' => $freeFrom,
            'daily_capacity_kg' => $validated['daily_capacity_kg'] ?? ($knitType === 'f' ? 80 : 190),
            'rate_label' => $validated['rate_label'] ?? null,
            'supported_fabrics_json' => $validated['supported_fabrics'] ?? [],
            'note' => $validated['note'] ?? null,
        ]);

        $this->syncFactoryMachineCount($factory);

        return $this->success(
            $this->formatMachine($machine),
            "মেশিন {$machine->code} ({$specLabel}) সফলভাবে যোগ করা হয়েছে।",
            201
        );
    }

    /**
     * POST /api/v1/portal/machines/bulk
     * Quick bulk-create multiple identical machines (e.g., 6 × 30"×24G Circular)
     */
    public function bulkStore(Request $request): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->error('অনুগ্রহ করে প্রথমে ফ্যাক্টরি অ্যাকাউন্টে লগইন করুন।', 401);
        }

        $validated = $request->validate([
            'count' => ['required', 'integer', 'min:1', 'max:50'],
            'prefix' => ['nullable', 'string', 'max:6'],
            'knit_type' => ['required', 'string', 'in:c,f'],
            'dia' => ['nullable', 'integer', 'min:4', 'max:120'],
            'gauge' => ['nullable', 'integer', 'min:3', 'max:60'],
            'brand' => ['nullable', 'string', 'max:100'],
            'broadcast_free' => ['nullable', 'boolean'],
            'free_from' => ['nullable', 'date'],
            'daily_capacity_kg' => ['nullable', 'integer', 'min:5', 'max:2000'],
            'rate_label' => ['nullable', 'string', 'max:60'],
            'supported_fabrics' => ['nullable', 'array'],
            'supported_fabrics.*' => ['string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $knitType = $validated['knit_type'];
        $prefix = !empty($validated['prefix']) ? $validated['prefix'] : ($knitType === 'f' ? 'F' : 'M');
        $dia = $validated['dia'] ?? ($knitType === 'c' ? 30 : null);
        $gauge = (int) ($validated['gauge'] ?? ($knitType === 'f' ? 14 : 24));
        $specLabel = $knitType === 'f'
            ? ($dia ? "{$dia}\" ফ্ল্যাট · {$gauge}G" : "ফ্ল্যাট · {$gauge}G")
            : "{$dia}\" × {$gauge}G";
        $dailyCap = $validated['daily_capacity_kg'] ?? ($knitType === 'f' ? 80 : 190);
        $broadcastFree = (bool) ($validated['broadcast_free'] ?? false);
        $freeFrom = $broadcastFree ? ($validated['free_from'] ?? now()->toDateString()) : null;

        $created = DB::transaction(function () use ($factory, $validated, $knitType, $prefix, $dia, $gauge, $specLabel, $dailyCap, $broadcastFree, $freeFrom) {
            $items = [];
            for ($i = 0; $i < $validated['count']; $i++) {
                $code = $this->nextCodeForFactory($factory->id, $prefix);
                $m = FactoryMachine::create([
                    'factory_id' => $factory->id,
                    'code' => $code,
                    'knit_type' => $knitType,
                    'dia' => $dia,
                    'gauge' => $gauge,
                    'spec_label' => $specLabel,
                    'brand' => $validated['brand'] ?? null,
                    'status' => 'idle',
                    'broadcast_free' => $broadcastFree,
                    'free_from' => $freeFrom,
                    'daily_capacity_kg' => $dailyCap,
                    'rate_label' => $validated['rate_label'] ?? null,
                    'supported_fabrics_json' => $validated['supported_fabrics'] ?? [],
                    'note' => $validated['note'] ?? null,
                ]);
                $items[] = $this->formatMachine($m);
            }
            return $items;
        });

        $this->syncFactoryMachineCount($factory);

        return $this->success(
            ['machines' => $created, 'created_count' => count($created)],
            count($created) . "টি নতুন মেশিন ({$specLabel}) একসাথে যোগ করা হয়েছে।",
            201
        );
    }

    /**
     * PUT /api/v1/portal/machines/{id}
     */
    public function update(Request $request, int|string $id): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->error('অনুগ্রহ করে প্রথমে ফ্যাক্টরি অ্যাকাউন্টে লগইন করুন।', 401);
        }

        $machine = FactoryMachine::where('factory_id', $factory->id)
            ->where(function ($q) use ($id) {
                $q->where('id', $id)->orWhere('code', $id);
            })
            ->firstOrFail();

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'knit_type' => ['nullable', 'string', 'in:c,f'],
            'dia' => ['nullable', 'integer', 'min:4', 'max:120'],
            'gauge' => ['nullable', 'integer', 'min:3', 'max:60'],
            'spec_label' => ['nullable', 'string', 'max:40'],
            'brand' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:idle,wait,down,run,free'],
            'broadcast_free' => ['nullable', 'boolean'],
            'free_from' => ['nullable', 'date'],
            'daily_capacity_kg' => ['nullable', 'integer', 'min:5', 'max:2000'],
            'rate_label' => ['nullable', 'string', 'max:60'],
            'supported_fabrics' => ['nullable', 'array'],
            'supported_fabrics.*' => ['string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        if (!empty($validated['code'])) {
            $newCode = strtoupper(trim($validated['code']));
            if ($newCode !== $machine->code && FactoryMachine::where('factory_id', $factory->id)->where('code', $newCode)->exists()) {
                return $this->error("'{$newCode}' কোডের মেশিন আগেই আছে।", 422);
            }
            $machine->code = $newCode;
        }

        if (isset($validated['knit_type'])) {
            $machine->knit_type = $validated['knit_type'];
        }
        if (array_key_exists('dia', $validated)) {
            $machine->dia = $validated['dia'];
        }
        if (array_key_exists('gauge', $validated) && $validated['gauge'] !== null) {
            $machine->gauge = (int) $validated['gauge'];
        }
        $machine->spec_label = !empty($validated['spec_label'])
            ? trim($validated['spec_label'])
            : ($machine->knit_type === 'f'
                ? ($machine->dia ? "{$machine->dia}\" ফ্ল্যাট · {$machine->gauge}G" : "ফ্ল্যাট · {$machine->gauge}G")
                : "{$machine->dia}\" × {$machine->gauge}G");

        if (array_key_exists('brand', $validated)) {
            $machine->brand = $validated['brand'];
        }
        if (array_key_exists('daily_capacity_kg', $validated) && $validated['daily_capacity_kg'] !== null) {
            $machine->daily_capacity_kg = $validated['daily_capacity_kg'];
        }
        if (array_key_exists('rate_label', $validated)) {
            $machine->rate_label = $validated['rate_label'];
        }
        if (array_key_exists('supported_fabrics', $validated)) {
            $machine->supported_fabrics_json = $validated['supported_fabrics'] ?? [];
        }
        if (array_key_exists('note', $validated)) {
            $machine->note = $validated['note'];
        }
        if (array_key_exists('free_from', $validated)) {
            $machine->free_from = $validated['free_from'];
        }
        if (array_key_exists('broadcast_free', $validated)) {
            $machine->broadcast_free = (bool) $validated['broadcast_free'];
            if ($machine->broadcast_free && empty($machine->free_from)) {
                $machine->free_from = now()->toDateString();
            }
        }
        if (!empty($validated['status'])) {
            if ($validated['status'] === 'free') {
                $machine->status = 'idle';
                $machine->broadcast_free = true;
                if (empty($machine->free_from)) {
                    $machine->free_from = now()->toDateString();
                }
            } else {
                $machine->status = $validated['status'];
                if (!array_key_exists('broadcast_free', $validated)) {
                    $machine->broadcast_free = false;
                }
            }
        }

        $machine->save();

        return $this->success(
            $this->formatMachine($machine),
            "মেশিন {$machine->code} এর তথ্য আপডেট করা হয়েছে।"
        );
    }

    /**
     * DELETE /api/v1/portal/machines/{id}
     */
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->error('অনুগ্রহ করে প্রথমে ফ্যাক্টরি অ্যাকাউন্টে লগইন করুন।', 401);
        }

        $machine = FactoryMachine::where('factory_id', $factory->id)
            ->where(function ($q) use ($id) {
                $q->where('id', $id)->orWhere('code', $id);
            })
            ->firstOrFail();

        $code = $machine->code;
        $machine->delete();
        $this->syncFactoryMachineCount($factory);

        return $this->success(null, "মেশিন {$code} মুছে ফেলা হয়েছে।");
    }
}
