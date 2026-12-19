<?php

declare(strict_types=1);

use App\Data\Package;
use App\Data\ProcessResult;
use App\Targets\BrewIndex;
use Tests\Fakes\FakeShell;

const BREW = '/opt/brew/bin/brew';

/**
 * An index that runs brew through a FakeShell, with the installed fixture and tap list loaded.
 *
 * @param  list<string>  $taps
 */
function loadedIndex(FakeShell $shell, array $taps = ['fif7y/tap', 'Versenilvis/Iris']): BrewIndex
{
    $shell
        ->expect([BREW, 'info', '--json=v2', '--installed'], file_get_contents(__DIR__.'/../Fixtures/brew/info-installed.json'))
        ->expect([BREW, 'tap'], implode("\n", $taps)."\n");

    $index = indexFor($shell);
    $index->load();

    return $index;
}

function indexFor(FakeShell $shell): BrewIndex
{
    return new BrewIndex(fn (array $arguments): ProcessResult => $shell->run([BREW, ...$arguments]));
}

/**
 * @param  iterable<Package>  $packages
 * @return list<string>
 */
function keysOf(iterable $packages): array
{
    return array_map(fn (Package $package) => $package->key(), [...$packages]);
}

beforeEach(function () {
    $this->shell = new FakeShell;
});

it('lists installed formulae and casks with their versions, then the lowercase taps', function () {
    $packages = loadedIndex($this->shell)->packages();

    expect(keysOf($packages))->toBe([
        'formula:subversion', 'formula:apr', 'formula:utf8proc', 'formula:jq', 'formula:youtube-dl',
        'formula:versenilvis/iris/iris', 'formula:xz', 'cask:zed', 'cask:old-app', 'cask:xquartz-helper',
        'tap:fif7y/tap', 'tap:versenilvis/iris',
    ])
        ->and($packages[3]->version)->toBe('1.7.1')
        ->and($packages[7]->version)->toBe('0.190.5');
});

it('picks the linked version when several are installed', function () {
    $info = json_decode(file_get_contents(__DIR__.'/../Fixtures/brew/info-installed.json'), true);
    $info['formulae'][3]['installed'] = [
        ['version' => '1.6', 'installed_as_dependency' => false, 'installed_on_request' => true, 'runtime_dependencies' => []],
        $info['formulae'][3]['installed'][0],
    ];
    $info['formulae'][3]['linked_keg'] = '1.6';
    $this->shell->expect([BREW, 'info', '--json=v2', '--installed'], json_encode($info))->expect([BREW, 'tap'], '');
    $index = indexFor($this->shell);
    $index->load();

    expect($index->packages()[3]->version)->toBe('1.6');
});

it('maps an alias to the full name and keeps tap names lowercase', function () {
    $index = loadedIndex($this->shell);

    expect($index->canonical(new Package('svn', 'formula'))->key())->toBe('formula:subversion')
        ->and($index->canonical(new Package('svn', 'formula'))->version)->toBe('1.0')
        ->and($index->canonical(new Package('unknown', 'formula'))->key())->toBe('formula:unknown')
        ->and($index->canonical(new Package('FIF7Y/Tap', 'tap'))->key())->toBe('tap:fif7y/tap');
});

it('lists the full name and every alias of a package', function () {
    $index = loadedIndex($this->shell);

    expect(keysOf($index->spellingsOf(new Package('subversion', 'formula'))))->toBe(['formula:subversion', 'formula:svn'])
        ->and(keysOf($index->spellingsOf(new Package('mpv', 'formula'))))->toBe(['formula:mpv']);
});

it('tracks dependencies, the taps of listed packages and anything not installed on request', function () {
    $index = loadedIndex($this->shell);
    $listed = collect([
        'formula:subversion' => new Package('subversion', 'formula'),
        'cask:xquartz-helper' => new Package('xquartz-helper', 'cask'),
        'formula:versenilvis/iris/iris' => new Package('versenilvis/iris/iris', 'formula'),
    ]);

    expect($index->trackedImplicitly($listed))->toBe([
        'formula:apr', 'formula:utf8proc',
        'tap:homebrew/core', 'tap:homebrew/cask', 'formula:xz', 'tap:versenilvis/iris',
    ]);
});

it('looks up only names from taps that are tapped', function () {
    $index = loadedIndex($this->shell);

    expect($index->canLookUp(new Package('mpv', 'formula')))->toBeTrue()
        ->and($index->canLookUp(new Package('versenilvis/iris/iris', 'formula')))->toBeTrue()
        ->and($index->canLookUp(new Package('someone/elsewhere/tool', 'formula')))->toBeFalse();
});

it('returns the installed entries of the listed packages by key', function () {
    $index = loadedIndex($this->shell);
    $listed = collect([
        'formula:jq' => new Package('jq', 'formula'),
        'formula:mpv' => new Package('mpv', 'formula'),
    ]);

    expect(array_keys($index->entriesOf($listed)))->toBe(['formula:jq']);
});

it('names formulae and casks in the plural', function () {
    expect(BrewIndex::plural('formula'))->toBe('formulae')
        ->and(BrewIndex::plural('cask'))->toBe('casks');
});

it('keys a missing lookup by the name that was asked for', function () {
    $this->shell->expect([BREW, 'info', '--json=v2', '--formula', 'mpv'], file_get_contents(__DIR__.'/../Fixtures/brew/info-missing-formulae.json'));

    [$found, $unknown, $error] = indexFor($this->shell)->lookUp('formula', ['mpv']);

    expect(array_keys($found))->toBe(['formula:mpv'])
        ->and($unknown)->toBe([])
        ->and($error)->toBeNull();
});

it('drops a name brew does not know and asks again for the rest', function () {
    $this->shell
        ->expect([BREW, 'info', '--json=v2', '--formula', 'gone-formula', 'mpv'], exitCode: 1,
            errorOutput: "Error: No available formula with the name \"gone-formula\".\n")
        ->expect([BREW, 'info', '--json=v2', '--formula', 'mpv'], file_get_contents(__DIR__.'/../Fixtures/brew/info-missing-formulae.json'));

    [$found, $unknown, $error] = indexFor($this->shell)->lookUp('formula', ['gone-formula', 'mpv']);

    expect(array_keys($found))->toBe(['formula:mpv'])
        ->and($unknown)->toBe(['gone-formula'])
        ->and($error)->toBeNull();
});

it('recognises an unavailable cask on stderr', function () {
    $this->shell->expect([BREW, 'info', '--json=v2', '--cask', 'nope'], exitCode: 1, errorOutput: "Error: Cask 'nope' is unavailable: No Cask with this name exists.\n");

    [$found, $unknown, $error] = indexFor($this->shell)->lookUp('cask', ['nope']);

    expect($found)->toBe([])
        ->and($unknown)->toBe(['nope'])
        ->and($error)->toBeNull();
});

it('returns brew stderr when a lookup fails some other way', function () {
    $this->shell->expect([BREW, 'info', '--json=v2', '--cask', 'superduper'], exitCode: 1, errorOutput: "Error: no network\n");

    [$found, $unknown, $error] = indexFor($this->shell)->lookUp('cask', ['superduper']);

    expect($found)->toBe([])
        ->and($unknown)->toBe([])
        ->and($error)->toBe('Error: no network');
});

it('returns the exit code when a failed lookup prints nothing', function () {
    $this->shell->expect([BREW, 'info', '--json=v2', '--cask', 'superduper'], exitCode: 1);

    [, , $error] = indexFor($this->shell)->lookUp('cask', ['superduper']);

    expect($error)->toBe('exited with code 1');
});

it("throws when a lookup succeeds but isn't brew info JSON", function () {
    $this->shell->expect([BREW, 'info', '--json=v2', '--cask', 'superduper'], "Warning: something\n");

    indexFor($this->shell)->lookUp('cask', ['superduper']);
})->throws(RuntimeException::class, "brew info didn't return the expected JSON");

it('throws when brew info fails', function () {
    $this->shell->expect([BREW, 'info', '--json=v2', '--installed'], exitCode: 1, errorOutput: "Error: boom\n");

    indexFor($this->shell)->load();
})->throws(RuntimeException::class, 'brew info failed: Error: boom');

it('throws when brew tap fails', function () {
    $this->shell
        ->expect([BREW, 'info', '--json=v2', '--installed'], file_get_contents(__DIR__.'/../Fixtures/brew/info-installed.json'))
        ->expect([BREW, 'tap'], exitCode: 1, errorOutput: "Error: no tap\n");

    indexFor($this->shell)->load();
})->throws(RuntimeException::class, 'brew tap failed: Error: no tap');
