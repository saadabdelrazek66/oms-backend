<?php

use App\Modules\Attendance\Enums\PresenceCheckStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_presence_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_record_id')->constrained('attendance_records')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('challenge_code', 32);
            $table->dateTime('dispatched_at');
            $table->dateTime('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->boolean('webauthn_verified')->default(false);
            $table->string('response_ip', 45)->nullable();
            $table->string('status', 24)->default(PresenceCheckStatus::PENDING->value);
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_presence_checks');
    }
};
