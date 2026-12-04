<?php

namespace App\Support;

use App\Models\Factory;
use App\Models\Party;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use WeakMap;

/**
 * Single source of truth for "who is asking, and what may they see".
 */
class Access
{
    private static ?WeakMap $vendorParties = null;

    public static function user(): ?User
    {
        return Auth::guard('sanctum')->user() ?? Auth::user();
    }

    public static function isVendor(?User $user): bool
    {
        return $user?->role === 'ven';
    }

    /** The factory tenant of a factory-side user. Vendors, suppliers and partners have none. */
    public static function factoryId(?User $user): ?int
    {
        return $user && $user->role === 'fac' && $user->factory_id ? (int) $user->factory_id : null;
    }

    public static function factoryCode(?User $user): ?string
    {
        $id = self::factoryId($user);

        return $id ? Factory::whereKey($id)->value('code') : null;
    }

    public static function normalizePhone(?string $phone): string
    {
        $clean = str_replace(
            ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            trim((string) $phone)
        );
        $clean = preg_replace('/[\s\-()]/', '', $clean);

        return preg_replace('/^\+?88(?=01)/', '', $clean);
    }

    /**
     * Party ledgers (across factories) that belong to a vendor user.
     * A factory grants access by saving the vendor's mobile number on the party;
     * the vendor proves ownership of that number with the registration OTP.
     * Names are deliberately not matched: anyone can register under any name.
     */
    public static function vendorParties(User $user): Collection
    {
        self::$vendorParties ??= new WeakMap();

        if (isset(self::$vendorParties[$user])) {
            return self::$vendorParties[$user];
        }

        $phone = self::normalizePhone($user->phone);

        $parties = strlen($phone) < 11
            ? collect()
            : Party::withoutTenancy()
                ->where('type', 'ven')
                ->where('is_active', true)
                ->whereNotNull('phone')
                ->get()
                ->filter(fn (Party $p) => self::normalizePhone($p->phone) === $phone)
                ->values();

        return self::$vendorParties[$user] = $parties;
    }
}
