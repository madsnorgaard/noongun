<?php

namespace App\Domain\Drafting\Models;

use App\Domain\Content\Models\PostVariant;
use App\Domain\Drafting\RewriteDirection;
use App\Domain\Drafting\RewriteOrder;
use App\Domain\Drafting\RewriteOutcome;
use App\Domain\Workspaces\Concerns\BelongsToWorkspace;
use App\Support\Database\StoresTimesInUtc;
use Carbon\CarbonImmutable;
use Database\Factories\RewriteFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Another version of the text of one variant, proposed by a draft run and
 * waiting for a person. It is not the text of the variant and it changes
 * nothing by existing: the person takes it, which puts it in the text
 * field to be saved as any edit is, or keeps their own text.
 *
 * At most one proposal is open for a variant. A later one replaces it.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $post_variant_id
 * @property int $draft_run_id
 * @property RewriteDirection|null $direction
 * @property string|null $line
 * @property string $body
 * @property string $based_on
 * @property RewriteOutcome|null $outcome
 * @property CarbonImmutable|null $settled_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read PostVariant|null $variant
 * @property-read DraftRun|null $run
 */
#[UseFactory(RewriteFactory::class)]
class Rewrite extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<RewriteFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => RewriteDirection::class,
            'outcome' => RewriteOutcome::class,
            'settled_at' => 'datetime',
        ];
    }

    /**
     * Stores what a run wrote as the open proposal for the variant, in
     * the place of any earlier one. Call it inside the transaction that
     * marks the run succeeded.
     */
    public static function propose(DraftRun $run, PostVariant $variant, RewriteOrder $order, string $body): self
    {
        self::query()
            ->where('post_variant_id', $variant->id)
            ->open()
            ->update(['outcome' => RewriteOutcome::Replaced, 'settled_at' => now()]);

        $rewrite = new self;
        $rewrite->forceFill([
            'post_variant_id' => $variant->id,
            'draft_run_id' => $run->id,
            'direction' => $order->direction,
            'line' => $order->line,
            'body' => $body,
            'based_on' => self::fingerprint($order->currentBody),
        ])->save();

        return $rewrite;
    }

    public static function fingerprint(string $body): string
    {
        return hash('sha256', $body);
    }

    /**
     * Closes the proposal with one conditional UPDATE, so two presses
     * settle it once.
     *
     * @return bool whether this call settled it
     */
    public function settle(RewriteOutcome $outcome): bool
    {
        $settled = self::query()
            ->whereKey($this->id)
            ->open()
            ->update(['outcome' => $outcome, 'settled_at' => now()]) === 1;

        $this->refresh();

        return $settled;
    }

    public function isOpen(): bool
    {
        return $this->outcome === null;
    }

    /**
     * Whether the text of the variant is still the one this was written
     * from.
     */
    public function isBasedOn(string $currentBody): bool
    {
        return hash_equals($this->based_on, self::fingerprint($currentBody));
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('settled_at');
    }

    /**
     * @return BelongsTo<PostVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(PostVariant::class, 'post_variant_id');
    }

    /**
     * @return BelongsTo<DraftRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(DraftRun::class, 'draft_run_id');
    }
}
