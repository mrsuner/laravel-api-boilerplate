<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('password')->nullable()->change();
            $table->unsignedInteger('auth_version')->default(0);
        });

        DB::table('otps')->delete();
        Schema::table('otps', function (Blueprint $table): void {
            $table->string('purpose', 40)->default('login');
            $table->foreignUlid('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('context_hash', 64)->nullable();
            $table->string('target', 255)->nullable();
            $table->unsignedInteger('auth_version')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('consumed_at')->nullable();
            $table->unique(['identifier', 'purpose'], 'uq_otps__identifier_purpose');
        });

        DB::table('personal_access_tokens')->delete();
    }

    public function down(): void
    {
        if (DB::table('users')->whereNull('password')->exists()) {
            throw new RuntimeException('Nullable passwords require a forward fix or explicit data migration.');
        }
        DB::table('otps')->delete();
        Schema::table('otps', function (Blueprint $table): void {
            $table->dropUnique('uq_otps__identifier_purpose');
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['purpose', 'context_hash', 'target', 'auth_version', 'attempts', 'consumed_at']);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->string('password')->nullable(false)->change();
            $table->dropColumn('auth_version');
        });
    }
};
