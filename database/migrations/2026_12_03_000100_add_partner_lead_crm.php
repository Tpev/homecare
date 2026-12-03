<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SQLite must disable foreign keys before opening the table-rebuild transaction.
    public $withinTransaction = false;

    public function up(): void
    {
        $this->applySchema(function (): void {
            Schema::table('partner_leads', function (Blueprint $table) {
                $table->string('origin', 16)->default('lolo');
                $table->string('sales_status', 24)->default('new');
                $table->date('follow_up_on')->nullable();
                // A partner's own contact has no purchased source or sharing attestations.
                // The original source/category unique index continues to protect deliveries.
                $table->unsignedBigInteger('source_lead_id')->nullable()->change();
                $table->timestamp('sharing_confirmed_at')->nullable()->change();
                $table->timestamp('geography_confirmed_at')->nullable()->change();
                $table->index(['partner_profile_id', 'sales_status', 'follow_up_on'], 'partner_leads_crm_pipeline_index');
                $table->index(['partner_profile_id', 'origin'], 'partner_leads_crm_origin_index');
            });

            Schema::create('partner_lead_activities', function (Blueprint $table) {
                $table->id();
                $table->foreignId('partner_lead_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('type', 24);
                $table->text('body')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->index(['partner_lead_id', 'created_at']);
            });
        });
    }

    public function down(): void
    {
        // Never erase a partner's contacts or working history as a side effect of rollback.
        if (DB::table('partner_leads')->where('origin', 'manual')
            ->orWhere('sales_status', '!=', 'new')->orWhereNotNull('follow_up_on')->exists()
            || DB::table('partner_lead_activities')->exists()) {
            throw new RuntimeException('Partner CRM contains user data. Preserve or export it before removing this schema.');
        }

        $this->applySchema(function (): void {
            Schema::dropIfExists('partner_lead_activities');
            Schema::table('partner_leads', function (Blueprint $table) {
                $table->dropIndex('partner_leads_crm_pipeline_index');
                $table->dropIndex('partner_leads_crm_origin_index');
                $table->dropColumn(['origin', 'sales_status', 'follow_up_on']);
                $table->unsignedBigInteger('source_lead_id')->nullable(false)->change();
                $table->timestamp('sharing_confirmed_at')->nullable(false)->change();
                $table->timestamp('geography_confirmed_at')->nullable(false)->change();
            });
        });
    }

    private function applySchema(callable $callback): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $callback();

            return;
        }

        // Otherwise dropping the old table would null existing delivery-claim links.
        if (DB::transactionLevel() > 0) {
            throw new RuntimeException('Run the partner CRM schema migration outside an existing SQLite transaction.');
        }
        Schema::withoutForeignKeyConstraints(fn () => DB::transaction($callback));
    }
};
