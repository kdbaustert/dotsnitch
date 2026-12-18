<?php

declare(strict_types=1);

namespace App\Sync;

use App\Contracts\ComparesSides;
use App\Data\Check;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Terminal;

/**
 * The list of drift items under their checks, as status and sync print it.
 */
final readonly class DriftView
{
    /** Spaces between two checks listed side by side. */
    private const COLUMN_GAP = 4;

    /**
     * @param  array<string, Check>  $checks  keyed by check
     * @param  OutputFormatterInterface  $formatter  the output's, to measure lines without their color tags
     * @param  bool  $withSides  adds what the dotfiles and this Mac each have, for a check that can tell
     */
    public function __construct(
        private array $checks,
        private OutputFormatterInterface $formatter,
        private bool $withSides,
    ) {}

    /**
     * The checks two across, when the terminal has room for a pair. One that doesn't fit, and the
     * last of an odd number, gets the full width.
     *
     * @param  list<DriftItem>  $items  in check order
     * @return list<string> lines with their color tags, with an empty line before each row of checks
     */
    public function lines(array $items, SavedScan $saved): array
    {
        $byCheck = [];

        foreach ($items as $item) {
            $byCheck[$item->check][] = $item;
        }

        $blocks = array_map(fn (array $group) => $this->blockOf($group, $saved), array_values($byCheck));
        $widthOf = fn (string $line) => Helper::width(Helper::removeDecoration($this->formatter, $line));
        $widest = fn (array $block) => max(array_map($widthOf, $block));
        $terminal = (new Terminal)->getWidth();
        $pairs = [];

        while ($blocks !== []) {
            $left = array_shift($blocks);
            $fits = $blocks !== [] && $widest($left) + self::COLUMN_GAP + $widest($blocks[0]) <= $terminal;
            $pairs[] = [$left, $fits ? array_shift($blocks) : []];
        }

        // The widest left column, so the right ones line up down the screen where that still fits.
        $shared = max([0, ...array_map(fn (array $pair) => $pair[1] === [] ? 0 : $widest($pair[0]), $pairs)]);
        $lines = [];

        foreach ($pairs as [$left, $right]) {
            $leftWidth = ($right !== [] && $shared + self::COLUMN_GAP + $widest($right) <= $terminal ? $shared : $widest($left)) + self::COLUMN_GAP;
            $lines[] = '';

            foreach (array_keys($left + $right) as $row) {
                $line = $left[$row] ?? '';
                $lines[] = isset($right[$row]) ? $line.str_repeat(' ', $leftWidth - $widthOf($line)).$right[$row] : $line;
            }
        }

        return $lines;
    }

    /**
     * A check's name, then its items one to a line: the kind, padded so the items line up, and
     * the item. Its notes go on the lines below it, so a long path doesn't make the block wider.
     *
     * @param  non-empty-list<DriftItem>  $group  one check's items
     * @return non-empty-list<string> lines with their color tags
     */
    private function blockOf(array $group, SavedScan $saved): array
    {
        $kinds = array_map(fn (DriftItem $item) => $item->kind->label().($saved->isNew($item) ? ' (new)' : ''), $group);
        $width = max(array_map(strlen(...), $kinds));
        $lines = ["<options=bold>{$this->checks[$group[0]->check]->target->label()}</>"];

        foreach ($group as $index => $item) {
            // Escaped, since a path or a name can hold something that reads as a color tag.
            $lines[] = sprintf('  <fg=%s>%s</>  %s', $this->colorOf($item->kind), str_pad($kinds[$index], $width), OutputFormatter::escape($item->subject->key()));

            foreach ($this->notesOn($item) as $note) {
                $lines[] = str_repeat(' ', $width + 4).'<fg=gray>'.OutputFormatter::escape($note).'</>';
            }
        }

        return $lines;
    }

    /**
     * The gray lines under an item: its detail, when it has one, then the two sides when asked
     * for, so it's clear which side is out of step.
     *
     * @return list<string>
     */
    private function notesOn(DriftItem $item): array
    {
        $notes = $item->detail === null ? [] : [$item->detail];
        $target = $this->checks[$item->check]->target;

        if ($this->withSides && $target instanceof ComparesSides) {
            $sides = $target->sides($item);
            array_push($notes, "dotfiles  {$sides['dotfiles']}", "this Mac  {$sides['mac']}");
        }

        return $notes;
    }

    /**
     * Red for what this Mac lacks or a link that's wrong, yellow for a link that isn't there yet,
     * cyan for what the dotfiles or their remote lack, and no color for what's only worth knowing.
     */
    private function colorOf(DriftKind $kind): string
    {
        return match ($kind) {
            DriftKind::NotLinked => 'yellow',
            DriftKind::Untracked, DriftKind::Uncommitted, DriftKind::Unpushed => 'cyan',
            DriftKind::Missing, DriftKind::Conflict, DriftKind::WrongTarget, DriftKind::Broken, DriftKind::Behind, DriftKind::Differs => 'red',
            DriftKind::Version, DriftKind::Deprecated, DriftKind::Disabled => 'default',
        };
    }
}
