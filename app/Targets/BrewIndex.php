<?php

declare(strict_types=1);

namespace App\Targets;

use App\Data\Package;
use App\Data\ProcessResult;
use Closure;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * What brew info says about formulae and casks: the raw entries, every name they go by, the taps,
 * and the lookups for names that aren't installed. Homebrew decides what that means for a sync.
 */
final class BrewIndex
{
    /** brew stops at the first unknown name and names it on stderr. */
    private const UNAVAILABLE = [
        'formula' => '/No available formula with the name "([^"]+)"/',
        'cask' => "/Cask '([^']+)' is unavailable/",
    ];

    /** @var array<string, array<string, mixed>> raw brew info entries by Package key */
    private array $entries = [];

    /** @var array<string, string> every alias, old name and short name to its Package key */
    private array $names = [];

    /** @var list<string> tapped taps, lowercase */
    private array $taps = [];

    /**
     * @param  Closure(list<string>): ProcessResult  $runBrew  runs brew with these arguments
     */
    public function __construct(private readonly Closure $runBrew) {}

    /**
     * For log lines, such as "Checking formulae that aren't installed".
     */
    public static function plural(string $type): string
    {
        return $type === 'formula' ? 'formulae' : 'casks';
    }

    /**
     * Loads the brew info JSON and tap list that the other methods read from.
     *
     * @throws RuntimeException when brew info or brew tap fails
     */
    public function load(): void
    {
        $info = $this->info(['--installed']);
        $this->entries = [];
        $this->names = [];

        foreach ($info['formulae'] as $formula) {
            $key = $this->remember("formula:{$formula['full_name']}", $formula);
            $this->alias($key, [$formula['name'], ...$formula['aliases'], ...$formula['oldnames']]);
        }

        foreach ($info['casks'] as $cask) {
            $key = $this->remember("cask:{$cask['full_token']}", $cask);
            $this->alias($key, [$cask['token'], ...$cask['old_tokens']]);
        }

        $this->taps = $this->tappedTaps();
    }

    /**
     * Every installed formula and cask, then the taps.
     *
     * @return Collection<int, Package>
     */
    public function packages(): Collection
    {
        return collect($this->entries)
            ->map(fn (array $entry, string $key) => $this->packageFor($key, $entry))
            ->values()
            ->concat(array_map(fn (string $tap) => new Package($tap, 'tap'), $this->taps));
    }

    /**
     * The installed entries for these packages, by Package key.
     *
     * @param  Collection<string, Package>  $listed  keyed by Package::key()
     * @return array<string, array<string, mixed>>
     */
    public function entriesOf(Collection $listed): array
    {
        return array_intersect_key($this->entries, $listed->all());
    }

    /**
     * Maps an alias, old name or short name to the full name brew reports, so either spelling in the
     * Brewfile matches. Tap names are case-insensitive.
     */
    public function canonical(Package $package): Package
    {
        if ($package->type === 'tap') {
            return new Package(strtolower($package->name), 'tap');
        }

        $key = $this->names["{$package->type}:{$package->name}"] ?? null;

        return $key === null ? $package : $this->packageFor($key, $this->entries[$key]);
    }

    /**
     * Dependencies of listed packages, anything brew installed as a dependency, and the taps
     * that listed packages come from.
     *
     * @param  Collection<string, Package>  $listed  keyed by Package::key()
     * @return list<string> Package keys
     */
    public function trackedImplicitly(Collection $listed): array
    {
        $tracked = [];

        foreach ($this->entries as $key => $entry) {
            if (str_starts_with($key, 'formula:') && ! ($this->currentInstall($entry)['installed_on_request'] ?? false)) {
                $tracked[] = $key;
            }
        }

        foreach ($listed as $key => $package) {
            $tracked = [...$tracked, ...$this->tapsOf($package), ...$this->dependenciesOf($key)];
        }

        return array_values(array_unique($tracked));
    }

    /**
     * The full name plus every alias, old name and short name the last load saw for it.
     *
     * @return list<Package>
     */
    public function spellingsOf(Package $package): array
    {
        $names = array_keys(array_filter($this->names, fn (string $key) => $key === $package->key()));
        $spellings = array_map(fn (string $key) => new Package(substr($key, strlen($package->type) + 1), $package->type), $names);

        return collect([$package, ...$spellings])->unique('name')->values()->all();
    }

    /**
     * A qualified name from a tap that isn't tapped would make brew info tap it, so skip those.
     */
    public function canLookUp(Package $package): bool
    {
        return substr_count($package->name, '/') !== 2
            || in_array(strtolower(dirname($package->name)), $this->taps, true);
    }

    /**
     * Drops each name brew says doesn't exist and asks again, so one typo doesn't hide the
     * flags on the rest. Returns entries by Package key, the names brew doesn't know, and brew's
     * error when it failed some other way.
     *
     * @param  'formula'|'cask'  $type
     * @param  list<string>  $names
     * @return array{array<string, array<string, mixed>>, list<string>, ?string}
     *
     * @throws RuntimeException when brew exits 0 but doesn't print brew info JSON
     */
    public function lookUp(string $type, array $names): array
    {
        $unknown = [];

        while ($names !== []) {
            $result = ($this->runBrew)(['info', '--json=v2', "--{$type}", ...$names]);

            if ($result->successful()) {
                return [$this->keyedByAskedName($this->decodeInfo($result)[self::plural($type)], $names), $unknown, null];
            }

            if (! preg_match(self::UNAVAILABLE[$type], $result->errorOutput, $match) || ! in_array($match[1], $names, true)) {
                return [[], $unknown, trim($result->errorOutput)];
            }

            $unknown[] = $match[1];
            $names = array_values(array_diff($names, [$match[1]]));
        }

        return [[], $unknown, null];
    }

    /**
     * @param  list<string>  $arguments  such as ['--installed'] or ['--cask', $name]
     * @return array{formulae: list<array<string, mixed>>, casks: list<array<string, mixed>>}
     *
     * @throws RuntimeException when brew fails or prints something other than JSON
     */
    private function info(array $arguments): array
    {
        $result = ($this->runBrew)(['info', '--json=v2', ...$arguments]);

        if (! $result->successful()) {
            throw new RuntimeException("brew info failed: {$result->error()}");
        }

        return $this->decodeInfo($result);
    }

    /**
     * @return array{formulae: list<array<string, mixed>>, casks: list<array<string, mixed>>}
     *
     * @throws RuntimeException when the output isn't brew info JSON
     */
    private function decodeInfo(ProcessResult $result): array
    {
        $info = json_decode($result->output, true);

        if (! is_array($info) || ! isset($info['formulae'], $info['casks'])) {
            throw new RuntimeException("brew info didn't return the expected JSON");
        }

        return $info;
    }

    /**
     * Keys each entry by the name the Brewfile used, since a missing alias comes back under its
     * full name and the alias map only knows installed packages.
     *
     * @param  list<array<string, mixed>>  $entries  all formulae or all casks
     * @param  list<string>  $asked
     * @return array<string, array<string, mixed>>
     */
    private function keyedByAskedName(array $entries, array $asked): array
    {
        $keyed = [];

        foreach ($entries as $entry) {
            $type = isset($entry['full_token']) ? 'cask' : 'formula';
            $names = $type === 'formula'
                ? [$entry['full_name'], $entry['name'], ...$entry['aliases'], ...$entry['oldnames']]
                : [$entry['full_token'], $entry['token'], ...$entry['old_tokens']];

            foreach (array_intersect($asked, $names) as $name) {
                $keyed["{$type}:{$name}"] = $entry;
            }
        }

        return $keyed;
    }

    /**
     * @return list<string> tap keys: the package's own tap, plus the one in a qualified name
     */
    private function tapsOf(Package $package): array
    {
        $taps = [];
        $tap = $this->entries[$package->key()]['tap'] ?? null;

        if (is_string($tap)) {
            $taps[] = 'tap:'.strtolower($tap);
        }

        if (substr_count($package->name, '/') === 2) {
            $taps[] = 'tap:'.strtolower(dirname($package->name));
        }

        return $taps;
    }

    /**
     * @return list<string> formula and cask keys this installed entry depends on
     */
    private function dependenciesOf(string $key): array
    {
        $entry = $this->entries[$key] ?? null;

        if ($entry === null) {
            return [];
        }

        $install = str_starts_with($key, 'formula:') ? $this->currentInstall($entry) : null;
        $formulae = array_column($install['runtime_dependencies'] ?? [], 'full_name');
        $formulae = [...$formulae, ...($entry['depends_on']['formula'] ?? [])];
        $casks = $entry['depends_on']['cask'] ?? [];

        return [
            ...array_map(fn (string $name) => $this->names["formula:{$name}"] ?? "formula:{$name}", $formulae),
            ...array_map(fn (string $name) => $this->names["cask:{$name}"] ?? "cask:{$name}", $casks),
        ];
    }

    /**
     * @return list<string>
     *
     * @throws RuntimeException when brew tap fails
     */
    private function tappedTaps(): array
    {
        $result = ($this->runBrew)(['tap']);

        if (! $result->successful()) {
            throw new RuntimeException("brew tap failed: {$result->error()}");
        }

        return array_values(array_filter(array_map(
            fn (string $line) => strtolower(trim($line)),
            explode("\n", $result->output),
        )));
    }

    /**
     * @param  string  $key  "type:full_name", as brew reports it
     * @param  array<string, mixed>  $entry
     */
    private function remember(string $key, array $entry): string
    {
        $this->entries[$key] = $entry;
        $this->names[$key] = $key;

        return $key;
    }

    /**
     * @param  list<string>  $names
     */
    private function alias(string $key, array $names): void
    {
        $type = strstr($key, ':', true);

        foreach ($names as $name) {
            $this->names["{$type}:{$name}"] ??= $key;
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function packageFor(string $key, array $entry): Package
    {
        [$type, $name] = explode(':', $key, 2);
        $version = $type === 'formula' ? ($this->currentInstall($entry)['version'] ?? null) : ($entry['installed'] ?? null);

        return new Package($name, $type, is_string($version) ? $version : null);
    }

    /**
     * The linked keg when several versions are installed, otherwise the newest.
     *
     * @param  array<string, mixed>  $formula
     * @return ?array<string, mixed> null for a formula that isn't installed
     */
    private function currentInstall(array $formula): ?array
    {
        $installs = $formula['installed'] ?? [];

        foreach ($installs as $install) {
            if ($install['version'] === ($formula['linked_keg'] ?? null)) {
                return $install;
            }
        }

        return $installs === [] ? null : end($installs);
    }
}
