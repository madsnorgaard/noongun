<?php

use App\Domain\Drafting\DraftingConfig;

/*
 * Project rule 5: no model names, API versions or prices hardcoded in
 * logic. They live in config/noongun.php and environment variables.
 *
 * Two searches over the literals of app/ and over resources/, without
 * comments: for the shapes such values have, and for the values that
 * config/noongun.php holds today. Neither can see a value that is put
 * together from parts, a price written as a whole number, or a kind of
 * value no pattern here describes.
 */

require_once __DIR__.'/../Support/architecture.php';

const HARDCODED_SHAPES = [
    'a Graph API version' => '/\bv[1-9][0-9]?\.[0-9]\b/',
    'a LinkedIn API version' => '/\b20[2-9][0-9](0[1-9]|1[0-2])\b/',
    'a model name' => '/\b(claude|gpt|chatgpt|gemini|mistral|llama|grok|deepseek|o[1-9])-[a-z0-9][a-z0-9.-]*/i',
    'a platform permission' => '/\b(pages_[a-z_]+|read_insights|instagram_[a-z_]+|business_management|publish_video|ads_[a-z_]+|[rw]_(member|organization|ads|basicprofile|liteprofile|emailaddress|compliance|events|1st_connections)[a-z_]*)\b/',
];

/**
 * Where money is worked out. No decimal number may be written there.
 */
const PRICING_CODE = ['Domain/Drafting/', 'Domain/Billing/', 'Http/Presenters/Money.php', 'Http/Presenters/ProposalPresenter.php'];

/**
 * Values of the configuration that are also ordinary words of the
 * application.
 */
const CONFIGURED_WORDS = [
    'profile' => 'A LinkedIn scope, and the name of the profile settings of a user.',
    'shares' => 'A Graph field, and the name of a metric.',
    'lifetime' => 'A Graph period, and an ordinary word.',
];

/**
 * The values a deployment may change and logic may not repeat: versions,
 * permissions, model names and Graph fields, as config/noongun.php and
 * the environment give them now.
 *
 * @return list<string>
 */
function configuredPlatformValues(): array
{
    $values = [];

    foreach ((array) config('noongun.channels') as $settings) {
        $values[] = $settings['api_version'] ?? null;
        $values = [...$values, ...($settings['scopes'] ?? [])];

        foreach (['insights_scope', 'engagement_scope', 'portfolio_scope', 'publish_scope'] as $scope) {
            $values[] = $settings[$scope] ?? null;
        }

        foreach ((array) ($settings['metrics'] ?? []) as $metric) {
            $values[] = is_string($metric) ? $metric : null;
        }
    }

    foreach ((array) config('noongun.drafting.providers') as $settings) {
        $values[] = $settings['model'] ?? null;
    }

    foreach ((array) config('noongun.drafting.prices') as $models) {
        $values = [...$values, ...array_map(strval(...), array_keys((array) $models))];
    }

    $values = array_filter($values, fn (mixed $value) => is_string($value) && $value !== '');

    return array_values(array_unique(array_diff($values, array_keys(CONFIGURED_WORDS))));
}

it('knows the values of the configuration it looks for', function () {
    expect(configuredPlatformValues())->toContain(
        config('noongun.channels.facebook.api_version'),
        config('noongun.channels.linkedin.api_version'),
        config('noongun.channels.linkedin.publish_scope'),
        config('noongun.channels.facebook.insights_scope'),
        config('noongun.drafting.providers.anthropic.model'),
        config('noongun.drafting.providers.openai.model'),
    );

    expect(preg_match(HARDCODED_SHAPES['a Graph API version'], 'https://graph.facebook.com/v27.0/me'))->toBe(1)
        ->and(preg_match(HARDCODED_SHAPES['a LinkedIn API version'], '202611'))->toBe(1)
        ->and(preg_match(HARDCODED_SHAPES['a model name'], 'claude-opus-5-5'))->toBe(1)
        ->and(preg_match(HARDCODED_SHAPES['a model name'], 'sk-ant-'))->toBe(0)
        ->and(preg_match(HARDCODED_SHAPES['a platform permission'], 'w_member_social'))->toBe(1)
        ->and(preg_match(HARDCODED_SHAPES['a platform permission'], 'pages_manage_posts'))->toBe(1);
});

it('writes no API version, model name or permission as a literal in the application', function (string $kind) {
    expect(literalsMatching(HARDCODED_SHAPES[$kind]))->toBe([]);
})->with(array_keys(HARDCODED_SHAPES));

it('repeats no value of config/noongun.php as a literal in the application', function () {
    $found = [];

    foreach (configuredPlatformValues() as $value) {
        $found = [...$found, ...literalsMatching('/(?<![A-Za-z0-9_.-])'.preg_quote($value, '/').'(?![A-Za-z0-9_-])/')];
    }

    expect($found)->toBe([]);
});

it('writes no API version, model name, permission or configured value in the interface', function () {
    $patterns = HARDCODED_SHAPES;

    foreach (configuredPlatformValues() as $value) {
        $patterns["the configured value {$value}"] = '/(?<![A-Za-z0-9_.-])'.preg_quote($value, '/').'(?![A-Za-z0-9_-])/';
    }

    $found = [];

    foreach (projectSources('resources', ['vue', 'ts', 'js', 'php', 'md', 'txt']) as $path => $source) {
        $code = withoutScriptComments($source);

        foreach ($patterns as $kind => $pattern) {
            if (preg_match($pattern, $code, $match) === 1) {
                $found[] = "{$path}: {$kind} ({$match[0]})";
            }
        }
    }

    expect($found)->toBe([]);
});

it('writes no price where money is worked out: no decimal number and no amount in a string', function () {
    $found = [];

    foreach (applicationSources() as $path => $source) {
        if (! pathIsUnder($path, PRICING_CODE)) {
            continue;
        }

        foreach (PhpToken::tokenize($source) as $token) {
            $decimal = $token->is(T_DNUMBER) && (float) str_replace('_', '', $token->text) !== 0.0;
            $amount = $token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[\'"][0-9]+[.,][0-9]{2,}[\'"]$/', $token->text) === 1;

            if ($decimal || $amount) {
                $found[] = "{$path}:{$token->line} {$token->text}";
            }
        }
    }

    expect($found)->toBe([]);
});

it('keeps the prices of the models in the configuration, where the environment can replace them', function () {
    config(['noongun.drafting.prices' => ['anthropic' => ['a-model-of-the-test' => ['input' => 7.0, 'output' => 11.0]]]]);

    expect(DraftingConfig::price('anthropic', 'a-model-of-the-test'))->not->toBeNull()
        ->and(DraftingConfig::price('anthropic', (string) config('noongun.drafting.providers.anthropic.model')))->toBeNull();
});
