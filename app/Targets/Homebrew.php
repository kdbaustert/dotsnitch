<?php

declare(strict_types=1);

namespace App\Targets;

use App\Contracts\ListsOutdated;
use App\Contracts\ManifestFormat;
use App\Data\OutdatedPackage;
use App\Data\Package;
use App\Data\ProcessResult;
use App\Manifests\BrewfileFormat;
use App\Sync\DriftItem;
use App\Sync\DriftKind;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Formulae, casks and taps. Everything comes from one `brew info --json=v2 --installed` call per
 * scan, which also carries the aliases, dependencies and deprecation flags.
 */
final class Homebrew extends PackageManagerTarget implements ListsOutdated
{
    /** Keeps brew from updating itself or printing hints in the middle of a scan. */
    public const ENVIRONMENT = ['HOMEBREW_NO_AUTO_UPDATE' => '1', 'HOMEBREW_NO_ENV_HINTS' => '1'];

    public const UNKNOWN_NAME = "Homebrew doesn't know this name";

    /** brew info flag => drift kind and the prefix of its reason and replacement fields, worst first. */
    private const FLAGS = [
        'disabled' => [DriftKind::Disabled, 'disable'],
        'deprecated' => [DriftKind::Deprecated, 'deprecation'],
    ];

    /** Made on first use, and again for each scan, so it never holds a stale list. */
    private ?BrewIndex $index = null;

    /** @var array<string, Package> the successor brew names for a flagged entry, by Package key */
    private array $replacements = [];

    /** @var array<string, true> listed entries brew won't install: unknown names and disabled ones */
    private array $notInstallable = [];

    /**
     * The command's name, as typed in --checks=brew and saved under ignore.brew.
     */
    public function key(): string
    {
        return 'brew';
    }

    /**
     * The full name, where the key is the brew command.
     */
    public function label(): string
    {
        return 'Homebrew';
    }

    /**
     * True when a Homebrew prefix exists, even if brew isn't on PATH.
     */
    public function isAvailable(): bool
    {
        return $this->paths->homebrewPrefix() !== null;
    }

    /**
     * The usual name and the hidden one `brew bundle --global` reads.
     */
    public function manifestPatterns(): array
    {
        return ['Brewfile', '.Brewfile'];
    }

    /**
     * Every Brewfile, base or overlay, reads the same way.
     */
    protected function format(string $manifest): ManifestFormat
    {
        return new BrewfileFormat($this->shell, $this->brew());
    }

    /**
     * Loads the brew info JSON and tap list that the other hooks read from.
     *
     * @throws RuntimeException when brew info or brew tap fails
     */
    protected function installed(): Collection
    {
        $this->index = new BrewIndex($this->brewRun(...));
        $this->index->load();

        return $this->index->packages();
    }

    /**
     * Maps an alias, old name or short name to the full name brew reports, so either spelling in the
     * Brewfile matches. Tap names are case-insensitive.
     */
    protected function canonical(Package $package): Package
    {
        return $this->index()->canonical($package);
    }

    /**
     * Dependencies of listed packages, anything brew installed as a dependency, and the taps
     * that listed packages come from.
     */
    protected function trackedImplicitly(Collection $listed): array
    {
        return $this->index()->trackedImplicitly($listed);
    }

    /**
     * Deprecated and disabled flags for listed entries, and a note on missing ones Homebrew
     * doesn't know. Installed entries come from the cached JSON; missing ones cost one more
     * brew info call per type.
     */
    protected function otherDrift(Collection $listed, Collection $installed, callable $log): array
    {
        $this->replacements = [];
        $this->notInstallable = [];
        $entries = $this->index()->entriesOf($listed);
        $missing = $listed->diffKeys($installed)->filter(fn (Package $package) => $this->index()->canLookUp($package));
        $items = [];

        foreach (['formula', 'cask'] as $type) {
            $names = $missing->where('type', $type)->pluck('name')->values()->all();

            if ($names === []) {
                continue;
            }

            $log('Checking '.BrewIndex::plural($type)." that aren't installed");
            [$found, $unknown, $error] = $this->index()->lookUp($type, $names);

            if ($error !== null) {
                $log("Couldn't check missing ".BrewIndex::plural($type).": {$error}");
            }

            $entries = [...$entries, ...$found];

            foreach ($unknown as $name) {
                $this->notInstallable["{$type}:{$name}"] = true;
                $items[] = new DriftItem($this->key(), DriftKind::Missing, $listed["{$type}:{$name}"], self::UNKNOWN_NAME);
            }
        }

        foreach ($entries as $key => $entry) {
            $package = $listed[$key];
            $flagged = $this->flagged($package, $entry);

            if ($flagged === null) {
                continue;
            }

            $items[] = $flagged['item'];

            if ($flagged['replacement'] !== null) {
                $this->replacements[$package->key()] = $flagged['replacement'];
            }

            if (! $flagged['installable']) {
                $this->notInstallable[$package->key()] = true;
            }
        }

        return $items;
    }

    /**
     * A tap goes through `brew tap`. Formulae and casks get the type flag, so a name both use can't
     * pick the wrong one.
     */
    protected function installCommand(Package $package): array
    {
        return $package->type === 'tap'
            ? [$this->brew(), 'tap', $package->name]
            : [$this->brew(), 'install', $this->typeFlag($package), $package->name];
    }

    /**
     * The reverse of installCommand(), with untap for a tap.
     */
    protected function uninstallCommand(Package $package): array
    {
        return $package->type === 'tap'
            ? [$this->brew(), 'untap', $package->name]
            : [$this->brew(), 'uninstall', $this->typeFlag($package), $package->name];
    }

    /**
     * Installs and uninstalls run with the scan's variables, so brew doesn't stop to update itself.
     */
    protected function environment(): array
    {
        return self::ENVIRONMENT;
    }

    /**
     * The full name plus every alias, old name and short name the last scan saw for it.
     */
    protected function spellingsOf(Package $package): array
    {
        return $this->index()->spellingsOf($package);
    }

    /**
     * @return ?Package the successor the last scan read from brew info, null when it named none
     */
    protected function replacementFor(Package $package): ?Package
    {
        return $this->replacements[$package->key()] ?? null;
    }

    /**
     * False for a name brew doesn't know and for a disabled entry.
     */
    protected function canInstall(Package $package): bool
    {
        return ! isset($this->notInstallable[$package->key()]);
    }

    /**
     * Leaves out a formula `brew pin` holds back, since that one is old on purpose.
     *
     * @throws RuntimeException when brew fails or prints something other than JSON
     */
    public function outdated(): array
    {
        $result = $this->brewRun(['outdated', '--json=v2']);
        $listed = json_decode($result->output, true);

        if (! $result->successful() || ! is_array($listed)) {
            throw new RuntimeException("brew outdated failed: {$result->error()}");
        }

        $outdated = [];

        foreach (['formula', 'cask'] as $type) {
            foreach ($listed[BrewIndex::plural($type)] ?? [] as $entry) {
                if (! ($entry['pinned'] ?? false)) {
                    $installed = $entry['installed_versions'];
                    $outdated[] = new OutdatedPackage(new Package($entry['name'], $type, end($installed) ?: null), $entry['current_version']);
                }
            }
        }

        return $outdated;
    }

    /**
     * Disabled wins, since a disabled entry is also deprecated and can't be installed. Also returns
     * the successor and whether it can still be installed, for actionsFor() and steps().
     *
     * @param  array<string, mixed>  $entry
     * @return ?array{item: DriftItem, replacement: ?Package, installable: bool} null when the entry isn't flagged
     */
    private function flagged(Package $package, array $entry): ?array
    {
        foreach (self::FLAGS as $flag => [$kind, $prefix]) {
            if (! ($entry[$flag] ?? false)) {
                continue;
            }

            $replacement = $this->replacementIn($entry, $prefix);
            $reason = $entry["{$prefix}_reason"] ?? null;

            $detail = match (true) {
                $replacement !== null => "{$kind->value}, use `{$replacement->name}` instead",
                $reason !== null => "{$kind->value} upstream ({$reason})",
                default => "{$kind->value} upstream",
            };

            return [
                'item' => new DriftItem($this->key(), $kind, $package, $detail),
                'replacement' => $replacement,
                'installable' => $kind !== DriftKind::Disabled,
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  string  $prefix  "deprecation" or "disable"
     */
    private function replacementIn(array $entry, string $prefix): ?Package
    {
        foreach (['formula', 'cask'] as $type) {
            $name = $entry["{$prefix}_replacement_{$type}"] ?? null;

            if (is_string($name)) {
                return new Package($name, $type);
            }
        }

        return null;
    }

    /**
     * The scan's index, empty before the first scan.
     */
    private function index(): BrewIndex
    {
        return $this->index ??= new BrewIndex($this->brewRun(...));
    }

    /**
     * --formula or --cask, so brew never guesses when a formula and a cask share a name.
     */
    private function typeFlag(Package $package): string
    {
        return $package->type === 'cask' ? '--cask' : '--formula';
    }

    /**
     * @param  list<string>  $arguments
     */
    private function brewRun(array $arguments): ProcessResult
    {
        return $this->shell->run([$this->brew(), ...$arguments], self::LOOKUP_TIMEOUT, self::ENVIRONMENT);
    }

    /**
     * @throws RuntimeException when Homebrew isn't installed
     */
    private function brew(): string
    {
        $prefix = $this->paths->homebrewPrefix() ?? throw new RuntimeException('Homebrew is not installed');

        return "{$prefix}/bin/brew";
    }
}
