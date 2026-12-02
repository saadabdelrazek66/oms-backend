<?php

use App\Models\VaultPlatform;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vault_platforms', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->unique();
            $table->string('category', 60)->default('أخرى');
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        VaultPlatform::syncDefaultsAndExisting();
    }

    public function down(): void
    {
        Schema::dropIfExists('vault_platforms');
    }
};
