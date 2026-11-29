<?php

namespace Database\Factories;

use App\Models\AdminUser;
use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AdminUser> */
class AdminUserFactory extends Factory
{
    protected $model = AdminUser::class;

    public function definition(): array
    {
        return [
            'name' => 'Test Admin',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'Test-Password-123!',
            'is_active' => true,
        ];
    }

    public function role(string $role): static
    {
        return $this->afterCreating(fn (AdminUser $admin) => $admin->roles()->attach(Role::query()->where('name', $role)->firstOrFail()));
    }
}
