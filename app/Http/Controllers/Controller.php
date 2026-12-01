<?php

namespace App\Http\Controllers;

use App\Models\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Resolve the authenticated user's active tenant factory via Sanctum.
     * Never falls back to a default/demo factory.
     */
    protected function resolveActiveFactory(Request $request): ?Factory
    {
        $user = $request->user('sanctum') ?? $request->user();
        if ($user && $user->factory_id) {
            return Factory::find($user->factory_id);
        }

        return null;
    }

    protected function success(mixed $data = null, string $message = 'সফল হয়েছে', int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    protected function error(string $message = 'ত্রুটি ঘটেছে', int $status = 400, mixed $errors = null): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], $status);
    }
}

