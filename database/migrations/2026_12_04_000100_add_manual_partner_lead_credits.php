<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->applySchema(function (): void {
            Schema::table('partner_lead_credits', function (Blueprint $table) {
                $table->string('source', 16)->default('stripe');
                $table->uuid('manual_grant_key')->nullable()->unique();
                $table->timestamp('granted_at')->nullable();
                $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('grant_reason')->nullable();
                // A manual grant is an entitlement, not a Stripe purchase or invoice.
                $table->unsignedBigInteger('partner_subscription_id')->nullable()->change();
                $table->string('stripe_invoice_id')->nullable()->change();
                $table->timestamp('period_start')->nullable()->change();
                $table->timestamp('period_end')->nullable()->change();
                $table->timestamp('paid_at')->nullable()->change();
                $table->index(['partner_profile_id', 'source', 'granted_at'], 'partner_credits_manual_history_index');
            });
        });
    }

    public function down(): void
    {
        if (DB::table('partner_lead_credits')->where('source', '!=', 'stripe')
            ->orWhereNotNull('manual_grant_key')->orWhereNotNull('granted_at')->orWhereNotNull('grant_reason')
            ->orWhereNull('partner_subscription_id')->orWhereNull('stripe_invoice_id')
            ->orWhereNull('period_start')->orWhereNull('period_end')->orWhereNull('paid_at')->exists()) {
            throw new RuntimeException('Manual partner credits or incomplete purchase records exist. Preserve them before removing this schema.');
        }

        $this->applySchema(function (): void {
            Schema::table('partner_lead_credits', function (Blueprint $table) {
                $table->dropForeign(['granted_by_user_id']);
                $table->dropUnique(['manual_grant_key']);
                $table->dropIndex('partner_credits_manual_history_index');
                $table->dropColumn(['source', 'manual_grant_key', 'granted_at', 'granted_by_user_id', 'grant_reason']);
                $table->unsignedBigInteger('partner_subscription_id')->nullable(false)->change();
                $table->string('stripe_invoice_id')->nullable(false)->change();
                $table->timestamp('period_start')->nullable(false)->change();
                $table->timestamp('period_end')->nullable(false)->change();
                $table->timestamp('paid_at')->nullable(false)->change();
            });
        });
    }

    private function applySchema(callable $callback): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $callback();

            return;
        }
        // Table rebuilds must not null the credit links on existing deliveries.
        if (DB::transactionLevel() > 0) {
            throw new RuntimeException('Run the manual partner credit migration outside an existing SQLite transaction.');
        }
        Schema::withoutForeignKeyConstraints(fn () => DB::transaction($callback));
    }
};
