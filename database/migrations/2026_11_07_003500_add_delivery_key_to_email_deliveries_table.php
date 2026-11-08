<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_deliveries', function (Blueprint $table): void {
            $table->string('delivery_key')->nullable()->after('recipient_email');
        });

        if (DB::connection()->getDriverName() === 'sqlsrv') {
            DB::statement(
                'CREATE UNIQUE INDEX email_deliveries_delivery_key_unique ON email_deliveries (delivery_key) WHERE delivery_key IS NOT NULL',
            );

            return;
        }

        Schema::table('email_deliveries', function (Blueprint $table): void {
            $table->unique('delivery_key', 'email_deliveries_delivery_key_unique');
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlsrv') {
            DB::statement('DROP INDEX email_deliveries_delivery_key_unique ON email_deliveries');
        } else {
            Schema::table('email_deliveries', function (Blueprint $table): void {
                $table->dropUnique('email_deliveries_delivery_key_unique');
            });
        }

        Schema::table('email_deliveries', function (Blueprint $table): void {
            $table->dropColumn('delivery_key');
        });
    }
};
