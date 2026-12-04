<?php

namespace Database\Seeders;

use App\Domain\Channels\ChannelStatus;
use App\Domain\Channels\Models\Channel;
use App\Domain\Content\Media\MediaConfig;
use App\Domain\Content\Models\Media;
use App\Domain\Content\Models\MediaAttachment;
use App\Domain\Content\Models\Pillar;
use App\Domain\Content\Models\Post;
use App\Domain\Content\Models\PostVariant;
use App\Domain\Content\PostState;
use App\Domain\Drafting\Models\DraftRun;
use App\Domain\Drafting\Models\Rewrite;
use App\Domain\Drafting\RewriteDirection;
use App\Domain\Insights\Models\MetricSnapshot;
use App\Domain\Workspaces\CurrentWorkspace;
use App\Domain\Workspaces\Models\Membership;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use GdImage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * The data of the browser smoke run (tests/Browser): one person, one
 * workspace in Africa/Johannesburg, three channels without a real token,
 * posts in every state the pages show, numbers for the published ones and
 * one image. The same rows every time; only the dates move with the clock.
 *
 * It refuses to run anywhere but in the smoke environment: a database whose
 * name ends in "_smoke", no platform address that leaves the machine and no
 * key of an LLM provider. See tests/Browser/smoke.env.
 */
class SmokeSeeder extends Seeder
{
    public const string EMAIL = 'smoke@example.com';

    public const string PASSWORD = 'noongun-smoke';

    public const string LONG_ADDRESS = 'https://example.com/journal/2026/the-hill-from-the-harbour-sixteen-years-of-the-same-photograph-and-what-changed-in-between';

    private const string LONG_TEXT = "I took this picture in 2010, standing on the breakwater with a borrowed camera and no plan for it.\n\nBack then everyone said the harbour would look different in six months. New quays, new cranes, a walkway all the way round. Some of it came. Most of it is still a drawing on a board by the gate, and the board has been repainted twice.\n\nThis week I stood in the same spot again. The hill has not moved, the light is the same at dusk, and the ferry still leaves late. What changed is the row of roofs under the slope, which is longer now, and the number of people who stop to look.";

    private const string LONG_TEXT_ENDING = 'So here is a simple question for anyone who was there in 2010: what do you remember of the plan? Write it under this post. The picture hangs by the till from Saturday, next to the new one.';

    private const array PLATFORM_ADDRESSES = [
        'noongun.channels.facebook.graph_url',
        'noongun.channels.facebook.dialog_url',
        'noongun.channels.linkedin.api_url',
        'noongun.channels.linkedin.web_url',
    ];

    private const array LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '[::1]'];

    public function run(CurrentWorkspace $current): void
    {
        $this->refuseOutsideTheSmokeEnvironment();

        $user = User::factory()->create([
            'name' => 'Thandi Mokoena',
            'email' => self::EMAIL,
            'password' => Hash::make(self::PASSWORD),
        ]);

        $workspace = Workspace::factory()->create([
            'name' => 'Signal Hill Coffee',
            'timezone' => 'Africa/Johannesburg',
        ]);

        Membership::factory()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'role' => Role::Owner,
        ]);

        $current->run($workspace, fn () => $this->fill($workspace, $user));
    }

    private function refuseOutsideTheSmokeEnvironment(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The smoke seeder does not run in production.');
        }

        $database = (string) DB::connection()->getDatabaseName();

        if (! str_ends_with($database, '_smoke')) {
            throw new RuntimeException("The smoke seeder only fills a database whose name ends in \"_smoke\". This one is \"{$database}\".");
        }

        foreach (self::PLATFORM_ADDRESSES as $key) {
            $host = parse_url((string) config($key), PHP_URL_HOST);

            if (! in_array($host, self::LOOPBACK_HOSTS, true)) {
                throw new RuntimeException("The smoke run must not reach a platform, and \"{$key}\" does not point at this machine. Run with the settings of tests/Browser/smoke.env.");
            }
        }

        foreach ((array) config('noongun.drafting.providers') as $name => $provider) {
            if (is_array($provider) && filled($provider['api_key'] ?? null)) {
                throw new RuntimeException("The smoke run must not reach an LLM provider, and a key is set for \"{$name}\". Run with the settings of tests/Browser/smoke.env.");
            }
        }
    }

    private function fill(Workspace $workspace, User $user): void
    {
        $now = CarbonImmutable::now('UTC');
        $morning = fn (int $days): CarbonImmutable => $workspace->toUtc($now->setTimezone($workspace->timezone)->addDays($days)->format('Y-m-d').' 09:00');

        $page = Channel::factory()->create([
            'platform' => 'facebook',
            'external_id' => '100000000000001',
            'display_name' => 'Signal Hill Coffee',
            'access_token' => 'smoke-not-a-token',
        ]);

        $profile = Channel::factory()->create([
            'platform' => 'linkedin',
            'external_id' => 'smoke-member-1',
            'display_name' => 'Thandi Mokoena',
            'access_token' => 'smoke-not-a-token',
            'token_expires_at' => $now->addDays(45),
            'scopes' => ['openid', 'profile', 'w_member_social'],
        ]);

        Channel::factory()->create([
            'platform' => 'facebook',
            'external_id' => '100000000000002',
            'display_name' => 'Signal Hill Roastery',
            'access_token' => 'smoke-not-a-token',
            'status' => ChannelStatus::NeedsReconnect,
        ]);

        $roast = Pillar::factory()->create(['name' => 'Behind the roast', 'description' => 'How the coffee is chosen and roasted.', 'weekly_target' => 2]);
        $people = Pillar::factory()->create(['name' => 'People of the hill', 'description' => 'Customers, staff and neighbours.', 'weekly_target' => 1]);
        $practical = Pillar::factory()->create(['name' => 'Hours and events', 'description' => 'What is on and when the doors are open.', 'weekly_target' => 1]);

        $withImage = $this->post($roast, $morning(1), [
            [$page, "A new lot from Limpopo arrived this morning. We roast the first batch on Thursday and it is on the bar from Saturday.\n\nCome and taste it before it is gone."],
            [$profile, 'A new lot from Limpopo arrived this morning. The first batch is roasted on Thursday. We will share the cupping notes once the team has tasted it.'],
        ], link: 'https://example.com/limpopo-lot');

        $image = $this->image($workspace, $user);

        foreach ($withImage->variants()->get() as $variant) {
            MediaAttachment::factory()->create([
                'post_variant_id' => $variant->id,
                'media_id' => $image->id,
                'position' => 1,
                'alt_text' => 'Signal Hill at dusk, seen from the harbour.',
            ]);
        }

        // Another version of the first text waits to be taken or not.
        $rewritten = $withImage->variants()->where('channel_id', $page->id)->firstOrFail();
        $rewriteRun = DraftRun::factory()->succeeded()->create([
            'requested_by' => $user->id,
            'request' => ['source' => DraftRun::SOURCE_REWRITE, 'post_id' => $withImage->id, 'post_variant_id' => $rewritten->id, 'direction' => RewriteDirection::Cheekier->value],
        ]);
        DB::table('draft_runs')->where('id', $rewriteRun->id)->update(['rationale' => 'Shorter, and the last line now admits who drinks the first batch.']);

        Rewrite::factory()->create([
            'post_variant_id' => $rewritten->id,
            'draft_run_id' => $rewriteRun->id,
            'direction' => RewriteDirection::Cheekier,
            'body' => "A new lot from Limpopo arrived this morning. First roast on Thursday, on the bar from Saturday.\n\nThat is assuming the roaster leaves any of it for you.",
            'based_on' => Rewrite::fingerprint($rewritten->body),
        ]);

        $this->post($people, null, [
            [$page, 'Meet Sipho, who has opened the shop at six every weekday for four years. Ask him about the cortado.'],
        ]);

        $approved = $this->post($practical, $morning(2), [
            [$page, 'We are open on the public holiday on Monday, from 08:00 to 14:00.'],
            [$profile, 'Signal Hill Coffee is open on the public holiday on Monday, from 08:00 to 14:00.'],
        ]);
        $this->place($approved, PostState::Approved, $user);

        $scheduled = $this->post($roast, $morning(3), [
            [$page, 'Roasting day. The whole street smells of caramel and we are not sorry.'],
        ]);
        $this->place($scheduled, PostState::Scheduled, $user);

        $failed = $this->post($practical, $now->subHours(5), [
            [$page, 'The cupping evening on Friday has two seats left. Reply here to take one.'],
        ]);
        $this->place($failed, PostState::Failed, $user);
        DB::table('post_variants')->where('post_id', $failed->id)->update(['error' => 'The platform refused the post.']);

        $rejected = $this->post($people, null, [
            [$page, 'Monday again. Coffee helps.'],
        ]);
        $this->place($rejected, PostState::Rejected);

        $published = [
            [$roast, 3, 'The Ethiopian natural is back. Blueberry in the cup, and no, we did not add any.', [41, 6, 3], true],
            [$people, 6, 'Thank you to everyone who came to the latte art evening. The winning rosetta is on the wall.', [88, 14, 9], true],
            [$practical, 9, 'Winter hours start on Monday: 07:00 to 17:00 on weekdays, 08:00 to 14:00 on Saturdays.', [12, 1, 0], false],
            [$roast, 12, 'Why we rest beans for a week before we sell them, in three short points.', [57, 9, 11], true],
            [$people, 15, 'Nomsa has been a regular since the first week. Today she brought the whole book club.', [134, 22, 7], false],
            [$roast, 18, 'A light roast is not a weak roast. Come and taste the difference at the bar.', [23, 2, 1], false],
            [$practical, 20, 'The card machine is working again. Thank you for your patience on Saturday.', [9, 0, 0], false],
        ];

        foreach ($published as [$pillar, $daysAgo, $body, $numbers, $alsoOnLinkedIn]) {
            $publishedAt = $now->subDays($daysAgo)->setTime(7, 0);
            $variants = [[$page, $body]];

            if ($alsoOnLinkedIn) {
                $variants[] = [$profile, $body];
            }

            $post = $this->post($pillar, $publishedAt, $variants);
            $this->publish($post, $user, $publishedAt);

            foreach ($post->variants()->get() as $variant) {
                if ($variant->channel_id === $page->id) {
                    $this->numbers($variant, $publishedAt, $now, $numbers);
                }
            }
        }

        // Added last, so that the posts above keep their ids. Everything
        // about it is long: the pages must hold it without breaking.
        $longAt = $now->subDays(2)->setTime(7, 0);
        $long = $this->post($people, $longAt, [
            [$page, self::LONG_TEXT."\n\n".self::LONG_TEXT_ENDING],
            [$profile, self::LONG_TEXT."\n\nIf you photograph the hill yourself, go back to the same spot in five years. That is how a record gets built."],
        ], link: self::LONG_ADDRESS);

        foreach ($long->variants()->get() as $variant) {
            MediaAttachment::factory()->create([
                'post_variant_id' => $variant->id,
                'media_id' => $image->id,
                'position' => 1,
                'alt_text' => 'Signal Hill at dusk, seen from the harbour, with the lights of the Bo-Kaap coming on below the slope, the cable station on the mountain behind it and one late ferry crossing the bay in front. Photographed from the breakwater in 2010.',
            ]);
        }

        $this->publish($long, $user, $longAt);
    }

    /**
     * Places a post as published, with a permalink on each of its texts.
     */
    private function publish(Post $post, User $approver, CarbonImmutable $at): void
    {
        $this->place($post, PostState::Published, $approver, $at);

        foreach ($post->variants()->get() as $variant) {
            DB::table('post_variants')->where('id', $variant->id)->update([
                'external_id' => 'smoke_'.$variant->id,
                'permalink' => 'https://example.com/smoke/'.$variant->id,
                'published_at' => $at,
            ]);
        }
    }

    /**
     * A draft with one text for each given channel.
     *
     * @param  list<array{Channel, string}>  $variants
     */
    private function post(Pillar $pillar, ?CarbonImmutable $plannedFor, array $variants, ?string $link = null): Post
    {
        $post = Post::factory()->create(['scheduled_at' => $plannedFor]);

        DB::table('posts')->where('id', $post->id)->update(['pillar_id' => $pillar->id]);

        foreach ($variants as [$channel, $body]) {
            PostVariant::factory()->create([
                'post_id' => $post->id,
                'channel_id' => $channel->id,
                'body' => $body,
                'link' => $link,
            ]);
        }

        return $post;
    }

    /**
     * Puts a post into a later state by writing the columns directly, the
     * way PostFactory does. Nothing is sent anywhere.
     */
    private function place(Post $post, PostState $state, ?User $approver = null, ?CarbonImmutable $at = null): void
    {
        DB::table('posts')->where('id', $post->id)->update([
            'state' => $state->value,
            'approved_by' => $approver?->id,
            'approved_at' => $approver !== null ? ($at ?? now())->subHour() : null,
            'failed_at' => $state === PostState::Failed ? ($at ?? now()) : null,
            'updated_at' => $at ?? now(),
        ]);
    }

    /**
     * Two readings of a published text: a first one an hour after it went
     * out, at a third of the numbers, and the newest one.
     *
     * @param  array{int, int, int}  $numbers  reactions, comments and shares
     */
    private function numbers(PostVariant $variant, CarbonImmutable $publishedAt, CarbonImmutable $now, array $numbers): void
    {
        [$reactions, $comments, $shares] = $numbers;
        $latest = $now->subHours(2);

        MetricSnapshot::factory()
            ->numbers(['reactions' => intdiv($reactions, 3), 'comments' => intdiv($comments, 3), 'shares' => intdiv($shares, 3)])
            ->capturedAt($publishedAt->addHour())
            ->superseded()
            ->create(['post_variant_id' => $variant->id]);

        MetricSnapshot::factory()
            ->numbers(['reactions' => $reactions, 'comments' => $comments, 'shares' => $shares])
            ->capturedAt($latest)
            ->create(['post_variant_id' => $variant->id]);

        DB::table('post_variants')->where('id', $variant->id)->update(['metrics_checked_at' => $latest]);
    }

    /**
     * A drawn image and its small copy on the media disk, without an upload.
     */
    private function image(Workspace $workspace, User $user): Media
    {
        $bytes = $this->jpeg(1200, 800);
        $path = "w{$workspace->id}/smoke/signal-hill.jpg";
        $thumbPath = "w{$workspace->id}/smoke/signal-hill_thumb.jpg";

        $disk = MediaConfig::disk();
        $disk->put($path, $bytes);
        $disk->put($thumbPath, $this->jpeg(480, 320));

        return Media::factory()->create([
            'uploaded_by' => $user->id,
            'disk' => MediaConfig::diskName(),
            'path' => $path,
            'thumb_path' => $thumbPath,
            'mime' => 'image/jpeg',
            'byte_size' => strlen($bytes),
            'width' => 1200,
            'height' => 800,
            'content_hash' => hash('sha256', $bytes),
        ]);
    }

    /**
     * A dusk sky, a sun, a hill and water, drawn with GD.
     *
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $horizon = intdiv($height * 2, 3);

        for ($y = 0; $y < $horizon; $y++) {
            $share = $y / $horizon;
            $this->line($image, $y, $width, (int) (40 + 200 * $share), (int) (60 + 110 * $share), (int) (120 - 30 * $share));
        }

        imagefilledellipse($image, intdiv($width * 3, 4), $horizon - intdiv($height, 10), intdiv($height, 5), intdiv($height, 5), $this->colour($image, 250, 214, 150));
        imagefilledellipse($image, intdiv($width, 3), $horizon, $width, intdiv($height, 2), $this->colour($image, 36, 44, 40));
        imagefilledrectangle($image, 0, $horizon, $width - 1, $height - 1, $this->colour($image, 28, 52, 84));

        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    private function line(GdImage $image, int $y, int $width, int $red, int $green, int $blue): void
    {
        imageline($image, 0, $y, $width - 1, $y, $this->colour($image, $red, $green, $blue));
    }

    private function colour(GdImage $image, int $red, int $green, int $blue): int
    {
        return (int) imagecolorallocate($image, max(0, min(255, $red)), max(0, min(255, $green)), max(0, min(255, $blue)));
    }
}
