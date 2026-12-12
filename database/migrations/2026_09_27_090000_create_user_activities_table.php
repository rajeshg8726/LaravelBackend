<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user activity trail, plus the fields needed to actually suspend someone.
 *
 * The admin panel already had a "toggle status" button, but `is_active` was
 * missing from the User model's $fillable, so every click was silently
 * discarded — and nothing checked the flag at login anyway. Suspension looked
 * like it worked and did nothing at all.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('user_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');

            // Short machine key, e.g. 'auth.login', 'ai.match', 'payment.verify'.
            $table->string('action', 60)->index();

            // Coarse bucket so the admin UI can filter without knowing every action.
            // 'auth' | 'ai' | 'tracker' | 'profile' | 'payment' | 'job' | 'other'
            $table->string('category', 24)->default('other')->index();

            $table->string('ip_address', 45)->nullable()->index();
            $table->string('user_agent', 255)->nullable();
            $table->string('route', 120)->nullable();
            $table->string('method', 8)->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();

            // Anything action-specific worth keeping: job id, amount, credits left.
            $table->json('meta')->nullable();

            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'action']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('is_active');
            $table->string('suspended_reason', 255)->nullable()->after('suspended_at');
            // Who suspended them, for accountability.
            $table->unsignedBigInteger('suspended_by')->nullable()->after('suspended_reason');

            $table->timestamp('last_seen_at')->nullable()->after('suspended_by');
            $table->string('last_ip', 45)->nullable()->after('last_seen_at');
        });

        // Existing rows have is_active = NULL, which is neither active nor
        // suspended. Treat everyone currently in the system as active.
        DB::table('users')->whereNull('is_active')->update(['is_active' => 1]);
    }

    public function down()
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'suspended_at', 'suspended_reason', 'suspended_by',
                'last_seen_at', 'last_ip',
            ]);
        });

        Schema::dropIfExists('user_activities');
    }
};
