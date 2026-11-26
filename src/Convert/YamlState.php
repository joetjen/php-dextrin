<?php

declare(strict_types=1);

namespace JOetjen\Dextrin\Convert;

/**
 * A reading position of {@see Yaml}, and what is known at it: the lines,
 * the anchors defined so far, the tag handles, the `%YAML` version, and
 * how many nodes aliases may still copy.
 *
 * It is a value: the reader never changes one in place, so a look ahead
 * is a position thrown away, as in the reference, whose state is
 * immutable. Each change is a copy ({@see self::at()} and the others).
 *
 * @internal
 */
final class YamlState
{
    /**
     * @param list<string> $lines the text's lines, without their line breaks
     * @param int $count how many lines there are
     * @param int $li the line, from 0
     * @param int $col the byte on the line, from 0
     * @param array<string, false|array{0: mixed, 1: int}> $anchors each anchor by name: false while
     *        its node is read, then its value and how many nodes it has
     * @param array<string, string> $handles each tag handle's prefix
     * @param ?string $version the `%YAML` directive's version
     * @param int $budget how many nodes aliases may still copy
     */
    public function __construct(
        public array $lines,
        public int $count,
        public int $li,
        public int $col,
        public array $anchors,
        public array $handles,
        public ?string $version,
        public int $budget,
    ) {
    }

    /** This position at column `$col` of its line. */
    public function at(int $col): self
    {
        $st = clone $this;
        $st->col = $col;
        return $st;
    }

    /** This position at column `$col` of line `$li`. */
    public function atLine(int $li, int $col): self
    {
        $st = clone $this;
        $st->li = $li;
        $st->col = $col;
        return $st;
    }

    /** This position, `$k` bytes further on its line. */
    public function advance(int $k): self
    {
        return $this->at($this->col + $k);
    }

    /** The start of the next line. */
    public function nextLine(): self
    {
        return $this->atLine($this->li + 1, 0);
    }

    /**
     * This position with `$name` anchored to `$anchor`.
     *
     * @param false|array{0: mixed, 1: int} $anchor
     */
    public function withAnchor(string $name, false|array $anchor): self
    {
        $st = clone $this;
        $st->anchors[$name] = $anchor;
        return $st;
    }

    /**
     * This position with other tag handles and `%YAML` version.
     *
     * @param array<string, string> $handles
     */
    public function withDirectives(array $handles, ?string $version): self
    {
        $st = clone $this;
        $st->handles = $handles;
        $st->version = $version;
        return $st;
    }

    /** This position with `$budget` nodes left for aliases to copy. */
    public function withBudget(int $budget): self
    {
        $st = clone $this;
        $st->budget = $budget;
        return $st;
    }
}
