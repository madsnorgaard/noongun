<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rewrites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('post_variant_id');
            // The run that wrote it, with provider, model, tokens and cost.
            $table->foreignId('draft_run_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('direction', 32)->nullable();
            $table->string('line', 300)->nullable();
            // The proposed text. It is not the text of the variant until a
            // person takes it, and then it is saved as any edit is.
            $table->text('body');
            // SHA-256 of the text it was written from, to tell a person
            // when the text has changed since.
            $table->char('based_on', 64);
            // Empty while the proposal is open. A person takes it or
            // dismisses it, or a later rewrite of the same text replaces it.
            $table->string('outcome', 16)->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            // A rewrite and its variant are always in the same workspace,
            // and it goes when the variant goes.
            $table->foreign(['post_variant_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('post_variants')->cascadeOnDelete();

            $table->index(['post_variant_id', 'settled_at']);
            $table->index('workspace_id');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE rewrites ADD CONSTRAINT rewrites_settled_with_an_outcome
            CHECK ((outcome IS NULL) = (settled_at IS NULL))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE rewrites ADD CONSTRAINT rewrites_asked_for_something
            CHECK (direction IS NOT NULL OR line IS NOT NULL)
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('rewrites');
    }
};
