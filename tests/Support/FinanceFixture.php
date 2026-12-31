<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Academics\Models\AcademicYear;
use App\Domain\Academics\Models\Grade;
use App\Domain\Academics\Models\SchoolClass;
use App\Domain\Academics\Models\Term;
use App\Domain\Billing\Modules;
use App\Domain\Billing\SchoolModules;
use App\Domain\Finance\Enums\DocumentStatus;
use App\Domain\Finance\Enums\DocumentType;
use App\Domain\Finance\Enums\FeeKind;
use App\Domain\Finance\Enums\PaymentMethod;
use App\Domain\Finance\Ledger\LedgerAllocator;
use App\Domain\Finance\Ledger\Money;
use App\Domain\Finance\Ledger\NumberSequence;
use App\Domain\Finance\Models\FeeCategory;
use App\Domain\Finance\Models\FeeDocument;
use App\Domain\Finance\Models\FeeDocumentLine;
use App\Domain\Finance\Models\FeePayment;
use App\Domain\Finance\Models\FeePaymentSplit;
use App\Domain\Finance\Models\Guardian;
use App\Domain\Finance\Models\GuardianLink;
use App\Domain\People\Models\Role;
use App\Domain\People\Models\Student;
use App\Domain\People\Models\StudentEnrolment;
use App\Domain\People\Models\User;
use App\Domain\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;

/**
 * A school with the finance module, for tests. Writes rows straight to the
 * tables, so each area's tests need no other area's services.
 *
 * Use in a TestCase with RefreshDatabase; call setUpFinance() in setUp(). The
 * school stays the current tenant. Today is 2026-03-15 in Nairobi.
 */
trait FinanceFixture
{
    protected School $school;

    protected User $admin;

    protected User $superadmin;

    protected AcademicYear $year;

    /** @var array<int, Term> term number => term. 1: Jan-Apr, 2: May-Aug, 3: Sep-Nov 2026 */
    protected array $terms;

    protected Grade $grade;

    protected SchoolClass $class;

    protected FeeCategory $tuition;

    protected FeeCategory $transport;

    protected FeeCategory $caution;

    protected function setUpFinance(): void
    {
        $this->travelTo('2026-03-15 09:00:00');
        $this->seedReferenceData();

        $this->school = $this->financeSchool('Hilltop');
        $this->superadmin = User::factory()->platformAdmin()->create();
        $this->admin = User::factory()->withRole(Role::SCHOOL_ADMIN)->create(['school_id' => $this->school->id, 'email' => 'admin@hilltop.test']);

        $this->year = AcademicYear::factory()->current()->create(['school_id' => $this->school->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        foreach ([1 => ['2026-01-05', '2026-04-10'], 2 => ['2026-05-04', '2026-08-07'], 3 => ['2026-09-01', '2026-11-20']] as $n => [$from, $to]) {
            $this->terms[$n] = Term::factory()->create([
                'school_id' => $this->school->id, 'academic_year_id' => $this->year->id, 'term_number' => $n, 'name' => "Term {$n}",
                'starts_on' => $from, 'ends_on' => $to, 'is_current' => $n === 1,
            ]);
        }

        $this->grade = Grade::query()->orderBy('ordinal')->firstOrFail();
        $this->class = $this->makeClass('Grade A Blue');

        $this->actingForSchool($this->school);
        $this->tuition = $this->category('Tuition', order: 1);
        $this->transport = $this->category('Transport', order: 2);
        $this->caution = $this->category('Caution money', FeeKind::RefundableDeposit, 3);
    }

    protected function financeSchool(string $name): School
    {
        $school = School::factory()->create(['name' => $name, 'timezone' => 'Africa/Nairobi']);
        app(SchoolModules::class)->set($school, Modules::FINANCE, true, null, null, 'Test');

        return $school;
    }

    protected function makeClass(string $name, ?Grade $grade = null): SchoolClass
    {
        return SchoolClass::factory()->withoutStream()->create(['school_id' => $this->school->id, 'grade_id' => ($grade ?? $this->grade)->id, 'name' => $name]);
    }

    protected function category(string $name, FeeKind $kind = FeeKind::Income, int $order = 0): FeeCategory
    {
        return FeeCategory::query()->create(['school_id' => $this->school->id, 'name' => $name, 'kind' => $kind, 'sort_order' => $order]);
    }

    /** An enrolled pupil, linked to the guardian if one is given. */
    protected function pupil(string $first = 'Amani', ?SchoolClass $class = null, ?Guardian $guardian = null): Student
    {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'middle_name' => null, 'last_name' => 'Test', 'guardian_name' => null, 'guardian_phone' => null,
        ]);
        StudentEnrolment::factory()->create([
            'school_id' => $this->school->id, 'student_id' => $student->id, 'academic_year_id' => $this->year->id, 'class_id' => ($class ?? $this->class)->id, 'status' => 'active',
        ]);

        if ($guardian) {
            GuardianLink::query()->create(['school_id' => $this->school->id, 'guardian_id' => $guardian->id, 'student_id' => $student->id]);
        }

        return $student;
    }

    protected function guardian(string $name = 'Test Parent', ?string $phone = '0712000001', ?string $email = null): Guardian
    {
        return Guardian::query()->create([
            'school_id' => $this->school->id, 'name' => $name, 'phone' => $phone, 'phone_norm' => $phone ? '254'.substr($phone, 1) : null, 'email' => $email,
        ]);
    }

    /**
     * An issued charge, not yet settled against any payment.
     *
     * @param  list<array{0: FeeCategory|null, 1: int|string, 2: string}>  $lines  [category, shillings, due_on]
     */
    protected function charge(Student $student, array $lines, string $issuedOn = '2026-01-05', DocumentType $type = DocumentType::Invoice, ?Term $term = null): FeeDocument
    {
        $term ??= $this->terms[1];
        $guardian = GuardianLink::query()->where('student_id', $student->id)->where('is_primary', true)->first()?->guardian;
        $enrolment = $student->enrolmentFor($this->year->id);

        return DB::transaction(function () use ($student, $lines, $issuedOn, $type, $term, $guardian, $enrolment): FeeDocument {
            $document = FeeDocument::query()->create([
                'school_id' => $this->school->id, 'type' => $type, 'status' => DocumentStatus::Issued,
                'number' => app(NumberSequence::class)->next($type->prefix(), $issuedOn),
                'student_id' => $student->id, 'academic_year_id' => $this->year->id, 'term_id' => $term->id,
                'class_id' => $enrolment?->class_id, 'class_name' => $enrolment?->schoolClass?->name,
                'guardian_id' => $guardian?->id, 'guardian_name' => $guardian?->name,
                'total' => Money::decimal(array_sum(array_map(fn ($l) => Money::cents($l[1]), $lines))), 'issued_on' => $issuedOn,
            ]);

            foreach ($lines as [$category, $amount, $due]) {
                FeeDocumentLine::query()->create([
                    'school_id' => $this->school->id, 'fee_document_id' => $document->id, 'student_id' => $student->id,
                    'fee_category_id' => $category?->id, 'description' => $category?->name ?? 'Balance brought forward', 'amount' => $amount, 'due_on' => $due,
                ]);
            }

            return $document->load('lines');
        });
    }

    /** An issued credit note against one charge line. */
    protected function credit(FeeDocumentLine $line, int|string $amount, string $on = '2026-03-01'): FeeDocument
    {
        return DB::transaction(function () use ($line, $amount, $on): FeeDocument {
            $document = FeeDocument::query()->create([
                'school_id' => $this->school->id, 'type' => DocumentType::CreditNote, 'status' => DocumentStatus::Issued,
                'number' => app(NumberSequence::class)->next('CN', $on), 'student_id' => $line->student_id, 'academic_year_id' => $this->year->id,
                'term_id' => $line->document->term_id, 'related_document_id' => $line->fee_document_id, 'total' => $amount, 'issued_on' => $on, 'reason' => 'Test',
            ]);
            FeeDocumentLine::query()->create([
                'school_id' => $this->school->id, 'fee_document_id' => $document->id, 'student_id' => $line->student_id, 'fee_category_id' => $line->fee_category_id,
                'description' => $line->description, 'amount' => $amount, 'against_line_id' => $line->id,
            ]);

            return $document;
        });
    }

    /**
     * A payment shared between pupils, and (unless told not to) settled.
     *
     * @param  list<array{0: Student, 1: int|string}>  $shares  what is left of $amount stays unidentified
     */
    protected function pay(int|string $amount, array $shares = [], string $on = '2026-03-01', PaymentMethod $method = PaymentMethod::Cash, bool $settle = true): FeePayment
    {
        return DB::transaction(function () use ($amount, $shares, $on, $method, $settle): FeePayment {
            $payment = FeePayment::query()->create([
                'school_id' => $this->school->id, 'number' => app(NumberSequence::class)->next('RCT', $on), 'payer_type' => 'other', 'payer_name' => 'Test Payer',
                'method' => $method, 'amount' => $amount, 'received_on' => $on,
            ]);

            foreach ($shares as [$student, $share]) {
                FeePaymentSplit::query()->create([
                    'school_id' => $this->school->id, 'fee_payment_id' => $payment->id, 'student_id' => $student->id, 'amount' => $share, 'split_on' => $on,
                ]);
                if ($settle) {
                    app(LedgerAllocator::class)->settle($student->id);
                }
            }

            return $payment->load('splits');
        });
    }

    /** Signs in, forgetting the last user: Sanctum's guard would otherwise keep them for the whole test. */
    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'sanctum');

        return $user->school_id === null ? $this->withHeader('X-School', $this->school->slug) : $this;
    }

    /** A staff member whose role holds only these permissions. */
    protected function staffWith(string ...$permissions): User
    {
        $name = 'Role '.uniqid();
        $role = $this->as($this->admin)->postJson('/api/roles', ['name' => $name, 'permissions' => $permissions])->assertCreated()->json('data');
        $user = User::factory()->create(['school_id' => $this->school->id]);
        $user->roles()->attach($role['id'], ['school_id' => $this->school->id]);
        $this->actingForSchool($this->school);

        return $user;
    }
}
