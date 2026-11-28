<?php

use App\Domain\Channels\ChannelStatus;
use App\Domain\Channels\Models\Channel;
use App\Domain\Content\Media\MediaConfig;
use App\Domain\Content\Models\Media;
use App\Domain\Content\Models\Post;
use App\Domain\Content\PostState;
use App\Domain\Insights\Models\MetricSnapshot;
use App\Domain\Workspaces\Models\Workspace;
use App\Models\User;
use Database\Seeders\SmokeSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The seeder of the browser smoke run (tests/Browser). It must refuse to
 * run outside the smoke environment, and inside it give the pages what
 * they are opened for.
 */
function smokeEnvironment(string $database = 'noongun_smoke'): void
{
    DB::connection()->setDatabaseName($database);

    config([
        'noongun.channels.facebook.graph_url' => 'http://127.0.0.1:9',
        'noongun.channels.facebook.dialog_url' => 'http://127.0.0.1:9',
        'noongun.channels.linkedin.api_url' => 'http://127.0.0.1:9',
        'noongun.channels.linkedin.web_url' => 'http://127.0.0.1:9',
        'noongun.drafting.providers.anthropic.api_key' => '',
        'noongun.drafting.providers.openai.api_key' => '',
    ]);
}

beforeEach(function () {
    $this->realDatabase = DB::connection()->getDatabaseName();

    Storage::fake(MediaConfig::diskName());
});

afterEach(function () {
    DB::connection()->setDatabaseName($this->realDatabase);
});

it('refuses a database that is not a smoke database', function () {
    smokeEnvironment($this->realDatabase);

    expect(fn () => $this->seed(SmokeSeeder::class))->toThrow(RuntimeException::class, '_smoke');
    expect(User::query()->count())->toBe(0);
});

it('refuses to run when a platform address leaves the machine', function (string $key) {
    smokeEnvironment();
    config([$key => 'https://platform.example']);

    expect(fn () => $this->seed(SmokeSeeder::class))->toThrow(RuntimeException::class, $key);
    expect(User::query()->count())->toBe(0);
})->with([
    'noongun.channels.facebook.graph_url',
    'noongun.channels.facebook.dialog_url',
    'noongun.channels.linkedin.api_url',
    'noongun.channels.linkedin.web_url',
]);

it('refuses to run when an LLM provider has a key', function () {
    smokeEnvironment();
    config(['noongun.drafting.providers.openai.api_key' => 'sk-test-not-a-key']);

    expect(fn () => $this->seed(SmokeSeeder::class))->toThrow(RuntimeException::class, 'openai');
    expect(User::query()->count())->toBe(0);
});

it('refuses to run in production', function () {
    smokeEnvironment();
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => app()->call([new SmokeSeeder, 'run']))->toThrow(RuntimeException::class, 'production');
    expect(User::query()->count())->toBe(0);
});

it('fills one workspace with what the smoke run opens', function () {
    smokeEnvironment();

    $this->seed(SmokeSeeder::class);

    $workspace = Workspace::query()->sole();
    $user = User::query()->sole();

    expect($workspace->timezone)->toBe('Africa/Johannesburg')
        ->and($user->email)->toBe(SmokeSeeder::EMAIL)
        ->and($workspace->roleOf($user))->not->toBeNull();

    inWorkspace($workspace, function () {
        $states = Post::query()->get()->countBy(fn (Post $post): string => $post->state->value);

        expect($states->all())->toEqualCanonicalizing([
            PostState::Draft->value => 2,
            PostState::Approved->value => 1,
            PostState::Scheduled->value => 1,
            PostState::Failed->value => 1,
            PostState::Rejected->value => 1,
            PostState::Published->value => 7,
        ]);

        expect(Channel::query()->count())->toBe(3)
            ->and(Channel::query()->where('status', ChannelStatus::NeedsReconnect)->count())->toBe(1)
            ->and(Channel::query()->pluck('access_token')->unique()->all())->toBe(['smoke-not-a-token'])
            ->and(MetricSnapshot::query()->where('is_latest', true)->count())->toBe(7);

        $image = Media::query()->sole();

        expect(MediaConfig::disk()->exists($image->path))->toBeTrue()
            ->and(MediaConfig::disk()->exists((string) $image->thumb_path))->toBeTrue()
            ->and(Post::query()->orderBy('id')->firstOrFail()->variants()->count())->toBe(2);
    });
});
