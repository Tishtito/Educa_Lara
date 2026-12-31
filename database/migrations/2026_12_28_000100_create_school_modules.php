<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional add-ons to a school's subscription (docs/billing.md). A row is kept
 * when a module is removed, so adding it back finds its last price; the
 * module's own data is never touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_modules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('module', 32);
            // Added to the base price each cycle. NULL: included at no charge.
            $table->unsignedInteger('price_kes')->nullable();
            $table->timestamp('enabled_at')->nullable();
            $table->timestamp('disabled_at')->nullable();   // NULL while the school has it
            $table->timestamps();

            $table->unique(['school_id', 'module'], 'school_modules_school_module_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_modules');
    }
};
