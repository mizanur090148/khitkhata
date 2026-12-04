<?php

namespace Tests;

use App\Models\Factory;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    protected function actingAsFactory(Factory $factory): User
    {
        $user = User::create([
            'name' => 'Factory Owner',
            'phone' => '019' . random_int(10000000, 99999999),
            'password' => 'password123',
            'role' => 'fac',
            'factory_id' => $factory->id,
            'is_active' => true,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }
}
