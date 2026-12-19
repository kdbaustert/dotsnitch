<?php

declare(strict_types=1);

namespace App\Sync;

/**
 * What the user can choose to do about one drift item.
 */
enum Action: string
{
    case Install = 'install';
    case Uninstall = 'uninstall';
    case AddToManifest = 'add';
    case RemoveFromManifest = 'remove';
    case Replace = 'replace';
    case Link = 'link';
    case BackUpAndLink = 'backup-link';
    case Adopt = 'adopt';
    case Repoint = 'repoint';
    case RepointAndBackUp = 'repoint-backup';
    case Unlink = 'unlink';
    case ShowDiff = 'diff';
    case Commit = 'commit';
    case Push = 'push';
    case Pull = 'pull';
    case Write = 'write';
    case UpdateManifest = 'update';
    case Ignore = 'ignore';
    case Skip = 'skip';

    /**
     * The menu wording when the check has nothing more specific. A check can name the replacement
     * or say "Keep" instead.
     */
    public function label(): string
    {
        return match ($this) {
            self::Install => 'Install',
            self::Uninstall => 'Uninstall',
            self::AddToManifest => 'Add to dotfiles',
            self::RemoveFromManifest => 'Remove from dotfiles',
            self::Replace => 'Replace',
            self::Link => 'Create link',
            self::BackUpAndLink => 'Back up and link',
            self::Adopt => 'Adopt into dotfiles',
            self::Repoint => 'Repoint link',
            self::RepointAndBackUp => 'Repoint and back up what it pointed at',
            self::Unlink => 'Remove link',
            self::ShowDiff => 'Show diff',
            self::Commit => 'Commit',
            self::Push => 'Push',
            self::Pull => 'Pull',
            self::Write => 'Write to this Mac',
            self::UpdateManifest => 'Change dotfiles to match',
            self::Ignore => 'Ignore on this Mac',
            self::Skip => 'Skip',
        };
    }

    /**
     * The menu for a check that uses the default wording.
     *
     * @param  list<self>  $actions
     * @return array<string, string> labels by action value, in the order given
     */
    public static function labels(array $actions): array
    {
        $labels = [];

        foreach ($actions as $action) {
            $labels[$action->value] = $action->label();
        }

        return $labels;
    }

    /**
     * The label as it reads after "pick the ones to", where "create link" wouldn't.
     */
    public function verb(): string
    {
        return match ($this) {
            self::Link => 'link',
            self::Repoint => 'repoint',
            self::Unlink => 'unlink',
            self::Write => 'write',
            default => lcfirst($this->label()),
        };
    }

    /**
     * Whether its boxes start ticked and its select starts on it. A commit takes your own
     * changes, so it waits for you to pick them and Enter alone never commits half-done work.
     */
    public function startsPicked(): bool
    {
        return $this !== self::Commit;
    }
}
