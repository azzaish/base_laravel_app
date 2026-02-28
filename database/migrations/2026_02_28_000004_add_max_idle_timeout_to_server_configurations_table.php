<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_configurations', function (Blueprint $table) {
            $table->unsignedInteger('max_idle_timeout')->default(5)->after('mfa_active');
        });
    }

    public function down(): void
    {
        Schema::table('server_configurations', function (Blueprint $table) {
            $table->dropColumn('max_idle_timeout');
        });
    }
};
