<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        $letters = strtoupper(Str::random(3));
        $letters = preg_replace('/[^A-Z]/', 'X', $letters);

        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'mobile' => '9' . fake()->unique()->numerify('#########'),
            'pan' => $letters . 'P' . chr(rand(65, 90)) . fake()->unique()->numerify('####') . chr(rand(65, 90)),
            'dob' => fake()->dateTimeBetween('-60 years', '-22 years')->format('Y-m-d'),
            'preferred_language' => 'en',
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password1'),
            'remember_token' => Str::random(10),
        ];
    }
}
