<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Database-level guards for financial invariants, so a bug or a manual SQL
 * fix cannot persist an impossible balance. Application services remain the
 * primary validation layer; these constraints are the last line of defence.
 *
 * Cross-row rules (invoice total = sum of item totals, allocation total =
 * payment amount) cannot be expressed as CHECK constraints and stay in the
 * services and their tests.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->supportsCheckConstraints()) {
            return;
        }

        foreach ($this->constraints() as [$table, $name, $expression]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }

    public function down(): void
    {
        if (! $this->supportsCheckConstraints()) {
            return;
        }

        $dropClause = DB::getDriverName() === 'mysql' ? 'DROP CHECK' : 'DROP CONSTRAINT';

        foreach (array_reverse($this->constraints()) as [$table, $name]) {
            DB::statement("ALTER TABLE {$table} {$dropClause} {$name}");
        }
    }

    /**
     * SQLite cannot add constraints to existing tables. The test suite and
     * production use MySQL.
     */
    private function supportsCheckConstraints(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'], true);
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function constraints(): array
    {
        return [
            ['invoices', 'chk_invoices_paid_within_total', 'amount_paid >= 0 AND amount_paid <= total_amount'],
            ['invoices', 'chk_invoices_balance_matches', 'balance = total_amount - amount_paid'],
            ['invoices', 'chk_invoices_status_valid', "status IN ('UNPAID', 'PARTIALLY_PAID', 'PAID', 'CANCELLED')"],
            [
                'invoices',
                'chk_invoices_status_matches_amounts',
                "status = 'CANCELLED'"
                ." OR (status = 'UNPAID' AND amount_paid = 0)"
                ." OR (status = 'PARTIALLY_PAID' AND amount_paid > 0 AND balance > 0)"
                ." OR (status = 'PAID' AND balance = 0)",
            ],

            ['invoice_items', 'chk_invoice_items_quantity_positive', 'quantity > 0'],
            ['invoice_items', 'chk_invoice_items_amounts_non_negative', 'unit_amount >= 0 AND total_amount >= 0'],
            ['invoice_items', 'chk_invoice_items_total_matches', 'total_amount = ROUND(quantity * unit_amount, 2)'],
            ['invoice_items', 'chk_invoice_items_paid_within_total', 'amount_paid >= 0 AND amount_paid <= total_amount'],
            ['invoice_items', 'chk_invoice_items_balance_matches', 'balance = total_amount - amount_paid'],

            ['fee_structures', 'chk_fee_structures_amount_non_negative', 'amount >= 0'],
            ['payments', 'chk_payments_amount_positive', 'amount > 0'],
            ['payment_allocations', 'chk_payment_allocations_amount_positive', 'amount > 0'],
            ['refunds', 'chk_refunds_amount_positive', 'amount > 0'],
        ];
    }
};
