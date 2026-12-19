<?php

declare(strict_types=1);

namespace App\Manifests;

use App\Contracts\ManifestEdit;
use App\Data\Package;

/**
 * A manifest that's edited a line at a time. Subclasses say which lines list a package.
 */
abstract class LineBasedEdit implements ManifestEdit
{
    /** @var list<string> */
    protected array $lines;

    /** \r\n for a file saved on Windows, so a new line ends like the ones around it. */
    private readonly string $lineEnding;

    private readonly bool $endsWithNewline;

    /**
     * @param  string  $contents  the whole file, empty for a new one
     */
    public function __construct(string $contents)
    {
        $this->lineEnding = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $this->endsWithNewline = $contents === '' || str_ends_with($contents, $this->lineEnding);
        $this->lines = $contents === '' ? [] : explode(
            $this->lineEnding,
            $this->endsWithNewline ? substr($contents, 0, -strlen($this->lineEnding)) : $contents,
        );
    }

    /**
     * @return list<int> indexes of the lines that list the package and can be edited
     */
    abstract protected function linesOf(Package $package): array;

    /**
     * $line, one linesOf($old) found, listing $new instead.
     */
    abstract protected function renamedLine(string $line, Package $old, Package $new): string;

    /**
     * Counts only the lines linesOf() returns, the ones remove() would drop.
     */
    public function lists(Package $package): bool
    {
        return $this->linesOf($package) !== [];
    }

    /**
     * Drops every line that lists it, so a duplicate goes too.
     */
    public function remove(Package $package): bool
    {
        $found = $this->linesOf($package);

        $this->lines = array_values(array_diff_key($this->lines, array_flip($found)));

        return $found !== [];
    }

    /**
     * When $new is listed already, the lines of $old just go, so it isn't listed twice.
     */
    public function replace(Package $old, Package $new): bool
    {
        if ($this->lists($new)) {
            return $this->remove($old);
        }

        $found = $this->linesOf($old);

        foreach ($found as $index) {
            $this->lines[$index] = $this->renamedLine($this->lines[$index], $old, $new);
        }

        return $found !== [];
    }

    /**
     * Keeps the original's trailing newline, and gives a new file one.
     */
    public function contents(): string
    {
        $contents = implode($this->lineEnding, $this->lines);

        return $this->endsWithNewline && $this->lines !== [] ? $contents.$this->lineEnding : $contents;
    }
}
