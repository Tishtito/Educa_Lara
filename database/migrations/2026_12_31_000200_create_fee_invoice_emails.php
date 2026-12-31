<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_invoice_runs', function (Blueprint $table): void {
            $table->boolean('email_guardians')->default(false)->after('issued_on');
        });

        // A family's invoice for a term, emailed. Whether it went is asked per
        // run, so emailing a run again reaches only those it has not reached.
        Schema::create('fee_invoice_emails', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guardian_id')->constrained()->cascadeOnDelete();
            $table->foreignId('term_id')->constrained();
            $table->foreignId('fee_invoice_run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipient', 190);
            $table->string('status', 16)->default('queued');   // queued | sent | failed
            $table->string('error', 255)->nullable();           // for the bursar; the mail server's own words are in email_log
            $table->timestamp('send_after')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['fee_invoice_run_id', 'guardian_id'], 'fee_invoice_emails_run_idx');
            $table->index(['school_id', 'guardian_id', 'term_id'], 'fee_invoice_emails_guardian_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_invoice_emails');
        Schema::table('fee_invoice_runs', function (Blueprint $table): void {
            $table->dropColumn('email_guardians');
        });
    }
};
