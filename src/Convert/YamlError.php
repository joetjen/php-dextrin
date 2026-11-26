<?php

declare(strict_types=1);

namespace JOetjen\Dextrin\Convert;

/**
 * A refusal of YAML text by {@see Yaml}: its message is
 * `"LINE:COLUMN: message"`, both counted from 1, the column in characters
 * as a person counts them. Nothing else is ever thrown by the reader.
 */
final class YamlError extends \RuntimeException
{
    /**
     * @param string $message `"LINE:COLUMN: message"`
     * @param int $textLine the line the refusal is at, from 1
     * @param int $textColumn the column the refusal is at, in characters, from 1
     */
    public function __construct(string $message, public readonly int $textLine, public readonly int $textColumn)
    {
        parent::__construct($message);
    }
}
