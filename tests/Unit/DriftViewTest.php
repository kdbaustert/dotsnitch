<?php

declare(strict_types=1);

use App\Data\Check;
use App\Data\Package;
use App\Sync\DriftItem;
use App\Sync\DriftKind;
use App\Sync\DriftView;
use App\Sync\SavedScan;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;

/**
 * @param  list<DriftItem>  $items
 * @param  array<string, list<string>>  $new  item keys by check
 * @return list<string> without their color tags
 */
function driftLines(array $items, bool $withSides = false, array $new = []): array
{
    $formatter = new OutputFormatter;
    $checks = [
        'brew' => new Check(fakeTarget('brew', false), [], true),
        'npm' => new Check(fakeTarget('npm', false), [], true),
    ];
    $lines = (new DriftView($checks, $formatter, $withSides))->lines($items, new SavedScan(new DateTimeImmutable, '/dotfiles', [], $new));

    return array_map(fn (string $line) => Helper::removeDecoration($formatter, $line), $lines);
}

function formulaDrift(string $check, DriftKind $kind, string $name, ?string $detail = null): DriftItem
{
    return new DriftItem($check, $kind, new Package($name, 'formula'), $detail);
}

afterEach(fn () => putenv('COLUMNS'));

it('puts two checks side by side when the terminal has room', function () {
    putenv('COLUMNS=200');

    expect(driftLines([formulaDrift('brew', DriftKind::Untracked, 'jq'), formulaDrift('npm', DriftKind::Missing, 'fd')]))->toBe([
        '',
        'Brew'.str_repeat(' ', 23).'Npm',
        '  untracked  formula:jq    '.'  not installed  formula:fd',
    ]);
});

it('stacks the checks when a pair is wider than the terminal', function () {
    putenv('COLUMNS=40');

    expect(driftLines([formulaDrift('brew', DriftKind::Untracked, 'jq'), formulaDrift('npm', DriftKind::Missing, 'fd')]))->toBe([
        '',
        'Brew',
        '  untracked  formula:jq',
        '',
        'Npm',
        '  not installed  formula:fd',
    ]);
});

it('marks new items and pads the kinds so the items line up', function () {
    putenv('COLUMNS=200');
    $items = [formulaDrift('brew', DriftKind::Untracked, 'jq'), formulaDrift('brew', DriftKind::Missing, 'wget')];

    expect(driftLines($items, new: ['brew' => ['brew:untracked:formula:jq']]))->toBe([
        '',
        'Brew',
        '  untracked (new)  formula:jq',
        '  not installed    formula:wget',
    ]);
});

it('adds what each side has under the detail only when asked', function () {
    putenv('COLUMNS=200');
    $items = [formulaDrift('brew', DriftKind::Version, 'jq', '1.7.1 -> 1.8.0')];
    $notes = fn (bool $withSides) => array_slice(driftLines($items, $withSides), 2);

    expect($notes(false))->toBe([
        '  version  formula:jq',
        str_repeat(' ', 11).'1.7.1 -> 1.8.0',
    ])->and($notes(true))->toBe([
        '  version  formula:jq',
        str_repeat(' ', 11).'1.7.1 -> 1.8.0',
        str_repeat(' ', 11).'dotfiles  not listed',
        str_repeat(' ', 11).'this Mac  installed 1.7.1',
    ]);
});

it('escapes a name that reads as a color tag', function () {
    putenv('COLUMNS=200');
    $formatter = new OutputFormatter;
    $checks = ['brew' => new Check(fakeTarget('brew', false), [], true)];
    $lines = (new DriftView($checks, $formatter, false))->lines([formulaDrift('brew', DriftKind::Untracked, '<error>')], new SavedScan(new DateTimeImmutable, '/dotfiles', []));

    expect($formatter->format($lines[2]))->toBe('  untracked  formula:<error>');
});
