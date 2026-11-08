<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table): void {
            $table->string('pdf_status', 16)->default('PENDING')->after('generated_at');
            $table->unsignedInteger('pdf_attempts')->default(0)->after('pdf_status');
            $table->timestamp('pdf_processing_started_at')->nullable()->after('pdf_attempts');
            $table->timestamp('pdf_generated_at')->nullable()->after('pdf_processing_started_at');
            $table->string('pdf_failure_reason', 500)->nullable()->after('pdf_generated_at');
            $table->index(['pdf_status', 'pdf_processing_started_at'], 'receipts_pdf_recovery_index');
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table): void {
            $table->dropIndex('receipts_pdf_recovery_index');
            $table->dropColumn([
                'pdf_status',
                'pdf_attempts',
                'pdf_processing_started_at',
                'pdf_generated_at',
                'pdf_failure_reason',
            ]);
        });
    }
};
