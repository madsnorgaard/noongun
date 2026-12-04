<?php

/**
 * The lines that speak of the gun live in resources/js/lib/voice.ts and are
 * listed in docs/design.md. These keep the two in step and hold every line
 * to the rule written there.
 */
function voiceLines(): array
{
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/lib/voice.ts');

    preg_match('/export const voice = \{(.*?)\} as const;/s', $source, $block);
    preg_match_all("/^\s+(\w+): '([^']*)',$/m", $block[1] ?? '', $found);

    return array_combine($found[1], $found[2]);
}

function pageSource(string $file): string
{
    return (string) file_get_contents(resource_path('js/'.$file));
}

it('has the lines the issue asked for, word for word', function () {
    expect(voiceLines())->toMatchArray([
        'atNoon' => 'At noon',
        'emptyQueue' => 'Nothing loaded. The gun stays quiet.',
        'misfireLabel' => 'Days since the last misfire',
        'noMisfire' => 'No misfire on record.',
        'notFound' => 'Nothing on this hill.',
        'firedAt' => 'Fired at',
    ]);
});

it('reads every line of the file, so that none escapes the rule', function () {
    $source = (string) file_get_contents(resource_path('js/lib/voice.ts'));

    preg_match('/export const voice = \{(.*?)\} as const;/s', $source, $block);

    expect(voiceLines())->toHaveCount((int) preg_match_all('/^\s+\w+:/m', $block[1]))
        ->and(substr_count($source, 'export '))->toBe(2);
});

it('keeps every line to the rule: no exclamation mark, no contraction, no long dash, no emoji', function (string $key, string $line) {
    expect($line)->not->toContain('!')
        ->and($line)->not->toContain("'")
        ->and($line)->not->toContain('’')
        ->and($line)->not->toContain('—')
        ->and($line)->not->toContain('–')
        ->and(preg_match('/[^\x20-\x7E]/', $line))->toBe(0);
})->with(fn () => array_map(null, array_keys(voiceLines()), voiceLines()));

it('lists every line in the design reference', function (string $key, string $line) {
    expect((string) file_get_contents(dirname(__DIR__, 2).'/docs/design.md'))->toContain($line);
})->with(fn () => array_map(null, array_keys(voiceLines()), voiceLines()));

it('uses each line where the design reference says it stands', function (string $file, string $key) {
    expect(pageSource($file))->toContain('voice.'.$key);
})->with([
    ['pages/queue/Index.vue', 'emptyQueue'],
    ['pages/queue/Index.vue', 'emptyHistory'],
    ['pages/posts/Edit.vue', 'atNoon'],
    ['components/posts/PostTexts.vue', 'firedAt'],
    ['components/posts/PostTexts.vue', 'secondGun'],
    ['pages/Dashboard.vue', 'misfireLabel'],
    ['pages/Dashboard.vue', 'noMisfire'],
    ['pages/errors/NotFound.vue', 'notFound'],
    ['components/posts/RewritePanel.vue', 'reloading'],
    ['components/posts/RewritePanel.vue', 'secondShot'],
]);

it('keeps the gun out of everything that is at stake', function () {
    $states = pageSource('lib/posts.ts');

    expect($states)->toContain("published: 'Published'")
        ->and($states)->toContain("failed: 'Failed'");

    $texts = pageSource('components/posts/PostTexts.vue');

    expect($texts)->toContain('Not published.')
        ->and($texts)->toContain('The last attempt did not get through. It is tried again');

    $queue = pageSource('pages/queue/Index.vue');

    expect($queue)->toContain('Write a post, approve it and give it a firing time.')
        ->and($queue)->toContain('data-test="new-post"');
});

it('keeps the lines in one file, so that they can be read in one place', function () {
    $pages = [
        ...glob(resource_path('js/pages/*.vue')),
        ...glob(resource_path('js/pages/*/*.vue')),
        ...glob(resource_path('js/components/*/*.vue')),
    ];

    expect($pages)->not->toBeEmpty();

    foreach ($pages as $page) {
        foreach (voiceLines() as $line) {
            expect((string) file_get_contents($page))->not->toContain($line);
        }
    }
});
