<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lets a payment record outlive the account it belonged to.
 *
 * When an admin deletes a user we detach their transactions rather than
 * destroying them — erasing one account should not erase the financial history
 * needed for reconciliation or a refund dispute. That requires user_id to
 * accept NULL, which it previously did not.
 *
 * Raw SQL because altering an existing column through the schema builder needs
 * doctrine/dbal, which this project does not install.
 */
return new class extends Migration
{
    public function up()
    {
        // The foreign key must be dropped before the column can be modified,
        // then restored with ON DELETE SET NULL so the DB enforces the same
        // intent even if a delete ever bypasses the application layer.
        $this->dropForeignKeyIfExists();

        DB::statement('ALTER TABLE transactions MODIFY COLUMN user_id BIGINT UNSIGNED NULL');

        DB::statement(
            'ALTER TABLE transactions
             ADD CONSTRAINT transactions_user_id_foreign
             FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL'
        );
    }

    public function down()
    {
        $this->dropForeignKeyIfExists();

        // Rows detached from a deleted user cannot be restored to one, so they
        // are removed to satisfy the NOT NULL constraint being put back.
        DB::table('transactions')->whereNull('user_id')->delete();

        DB::statement('ALTER TABLE transactions MODIFY COLUMN user_id BIGINT UNSIGNED NOT NULL');
        DB::statement(
            'ALTER TABLE transactions
             ADD CONSTRAINT transactions_user_id_foreign
             FOREIGN KEY (user_id) REFERENCES users(id)'
        );
    }

    private function dropForeignKeyIfExists(): void
    {
        $exists = DB::select(
            "SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'transactions'
               AND COLUMN_NAME = 'user_id'
               AND REFERENCED_TABLE_NAME = 'users'"
        );

        foreach ($exists as $row) {
            DB::statement("ALTER TABLE transactions DROP FOREIGN KEY {$row->CONSTRAINT_NAME}");
        }
    }
};
