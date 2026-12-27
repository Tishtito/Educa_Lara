<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Billing\Models\SchoolModule;
use App\Domain\Billing\Models\SchoolSubscription;
use App\Domain\Billing\Models\SubscriptionAdjustment;
use App\Domain\Billing\SubscriptionLedger;
use App\Domain\Billing\Subscriptions;
use App\Domain\People\Models\Role;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Models\School;
use App\Events\ModuleEnabled;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsureSubscriptionActive;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Optional add-ons: adding, pricing and removing them, and the lock on their routes. */
class SchoolModulesTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $superadmin;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        Notification::fake();
        Event::fake([ModuleEnabled::class]);
        $this->travelTo(Carbon::parse('2026-09-19 10:00', 'Africa/Nairobi'));

        $this->school = School::factory()->create(['name' => 'Hilltop', 'slug' => 'hilltop']);
        $this->superadmin = User::factory()->platformAdmin()->create();
        $this->admin = User::factory()->withRole(Role::SCHOOL_ADMIN)->create(['school_id' => $this->school->id]);
        SchoolSubscription::query()->where('school_id', $this->school->id)->update(['price_kes' => 12000, 'cycle_months' => 4, 'paid_until' => '2026-09-30', 'credit_kes' => 0]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    private function setFinance(bool $enabled, ?int $price = null, string $reason = 'Agreed by phone')
    {
        return $this->as($this->superadmin)->putJson("/api/platform/schools/{$this->school->uuid}/modules/finance", ['enabled' => $enabled, 'price_kes' => $price, 'reason' => $reason]);
    }

    public function test_only_a_superadmin_adds_a_module_with_a_reason_and_it_is_recorded(): void
    {
        $url = "/api/platform/schools/{$this->school->uuid}/modules/finance";
        $this->as($this->admin)->putJson($url, ['enabled' => true, 'reason' => 'I want it'])->assertForbidden();
        $this->as($this->superadmin)->putJson($url, ['enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->as($this->superadmin)->putJson(str_replace('finance', 'payroll', $url), ['enabled' => true, 'reason' => 'Nope'])->assertNotFound();

        $this->setFinance(true, 5000)->assertOk()
            ->assertJsonPath('data.subscription.modules', [['module' => 'finance', 'name' => 'Finance', 'price_kes' => 5000]])
            ->assertJsonPath('data.subscription.price_kes', 12000)
            ->assertJsonPath('data.subscription.cycle_price_kes', 17000)
            ->assertJsonPath('data.subscription.amount_due_kes', 17000)
            ->assertJsonPath('data.subscription.paid_until', '2026-09-30')
            ->assertJsonPath('data.history.0.action', 'modules')
            ->assertJsonPath('data.history.0.after.module_price_kes', 5000);
        Event::assertDispatchedTimes(ModuleEnabled::class, 1);

        // Asking again changes and records nothing; a new price is recorded but is not a new module.
        $this->setFinance(true, 5000)->assertOk();
        $this->setFinance(true, 6000)->assertOk();
        $this->assertSame(2, SubscriptionAdjustment::query()->where('school_id', $this->school->id)->count());
        Event::assertDispatchedTimes(ModuleEnabled::class, 1);

        $this->as($this->admin)->getJson('/api/auth/me')->assertJsonPath('data.school.modules', ['finance']);
        $this->as($this->superadmin)->getJson('/api/platform/schools')->assertJsonPath('data.0.modules', ['finance']);
    }

    public function test_the_add_on_is_part_of_the_cycle_price_until_removed(): void
    {
        $this->setFinance(true, 5000);
        $subscription = fn () => SchoolSubscription::query()->where('school_id', $this->school->id)->sole();
        $pay = fn (int $amount) => $this->as($this->superadmin)->postJson("/api/platform/schools/{$this->school->uuid}/subscription/payments", ['amount_kes' => $amount, 'reference' => 'BANK'.$amount, 'reason' => 'Bank transfer'])->assertCreated();

        // The base price alone no longer buys a cycle.
        $pay(12000);
        $this->assertSame(['2026-09-30', 12000], [$subscription()->paid_until->toDateString(), $subscription()->credit_kes]);
        $pay(5000);
        $this->assertSame(['2027-01-31', 0], [$subscription()->paid_until->toDateString(), $subscription()->credit_kes]);

        $this->setFinance(false)->assertOk()->assertJsonPath('data.subscription.modules', [])->assertJsonPath('data.subscription.amount_due_kes', 12000);
        $this->assertSame('2027-01-31', $subscription()->paid_until->toDateString());
    }

    public function test_an_unpriced_school_cannot_pay_whatever_its_modules_cost_and_a_free_module_costs_nothing(): void
    {
        $this->setFinance(true)->assertOk()->assertJsonPath('data.subscription.amount_due_kes', 12000);

        SchoolSubscription::query()->where('school_id', $this->school->id)->update(['price_kes' => null]);
        $this->setFinance(true, 5000)->assertOk()->assertJsonPath('data.subscription.amount_due_kes', null);
        $this->assertNull(app(Subscriptions::class)->cyclePrice(SchoolSubscription::query()->where('school_id', $this->school->id)->sole()));
        $this->assertInstanceOf(SubscriptionLedger::class, app(SubscriptionLedger::class));
    }

    public function test_a_school_can_be_created_with_the_module(): void
    {
        $this->as($this->superadmin)->postJson('/api/platform/schools', [
            'name' => 'New Dawn', 'slug' => 'new-dawn', 'modules' => [['module' => 'finance', 'price_kes' => 4000]],
            'admin' => ['name' => 'Head', 'username' => 'newdawn.head'],
        ])->assertCreated()->assertJsonPath('data.school.modules', ['finance']);

        $school = School::query()->where('slug', 'new-dawn')->sole();
        $this->assertSame(4000, SchoolModule::query()->where('school_id', $school->id)->sole()->price_kes);
        $this->assertSame($this->superadmin->id, SubscriptionAdjustment::query()->where('school_id', $school->id)->sole()->user_id);

        $this->as($this->superadmin)->postJson('/api/platform/schools', [
            'name' => 'Bad One', 'modules' => [['module' => 'payroll']], 'admin' => ['name' => 'Head', 'username' => 'bad.head'],
        ])->assertUnprocessable()->assertJsonValidationErrors('modules.0.module');
    }

    public function test_module_routes_answer_403_without_it_even_for_a_superadmin_and_open_again_when_added_back(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'tenant', 'subscribed', 'module:finance'])->get('/api/finance-probe', fn () => ['success' => true]);
        $probe = fn (User $user) => $this->as($user)->withHeader('X-School', 'hilltop')->getJson('/api/finance-probe');

        $probe($this->admin)->assertForbidden()->assertJsonPath('module_required', 'finance');
        $probe($this->superadmin)->assertForbidden()->assertJsonPath('module_required', 'finance');

        $this->setFinance(true, 5000);
        $probe($this->admin)->assertOk();
        $probe($this->superadmin)->assertOk();

        $this->setFinance(false);
        $probe($this->admin)->assertForbidden();
        $this->setFinance(true, 5000);
        $probe($this->admin)->assertOk();

        // A lapsed school hears about its subscription first.
        SchoolSubscription::query()->where('school_id', $this->school->id)->update(['paid_until' => '2026-09-01']);
        $probe($this->admin)->assertStatus(402);
    }

    public function test_the_module_check_runs_after_the_subscription_and_before_bindings(): void
    {
        $priority = $this->app->make(Kernel::class)->getMiddlewarePriority();
        $at = fn (string $class) => array_search($class, $priority, true);

        $this->assertLessThan($at(EnsureModuleEnabled::class), $at(EnsureSubscriptionActive::class));
        $this->assertLessThan($at(SubstituteBindings::class), $at(EnsureModuleEnabled::class));
    }

    public function test_finance_permissions_are_offered_only_with_the_module(): void
    {
        $groups = fn () => collect($this->as($this->admin)->getJson('/api/permissions')->json('data'))->pluck('group');

        $this->assertNotContains('Finance', $groups());
        $this->setFinance(true);
        $this->assertContains('Finance', $groups());
    }
}
