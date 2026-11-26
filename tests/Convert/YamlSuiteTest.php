<?php

declare(strict_types=1);

namespace JOetjen\Dextrin\Tests\Convert;

use JOetjen\Dextrin\Convert\Yaml;
use JOetjen\Dextrin\Convert\YamlError;
use JOetjen\Dextrin\Tests\Support\YamlValues;
use PHPUnit\Framework\TestCase;

/**
 * The YAML reader against the official yaml-test-suite (T675, dextrin's
 * design/yaml.md, as its test/convert/yaml_suite_test.exs, over the same
 * vendored copy, tests/Fixtures/yaml-test-suite): a case with `in.json`
 * reads to the same values, keys in the same order; a case with `error`
 * is refused; every other case is read or refused, never a crash. The
 * cases it refuses on purpose are listed, by reason, in
 * tests/Fixtures/yaml-test-suite-exceptions.txt, the reference's list
 * unchanged; a listed case that passes fails this too, so the list stays
 * true.
 */
final class YamlSuiteTest extends TestCase
{
    public function testTheSuitePassesButForTheListedExceptions(): void
    {
        $fixtures = dirname(__DIR__) . '/Fixtures';
        $root = "{$fixtures}/yaml-test-suite/cases";

        $exceptions = [];
        foreach (explode("\n", (string) file_get_contents("{$fixtures}/yaml-test-suite-exceptions.txt")) as $line) {
            if ($line !== '' && !str_starts_with($line, '#')) {
                $exceptions[explode(' ', $line, 2)[0]] = true;
            }
        }

        $cases = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file instanceof \SplFileInfo && $file->getFilename() === 'in.yaml') {
                $cases[] = substr($file->getPath(), strlen($root) + 1);
            }
        }
        sort($cases, SORT_STRING);

        $failing = [];
        $fixed = [];
        foreach ($cases as $id) {
            $passes = self::passes("{$root}/{$id}");
            if (!$passes && !isset($exceptions[$id])) {
                $failing[] = $id;
            }
            if ($passes && isset($exceptions[$id])) {
                $fixed[] = $id;
            }
        }
        $unknown = array_values(array_filter(array_keys($exceptions), static fn (string|int $id): bool => !in_array((string) $id, $cases, true)));

        self::assertGreaterThan(300, count($cases));
        self::assertSame([], $failing, "failing, not listed:\n" . implode("\n", $failing));
        self::assertSame([], $fixed, "listed, but passing now:\n" . implode("\n", $fixed));
        self::assertSame([], $unknown, "listed, but no such case:\n" . implode("\n", $unknown));
    }

    /** Whether the reader does what the case in `$dir` says. */
    private static function passes(string $dir): bool
    {
        $yaml = (string) file_get_contents("{$dir}/in.yaml");
        try {
            $result = ['ok', Yaml::decodeAll($yaml)];
        } catch (YamlError $err) {
            $result = ['error', $err->getMessage()];
        } catch (\Throwable $err) {
            $result = ['crash', $err];
        }
        if (is_file("{$dir}/error")) {
            return $result[0] === 'error';
        }
        if (is_file("{$dir}/in.json")) {
            return $result[0] === 'ok'
                && YamlValues::same($result[1], YamlValues::jsonAll((string) file_get_contents("{$dir}/in.json")));
        }
        return $result[0] !== 'crash';
    }
}
