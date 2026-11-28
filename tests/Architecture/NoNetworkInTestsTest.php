<?php

/*
 * Project rule 6: tests never call a real external API. Use Http::fake()
 * and recorded fixtures. Real calls only happen in scripts under
 * scripts/spike/.
 *
 * tests/Pest.php refuses every request that no fake answers, for every
 * test that boots the application. These tests prove that the refusal is
 * on, that Prism is behind it as well, and that nothing under tests/ has
 * another way out.
 */

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;

require_once __DIR__.'/../Support/architecture.php';
require_once __DIR__.'/../Support/facebook.php';
require_once __DIR__.'/../Support/linkedin.php';

/**
 * The directories of tests, and whether tests/Pest.php refuses stray
 * requests in them. A directory that does not boot the application has no
 * HTTP client to refuse, so it may not use one at all.
 */
const TEST_DIRECTORIES = [
    'Architecture' => true,
    'Feature' => true,
    'Unit' => false,
];

/**
 * Test files that write the host of a real platform, and why none of them
 * sends anything there.
 */
const REAL_HOSTS_AS_DATA = [
    'tests/Feature/Channels/FakeChannelAdapterTest.php' => 'The permalink a fake adapter returns.',
    'tests/Feature/Channels/LinkedIn/LinkedInImagesTest.php' => 'The upload host setting, and an address the adapter must refuse.',
    'tests/Feature/Content/PostVariantTest.php' => 'A permalink, and an error text that must be redacted.',
    'tests/Feature/Drafting/OpenAiDraftingTest.php' => 'The addresses that Http::fake() answers for Prism.',
    'tests/Unit/Channels/ChannelExceptionTest.php' => 'Error texts that must be redacted.',
    'tests/Unit/Channels/ValueObjectsTest.php' => 'The permalink of a PublishResult.',
];

const REAL_HOST = '/\b([a-z0-9-]+\.)*(facebook|fb|fbcdn|instagram|linkedin|licdn|anthropic|openai|stripe|paddle|paystack|payfast)\.(com|net|io|co\.za)\b/i';

/**
 * @return array<string, string> the PHP files under tests/ except this directory's own
 */
function testSources(): array
{
    return array_filter(
        projectSources('tests'),
        fn (string $path) => ! str_starts_with($path, 'tests/Architecture/') && $path !== 'tests/Support/architecture.php',
        ARRAY_FILTER_USE_KEY,
    );
}

it('refuses a request that no fake answers', function (string $url) {
    expect(Http::preventingStrayRequests())->toBeTrue()
        ->and(fn () => Http::get($url))->toThrow(StrayRequestException::class);

    Http::assertNothingSent();
})->with([
    'the Graph API' => fn () => config('noongun.channels.facebook.graph_url').'/'.config('noongun.channels.facebook.api_version').'/me',
    'the LinkedIn API' => fn () => config('noongun.channels.linkedin.api_url').'/rest/posts',
    'any other address' => 'https://example.com',
]);

it('refuses a call that Prism makes without a fake, for every provider that is configured', function () {
    $providers = array_keys(config('noongun.drafting.providers'));

    expect($providers)->not->toBe([])
        ->and(Http::preventingStrayRequests())->toBeTrue();

    foreach ($providers as $provider) {
        config(["prism.providers.{$provider}.api_key" => 'a-key-of-the-test']);

        $chain = [];

        try {
            Prism::text()->using($provider, 'a-model-of-the-test')->withPrompt('Hello')->asText();
        } catch (Throwable $thrown) {
            for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
                $chain[] = $link::class.': '.$link->getMessage();
            }
        }

        expect(str_contains(implode("\n", $chain), 'Attempted request to'))->toBeTrue("Prism reached past the refusal for {$provider}.");
    }

    Http::assertNothingSent();
});

it('sets up the refusal for every directory of tests that boots the application', function () {
    $directories = array_map(basename(...), array_filter(
        (array) glob(base_path('tests/*'), GLOB_ONLYDIR),
        fn (string $directory) => projectSources('tests/'.basename($directory)) !== [] && preg_grep('/Test\.php$/', array_keys(projectSources('tests/'.basename($directory)))) !== [],
    ));

    sort($directories);

    expect($directories)->toBe(array_keys(TEST_DIRECTORIES));

    $pest = (string) file_get_contents(base_path('tests/Pest.php'));
    preg_match('/->in\(([^)]*)\)/', $pest, $in);
    preg_match_all('/[\'"]([A-Za-z]+)[\'"]/', $in[1] ?? '', $guarded);

    $expected = array_keys(array_filter(TEST_DIRECTORIES));

    expect($guarded[1])->toEqualCanonicalizing($expected)
        ->and($pest)->toContain('Http::preventStrayRequests();')
        ->and(substr_count($pest, 'pest()->extend('))->toBe(1);

    $suites = (string) file_get_contents(base_path('phpunit.xml'));

    foreach (array_keys(TEST_DIRECTORIES) as $directory) {
        expect($suites)->toContain("<directory>tests/{$directory}</directory>");
    }
});

it('never lifts the refusal', function () {
    $lifting = '/allowStrayRequests|preventStrayRequests\(\s*false|preventingStrayRequests\(\s*false|Http::swap|Http::clearResolvedInstance|Facade::clearResolvedInstance/';

    // A test may put a new client in place when it sets the refusal on it in the next statement.
    $rearmed = '/Http::swap\([^;]*\);\s*Http::preventStrayRequests\(\);/';

    $found = array_keys(array_filter(
        testSources(),
        fn (string $source) => preg_match($lifting, (string) preg_replace($rearmed, '', $source)) === 1,
    ));

    expect($found)->toBe([]);
});

it('has no HTTP client in the tests that do not boot the application', function () {
    $client = '/\bHttp::|Illuminate\\\\Http\\\\Client|GuzzleHttp\\\\Client|Prism::|->asText\(|->asStructured\(|uses\(|pest\(\)|TestCase/';
    $unguarded = array_keys(array_filter(TEST_DIRECTORIES, fn (bool $guarded) => ! $guarded));
    $found = [];

    foreach ($unguarded as $directory) {
        foreach (projectSources('tests/'.$directory) as $path => $source) {
            if (preg_match($client, $source) === 1) {
                $found[] = $path;
            }
        }
    }

    expect($found)->toBe([]);
});

it('has no other way to the network under tests/: no socket, no curl, no client of its own, no process', function () {
    $ways = '/\b(curl_[a-z_]+|fsockopen|pfsockopen|stream_socket_client|socket_create|get_headers|dns_get_record|gethostbyname|shell_exec|passthru|proc_open|popen)\s*\('
        .'|new\s+\\\\?(GuzzleHttp\\\\)?Client\(|GuzzleHttp\\\\Client|Symfony\\\\Component\\\\HttpClient|HttpClient::create'
        .'|\b(file_get_contents|fopen|copy|readfile|file)\(\s*[\'"](https?|ftp|tcp|tls|ssl):\/\//i';

    expect(array_keys(array_filter(testSources(), fn (string $source) => preg_match($ways, $source) === 1)))->toBe([]);
});

it('names the host of a real platform only as data, in the files that are listed', function () {
    $naming = array_keys(array_filter(testSources(), fn (string $source) => preg_match(REAL_HOST, $source) === 1));

    expect($naming)->toEqualCanonicalizing(array_keys(REAL_HOSTS_AS_DATA));
});

it('gives the adapters under test an address that does not exist, in the helpers that set them up', function () {
    configureFacebook();
    configureLinkedIn();

    $addresses = [
        config('noongun.channels.facebook.graph_url'),
        config('noongun.channels.facebook.dialog_url'),
        config('noongun.channels.linkedin.api_url'),
        config('noongun.channels.linkedin.web_url'),
    ];

    foreach ($addresses as $address) {
        expect(parse_url((string) $address, PHP_URL_HOST))->toEndWith('.test');
    }
});

it('runs with no credential of a platform or a provider, whatever the .env of the machine holds', function () {
    expect(array_filter([
        'FACEBOOK_APP_ID' => config('noongun.channels.facebook.app_id'),
        'FACEBOOK_APP_SECRET' => config('noongun.channels.facebook.app_secret'),
        'LINKEDIN_CLIENT_ID' => config('noongun.channels.linkedin.client_id'),
        'LINKEDIN_CLIENT_SECRET' => config('noongun.channels.linkedin.client_secret'),
        'ANTHROPIC_API_KEY' => config('noongun.drafting.providers.anthropic.api_key'),
        'OPENAI_API_KEY' => config('noongun.drafting.providers.openai.api_key'),
    ]))->toBe([]);
});

it('keeps real calls in scripts/spike, which no test and no part of the application runs', function () {
    $running = '/scripts\/spike/';

    expect(is_dir(base_path('scripts/spike')))->toBeTrue()
        ->and(literalsMatching($running))->toBe([])
        ->and(array_keys(array_filter(testSources(), fn (string $source) => preg_match($running, $source) === 1)))->toBe([])
        ->and(preg_match($running, (string) file_get_contents(base_path('composer.json'))))->toBe(0)
        ->and(preg_match($running, (string) file_get_contents(base_path('package.json'))))->toBe(0);
});
