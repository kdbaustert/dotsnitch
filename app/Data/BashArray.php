<?php

declare(strict_types=1);

namespace App\Data;

/**
 * One `name=( ... )` array in a setup script. Open and close are the line indexes of its parens.
 */
final readonly class BashArray
{
    /**
     * @param  string  $inline  what sits after the "(" on its line
     * @param  string  $tail  what sits before the ")" on its line, empty when both parens share a line
     */
    public function __construct(
        public string $name,
        public int $open,
        public int $close,
        public string $inline,
        public string $tail,
    ) {}

    /**
     * @return list<int> the lines between the parens
     */
    public function bodyLines(): array
    {
        return $this->close - $this->open < 2 ? [] : range($this->open + 1, $this->close - 1);
    }
}
