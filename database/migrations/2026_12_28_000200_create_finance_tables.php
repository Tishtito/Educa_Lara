<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * School fees (docs/finance.md). New build: legacy had none.
 *
 * Nothing here stores a balance. What a pupil owes is always worked out from
 * issued lines, less credit notes, awards and allocations. Issued rows are
 * never edited: corrections are new rows, and undone allocations keep their row
 * with reversed_on set, so any past date can be reported exactly.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->setup();
        $this->structures();
        $this->billing();
        $this->money();
        $this->control();
    }

    private function owned(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('school_id')->constrained()->cascadeOnDelete();
    }

    private function user(Blueprint $table, string $column): void
    {
        $table->foreignId($column)->nullable()->constrained('users')->nullOnDelete();
    }

    private function setup(): void
    {
        Schema::create('fee_categories', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            // income | refundable_deposit. A deposit is a liability, never revenue.
            $table->string('kind', 24);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'fee_categories_school_name_unique');
        });

        Schema::create('fee_student_categories', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'fee_student_categories_school_name_unique');
        });

        // Per year: a day scholar this year may board next year.
        Schema::create('student_fee_profiles', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('academic_year_id')->constrained()->cascadeOnDelete();
            $table->string('residence', 16)->default('day');   // day | boarding
            $table->foreignId('fee_student_category_id')->nullable()->constrained()->nullOnDelete();
            $this->user($table, 'updated_by');
            $table->timestamps();

            $table->unique(['school_id', 'student_id', 'academic_year_id'], 'sfp_school_student_year_unique');
        });

        Schema::create('guardians', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('name', 160);
            $table->string('phone', 40)->nullable();
            // Not unique: one phone under two names is kept as two guardians and
            // flagged, because only the school knows whether they are one person.
            $table->string('phone_norm', 20)->nullable();
            $table->string('email', 190)->nullable();
            $table->boolean('needs_review')->default(false);
            $table->timestamps();

            $table->index(['school_id', 'phone_norm'], 'guardians_school_phone_idx');
            $table->index(['school_id', 'name'], 'guardians_school_name_idx');
        });

        Schema::create('guardian_student', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('guardian_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('relationship', 40)->nullable();
            // The one billed: at most one per pupil, kept by GuardianService.
            $table->boolean('is_primary')->default(true);
            $table->string('source', 16)->default('manual');   // synced | manual; manual always wins
            $table->timestamps();

            $table->unique(['school_id', 'guardian_id', 'student_id'], 'guardian_student_unique');
            $table->index(['school_id', 'student_id'], 'guardian_student_student_idx');
        });
    }

    private function structures(): void
    {
        Schema::create('fee_structures', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('academic_year_id')->constrained();
            $table->string('name', 160);
            $table->unsignedSmallInteger('version')->default(1);
            $table->foreignId('previous_id')->nullable()->constrained('fee_structures')->nullOnDelete();
            $table->string('status', 16)->default('draft');   // draft | submitted | approved | superseded
            $table->string('notes', 1000)->nullable();
            $this->user($table, 'created_by');
            $this->user($table, 'approved_by');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'academic_year_id', 'status'], 'fee_structures_year_status_idx');
        });

        // Exactly one of grade_id and class_id. A class target beats its grade's.
        Schema::create('fee_structure_targets', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('fee_structure_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained();
            $table->foreignId('class_id')->nullable()->constrained('classes');
            $table->timestamps();

            $table->unique(['school_id', 'fee_structure_id', 'grade_id', 'class_id'], 'fst_target_unique');
        });

        Schema::create('fee_structure_items', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('fee_structure_id')->constrained()->cascadeOnDelete();
            // The same charge across versions of a structure, so pupils who take
            // an optional item keep it when a new version is approved.
            $table->uuid('item_key');
            $table->foreignId('fee_category_id')->constrained();
            $table->foreignId('term_id')->constrained();
            $table->string('description', 255)->nullable();
            $table->decimal('amount', 12, 2);
            $table->date('due_on');
            $table->string('residence', 16)->nullable();   // NULL: day and boarding alike
            $table->foreignId('fee_student_category_id')->nullable()->constrained();   // NULL: every category
            $table->boolean('is_optional')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['school_id', 'fee_structure_id', 'item_key'], 'fsi_structure_key_unique');
        });

        Schema::create('student_optional_fees', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->uuid('item_key');
            $this->user($table, 'created_by');
            $table->timestamps();

            $table->unique(['school_id', 'student_id', 'item_key'], 'sof_student_key_unique');
        });
    }

    private function billing(): void
    {
        Schema::create('fee_schemes', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('name', 160);
            $table->string('description', 500)->nullable();
            // school: the school gives the money up. sponsor: somebody else owes it.
            $table->string('funding', 16);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'fee_schemes_school_name_unique');
        });

        Schema::create('fee_sponsors', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('name', 160);
            $table->string('contact_name', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 190)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'fee_sponsors_school_name_unique');
        });

        Schema::create('fee_awards', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('student_id')->constrained();
            $table->foreignId('fee_scheme_id')->constrained();
            $table->foreignId('fee_sponsor_id')->nullable()->constrained();   // required when the scheme is sponsor-funded
            $table->foreignId('academic_year_id')->constrained();
            $table->foreignId('term_id')->nullable()->constrained();          // NULL: every term of the year
            $table->string('value_type', 16);                                 // percent | fixed (fixed: per term)
            $table->decimal('value', 12, 2);
            $table->string('status', 16)->default('pending');                 // pending | approved | rejected | ended
            $table->string('reason', 500);
            $this->user($table, 'created_by');
            $this->user($table, 'approved_by');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'student_id', 'academic_year_id', 'status'], 'fee_awards_student_year_idx');
        });

        // The fee types an award covers. None: every income type (never deposits).
        Schema::create('fee_award_categories', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('fee_award_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_category_id')->constrained();

            $table->unique(['school_id', 'fee_award_id', 'fee_category_id'], 'fac_award_category_unique');
        });

        Schema::create('fee_invoice_runs', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('academic_year_id')->constrained();
            $table->foreignId('term_id')->constrained();
            $table->json('scope');                               // {grade_ids: [], class_ids: []}; both empty: whole school
            $table->date('issued_on');
            $table->string('status', 16)->default('queued');     // queued | running | completed | failed
            $table->unsignedInteger('invoices_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->json('problems')->nullable();
            $table->text('error')->nullable();
            $this->user($table, 'requested_by');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'term_id'], 'fee_invoice_runs_term_idx');
        });

        Schema::create('fee_documents', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('type', 20);                          // invoice | debit_note | credit_note | opening_balance
            $table->string('status', 16);                        // pending | issued | rejected (only notes are ever pending)
            $table->string('number', 30)->nullable();            // given when issued, so rejected notes leave no gap
            // "{student}:{term}" on term invoices only: at most one each.
            $table->string('invoice_key', 60)->nullable();
            $table->foreignId('student_id')->constrained();
            $table->foreignId('academic_year_id')->constrained();
            $table->foreignId('term_id')->nullable()->constrained();
            // Who and where the pupil was when it was issued.
            $table->foreignId('class_id')->nullable()->constrained('classes');
            $table->string('class_name', 120)->nullable();
            $table->foreignId('guardian_id')->nullable()->constrained()->nullOnDelete();
            $table->string('guardian_name', 160)->nullable();
            $table->foreignId('fee_structure_id')->nullable()->constrained();
            $table->foreignId('fee_invoice_run_id')->nullable()->constrained();
            $table->foreignId('related_document_id')->nullable()->constrained('fee_documents');
            $table->decimal('total', 12, 2);                     // the sum of its lines, always positive
            $table->date('issued_on')->nullable();
            $table->string('reason', 500)->nullable();
            $this->user($table, 'created_by');
            $this->user($table, 'issued_by');
            $table->timestamps();

            $table->unique(['school_id', 'number'], 'fee_documents_school_number_unique');
            $table->unique(['school_id', 'invoice_key'], 'fee_documents_invoice_key_unique');
            $table->index(['school_id', 'student_id', 'status'], 'fee_documents_student_idx');
            $table->index(['school_id', 'term_id', 'type'], 'fee_documents_term_type_idx');
            $table->index(['school_id', 'guardian_id'], 'fee_documents_guardian_idx');
        });

        Schema::create('fee_document_lines', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('fee_document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained();
            $table->foreignId('fee_category_id')->nullable()->constrained();   // NULL only on opening balances
            $table->uuid('item_key')->nullable();
            $table->string('description', 255);
            $table->decimal('amount', 12, 2);                    // always positive; the document's type gives the sign
            $table->date('due_on')->nullable();                  // set on charges, NULL on credit-note lines
            // Credit-note lines only: the charge they reduce.
            $table->foreignId('against_line_id')->nullable()->constrained('fee_document_lines');
            $table->timestamps();

            $table->index(['school_id', 'student_id'], 'fdl_school_student_idx');
            $table->index(['school_id', 'due_on'], 'fdl_school_due_idx');
        });

        Schema::create('fee_award_applications', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('fee_award_id')->constrained();
            $table->foreignId('fee_sponsor_id')->nullable()->constrained();   // set: this amount is owed by the sponsor
            $table->foreignId('student_id')->constrained();
            $table->foreignId('fee_document_line_id')->constrained();
            $table->decimal('amount', 12, 2);
            $table->date('applied_on');
            $table->date('reversed_on')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'student_id'], 'faa_school_student_idx');
            $table->index(['school_id', 'fee_sponsor_id'], 'faa_school_sponsor_idx');
        });
    }

    private function money(): void
    {
        Schema::create('fee_payments', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('number', 30);                        // the receipt number
            $table->string('payer_type', 16);                    // guardian | sponsor | other
            $table->foreignId('guardian_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('fee_sponsor_id')->nullable()->constrained();
            $table->string('payer_name', 160)->nullable();
            $table->string('payer_phone', 40)->nullable();
            // cash | bank | cheque | mpesa | other are money received. opening
            // (a credit brought forward) and deposit_transfer (a deposit used
            // for fees) are not, and are left out of collections.
            $table->string('method', 20);
            $table->string('reference', 120)->nullable();
            // PaymentReference::key() while the payment stands; cleared by a reversal
            // so the same slip can be recorded again correctly.
            $table->string('reference_key', 150)->nullable();
            // Made by the form that sent it, so sending it again after a lost
            // connection finds this payment instead of recording another.
            $table->uuid('client_key')->nullable();
            // Of everything that form held, to tell a repeat from a changed one.
            $table->char('client_hash', 64)->nullable();
            $table->decimal('amount', 12, 2);
            $table->date('received_on');
            $table->string('notes', 500)->nullable();
            $table->string('status', 16)->default('recorded');   // recorded | reversed
            $table->date('reversed_on')->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $this->user($table, 'reversed_by');
            $this->user($table, 'recorded_by');
            $table->timestamps();

            $table->unique(['school_id', 'number'], 'fee_payments_school_number_unique');
            $table->unique(['school_id', 'reference_key'], 'fee_payments_reference_unique');
            $table->unique(['school_id', 'client_key'], 'fee_payments_client_key_unique');
            $table->index(['school_id', 'received_on'], 'fee_payments_received_idx');
        });

        // How a payment is shared. What no active split covers is unidentified.
        // student_id: that pupil's money. fee_sponsor_id: held for the sponsor's
        // account. Neither: money being refunded without ever being identified.
        Schema::create('fee_payment_splits', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('fee_payment_id')->constrained();
            $table->foreignId('student_id')->nullable()->constrained();
            $table->foreignId('fee_sponsor_id')->nullable()->constrained();
            $table->decimal('amount', 12, 2);
            $table->date('split_on');
            $table->date('reversed_on')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'student_id'], 'fps_school_student_idx');
        });

        Schema::create('fee_refunds', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('number', 30)->nullable();            // given on approval
            $table->string('source', 16);                        // prepayment | deposit | unidentified | sponsor
            $table->string('destination', 16);                   // paid_out | fees (deposits only)
            $table->foreignId('student_id')->nullable()->constrained();
            $table->foreignId('fee_sponsor_id')->nullable()->constrained();        // sponsor: whose overpayment
            $table->foreignId('fee_payment_id')->nullable()->constrained();        // unidentified: which payment
            $table->foreignId('fee_category_id')->nullable()->constrained();       // deposit: which deposit
            $table->foreignId('transfer_payment_id')->nullable()->constrained('fee_payments');   // fees: the deposit_transfer made
            $table->decimal('amount', 12, 2);
            $table->string('method', 20)->nullable();
            $table->string('reference', 120)->nullable();
            $table->string('paid_to', 160)->nullable();
            $table->string('reason', 500);
            $table->string('status', 16)->default('pending');    // pending | approved | rejected
            $table->date('refunded_on')->nullable();             // set on approval
            $this->user($table, 'created_by');
            $this->user($table, 'approved_by');
            $table->timestamps();

            $table->unique(['school_id', 'number'], 'fee_refunds_school_number_unique');
            $table->index(['school_id', 'student_id', 'status'], 'fee_refunds_student_idx');
        });

        // Part of a split put to one use: exactly one of the three targets.
        // What no active allocation covers of a pupil's split is their prepayment.
        Schema::create('fee_allocations', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('fee_payment_split_id')->constrained();
            $table->foreignId('fee_document_line_id')->nullable()->constrained();
            $table->foreignId('fee_award_application_id')->nullable()->constrained();
            $table->foreignId('fee_refund_id')->nullable()->constrained();
            $table->decimal('amount', 12, 2);
            $table->date('allocated_on');
            $table->date('reversed_on')->nullable();
            $this->user($table, 'created_by');
            $table->timestamps();

            $table->index(['school_id', 'fee_document_line_id'], 'fee_allocations_line_idx');
            $table->index(['school_id', 'fee_award_application_id'], 'fee_allocations_application_idx');
        });
    }

    private function control(): void
    {
        // Every request for approval and what was decided. The subject's own
        // status follows it (App\Domain\Finance\Approvals).
        Schema::create('fee_approvals', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('subject_type', 24);   // structure | award | note | refund | reversal
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('student_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 255);
            $table->decimal('amount', 12, 2)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('status', 16)->default('pending');   // pending | approved | rejected
            $this->user($table, 'requested_by');
            $this->user($table, 'decided_by');
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status'], 'fee_approvals_status_idx');
            $table->index(['school_id', 'subject_type', 'subject_id'], 'fee_approvals_subject_idx');
        });

        Schema::create('fee_sequences', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('kind', 8);            // INV, DN, CN, OB, RCT, RF
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last')->default(0);
            $table->timestamps();

            $table->unique(['school_id', 'kind', 'year'], 'fee_sequences_unique');
        });

        // Large PDFs made on a worker, like report_card_batches.
        Schema::create('fee_print_batches', function (Blueprint $table): void {
            $this->owned($table);
            $table->string('kind', 24);           // invoices | statements | notices
            $table->json('params');
            $table->string('status', 16)->default('queued');   // queued | running | completed | failed
            $table->unsignedInteger('documents_count')->nullable();
            $table->string('storage_path')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->text('error')->nullable();
            $this->user($table, 'requested_by');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'finished_at'], 'fee_print_batches_status_idx');
        });

        // Balance notices sent, so nobody is reminded twice for one day.
        Schema::create('fee_notices', function (Blueprint $table): void {
            $this->owned($table);
            $table->foreignId('guardian_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 16);        // email
            $table->decimal('balance', 12, 2);
            $table->date('as_of');
            $table->boolean('is_automatic')->default(false);
            $this->user($table, 'sent_by');
            $table->timestamps();

            $table->index(['school_id', 'guardian_id', 'as_of'], 'fee_notices_guardian_idx');
        });
    }

    public function down(): void
    {
        foreach ([
            'fee_notices', 'fee_print_batches', 'fee_sequences', 'fee_approvals', 'fee_allocations', 'fee_refunds',
            'fee_payment_splits', 'fee_payments', 'fee_award_applications', 'fee_document_lines', 'fee_documents',
            'fee_invoice_runs', 'fee_award_categories', 'fee_awards', 'fee_sponsors', 'fee_schemes', 'student_optional_fees',
            'fee_structure_items', 'fee_structure_targets', 'fee_structures', 'guardian_student', 'guardians',
            'student_fee_profiles', 'fee_student_categories', 'fee_categories',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
