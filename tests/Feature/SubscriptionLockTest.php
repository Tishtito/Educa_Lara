<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Billing\Models\SchoolSubscription;
use App\Domain\Examination\Models\Exam;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Models\School;
use Database\Seeders\DemoSchoolSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/** Exams, marking, mark lists, report cards, timetables, teaching materials and finance lock when a school's subscription lapses. */
class SubscriptionLockTest extends TestCase
{
    use RefreshDatabase;

    /** Every route the lock must cover, so a new exam or timetable route cannot slip out of it unnoticed. */
    private const LOCKED = [
        'POST api/exams',
        'GET api/exams/{exam}/setup',
        'PATCH api/exams/{exam}',
        'PUT api/exams/{exam}/subjects',
        'DELETE api/exams/{exam}',
        'POST api/exams/{exam}/transition',
        'POST api/exams/{exam}/compute',
        'GET api/exams/{exam}/marking',
        'GET api/exams/{exam}/marksheet',
        'PUT api/exams/{exam}/marksheet',
        'PUT api/exams/{exam}/max-marks',
        'GET api/exams/{exam}/marklist',
        'GET api/exams/{exam}/report-cards',
        'GET api/exams/{exam}/report-cards/{enrolment}',
        'GET api/exams/{exam}/report-cards/{enrolment}/pdf',
        'POST api/exams/{exam}/report-card-batches',
        'GET api/report-card-batches/{batch}',
        'GET api/report-card-batches/{batch}/download',
        'GET api/exams/{exam}/report-entries',
        'PUT api/exams/{exam}/report-entries',
        'GET api/exams/{exam}/stream-list',
        'GET api/exams/{exam}/statistics',
        'GET api/timetable/bell-schedules',
        'PUT api/timetable/bell-schedules',
        'POST api/timetable/bell-schedules/defaults',
        'DELETE api/timetable/bell-schedules/{bellSchedule}',
        'GET api/timetable/requirements',
        'PUT api/timetable/requirements',
        'POST api/timetable/requirements/copy-year',
        'GET api/timetables/readiness',
        'POST api/timetables',
        'GET api/timetables',
        'GET api/timetables/{timetable}',
        'GET api/timetables/{timetable}/classes/{schoolClass}',
        'GET api/timetables/{timetable}/teachers/{user}',
        'POST api/timetables/{timetable}/publish',
        'POST api/timetables/{timetable}/duplicate',
        'DELETE api/timetables/{timetable}',
        'GET api/timetables/{timetable}/lessons/{lesson}/options',
        'PATCH api/timetables/{timetable}/lessons/{lesson}',
        'GET api/teaching-assignments',
        'PUT api/classes/{schoolClass}/teaching-assignments',
        'POST api/teaching-assignments/from-examiners',
        'POST api/teaching-assignments/copy-year',
        'GET api/teacher-subjects',
        'PUT api/staff/{user}/teacher-subjects',
        'POST api/teacher-subjects/copy-year',
        'POST api/teacher-subjects/from-examiners',
        'GET api/me/timetable',
        'GET api/my/classes/{schoolClass}/timetable',
        'GET api/teaching-materials',
        'GET api/teaching-materials/summary',
        'POST api/teaching-materials',
        'PATCH api/teaching-materials/{material}',
        'POST api/teaching-materials/{material}/file',
        'DELETE api/teaching-materials/{material}',
        'POST api/teaching-materials/{material}/restore',
        'GET api/teaching-materials/{material}/download',
        'GET api/my/teaching-materials',
        'GET api/my/teaching-materials/summary',
        'GET api/my/teaching-materials/{material}/download',
        'GET api/finance/approvals',
        'POST api/finance/approvals/{approval}/approve',
        'POST api/finance/approvals/{approval}/reject',
        'GET api/finance/arrears',
        'GET api/finance/awards',
        'POST api/finance/awards',
        'POST api/finance/awards/{award}/end',
        'GET api/finance/documents',
        'GET api/finance/documents/{document}',
        'POST api/finance/documents/{document}/email',
        'GET api/finance/documents/{document}/pdf',
        'GET api/finance/fee-categories',
        'POST api/finance/fee-categories',
        'POST api/finance/fee-categories/starter',
        'PATCH api/finance/fee-categories/{feeCategory}',
        'DELETE api/finance/fee-categories/{feeCategory}',
        'GET api/finance/guardians',
        'POST api/finance/guardians',
        'POST api/finance/guardians/sync',
        'GET api/finance/guardians/{guardian}',
        'PATCH api/finance/guardians/{guardian}',
        'GET api/finance/guardians/{guardian}/invoice/pdf',
        'POST api/finance/guardians/{guardian}/keep',
        'POST api/finance/guardians/{guardian}/merge',
        'GET api/finance/guardians/{guardian}/statement',
        'GET api/finance/guardians/{guardian}/statement/pdf',
        'POST api/finance/guardians/{guardian}/students',
        'DELETE api/finance/guardians/{guardian}/students/{student}',
        'GET api/finance/invoice-runs',
        'POST api/finance/invoice-runs',
        'POST api/finance/invoice-runs/adjust',
        'POST api/finance/invoice-runs/preview',
        'GET api/finance/invoice-runs/{run}',
        'POST api/finance/invoice-runs/{run}/email',
        'GET api/finance/invoice-runs/{run}/families',
        'POST api/finance/notes',
        'POST api/finance/notices',
        'GET api/finance/notices/preview',
        'POST api/finance/opening-balances/import',
        'GET api/finance/optional-items',
        'PUT api/finance/optional-items/{itemKey}',
        'GET api/finance/overview',
        'GET api/finance/payments',
        'POST api/finance/payments',
        'POST api/finance/payments/import',
        'GET api/finance/payments/{payment}',
        'GET api/finance/payments/{payment}/pdf',
        'POST api/finance/payments/{payment}/reversal',
        'POST api/finance/payments/{payment}/splits',
        'POST api/finance/print-batches',
        'GET api/finance/print-batches/{batch}',
        'GET api/finance/print-batches/{batch}/download',
        'GET api/finance/profiles',
        'PUT api/finance/profiles',
        'GET api/finance/refunds',
        'POST api/finance/refunds',
        'GET api/finance/revenue',
        'GET api/finance/schemes',
        'POST api/finance/schemes',
        'POST api/finance/schemes/starter',
        'PATCH api/finance/schemes/{scheme}',
        'DELETE api/finance/schemes/{scheme}',
        'GET api/finance/settings',
        'PUT api/finance/settings',
        'PUT api/finance/splits/{split}/allocations',
        'GET api/finance/sponsors',
        'POST api/finance/sponsors',
        'GET api/finance/sponsors/{sponsor}',
        'PATCH api/finance/sponsors/{sponsor}',
        'DELETE api/finance/sponsors/{sponsor}',
        'GET api/finance/structures',
        'POST api/finance/structures',
        'GET api/finance/structures/{structure}',
        'PUT api/finance/structures/{structure}',
        'DELETE api/finance/structures/{structure}',
        'POST api/finance/structures/{structure}/copy',
        'POST api/finance/structures/{structure}/new-version',
        'POST api/finance/structures/{structure}/submit',
        'GET api/finance/student-categories',
        'POST api/finance/student-categories',
        'PATCH api/finance/student-categories/{studentCategory}',
        'DELETE api/finance/student-categories/{studentCategory}',
        'GET api/finance/students/{student}/account',
        'GET api/finance/students/{student}/statement',
        'GET api/finance/students/{student}/statement/pdf',
    ];

    private School $school;

    private Exam $exam;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->school = (new DemoSchoolSeeder)->run('Gatimu Primary', 'gatimu', 'gatimu.educa.test');
        $this->exam = $this->tenancy()->asSchool($this->school, fn () => Exam::query()->firstOrFail());
        $this->tenancy()->forget();
        User::factory()->platformAdmin()->create(['username' => 'superadmin']);
    }

    private function lapse(string $paidUntil = 'yesterday'): void
    {
        SchoolSubscription::query()->where('school_id', $this->school->id)->update([
            'paid_until' => Carbon::parse($paidUntil, 'Africa/Nairobi')->toDateString(),
            'is_trial' => false,
        ]);
    }

    private function user(string $username): User
    {
        return User::query()->where('username', $username)->firstOrFail();
    }

    public function test_exactly_the_subscription_features_are_locked(): void
    {
        $subscribed = collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => in_array('subscribed', $route->gatherMiddleware(), true))
            ->map(fn (Route $route) => implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri())
            ->sort()->values()->all();

        $expected = self::LOCKED;
        sort($expected);

        $this->assertSame($expected, $subscribed);
    }

    public function test_a_lapsed_school_gets_402_on_every_locked_route_for_every_role(): void
    {
        $this->lapse();

        foreach (['admin', 'teacher', 'examiner'] as $username) {
            foreach (self::LOCKED as $route) {
                [$method, $uri] = explode(' ', $route, 2);
                $url = '/'.preg_replace('/\{\w+\}/', '1', strtr($uri, [
                    '{exam}' => (string) $this->exam->id, '{itemKey}' => '00000000-0000-4000-8000-000000000000',
                ]));

                $this->app['auth']->forgetGuards();
                $this->actingAs($this->user($username), 'sanctum')
                    ->json($method, $url)
                    ->assertStatus(402)
                    ->assertJsonPath('subscription_required', true)
                    ->assertJsonPath('subscription.status', 'overdue');
            }
        }
    }

    public function test_everything_else_stays_open_so_the_school_can_pay_and_reach_its_records(): void
    {
        $this->lapse();
        $admin = $this->user('admin');

        foreach (['/api/auth/me', '/api/exams', "/api/exams/{$this->exam->id}", '/api/students', '/api/staff', '/api/classes', '/api/dashboard', '/api/billing', '/api/me/exams'] as $url) {
            $this->actingAs($admin, 'sanctum')->getJson($url)->assertOk();
        }

        $this->actingAs($admin, 'sanctum')->getJson('/api/auth/me')
            ->assertJsonPath('data.school.subscription.status', 'overdue');
    }

    public function test_a_superadmin_can_still_look_into_a_locked_school(): void
    {
        $this->lapse();

        $this->actingAs($this->user('superadmin'), 'sanctum')
            ->withHeader('X-School', 'gatimu')
            ->getJson("/api/exams/{$this->exam->id}/marking")
            ->assertOk();
    }

    public function test_the_last_paid_day_is_open_all_day_in_nairobi_and_locked_from_midnight(): void
    {
        $this->travelTo(Carbon::parse('2026-10-31 23:30', 'Africa/Nairobi'));
        $this->lapse('2026-10-31');
        $examiner = $this->user('examiner');

        $this->actingAs($examiner, 'sanctum')->getJson("/api/exams/{$this->exam->id}/marking")->assertOk();

        $this->travelTo(Carbon::parse('2026-11-01 00:01', 'Africa/Nairobi'));
        $this->app['auth']->forgetGuards();
        $this->actingAs($examiner, 'sanctum')->getJson("/api/exams/{$this->exam->id}/marking")->assertStatus(402);
    }

    public function test_a_trial_counts_as_paid_and_a_school_with_no_subscription_is_locked(): void
    {
        $this->assertTrue(SchoolSubscription::query()->where('school_id', $this->school->id)->value('is_trial'));

        $admin = $this->user('admin');
        $this->actingAs($admin, 'sanctum')->getJson("/api/exams/{$this->exam->id}/marking")->assertOk();
        $this->actingAs($admin, 'sanctum')->getJson('/api/auth/me')->assertJsonPath('data.school.subscription.status', 'trial')
            ->assertJsonPath('data.school.subscription.days_left', 30);

        SchoolSubscription::query()->where('school_id', $this->school->id)->delete();
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'sanctum')->getJson("/api/exams/{$this->exam->id}/marking")->assertStatus(402);
    }

    public function test_new_schools_start_on_the_configured_trial(): void
    {
        config(['elimupass.billing.trial_days' => 14]);
        $school = School::query()->create(['name' => 'New School', 'slug' => 'new-school']);

        $subscription = SchoolSubscription::query()->where('school_id', $school->id)->sole();
        $this->assertTrue($subscription->is_trial);
        $this->assertSame(now('Africa/Nairobi')->addDays(13)->toDateString(), $subscription->paid_until->toDateString());
        $this->assertNull($subscription->price_kes);
    }
}
