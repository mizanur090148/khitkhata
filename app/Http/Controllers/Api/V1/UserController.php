<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Factory;
use App\Models\User;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function storeUser(Request $request): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory) {
            return $this->error('অনুগ্রহ করে প্রথমে লগইন করুন।', 401);
        }
        if (!$this->canManageUsers($request, $factory)) {
            return $this->error('শুধু ফ্যাক্টরি মালিক ইউজার ম্যানেজ করতে পারবেন।', 403);
        }

        if ($request->filled('phone')) {
            $request->merge(['phone' => Access::normalizePhone($request->input('phone'))]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30', 'unique:users,phone'],
            'email' => ['nullable', 'email', 'max:150', 'unique:users,email'],
            'designation' => ['required', 'string', 'max:80'],
            'role' => ['required', 'string', 'in:fac,ven'],
            'password' => ['nullable', 'string', 'min:6'],
            'can_message' => ['nullable', 'boolean'],
        ]);

        $password = $validated['password'] ?? (string) random_int(10000000, 99999999);

        $user = User::create([
            'name' => $validated['name'],
            'phone' => $validated['phone'],
            'email' => $validated['email'] ?? null,
            'password' => Hash::make($password),
            'role' => $validated['role'],
            'designation' => $validated['designation'],
            'organization_name' => $factory->name,
            'factory_id' => $factory->id,
            'is_owner' => false,
            'is_vendor_rep' => $validated['role'] === 'ven',
            'can_message' => (bool) ($validated['can_message'] ?? true),
            'is_active' => true,
            'last_login_label' => 'নতুন যোগকৃত',
        ]);

        $message = "{$user->name} টিম মেম্বার হিসেবে যুক্ত হয়েছেন।";
        if (empty($validated['password'])) {
            $message .= " অস্থায়ী পাসওয়ার্ড: {$password}";
        }

        return $this->success($user, $message, 201);
    }

    public function toggleUser(Request $request, int $id): JsonResponse
    {
        $factory = $this->resolveActiveFactory($request);
        if (!$factory || !$this->canManageUsers($request, $factory)) {
            return $this->error('শুধু ফ্যাক্টরি মালিক ইউজার ম্যানেজ করতে পারবেন।', 403);
        }

        $user = User::where('factory_id', $factory->id)->findOrFail($id);
        if ($user->id === $request->user()->id || $user->id === (int) $factory->owner_id) {
            return $this->error('মালিক বা নিজের অ্যাকাউন্ট বন্ধ করা যাবে না।', 422);
        }

        $user->is_active = !$user->is_active;
        $user->save();
        if (!$user->is_active) {
            $user->tokens()->delete();
        }

        return $this->success($user, "{$user->name} এর অ্যাক্টিভেশন স্ট্যাটাস আপডেট হয়েছে।");
    }

    private function canManageUsers(Request $request, Factory $factory): bool
    {
        return !$factory->owner_id || (int) $factory->owner_id === $request->user()->id;
    }
}
