<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Commands\StatusCommand;
use App\Contracts\SyncTarget;
use App\Data\Check;
use App\Support\AmbiguousHomebrew;
use App\Support\DotfilesRepo;
use App\Support\Machine;
use App\Support\Manifests;
use App\Support\PathResolver;
use App\Sync\DriftItem;
use App\Sync\DriftKind;
use App\Sync\DriftReport;
use App\Sync\DriftView;
use App\Sync\IgnoreList;
use App\Sync\ReportStore;
use App\Sync\SavedScan;
use ErrorException;
use Fiber;
use Laravel\Prompts\Support\Logger;
use LaravelZero\Framework\Commands\Command;
use RuntimeException;
use Symfony\Component\Console\Exception\InvalidArgumentException;

use function Laravel\Prompts\spin;
use function Laravel\Prompts\table;
use function Laravel\Prompts\task;

/**
 * Finds the repo and the checks, scans them, saves the result and prints the report. Shared by
 * sync and status.
 *
 * @mixin Command
 */
trait ScansChecks
{
    use ChoosesHomebrew;

    /** How long scanEach() waits between looks at the commands its scans are running. */
    private const SCAN_POLL_MICROSECONDS = 2000;

    /** @var array<string, Check> the checks that ran, by key */
    private array $checksByKey = [];

    private string $root = '';

    private string $hostname = '';

    /**
     * Resolves the repo, this Mac and its Homebrew, then pairs every registered check with the
     * manifests it reads here. Without a terminal, manifest choices fall back to defaults.
     *
     * @return list<Check>
     */
    private function allChecks(): array
    {
        $paths = $this->laravel->make(PathResolver::class);
        $machine = $this->laravel->make(Machine::class);
        $manifests = $this->laravel->make(Manifests::class);

        // Prompts can't run under the spinner, so the dotfiles prompt comes before it and the
        // manifest and Homebrew prompts after.
        $this->root = $this->laravel->make(DotfilesRepo::class)->resolve($this->option('repo'));
        $this->hostname = spin(function () use ($machine, $paths) {
            $this->detectEnvironment($paths);

            return $machine->hostname();
        }, 'Detecting machine and locating manifests…');

        $this->resolveHomebrewPrefix($paths);

        /** @var list<SyncTarget> $targets */
        $targets = [...$this->laravel->tagged('sync-targets')];
        $chosen = ($this->input->isInteractive() ? $manifests : $manifests->withDefaults())
            ->only(array_map(fn (SyncTarget $target) => $target->key(), $targets))
            ->chosen($this->root, $this->hostname);

        return array_map(fn (SyncTarget $target) => new Check($target, $chosen[$target->key()], $target->isAvailable()), $targets);
    }

    /**
     * Builds the login environment while the spinner is up. When both Homebrews exist and none is
     * chosen yet, this leaves it for the prompt after the spinner.
     */
    private function detectEnvironment(PathResolver $paths): void
    {
        try {
            $paths->homebrewPrefix();
        } catch (AmbiguousHomebrew) {
            return;
        }

        $paths->homeEnvironment();
    }

    /**
     * @param  list<Check>  $checks
     * @return array<string, Check>
     */
    private function byKey(array $checks): array
    {
        return array_combine(array_map(fn (Check $check) => $check->key(), $checks), $checks);
    }

    /**
     * @param  list<Check>  $checks
     * @return list<Check> in registration order, not the order typed
     *
     * @throws InvalidArgumentException for no keys, an unknown key, or a check whose tool isn't installed
     */
    private function checksFromOption(array $checks): array
    {
        $keys = array_filter(array_map(trim(...), explode(',', $this->option('checks'))));
        $known = array_map(fn (Check $check) => $check->key(), $checks);
        $unknown = array_diff($keys, $known);

        if ($keys === []) {
            throw new InvalidArgumentException('--checks needs at least one check. Checks: '.implode(', ', $known).'.');
        }

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown check "'.implode('", "', $unknown).'" in --checks. Checks: '.implode(', ', $known).'.');
        }

        $selected = array_values(array_filter($checks, fn (Check $check) => in_array($check->key(), $keys, true)));

        foreach ($selected as $check) {
            if (! $check->available) {
                throw new InvalidArgumentException("{$check->target->label()} isn't installed on this Mac.");
            }
        }

        return $selected;
    }

    /**
     * Scans the checks side by side and remembers them for report() and resolving. Each scan is a
     * fiber that steps aside while one of its commands runs (see ProcessShell), so the time spent
     * waiting on brew, npm and the rest overlaps. The checks still show one at a time, in order.
     *
     * @param  list<Check>  $selected
     * @return array<string, DriftReport|RuntimeException> keyed by check
     */
    private function scanEach(array $selected): array
    {
        $scans = [];
        $lines = [];

        foreach ($selected as $check) {
            $key = $check->key();
            $this->checksByKey[$key] = $check;
            $lines[$key] = [];
            $scans[$key] = new Fiber(fn () => $this->outcomeOf($check, function (string $line) use (&$lines, $key) {
                $lines[$key][] = $line;
            }));
            $scans[$key]->start();
        }

        $reports = [];

        foreach ($selected as $check) {
            $key = $check->key();
            $reports[$key] = task($check->target->label(), function (Logger $logger) use ($key, $scans, &$lines) {
                do {
                    $this->advance($scans);
                    array_map($logger->line(...), array_splice($lines[$key], 0));
                } while (! $scans[$key]->isTerminated());

                $this->logOutcome($logger, $scans[$key]->getReturn());

                return $scans[$key]->getReturn();
            }, keepSummary: true);
        }

        return $reports;
    }

    /**
     * Lets every scan that's waiting on a command look at it once, then waits a moment itself.
     *
     * @param  array<string, Fiber<null, null, DriftReport|RuntimeException, null>>  $scans
     */
    private function advance(array $scans): void
    {
        foreach ($scans as $scan) {
            if ($scan->isSuspended()) {
                $scan->resume();
            }
        }

        usleep(self::SCAN_POLL_MICROSECONDS);
    }

    /**
     * Runs one check under a task status that shows its log lines while it works and keeps the
     * outcome on screen after. Without a terminal only the outcome prints, so report() repeats
     * any error.
     *
     * @return DriftReport|RuntimeException the error when the check couldn't finish
     */
    private function scan(Check $check): DriftReport|RuntimeException
    {
        return task($check->target->label(), function (Logger $logger) use ($check) {
            $outcome = $this->outcomeOf($check, $logger->line(...));
            $this->logOutcome($logger, $outcome);

            return $outcome;
        }, keepSummary: true);
    }

    /**
     * @param  callable(string): void  $log  takes each progress line
     * @return DriftReport|RuntimeException the error when the check couldn't finish
     */
    private function outcomeOf(Check $check, callable $log): DriftReport|RuntimeException
    {
        try {
            return $this->laravel->make(IgnoreList::class)->apply($check->target->scan(
                array_map(fn (string $file) => "{$this->root}/{$file}", $check->manifests),
                $log,
            ));
        } catch (RuntimeException|ErrorException $e) {
            // Laravel throws a PHP warning, such as a manifest that can't be read, as an ErrorException.
            return $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), previous: $e);
        }
    }

    private function logOutcome(Logger $logger, DriftReport|RuntimeException $outcome): void
    {
        match (true) {
            $outcome instanceof RuntimeException => $logger->error("Check failed: {$outcome->getMessage()}"),
            $outcome->isInSync() => $logger->success($this->statusOf($outcome)),
            default => $logger->warning(count($outcome->items).' out of sync'.$this->ignoredSuffix($outcome->ignored)),
        };
    }

    /**
     * Saves the scan, so the next run and shell prompts can see what's new.
     *
     * @param  array<string, DriftReport|RuntimeException>  $reports  keyed by check
     */
    private function saveScan(array $reports): SavedScan
    {
        return $this->laravel->make(ReportStore::class)->save($this->root, $reports);
    }

    /**
     * One summary row per check, a count line, then every drift item under its check, with the
     * new ones marked. status --new lists only the new ones.
     *
     * @param  array<string, DriftReport|RuntimeException>  $reports  keyed by check
     * @return int failure when any check couldn't finish
     */
    private function report(array $reports, SavedScan $saved): int
    {
        table(['Check', 'Status'], array_map(
            fn (Check $check) => [$check->target->label(), $this->statusOf($reports[$check->key()])],
            array_values($this->checksByKey),
        ));

        $finished = $this->finished($reports);
        $items = $this->itemsOf($reports);

        if ($items !== []) {
            $this->line($this->driftCount(count($items), $saved));
            $listed = $this->listsOnlyNew() ? array_values(array_filter($items, $saved->isNew(...))) : $items;

            // sync shows what each side has under an item. status keeps to the detail.
            $view = new DriftView($this->checksByKey, $this->output->getFormatter(), withSides: ! $this instanceof StatusCommand);

            foreach ($view->lines($listed, $saved) as $line) {
                $this->line($line);
            }
        }

        $ignored = array_sum(array_map(fn (DriftReport $report) => $report->ignored, $finished));

        if ($ignored > 0) {
            $this->line("{$ignored} ignored on this Mac. See them with dotsnitch config --ignored.");
        }

        if (count($finished) < count($reports)) {
            return Command::FAILURE;
        }

        if ($items === []) {
            $this->info('Everything is in sync.');
        }

        return Command::SUCCESS;
    }

    /**
     * @param  array<string, DriftReport|RuntimeException>  $reports
     * @return list<DriftItem> from the checks that finished
     */
    private function itemsOf(array $reports): array
    {
        return array_merge(...array_map(fn (DriftReport $report) => $report->items, array_values($this->finished($reports))));
    }

    /**
     * @param  array<string, DriftReport|RuntimeException>  $reports
     * @return array<string, DriftReport> without the checks that failed
     */
    private function finished(array $reports): array
    {
        return array_filter($reports, fn ($report) => $report instanceof DriftReport);
    }

    /**
     * Such as "9 out of sync, 2 new since Nov 20, 09:00", or just "9 out of sync" on a first scan
     * and when nothing is new. status --new says "0 new", since that's the answer it was asked for.
     */
    private function driftCount(int $count, SavedScan $saved): string
    {
        return $saved->since === null || ($saved->newCount() === 0 && ! $this->listsOnlyNew())
            ? "{$count} out of sync"
            : "{$count} out of sync, {$saved->newCount()} new since {$saved->since->format('M j, H:i')}";
    }

    /**
     * Only status has --new.
     */
    private function listsOnlyNew(): bool
    {
        return $this->input->hasOption('new') && $this->option('new');
    }

    /**
     * Such as "In sync", "In sync (2 ignored)", "1 not installed, 8 untracked" or "Failed: brew info failed: ...".
     */
    private function statusOf(DriftReport|RuntimeException $report): string
    {
        if ($report instanceof RuntimeException) {
            return "Failed: {$report->getMessage()}";
        }

        if ($report->isInSync()) {
            return 'In sync'.$this->ignoredSuffix($report->ignored);
        }

        $counts = [];

        foreach (DriftKind::cases() as $kind) {
            $count = count($report->itemsOfKind($kind));

            if ($count > 0) {
                $counts[] = "{$count} {$kind->label()}";
            }
        }

        return implode(', ', $counts).$this->ignoredSuffix($report->ignored);
    }

    /**
     * @return string such as " (2 ignored)", or empty when nothing was
     */
    private function ignoredSuffix(int $ignored): string
    {
        return $ignored > 0 ? " ({$ignored} ignored)" : '';
    }
}
