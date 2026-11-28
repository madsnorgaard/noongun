<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->timestamp('failed_at')->nullable();
            $table->index(['workspace_id', 'failed_at']);
        });

        DB::table('posts')->where('state', 'failed')->update(['failed_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'failed_at']);
            $table->dropColumn('failed_at');
        });
    }
};
