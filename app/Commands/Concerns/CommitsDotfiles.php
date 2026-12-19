<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use App\Contracts\Shell;
use App\Data\Link;
use App\Data\Package;
use App\Support\DotfilesGit;
use App\Support\ManifestEditor;
use App\Support\PathResolver;
use App\Support\SecretScanner;
use App\Sync\Action;
use App\Sync\Change;
use App\Sync\SyncLog;
use Illuminate\Support\Str;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;

/**
 * Commits what a sync changed in the dotfiles repo, and warns about secrets before an adopt or a
 * commit takes them along. A git error goes on the failures ResolvesDrift lists at the end.
 *
 * @mixin Command
 */
trait CommitsDotfiles
{
    private const SECRETS_SHOWN = 5;

    /**
     * Asked before the sync changes anything, so offerCommit() can say which files already held
     * changes of yours.
     *
     * @return ?list<string> paths relative to the repo, null when git isn't installed or the repo
     *                       isn't inside a git checkout
     */
    private function uncommittedFiles(): ?array
    {
        return $this->dotfilesGit()?->uncommittedFiles();
    }

    /**
     * When the repo is inside a git checkout, shows what changed in it and offers to commit just
     * those files. Defaults to no.
     *
     * @param  list<Change>  $applied
     * @param  ?list<string>  $uncommitted  from uncommittedFiles(), before the sync
     */
    private function offerCommit(array $applied, ?array $uncommitted): void
    {
        $root = $this->realRoot();
        $files = [];

        foreach ($this->laravel->make(ManifestEditor::class)->changed() as $file) {
            if (str_starts_with($file, "{$root}/")) {
                $files[] = substr($file, strlen($root) + 1);
            }
        }

        $git = $this->dotfilesGit();

        if ($files === [] || $uncommitted === null || $git === null) {
            return;
        }

        $this->line($git->status($files));
        $yours = array_values(array_intersect($files, $uncommitted));

        if ($yours !== []) {
            $this->warn('Already changed before this sync, and the commit takes those changes too: '.implode(', ', $yours));
        }

        $this->warnAboutCommittedSecrets($files, $root);

        $message = $this->commitMessage($applied);

        if (confirm('Commit these changes to your dotfiles?', default: false, hint: $message)) {
            $this->commit($git, $files, $message);
        }
    }

    /**
     * @param  list<string>  $paths  from pickedToCommit()
     * @return ?string null when no file was picked to commit
     */
    private function askCommitMessage(array $paths): ?string
    {
        if ($paths === []) {
            return null;
        }

        $count = count($paths).' '.Str::plural('file', count($paths));

        return text('Commit message', default: "Commit {$count}", required: true);
    }

    /**
     * Commits the files you picked from the dotfiles repo check in one commit, with the message
     * from askCommitMessage(). Their steps only staged them.
     *
     * @param  list<Change>  $applied
     */
    private function commitPicked(array $applied, ?string $message): void
    {
        $paths = $this->pickedToCommit($applied);
        $git = $this->dotfilesGit();

        if ($paths !== [] && $message !== null && $git !== null) {
            $this->commit($git, $paths, $message);
        }
    }

    /**
     * @param  list<Change>  $changes
     * @return list<string> paths relative to the dotfiles folder
     */
    private function pickedToCommit(array $changes): array
    {
        $paths = [];

        foreach ($changes as $change) {
            $subject = $change->decision->item->subject;

            if ($change->decision->action === Action::Commit && $subject instanceof Package) {
                $paths[] = $subject->name;
            }
        }

        return $paths;
    }

    /**
     * Logs the commit for undo, or adds the git error to the failures listed at the end.
     *
     * @param  list<string>  $paths  relative to the repo
     */
    private function commit(DotfilesGit $git, array $paths, string $message): void
    {
        $error = $git->commit($paths, $message);

        if ($error !== null) {
            $this->failures[] = $error;

            return;
        }

        $this->laravel->make(SyncLog::class)->committed($git->root, $message);
    }

    /**
     * @return ?DotfilesGit null when git isn't installed
     */
    private function dotfilesGit(): ?DotfilesGit
    {
        $git = $this->laravel->make(PathResolver::class)->find('git');

        return $git === null ? null : new DotfilesGit($this->realRoot(), $git, $this->laravel->make(Shell::class));
    }

    /**
     * The repo with symlinks resolved.
     */
    private function realRoot(): string
    {
        return realpath($this->root) ?: $this->root;
    }

    /**
     * What each adopt moves from ~ into the repo.
     *
     * @param  list<Change>  $changes
     * @return list<string>
     */
    private function adoptedPaths(array $changes): array
    {
        $paths = [];

        foreach ($changes as $change) {
            $subject = $change->decision->item->subject;

            if ($change->decision->action === Action::Adopt && $subject instanceof Link) {
                $paths[] = $subject->target;
            }
        }

        return $paths;
    }

    /**
     * @param  list<string>  $paths  files or folders
     * @return list<array{path: string, line: int, kind: string}>
     */
    private function secretsIn(array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        $scanner = $this->laravel->make(SecretScanner::class);

        // A big folder can take seconds: 20,000 files took 0.6s here.
        return spin(fn () => array_merge(...array_map($scanner->scan(...), $paths)), 'Looking for secrets…');
    }

    /**
     * A deleted file has nothing left to scan.
     *
     * @param  list<string>  $files  relative to $root
     * @return bool whether it found any
     */
    private function warnAboutCommittedSecrets(array $files, string $root): bool
    {
        $paths = array_filter(array_map(fn (string $file) => "{$root}/{$file}", $files), is_file(...));
        $secrets = $this->secretsIn(array_values($paths));
        $this->warnAboutSecrets($secrets, 'A commit keeps them in the history, even after you delete them.', $root);

        return $secrets !== [];
    }

    /**
     * Names the file, line and kind of up to five, and never the value.
     *
     * @param  list<array{path: string, line: int, kind: string}>  $secrets
     * @param  string  $root  paths under it are shown relative to it
     */
    private function warnAboutSecrets(array $secrets, string $why, string $root = ''): void
    {
        if ($secrets === []) {
            return;
        }

        $this->warn("These lines look like they hold a secret. {$why}");

        foreach (array_slice($secrets, 0, self::SECRETS_SHOWN) as $secret) {
            $path = $root !== '' && str_starts_with($secret['path'], "{$root}/") ? substr($secret['path'], strlen($root) + 1) : $secret['path'];
            $this->line('  '.OutputFormatter::escape($path)." line {$secret['line']}: {$secret['kind']}");
        }

        if (count($secrets) > self::SECRETS_SHOWN) {
            $this->line('  and '.(count($secrets) - self::SECRETS_SHOWN).' more');
        }
    }

    /**
     * Such as "Add jq, remove mpv, replace youtube-dl, adopt .zshrc".
     *
     * @param  list<Change>  $applied
     */
    private function commitMessage(array $applied): string
    {
        $verbs = [
            Action::AddToManifest->value => 'add',
            Action::RemoveFromManifest->value => 'remove',
            Action::Replace->value => 'replace',
            Action::Adopt->value => 'adopt',
            Action::UpdateManifest->value => 'update',
        ];
        $parts = [];

        foreach ($applied as $change) {
            $verb = $verbs[$change->decision->action->value] ?? null;
            $subject = $change->decision->item->subject;

            if ($verb !== null) {
                $parts[] = $verb.' '.($subject instanceof Link ? basename($subject->source) : $subject->name);
            }
        }

        return ucfirst(implode(', ', $parts));
    }
}
