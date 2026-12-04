<?php

use App\Domain\Content\Models\PostVariant;
use App\Domain\Drafting\Models\DraftRun;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Drafting\RewriteDirection;
use App\Domain\Drafting\RewriteOrder;
use App\Domain\Drafting\RewriteOutcome;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

itIsolatesWorkspaces(fn () => Rewrite::factory()->create());

describe('a proposed rewrite', function () {
    beforeEach(function () {
        $this->workspace = Workspace::factory()->create();
    });

    it('is stored open, with what was asked and a mark of the text it was written from', function () {
        inWorkspace($this->workspace, function () {
            $variant = PostVariant::factory()->create(['body' => 'The long text.']);
            $order = new RewriteOrder('The long text.', RewriteDirection::Cheekier, 'lead with the picture');

            $rewrite = Rewrite::propose(DraftRun::factory()->create(), $variant, $order, 'The short text.');

            expect($rewrite->isOpen())->toBeTrue()
                ->and($rewrite->direction)->toBe(RewriteDirection::Cheekier)
                ->and($rewrite->line)->toBe('lead with the picture')
                ->and($rewrite->body)->toBe('The short text.')
                ->and($rewrite->isBasedOn('The long text.'))->toBeTrue()
                ->and($rewrite->isBasedOn('The long text, edited.'))->toBeFalse()
                ->and($variant->refresh()->body)->toBe('The long text.');
        });
    });

    it('takes the place of an earlier open proposal for the same text, and of no other', function () {
        inWorkspace($this->workspace, function () {
            $variant = PostVariant::factory()->create(['body' => 'A text.']);
            $other = Rewrite::factory()->create();
            $order = new RewriteOrder('A text.', RewriteDirection::Shorter);

            $first = Rewrite::propose(DraftRun::factory()->create(), $variant, $order, 'One.');
            $second = Rewrite::propose(DraftRun::factory()->create(), $variant, $order, 'Two.');

            expect($first->refresh()->outcome)->toBe(RewriteOutcome::Replaced)
                ->and($first->settled_at)->not->toBeNull()
                ->and($second->isOpen())->toBeTrue()
                ->and($other->refresh()->isOpen())->toBeTrue()
                ->and(Rewrite::query()->where('post_variant_id', $variant->id)->open()->count())->toBe(1);
        });
    });

    it('is settled once, however often it is asked', function () {
        inWorkspace($this->workspace, function () {
            $rewrite = Rewrite::factory()->create();

            expect($rewrite->settle(RewriteOutcome::Taken))->toBeTrue()
                ->and($rewrite->settle(RewriteOutcome::Dismissed))->toBeFalse()
                ->and($rewrite->outcome)->toBe(RewriteOutcome::Taken);
        });
    });

    it('goes when its text goes', function () {
        inWorkspace($this->workspace, function () {
            $rewrite = Rewrite::factory()->create();

            $rewrite->variant->post->delete();

            expect(Rewrite::query()->whereKey($rewrite->id)->exists())->toBeFalse();
        });
    });

    it('cannot be stored without a direction or a line, or settled without an outcome', function () {
        inWorkspace($this->workspace, function () {
            $rewrite = Rewrite::factory()->create();

            expect(fn () => DB::transaction(fn () => DB::table('rewrites')->where('id', $rewrite->id)->update(['direction' => null, 'line' => null])))
                ->toThrow(QueryException::class)
                ->and(fn () => DB::transaction(fn () => DB::table('rewrites')->where('id', $rewrite->id)->update(['settled_at' => now()])))
                ->toThrow(QueryException::class);
        });
    });
});
