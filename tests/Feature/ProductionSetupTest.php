<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Grading\Models\GradingScale;
use App\Domain\People\Models\Role;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Bringing up a new production server (docs/prod-deploy.md). */
class ProductionSetupTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'a-long-test-password';

    public function test_seeding_production_creates_reference_data_but_no_accounts_or_schools(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $this->assertTrue(Role::query()->where('slug', Role::SUPER_ADMIN)->exists());
        $this->assertGreaterThan(0, GradingScale::withoutGlobalScopes()->count());
        $this->assertSame(0, User::withTrashed()->count());
        $this->assertSame(0, School::withTrashed()->count());
    }

    public function test_it_creates_a_superadmin_who_belongs_to_no_school(): void
    {
        $this->seedReferenceData();

        $this->createAdmin()->assertSuccessful();

        $user = User::query()->where('username', 'grace')->sole();
        $this->assertNull($user->school_id);
        $this->assertTrue($user->is_active);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertSame([Role::SUPER_ADMIN], $user->roles->pluck('slug')->all());
    }

    public function test_it_refuses_a_short_password_or_a_taken_username(): void
    {
        $this->seedReferenceData();

        $this->createAdmin('short')->assertFailed();
        $this->assertSame(0, User::query()->count());

        $this->createAdmin()->assertSuccessful();
        $this->createAdmin(email: 'other@example.test')->assertFailed();
        $this->assertSame(1, User::query()->count());
    }

    public function test_it_asks_for_the_reference_data_first(): void
    {
        $this->artisan('platform:create-admin', ['--name' => 'Grace', '--username' => 'grace', '--email' => 'grace@example.test'])
            ->expectsOutputToContain('db:seed --force')
            ->assertFailed();
    }

    private function createAdmin(string $password = self::PASSWORD, string $email = 'grace@example.test')
    {
        return $this->artisan('platform:create-admin', ['--name' => 'Grace Test', '--username' => 'Grace', '--email' => $email])
            ->expectsQuestion('Password (at least 12 characters)', $password)
            ->expectsQuestion('Password again', $password);
    }
}
