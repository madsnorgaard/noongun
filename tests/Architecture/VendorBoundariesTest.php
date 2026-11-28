<?php

/*
 * Project rule 4: vendor code stays behind our interfaces. Controllers,
 * jobs and UI never call the Graph API, the LinkedIn API, Prism or a
 * payment SDK directly. They call ChannelAdapter, DraftGenerator and
 * BillingGateway.
 *
 * Each vendor has one place in the application. Everything else is
 * checked for the names, the hosts and the tools that would let it talk
 * to a vendor without going through that place.
 */

use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Drafting\Contracts\DraftGenerator;

require_once __DIR__.'/../Support/architecture.php';

const CHANNEL_ADAPTERS = 'Domain/Channels/Adapters/';
const DRAFT_GENERATORS = 'Domain/Drafting/Generators/';
const BILLING_GATEWAYS = 'Domain/Billing/Gateways/';

const PLATFORM_HOST = '/\b(facebook|fb|fbcdn|fbsbx|instagram|linkedin|licdn|anthropic|openai|stripe|paddle|paystack|payfast)\.(com|net|io|co\.za)\b/i';

const PAYMENT_SDK = '/^(Stripe|Laravel\\\\Cashier|Laravel\\\\Paddle|Paddle|Paystack|Yabacon|PayFast|Mollie|LemonSqueezy|Braintree|PayPal|Srmklive|Omnipay)\\\\/';

/**
 * Addresses the interface may write. It sends requests to none of them.
 */
const INTERFACE_ADDRESSES = [
    // An XML namespace, never requested.
    'http://www.w3.org',
    // The base that useCurrentUrl gives the URL parser for a relative path.
    'http://localhost',
    // Links in the header that came with the starter kit.
    'https://github.com',
    'https://laravel.com',
];

it('finds names and literals in the application, and not in its comments', function () {
    $source = "<?php\n// Prism\\Prism and https://graph.facebook.com\nuse Prism\\Prism;\n\$url = 'https://graph.facebook.com';\ncurl_init();";

    expect(array_column(phpNames($source), 1))->toBe(['Prism\\Prism', 'curl_init'])
        ->and(array_column(phpLiterals($source), 1))->toBe(["'https://graph.facebook.com'"])
        ->and(namesMatching('/^Prism\\\\/'))->not->toBe([])
        ->and(namesMatching('/^Illuminate\\\\Http\\\\Client\\\\/'))->not->toBe([]);
});

it('uses Prism only in the draft generators', function () {
    expect(namesMatching('/^Prism\\\\/', [DRAFT_GENERATORS]))->toBe([]);
});

it('uses an HTTP client only in the channel adapters and the draft generators', function () {
    $client = '/^(Illuminate\\\\Support\\\\Facades\\\\Http|Illuminate\\\\Http\\\\Client\\\\|GuzzleHttp\\\\|Symfony\\\\Component\\\\HttpClient\\\\|Psr\\\\Http\\\\Client\\\\)/';

    expect(namesMatching($client, [
        CHANNEL_ADAPTERS,
        DRAFT_GENERATORS,
        BILLING_GATEWAYS,
        // Tells a failed connection from a timeout for the adapters. Sends nothing.
        'Domain/Channels/Support/NetworkFailure.php',
    ]))->toBe([]);
});

it('opens no connection with the functions of PHP itself', function () {
    $functions = '/^(curl_[a-z_]+|fsockopen|pfsockopen|stream_socket_client|socket_create|fopen|file_get_contents|get_headers|readfile|copy)$/';
    $remote = [];

    foreach (applicationSources() as $path => $source) {
        $tokens = PhpToken::tokenize($source);

        foreach ($tokens as $index => $token) {
            if (! $token->is(T_STRING) || preg_match($functions, $token->text) !== 1) {
                continue;
            }

            if (str_starts_with($token->text, 'curl_') || in_array($token->text, ['fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_create', 'get_headers'], true)) {
                $remote[] = "{$path}:{$token->line} {$token->text}";

                continue;
            }

            $argument = '';

            for ($next = $index + 1; isset($tokens[$next]) && $tokens[$next]->text !== ';' && $next < $index + 12; $next++) {
                $argument .= $tokens[$next]->text;
            }

            if (preg_match('#[\'"](https?|ftp|ssh2?|tcp|udp|tls)://#i', $argument) === 1) {
                $remote[] = "{$path}:{$token->line} {$token->text}";
            }
        }
    }

    expect($remote)->toBe([])
        ->and(literalsMatching('#^[\'"]https?://#', [CHANNEL_ADAPTERS, DRAFT_GENERATORS, BILLING_GATEWAYS]))->toBe([]);
});

it('uses a payment SDK only in the billing gateways', function () {
    expect(namesMatching(PAYMENT_SDK, [BILLING_GATEWAYS]))->toBe([]);

    $installed = array_keys((array) json_decode((string) file_get_contents(base_path('composer.json')), true)['require']);
    $sdks = array_values(array_filter($installed, fn (string $package) => preg_match('#^(stripe|paddle|paystack|yabacon|payfast|mollie|lemonsqueezy|braintree|paypal|srmklive|omnipay)/|^laravel/cashier#', $package) === 1));

    if ($sdks !== []) {
        expect(is_dir(app_path(BILLING_GATEWAYS)))->toBeTrue('A payment SDK is installed, so it needs a gateway under app/'.BILLING_GATEWAYS.' behind BillingGateway.');
    }
});

it('names the adapters and the generators only inside their own directories and in the configuration', function () {
    expect(namesMatching('/^App\\\\Domain\\\\Channels\\\\Adapters\\\\/', [CHANNEL_ADAPTERS]))->toBe([])
        ->and(namesMatching('/^App\\\\Domain\\\\Drafting\\\\Generators\\\\/', [
            DRAFT_GENERATORS,
            // Binds ProviderReplies, which the generators share.
            'Providers/AppServiceProvider.php',
        ]))->toBe([])
        ->and(namesMatching('/^(Graph(Client|Answer|Outcome)|LinkedInClient|FacebookAdapter|LinkedInAdapter|PrismDraftGenerator|PrismDialect)$/', [CHANNEL_ADAPTERS, DRAFT_GENERATORS]))->toBe([]);

    foreach (config('noongun.channels') as $platform => $settings) {
        expect(is_subclass_of($settings['adapter'], ChannelAdapter::class))->toBeTrue("The adapter of {$platform} is not a ChannelAdapter.")
            ->and(str_starts_with($settings['adapter'], 'App\\Domain\\Channels\\Adapters\\'))->toBeTrue();
    }

    foreach (config('noongun.drafting.providers') as $provider => $settings) {
        expect(is_subclass_of($settings['generator'], DraftGenerator::class))->toBeTrue("The generator of {$provider} is not a DraftGenerator.")
            ->and(str_starts_with($settings['generator'], 'App\\Domain\\Drafting\\Generators\\'))->toBeTrue();
    }
});

it('names the host of a platform nowhere in the application outside the adapters, the generators and the gateways', function () {
    expect(literalsMatching(PLATFORM_HOST, [CHANNEL_ADAPTERS, DRAFT_GENERATORS, BILLING_GATEWAYS]))->toBe([]);
});

it('names no host of a platform and no other site in the interface, which talks to this application only', function () {
    $found = [];

    foreach (projectSources('resources', ['vue', 'ts', 'js', 'php', 'css']) as $path => $source) {
        $code = withoutScriptComments($source);

        if (preg_match(PLATFORM_HOST, $code, $match) === 1) {
            $found[] = "{$path}: {$match[0]}";
        }

        preg_match_all('#https?://[a-z0-9.-]+#i', $code, $addresses);

        foreach (array_diff($addresses[0], INTERFACE_ADDRESSES) as $address) {
            $found[] = "{$path}: {$address}";
        }
    }

    expect($found)->toBe([]);
});

arch('the HTTP layer, the jobs and the commands do not depend on a vendor or on a concrete adapter')
    ->expect(['App\Http', 'App\Domain\Scheduling', 'App\Domain\Insights', 'App\Domain\Content', 'App\Domain\Workspaces', 'App\Models', 'App\Providers'])
    ->not->toUse(['Prism', 'GuzzleHttp', 'Illuminate\Support\Facades\Http', 'Illuminate\Http\Client', 'App\Domain\Channels\Adapters', 'Stripe', 'Laravel\Cashier', 'Laravel\Paddle']);
