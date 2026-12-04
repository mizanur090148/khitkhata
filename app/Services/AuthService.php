<?php

namespace App\Services;

use App\Models\AuthOtp;
use App\Models\Factory;
use App\Models\Partner;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vendor;
use App\Support\Access;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthService
{
    public function __construct(
        protected TenantService $tenantService,
        protected SubscriptionService $subscriptionService
    ) {
    }

    /**
     * Clean Bengali numerals, spaces, and prefixes to standardize phone.
     */
    public function normalizePhone(string $phone): string
    {
        return Access::normalizePhone($phone);
    }

    /**
     * Authenticate user with mobile phone OR email, password, and expected role.
     */
    public function authenticate(string $identifier, string $password, ?string $role = null): array
    {
        $identifier = trim($identifier);
        $user = null;

        // 1. Check if identifier is an email address
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL) || str_contains($identifier, '@')) {
            $user = User::where('email', strtolower($identifier))->first();
        } else {
            // 2. Otherwise treat as mobile phone number
            $normPhone = $this->normalizePhone($identifier);
            if (!empty($normPhone)) {
                $user = User::where('phone', $normPhone)->first();
            }
        }

        // 3. Unknown account
        if (!$user) {
            throw ValidationException::withMessages([
                'identifier' => ['এই মোবাইল নম্বর বা ইমেইলে কোনো অ্যাকাউন্ট পাওয়া যায়নি। অনুগ্রহ করে সাইন আপ করুন।'],
            ]);
        }

        // 4. Verify password strictly
        if (!Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['পাসওয়ার্ড সঠিক নয়। পুনরায় চেষ্টা করুন।'],
            ]);
        }

        if (!$user->is_active) {
            throw ValidationException::withMessages([
                'identifier' => ['আপনার অ্যাকাউন্টটি বর্তমানে নিষ্ক্রিয় রয়েছে। কর্তৃপক্ষের সাথে যোগাযোগ করুন।'],
            ]);
        }

        // 5. Update last login
        $user->update(['last_login_label' => 'এখন']);

        // 6. Load relevant model relations
        if ($user->role === 'fac' && $user->factory_id) {
            $user->load(['factory.machines']);
        } elseif ($user->role === 'ven' && $user->vendor_id) {
            $user->load('vendor');
        } elseif ($user->role === 'sup' && $user->supplier_id) {
            $user->load('supplier');
        } elseif ($user->role === 'par') {
            $user->load('partner');
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        return [
            'token' => $token,
            'user' => $this->formatUserPayload($user),
        ];
    }

    /**
     * Register a new user across any B2B ecosystem role.
     */
    public function register(array $data): array
    {
        $phone = $this->normalizePhone($data['phone']);
        $email = !empty($data['email']) ? strtolower(trim($data['email'])) : null;

        if (empty($phone) || strlen($phone) < 11) {
            throw ValidationException::withMessages([
                'phone' => ['সঠিক ১১ সংখ্যার মোবাইল নম্বর দিন (যেমন: 017XXXXXXXX)'],
            ]);
        }

        if (User::where('phone', $phone)->exists()) {
            throw ValidationException::withMessages([
                'phone' => ['এই মোবাইল নম্বর দিয়ে ইতিমধ্যেই অ্যাকাউন্ট রয়েছে। লগইন করুন।'],
            ]);
        }

        if ($email && User::where('email', $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => ['এই ইমেইল দিয়ে ইতিমধ্যেই অ্যাকাউন্ট রয়েছে। লগইন করুন।'],
            ]);
        }

        $role = $data['role'] ?? 'fac';

        // The phone number grants access to vendor ledgers, so it must be proven.
        if (!$this->hasVerifiedOtp($phone)) {
            throw ValidationException::withMessages([
                'phone' => ['মোবাইল নম্বরটি আগে OTP দিয়ে যাচাই করুন।'],
            ]);
        }

        return DB::transaction(function () use ($data, $phone, $email, $role) {
            $user = new User();
            $user->name = $data['name'];
            $user->phone = $phone;
            $user->email = $email;
            $user->password = Hash::make($data['password']);
            $user->is_owner = true;
            $user->role = $role;
            $user->organization_name = $data['organization_name'] ?? null;
            $user->designation = $data['designation'] ?? ($role === 'fac' ? 'মালিক' : 'প্রতিনিধি');
            $user->phone_verified_at = Carbon::now();

            // Factory Tenant Registration
            if ($role === 'fac') {
                $factory = $this->tenantService->provisionFactory([
                    'name' => $data['organization_name'] ?? ($data['name'] . ' নিটিং'),
                    'area' => $data['area'] ?? 'গাজীপুর',
                    'phone' => $phone,
                    'machines_count' => $data['machines_count'] ?? 12,
                    'plan_code' => $data['plan_code'] ?? 'g',
                    'billing_cycle' => $data['billing_cycle'] ?? 'm',
                ]);

                $user->factory_id = $factory->id;
                $user->subscription_plan = $factory->plan_code;
                $user->billing_cycle = $factory->billing_cycle;
                $user->trial_ends_at = $factory->trial_ends_at;
            }

            // Vendor Registration
            if ($role === 'ven') {
                $vendor = Vendor::create([
                    'code' => 'ven_' . Str::random(6),
                    'name' => $data['organization_name'] ?? $data['name'],
                    'type' => $data['vendor_type'] ?? 'বায়িং হাউস',
                    'contact_person' => $data['name'],
                    'phone' => $phone,
                    'email' => $email,
                    'area' => $data['area'] ?? 'উত্তরা, ঢাকা',
                    'is_verified' => true,
                ]);
                $user->vendor_id = $vendor->id;
            }

            // Supplier Registration
            if ($role === 'sup') {
                $supplier = Supplier::create([
                    'code' => 'sup_' . Str::random(6),
                    'name' => $data['organization_name'] ?? $data['name'],
                    'contact_person' => $data['name'],
                    'phone' => $phone,
                    'email' => $email,
                    'area' => $data['area'] ?? 'ঢাকা',
                    'supplied_items_json' => $data['items'] ?? ['মেশিন', 'স্পেয়ার পার্টস'],
                    'is_verified' => true,
                ]);
                $user->supplier_id = $supplier->id;
            }

            // Partner Registration
            if ($role === 'par') {
                $partnerCode = 'PAR-' . strtoupper(Str::random(5));
                $user->partner_code = $partnerCode;
            }

            $user->save();

            // Link Factory Owner
            if ($role === 'fac' && isset($factory)) {
                $factory->owner_id = $user->id;
                $factory->saveQuietly();
            }

            // Link Vendor Owner
            if ($role === 'ven' && isset($vendor)) {
                $vendor->user_id = $user->id;
                $vendor->saveQuietly();
            }

            // Link Supplier Owner
            if ($role === 'sup' && isset($supplier)) {
                $supplier->user_id = $user->id;
                $supplier->saveQuietly();
            }

            // Create Partner account
            if ($role === 'par') {
                Partner::create(['user_id' => $user->id, 'partner_code' => $partnerCode]);
            }

            AuthOtp::where('phone', $phone)->delete();

            $token = $user->createToken('auth-token')->plainTextToken;

            return [
                'token' => $token,
                'user' => $this->formatUserPayload($user),
            ];
        });
    }

    /**
     * Configured only for development, while no SMS gateway is connected.
     */
    public function demoOtp(): ?string
    {
        $code = config('services.otp.demo_code');

        return $code ? (string) $code : null;
    }

    /**
     * Send OTP to mobile phone.
     */
    public function sendOtp(string $phone, string $purpose = 'register'): string
    {
        $phone = $this->normalizePhone($phone);
        $code = $this->demoOtp() ?? (string) random_int(100000, 999999);

        AuthOtp::create([
            'phone' => $phone,
            'code' => $code,
            'purpose' => $purpose,
            'expires_at' => Carbon::now()->addMinutes(10),
            'is_used' => false,
        ]);

        return $code;
    }

    /**
     * Verify OTP for mobile phone. A code works once, for the purpose it was issued.
     */
    public function verifyOtp(string $phone, string $code, string $purpose = 'register'): bool
    {
        $phone = $this->normalizePhone($phone);

        if ($this->demoOtp() !== null && hash_equals($this->demoOtp(), $code)) {
            AuthOtp::create([
                'phone' => $phone,
                'code' => $code,
                'purpose' => $purpose,
                'expires_at' => Carbon::now()->addMinutes(10),
                'is_used' => true,
            ]);

            return true;
        }

        $otp = AuthOtp::where('phone', $phone)
            ->where('code', $code)
            ->where('purpose', $purpose)
            ->where('is_used', false)
            ->where('expires_at', '>=', Carbon::now())
            ->latest()
            ->first();

        if (!$otp) {
            return false;
        }

        $otp->update(['is_used' => true]);

        return true;
    }

    private function hasVerifiedOtp(string $phone): bool
    {
        return AuthOtp::where('phone', $phone)
            ->where('purpose', 'register')
            ->where('is_used', true)
            ->where('updated_at', '>=', Carbon::now()->subMinutes(30))
            ->exists();
    }

    /**
     * Reset password with verified OTP
     */
    public function resetPassword(string $identifier, string $code, string $newPassword): array
    {
        $identifier = trim($identifier);
        $user = null;

        if (filter_var($identifier, FILTER_VALIDATE_EMAIL) || str_contains($identifier, '@')) {
            $user = User::where('email', strtolower($identifier))->first();
            $phone = $user?->phone ?? '';
        } else {
            $phone = $this->normalizePhone($identifier);
            $user = User::where('phone', $phone)->first();
        }

        if (!$user) {
            throw ValidationException::withMessages([
                'identifier' => ['এই মোবাইল নম্বর বা ইমেইলে কোনো অ্যাকাউন্ট নেই।'],
            ]);
        }

        if (!$this->verifyOtp($phone, $code, 'reset')) {
            throw ValidationException::withMessages([
                'code' => ['ওটিপি কোডটি সঠিক নয় বা মেয়াদ শেষ হয়ে গেছে।'],
            ]);
        }

        $user->password = Hash::make($newPassword);
        $user->save();
        $user->tokens()->delete();

        $token = $user->createToken('auth-token')->plainTextToken;

        return [
            'token' => $token,
            'user' => $this->formatUserPayload($user),
        ];
    }

    /**
     * Helper to format User model for API response.
     */
    public function formatUserPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'phone' => $user->phone,
            'email' => $user->email,
            'role' => $user->role,
            'designation' => $user->designation,
            'organization_name' => $user->organization_name,
            'factory_id' => $user->factory_id,
            'vendor_id' => $user->vendor_id,
            'supplier_id' => $user->supplier_id,
            'partner_code' => $user->partner_code,
            'subscription_plan' => $user->subscription_plan,
            'billing_cycle' => $user->billing_cycle,
            'trial_ends_at' => $user->trial_ends_at,
            'is_owner' => (bool) $user->is_owner,
        ];
    }
}
