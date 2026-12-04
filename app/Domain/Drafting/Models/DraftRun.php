<?php

namespace App\Domain\Drafting\Models;

use App\Domain\Content\Models\Idea;
use App\Domain\Content\Models\Pillar;
use App\Domain\Content\Models\Post;
use App\Domain\Drafting\CostEstimate;
use App\Domain\Drafting\CredentialScope;
use App\Domain\Drafting\DraftingContext;
use App\Domain\Drafting\DraftResult;
use App\Domain\Drafting\DraftRunStatus;
use App\Domain\Drafting\DraftUsage;
use App\Domain\Drafting\Exceptions\DraftingException;
use App\Domain\Drafting\Exceptions\DraftingStateConflict;
use App\Domain\Workspaces\Concerns\BelongsToWorkspace;
use App\Domain\Workspaces\Policies\ContentPolicy;
use App\Models\User;
use App\Support\Database\StoresTimesInUtc;
use Carbon\CarbonImmutable;
use Database\Factories\DraftRunFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * One generation: one request to a provider for one post, with who asked,
 * what was asked, which provider, model and prompt version answered, what
 * it used and what it is estimated to have cost. The basis for cost
 * tracking now and for metering later.
 *
 * Nothing is fillable. A run is opened with start() and moves only through
 * markRunning(), markSucceeded() and markFailed(), each of which is one
 * conditional UPDATE, so two processes can never both win the same move:
 *
 *     pending -> running -> succeeded
 *     pending or running -> failed
 *
 * provider, model and prompt_version are what was asked for when the run
 * was opened. A run never holds the prompt or the key.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int|null $requested_by
 * @property DraftRunStatus $status
 * @property string $provider
 * @property string $model
 * @property string $prompt_version
 * @property CredentialScope $credential_scope
 * @property int|null $brief_id
 * @property int|null $pillar_id
 * @property int|null $idea_id
 * @property array<string, mixed> $request
 * @property int $attempts
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property string|null $cost_estimate decimal with six places
 * @property string|null $cost_currency
 * @property string|null $rationale
 * @property string|null $alt_text
 * @property bool $link_dropped the model suggested a link the author never gave, and it was left out
 * @property string|null $failure_reason
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Post|null $post
 */
#[UseFactory(DraftRunFactory::class)]
#[UsePolicy(ContentPolicy::class)]
class DraftRun extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<DraftRunFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    public const MAX_FAILURE_REASON_LENGTH = 1000;

    /** request['source'] of a run for one post that was asked for on an idea, outside a proposed week. */
    public const SOURCE_IDEA = 'idea';

    /** What a failed run of that kind says in place of "propose the week again". */
    public const DRAFT_AGAIN = 'draft the post again from the Ideas page';

    /** request['source'] of a run that rewrites the text of one variant. */
    public const SOURCE_REWRITE = 'rewrite';

    public const REWRITE_AGAIN = 'ask for the rewrite again from the post';

    /** Attributes that only the mark methods may change. */
    private const GUARDED_BY_TRANSITIONS = [
        'status', 'attempts', 'input_tokens', 'output_tokens', 'cost_estimate', 'cost_currency',
        'rationale', 'alt_text', 'link_dropped', 'failure_reason', 'started_at', 'finished_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => DraftRunStatus::Pending->value,
        'request' => '{}',
        'attempts' => 0,
    ];

    protected static function booted(): void
    {
        static::updating(function (DraftRun $run): void {
            foreach (self::GUARDED_BY_TRANSITIONS as $attribute) {
                if ($run->isDirty($attribute)) {
                    throw DraftingStateConflict::writtenDirectly($run, $attribute);
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DraftRunStatus::class,
            'credential_scope' => CredentialScope::class,
            'request' => 'array',
            'attempts' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'link_dropped' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<Brief, $this>
     */
    public function brief(): BelongsTo
    {
        return $this->belongsTo(Brief::class);
    }

    /**
     * @return BelongsTo<Pillar, $this>
     */
    public function pillar(): BelongsTo
    {
        return $this->belongsTo(Pillar::class);
    }

    /**
     * @return BelongsTo<Idea, $this>
     */
    public function idea(): BelongsTo
    {
        return $this->belongsTo(Idea::class);
    }

    /**
     * The draft this run produced, if it succeeded and the post still exists.
     *
     * @return HasOne<Post, $this>
     */
    public function post(): HasOne
    {
        return $this->hasOne(Post::class);
    }

    /**
     * @param  Builder<DraftRun>  $query
     */
    #[Scope]
    protected function inStatus(Builder $query, DraftRunStatus ...$statuses): void
    {
        $query->whereIn('status', $statuses);
    }

    /**
     * Opens a run in the pending state for the current workspace. $request
     * is a free-form note of what was asked that the columns do not hold,
     * for example ['channel_ids' => [1, 2], 'source_url' => ..., 'planned_at' => ...].
     * It is shown to the user; never put a prompt or a key in it.
     *
     * @param  array<string, mixed>  $request
     */
    public static function start(
        User $requestedBy,
        DraftingContext $context,
        array $request = [],
        ?Brief $brief = null,
        ?Pillar $pillar = null,
        ?Idea $idea = null,
    ): self {
        $run = new self;

        $run->forceFill([
            'requested_by' => $requestedBy->id,
            'provider' => $context->provider,
            'model' => $context->model,
            'prompt_version' => $context->promptVersion,
            'credential_scope' => $context->key->scope,
            'brief_id' => $brief?->id,
            'pillar_id' => $pillar?->id,
            'idea_id' => $idea?->id,
            'request' => $request,
        ])->save();

        return $run;
    }

    /**
     * Notes on a pending run that it is drafted for fewer channels than it
     * was planned for, because the others can no longer publish. The run
     * then names only the channels it writes for and only their slots, so
     * that the slot of a channel that was left out counts as open when the
     * week is proposed again. Returns false when the run is no longer
     * pending.
     *
     * @param  list<int>  $channelIds  the channels that are drafted for
     * @param  list<int>  $slotIds  the slots of those channels
     * @param  list<int>  $leftOutChannelIds
     */
    public function draftForFewer(array $channelIds, array $slotIds, array $leftOutChannelIds): bool
    {
        return $this->move([DraftRunStatus::Pending], [
            'request' => json_encode([
                ...$this->request,
                'channel_ids' => $channelIds,
                'slot_ids' => $slotIds,
                'left_out_channel_ids' => $leftOutChannelIds,
            ]),
        ]);
    }

    /**
     * Notes on a pending run which approved posts its request carries as
     * examples, and which of them were chosen because they did well, so
     * that the draft can say what it was written with. Only the ids are
     * kept; the texts and the numbers stay where they are. Returns false
     * when the run is no longer pending.
     *
     * Two more things are noted so that what is said later is exactly
     * true: whether the prompt of this run told the model which examples
     * did well (a version from before the mark sends them unmarked), and
     * how many texts were chosen for how they did and then left out for
     * the limit on characters.
     *
     * @param  list<int>  $postIds
     * @param  list<int>  $performancePostIds  those of $postIds chosen for how they did
     * @param  bool  $marked  RenderedPrompt::$marksPerformance of the prompt this run is sent
     * @param  int  $performanceLeftOut  ExampleSelection::$performanceLeftOut
     */
    public function noteExamples(array $postIds, array $performancePostIds = [], bool $marked = false, int $performanceLeftOut = 0): bool
    {
        if ($postIds === [] && $performanceLeftOut === 0 && ! array_key_exists('example_post_ids', $this->request)) {
            return $this->status === DraftRunStatus::Pending;
        }

        return $this->move([DraftRunStatus::Pending], [
            'request' => json_encode([
                ...$this->request,
                'example_post_ids' => $postIds,
                'performance_example_post_ids' => array_values(array_intersect($performancePostIds, $postIds)),
                'performance_examples_marked' => $marked,
                'performance_examples_left_out' => max(0, $performanceLeftOut),
            ]),
        ]);
    }

    /**
     * How many approved posts the request of this run carried as examples.
     */
    public function exampleCount(): int
    {
        $ids = $this->request['example_post_ids'] ?? null;

        return is_array($ids) ? count($ids) : 0;
    }

    /**
     * How many of those were chosen because they did well with readers:
     * of the texts that were sent, not of those that were chosen and then
     * left out for the limit. 0 for a run from before that was noted.
     */
    public function performanceExampleCount(): int
    {
        $ids = $this->request['performance_example_post_ids'] ?? null;

        return is_array($ids) ? min(count($ids), $this->exampleCount()) : 0;
    }

    /**
     * Whether the prompt of this run told the model which of its examples
     * did well. False when none was chosen that way, and when the prompt
     * version of the run does not print the mark: then the same texts
     * were sent as plain examples.
     */
    public function performanceExamplesMarked(): bool
    {
        return $this->performanceExampleCount() > 0 && ($this->request['performance_examples_marked'] ?? null) === true;
    }

    /**
     * How many texts were chosen because they did well and were not sent,
     * because the examples would have held more characters than allowed.
     */
    public function performanceExamplesLeftOut(): int
    {
        $count = $this->request['performance_examples_left_out'] ?? null;

        return is_int($count) ? max(0, $count) : 0;
    }

    /**
     * Whether the run drafts one post that was asked for on an idea, and
     * not a post of a proposed week.
     */
    public function isFromIdea(): bool
    {
        return ($this->request['source'] ?? null) === self::SOURCE_IDEA;
    }

    /**
     * Whether the run rewrites the text of one variant. It creates no post:
     * what it writes is kept as a Rewrite next to the text.
     */
    public function isRewrite(): bool
    {
        return ($this->request['source'] ?? null) === self::SOURCE_REWRITE;
    }

    /**
     * The variant a rewrite run was asked for, or null for any other run.
     */
    public function rewrittenVariantId(): ?int
    {
        $id = $this->request['post_variant_id'] ?? null;

        return $this->isRewrite() && is_numeric($id) ? (int) $id : null;
    }

    /**
     * Runs that draft posts: everything but rewrites. The pages that show
     * how a proposal is coming along read these.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function draftingPosts(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('request->source')
            ->orWhere('request->source', '!=', self::SOURCE_REWRITE));
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function rewriting(Builder $query): void
    {
        $query->where('request->source', self::SOURCE_REWRITE);
    }

    /**
     * The reasons this application gives for a failed run end with what to
     * do next, and that was written for a proposed week. A run for one post
     * from an idea has no week to propose again, so its reason names the
     * Ideas page, and a rewrite names the post. Every failure is stored through markFailed(), which is
     * why this is the one place.
     */
    private function inItsOwnWords(string $reason): string
    {
        $next = match (true) {
            $this->isRewrite() => self::REWRITE_AGAIN,
            $this->isFromIdea() => self::DRAFT_AGAIN,
            default => null,
        };

        if ($next === null) {
            return $reason;
        }

        return (string) preg_replace_callback(
            '/\b(p)ropose the week again(?: to [^.]*)?\./i',
            fn (array $found): string => ($found[1] === 'P' ? ucfirst($next) : $next).'.',
            $reason,
        );
    }

    /**
     * pending -> running. Returns whether this call started the run: a job
     * that gets false was queued twice or arrives after the run was
     * settled, and must do nothing.
     */
    public function markRunning(): bool
    {
        return $this->move([DraftRunStatus::Pending], [
            'status' => DraftRunStatus::Running,
            'started_at' => now(),
        ]);
    }

    /**
     * running -> succeeded, with what the result used and, when a price is
     * known, what that is estimated to have cost. Returns whether this call
     * recorded it. Call it through Actions\CreateDraftFromResult, which
     * creates the post in the same transaction.
     */
    public function markSucceeded(DraftResult $result, ?CostEstimate $cost = null): bool
    {
        return $this->move([DraftRunStatus::Running], [
            'status' => DraftRunStatus::Succeeded,
            ...self::usageColumns($result->usage, $cost),
            'rationale' => $result->rationale,
            'alt_text' => $result->altText,
            'link_dropped' => $result->linkDropped,
            'finished_at' => now(),
        ]);
    }

    /**
     * pending or running -> failed, with a reason a user can read. The
     * reason is cleared of credentials and cut to a sensible length. Pass
     * the usage when the provider reported any, so a failed run still shows
     * what it cost. Returns whether this call recorded it.
     */
    public function markFailed(string $reason, ?DraftUsage $usage = null, ?CostEstimate $cost = null): bool
    {
        $reason = Str::limit(trim(DraftingException::redact($this->inItsOwnWords($reason))), self::MAX_FAILURE_REASON_LENGTH);

        return $this->move([DraftRunStatus::Pending, DraftRunStatus::Running], [
            'status' => DraftRunStatus::Failed,
            ...($usage !== null ? self::usageColumns($usage, $cost) : []),
            'failure_reason' => $reason === '' ? 'The run failed.' : $reason,
            'finished_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function usageColumns(DraftUsage $usage, ?CostEstimate $cost): array
    {
        return [
            'attempts' => $usage->attempts,
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'cost_estimate' => $cost?->amount,
            'cost_currency' => $cost?->currency,
        ];
    }

    /**
     * One UPDATE that only matches while the row is in one of the expected
     * states.
     *
     * @param  list<DraftRunStatus>  $from
     * @param  array<string, mixed>  $attributes
     */
    private function move(array $from, array $attributes): bool
    {
        static::guardWorkspace($this);

        $moved = static::query()
            ->whereKey($this->getKey())
            ->whereIn('status', $from)
            ->update($attributes) === 1;

        $this->refresh();

        return $moved;
    }
}
