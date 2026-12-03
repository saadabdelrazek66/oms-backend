<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('quotation_number', 40)->unique();
            $table->string('document_type', 20)->default('quotation'); // quotation, invoice
            $table->string('status', 20)->default('draft'); // draft, sent, approved, rejected, invoiced, cancelled
            $table->string('title', 200)->nullable();

            // Client info (either linked registered client or external prospect snapshot)
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->string('client_name', 191);
            $table->string('client_company', 191)->nullable();
            $table->string('client_phone', 50)->nullable();
            $table->string('client_email', 150)->nullable();
            $table->string('client_address', 255)->nullable();

            // Dates & Currency
            $table->date('issue_date');
            $table->date('valid_until')->nullable();
            $table->string('currency', 3)->default('EGP');

            // Financial Totals (computed strictly with bcmath on server)
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->string('discount_type', 20)->default('none'); // none, percentage, fixed
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2)->default(0);

            $table->text('notes')->nullable();
            $table->text('terms_and_conditions')->nullable();
            $table->foreignId('converted_from_id')->nullable()->constrained('quotations')->nullOnDelete();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['document_type', 'status', 'issue_date'], 'q_type_status_date_idx');
            $table->index(['client_id', 'issue_date'], 'q_client_date_idx');
            $table->index(['status', 'valid_until'], 'q_status_valid_idx');
            $table->index('created_at', 'q_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quotations');
    }
};
