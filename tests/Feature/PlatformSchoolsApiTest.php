<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\People\Models\Role;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Models\School;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PlatformSchoolsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    public function test_a_superadmin_lists_every_school(): void
    {
        School::factory()->create(['name' => 'Beta School', 'slug' => 'beta']);
        School::factory()->suspended()->create(['name' => 'Alpha School', 'slug' => 'alpha']);

        $this->actingAs(User::factory()->platformAdmin()->create(), 'sanctum')
            ->getJson('/api/platform/schools')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.slug', 'alpha')
            ->assertJsonPath('data.0.status', 'suspended')
            ->assertJsonMissingPath('data.0.id');
    }

    public function test_schools_can_be_searched(): void
    {
        School::factory()->create(['name' => 'Gatimu Primary', 'slug' => 'gatimu']);
        School::factory()->create(['name' => 'Riverside Academy', 'slug' => 'riverside']);

        $this->actingAs(User::factory()->platformAdmin()->create(), 'sanctum')
            ->getJson('/api/platform/schools?search=river')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'riverside');
    }

    private function createSchool(string $username, array $extra = []): TestResponse
    {
        return $this->actingAs(User::factory()->platformAdmin()->create(), 'sanctum')
            ->postJson('/api/platform/schools', [
                'name' => 'Riverside Academy',
                'admin' => ['name' => 'Grace Head', 'username' => $username],
                ...$extra,
            ])
            ->assertCreated();
    }

    public function test_the_system_gives_the_school_code_and_ignores_one_sent_by_an_older_app(): void
    {
        $this->createSchool('grace', ['slug' => 'riverside'])->assertJsonPath('data.school.slug', 'EP0001');
        $this->assertFalse(School::query()->where('slug', 'riverside')->exists());
    }

    public function test_a_deleted_schools_code_is_not_given_again(): void
    {
        School::factory()->create(['slug' => 'EP0006']);
        School::factory()->create(['slug' => 'EP0007'])->delete();

        $this->createSchool('grace')->assertJsonPath('data.school.slug', 'EP0008');
    }

    public function test_codes_made_from_names_do_not_affect_the_numbering(): void
    {
        School::factory()->create(['slug' => 'epworth-primary']);
        School::factory()->create(['slug' => 'ep2030-academy']);
        School::factory()->create(['slug' => 'riverside']);

        $this->createSchool('grace')->assertJsonPath('data.school.slug', 'EP0001');
    }

    public function test_the_numbering_continues_past_four_digits(): void
    {
        School::factory()->create(['slug' => 'EP9999']);

        $this->createSchool('grace')->assertJsonPath('data.school.slug', 'EP10000');
        $this->createSchool('wanjiku')->assertJsonPath('data.school.slug', 'EP10001');
    }

    public function test_a_school_admin_cannot_list_schools(): void
    {
        $school = School::factory()->create();
        $admin = User::factory()->withRole(Role::SCHOOL_ADMIN)->create(['school_id' => $school->id]);

        $this->actingAs($admin, 'sanctum')->getJson('/api/platform/schools')->assertForbidden();
    }
}
