<?php

declare(strict_types=1);

namespace JOetjen\Dextrin\Tests\Support;

use JOetjen\Dextrin\Convert\Json;
use JOetjen\Dextrin\Convert\JsonObject;
use JOetjen\Dextrin\Value\DXNInteger;

/**
 * What the YAML reader's tests share (T675, dextrin's design/yaml.md):
 * a value written out with its types, so that two values compare as
 * the reference's tests compare them, and the JSON values of a
 * yaml-test-suite case's `in.json`, one after the other.
 */
final class YamlValues
{
    /**
     * `$value` written with its types and its keys' order: `i12`, `d` and
     * the float's bytes, `s` and the string's bytes, `n`, `t`, `f`, `[...]`
     * and `{key=value,...}`. Two values the reader answers are the same
     * when these are; it is also what the side-by-side comparison with the
     * reference writes.
     */
    public static function canon(mixed $value): string
    {
        return match (true) {
            $value === null => 'n',
            $value === true => 't',
            $value === false => 'f',
            is_int($value) => 'i' . $value,
            $value instanceof DXNInteger => 'i' . $value->toString(),
            is_float($value) => 'd' . bin2hex(pack('E', $value)),
            is_string($value) => 's' . bin2hex($value),
            is_array($value) => '[' . implode(',', array_map(self::canon(...), $value)) . ']',
            $value instanceof JsonObject => '{' . implode(',', array_map(
                static fn (array $pair): string => bin2hex($pair[0]) . '=' . self::canon($pair[1]),
                $value->pairs(),
            )) . '}',
            default => throw new \LogicException('no YAML value: ' . get_debug_type($value)),
        };
    }

    /**
     * Whether `$a` and `$b` are equal as the reference's `==` compares
     * them: numbers by value, an integer and a float alike; objects by
     * their keys in order and their values.
     */
    public static function same(mixed $a, mixed $b): bool
    {
        $number = static fn (mixed $x): bool => is_int($x) || is_float($x) || $x instanceof DXNInteger;
        if ($number($a) && $number($b)) {
            return is_float($a) || is_float($b)
                ? (float) (string) $a === (float) (string) $b
                : (string) $a === (string) $b;
        }
        if ($a instanceof JsonObject && $b instanceof JsonObject) {
            if ($a->keys() !== $b->keys()) {
                return false;
            }
            foreach ($a->keys() as $key) {
                if (!self::same($a->get($key), $b->get($key))) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $i => $x) {
                if (!self::same($x, $b[$i])) {
                    return false;
                }
            }
            return true;
        }
        return $a === $b;
    }

    /**
     * Every JSON value in `$text`, one after the other, each read as the
     * converter's JSON reader reads it.
     *
     * @return list<mixed>
     */
    public static function jsonAll(string $text): array
    {
        $values = [];
        $i = 0;
        while (true) {
            $i += strspn($text, " \t\r\n", $i);
            if ($i >= strlen($text)) {
                return $values;
            }
            $end = self::valueEnd($text, $i);
            $values[] = Json::decode(substr($text, $i, $end - $i));
            $i = $end;
        }
    }

    /**
     * Where the JSON value starting at `$i` ends: a string, a bracketed
     * value (strings in it skipped), or a word or number up to white space.
     */
    private static function valueEnd(string $text, int $i): int
    {
        $depth = 0;
        $j = $i;
        do {
            $c = $text[$j];
            if ($c === '"') {
                $j++;
                while ($text[$j] !== '"') {
                    $j += $text[$j] === '\\' ? 2 : 1;
                }
            } elseif ($c === '{' || $c === '[') {
                $depth++;
            } elseif ($c === '}' || $c === ']') {
                $depth--;
            } elseif ($depth === 0) {
                while ($j + 1 < strlen($text) && strpbrk($text[$j + 1], " \t\r\n{[\"") === false) {
                    $j++;
                }
            }
            $j++;
        } while ($depth > 0);
        return $j;
    }
}
