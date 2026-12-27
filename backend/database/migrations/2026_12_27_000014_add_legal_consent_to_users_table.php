<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('terms_accepted_at')->nullable()->after('telegram_linked_at');
            $table->timestamp('privacy_policy_accepted_at')->nullable()->after('terms_accepted_at');
            $table->string('legal_version', 32)->nullable()->after('privacy_policy_accepted_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['terms_accepted_at', 'privacy_policy_accepted_at', 'legal_version']);
        });
    }
};
