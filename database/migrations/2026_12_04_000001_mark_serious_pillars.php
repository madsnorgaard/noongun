<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A pillar whose posts are never given humour, whatever is asked.
        Schema::table('pillars', function (Blueprint $table) {
            $table->boolean('serious')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('pillars', function (Blueprint $table) {
            $table->dropColumn('serious');
        });
    }
};
