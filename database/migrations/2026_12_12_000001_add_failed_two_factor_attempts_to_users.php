<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * FR-11 / FR-12 (security review 12 Dec 2026): wrong 2FA codes are counted on their own, because
     * a correct password resets failed_login_attempts and the person guessing codes has the password.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedTinyInteger('failed_two_factor_attempts')->default(0)->after('failed_login_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('failed_two_factor_attempts');
        });
    }
};
