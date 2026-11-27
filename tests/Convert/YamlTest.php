<?php

declare(strict_types=1);

namespace JOetjen\Dextrin\Tests\Convert;

use JOetjen\Dextrin\Convert\Json;
use JOetjen\Dextrin\Convert\JsonObject;
use JOetjen\Dextrin\Convert\JsonSchema;
use JOetjen\Dextrin\Convert\JsonSchemaError;
use JOetjen\Dextrin\Convert\Yaml;
use JOetjen\Dextrin\Convert\YamlError;
use JOetjen\Dextrin\Dextrin;
use JOetjen\Dextrin\Tests\Support\JsonSchemaSuite;
use JOetjen\Dextrin\Tests\Support\YamlValues;
use JOetjen\Dextrin\Value\DXNInteger;
use PHPUnit\Framework\TestCase;

/**
 * The YAML reader (T675, dextrin's design/yaml.md): YAML 1.2 read into the
 * values JSON would have, keys in written order, and what it refuses --
 * and a JSON Schema written in YAML converted as the same schema in JSON.
 * As the reference's test/convert/yaml_test.exs; the yaml-test-suite is
 * YamlSuiteTest.
 */
final class YamlTest extends TestCase
{
    private static function yaml(string $text): mixed
    {
        return Yaml::decode($text);
    }

    private static function json(string $text): mixed
    {
        return Json::decode($text);
    }

    private static function refused(string $text): string
    {
        try {
            Yaml::decode($text);
        } catch (YamlError $err) {
            return $err->getMessage();
        }
        self::fail("expected a refusal of {$text}");
    }

    /** Asserts `$actual` is `$expected`, types and key order included. */
    private static function assertValue(mixed $expected, mixed $actual): void
    {
        self::assertSame(YamlValues::canon($expected), YamlValues::canon($actual));
    }

    // ---- block collections ------------------------------------------------------------------

    public function testAMappingKeepsTheOrderItsKeysAreWrittenIn(): void
    {
        self::assertValue(self::json('{"b": 1, "a": 2, "c": 3}'), self::yaml("b: 1\na: 2\nc: 3\n"));
        $value = self::yaml("b: 1\na: 2\nc: 3\n");
        self::assertInstanceOf(JsonObject::class, $value);
        self::assertSame(['b', 'a', 'c'], $value->keys());
    }

    public function testMappingsAndSequencesNestByIndentation(): void
    {
        $text = <<<'YAML'
            type: object
            properties:
              id:
                type: integer
              tags:
                type: array
                items:
                  - type: string
                  - type: [string, "null"]
            required:
            - id

            YAML;
        self::assertValue(
            self::json('{"type": "object", "properties": {"id": {"type": "integer"}, "tags": {"type": "array", "items": [{"type": "string"}, {"type": ["string", "null"]}]}}, "required": ["id"]}'),
            self::yaml($text),
        );
    }

    public function testASequenceOfSequencesCompact(): void
    {
        self::assertValue(self::json('[["a", "b"], ["c"]]'), self::yaml("- - a\n  - b\n- - c\n"));
    }

    public function testAKeyWithNothingAfterItIsNull(): void
    {
        self::assertValue(self::json('{"a": null, "b": 1}'), self::yaml("a:\nb: 1\n"));
    }

    // ---- flow collections -------------------------------------------------------------------

    public function testFlowCollectionsOverSeveralLinesWithATrailingComma(): void
    {
        self::assertValue(self::json('{"a": [1, 2, {"x": "y", "z": []}]}'), self::yaml("a: [1,\n  2, {x: y,\n  z: [],},\n  ]\n"));
    }

    public function testASinglePairInASequenceIsAMapOfOneEntry(): void
    {
        self::assertValue(self::json('[{"a": 1}, "b"]'), self::yaml('[a: 1, b]'));
    }

    public function testJsonIsYaml(): void
    {
        $text = '{"a":1,"b":[true,false,null,"x\u00e9\ud83d\ude00"],"c":{"d":-1.5e3}}';
        self::assertValue(self::json($text), self::yaml($text));
    }

    // ---- the core schema --------------------------------------------------------------------

    public function testNullBooleansIntegersAndFloatsAs12WritesThem(): void
    {
        $text = "- null\n- Null\n- ~\n-\n- true\n- FALSE\n- 12\n- -0\n- 0o17\n- 0xfF\n"
            . "- 123456789012345678901234567890\n- 1.5\n- .5\n- -1.\n- 1e3\n- +2.5E-2\n";
        self::assertValue(
            [null, null, null, null, true, false, 12, 0, 15, 255,
                new DXNInteger('123456789012345678901234567890'), 1.5, 0.5, -1.0, 1000.0, 0.025],
            self::yaml($text),
        );
    }

    public function testAnythingElseIsAStringUnlikeYaml11(): void
    {
        self::assertValue(
            ['yes', 'on', '2001-12-14', '0b11', '1_000', '12', 'true', 12],
            self::yaml("[yes, on, 2001-12-14, 0b11, 1_000, '12', \"true\", 012]"),
        );
    }

    public function testInfAndNanAreRefusedJsonHasNoSuchNumbers(): void
    {
        self::assertStringStartsWith('1:4: ', self::refused('a: .inf'));
        self::assertStringContainsString('no JSON value', self::refused('a: -.Inf'));
        self::assertStringStartsWith('1:2: ', self::refused('[.nan]'));
    }

    // ---- scalars ----------------------------------------------------------------------------

    public function testAPlainScalarOverSeveralLinesIsFolded(): void
    {
        self::assertValue(self::json('{"a": "one two\nthree", "b": "x"}'), self::yaml("a: one\n  two\n\n  three\nb: x\n"));
    }

    public function testDoubleQuotesTakeEveryEscapeSingleQuotesDoubleTheQuote(): void
    {
        $text = '["a\tb\x41\u00e9\U0001F600\/\N\_", \'it\'\'s\', "x\\' . "\n" . '        y", \'p' . "\n\n" . '        q\']';
        self::assertValue(["a\tbA\u{e9}\u{1F600}/\u{85}\u{a0}", "it's", 'xy', "p\nq"], self::yaml($text));
    }

    public function testALiteralBlockScalarKeepsItsLinesAFoldedOneFoldsThem(): void
    {
        $text = "lit: |\n  one\n    two\n  three\nfold: >\n  one\n  two\n\n  three\n";
        self::assertValue(self::json('{"lit": "one\n  two\nthree\n", "fold": "one two\nthree\n"}'), self::yaml($text));
    }

    public function testChompingAndAnIndentationIndicator(): void
    {
        $text = "a: |-\n  x\n\nb: >+\n  y\n\nc: |2\n    z\n";
        self::assertValue(self::json('{"a": "x", "b": "y\n\n", "c": "  z\n"}'), self::yaml($text));
    }

    public function testCommentsAreDroppedAHashInsideAScalarIsNotOne(): void
    {
        self::assertValue(self::json('{"a": "b#c"}'), self::yaml("# top\na: b#c # comment\n# end\n"));
    }

    // ---- keys -------------------------------------------------------------------------------

    public function testAPlainKeyThatIsNoStringIsTheStringAsWritten(): void
    {
        self::assertValue(self::json('{"200": "ok", "true": "t", "0x1": "h"}'), self::yaml("200: ok\ntrue: t\n0x1: h\n"));
    }

    public function testAKeyWrittenTwiceIsRefusedAtItsSecondPlace(): void
    {
        self::assertSame('3:1: a key is written once in a mapping: "a"', self::refused("a: 1\nb: 2\na: 3\n"));
        self::assertStringStartsWith('1:8: ', self::refused('{1: a, "1": b}'));
    }

    public function testAMappingOrSequenceAsAKeyAndExplicitKeysAreRefused(): void
    {
        self::assertStringContainsString('a JSON key is a string', self::refused('[a]: b'));
        self::assertStringStartsWith('1:1: ', self::refused("? a\n: b\n"));
        self::assertStringContainsString('a JSON key is a string', self::refused('{[a]: b}'));
    }

    public function testTheMergeKeyOfYaml11IsRefusedQuotedItIsTheString(): void
    {
        self::assertStringStartsWith('3:3: ', self::refused("a: &x {b: 1}\nc:\n  <<: *x\n"));
        self::assertValue(self::json('{"<<": 1}'), self::yaml('"<<": 1'));
    }

    // ---- anchors and aliases ----------------------------------------------------------------

    public function testAnAliasIsACopyOfItsNode(): void
    {
        $value = self::yaml("a: &s {type: string}\nb: *s\n");
        self::assertValue(self::json('{"a": {"type": "string"}, "b": {"type": "string"}}'), $value);
        // A copy: changing one leaves the other as it was.
        self::assertInstanceOf(JsonObject::class, $value);
        $b = $value->get('b');
        self::assertInstanceOf(JsonObject::class, $b);
        $b->set('type', 'integer');
        self::assertValue(self::json('{"type": "string"}'), $value->get('a'));
    }

    public function testAnAliasToAnAnchorNotDefinedOrNotYetCompleteIsRefused(): void
    {
        self::assertStringStartsWith('1:4: ', self::refused('a: *nope'));
        self::assertStringStartsWith('1:5: ', self::refused('&a [*a]'));
    }

    public function testAliasesCopyingMoreThanAMillionNodesAreRefused(): void
    {
        $laughs = implode("\n", array_map(
            static fn (int $i): string => "l{$i}: &l{$i} [" . implode(', ', array_fill(0, 10, '*l' . ($i - 1))) . ']',
            range(1, 7),
        ));
        self::assertStringContainsString('a million', self::refused("l0: &l0 [x, x, x, x, x, x, x, x, x, x]\n" . $laughs));
    }

    // ---- tags -------------------------------------------------------------------------------

    public function testTheCoreSchemasTagsAndTheNonSpecificOne(): void
    {
        self::assertValue(
            ['12', 7, 1.0, true, null, '12', self::json('{}'), []],
            self::yaml("[!!str 12, !!int '7', !!float 1, !!bool true, !!null '', ! 12, !!map {}, !!seq []]"),
        );
    }

    public function testTagDirectivesAndVerbatimTagsResolveToThem(): void
    {
        self::assertValue(['1', 2], self::yaml("%TAG !y! tag:yaml.org,2002:\n---\n[!y!str 1, !<tag:yaml.org,2002:int> 2]"));
    }

    public function testAnyOtherTagOrAValueItsTagDoesNotTakeIsRefused(): void
    {
        self::assertStringStartsWith('1:4: ', self::refused('a: !!binary aGVsbG8='));
        self::assertStringContainsString('no JSON value', self::refused('a: !local x'));
        self::assertStringStartsWith('1:4: ', self::refused('a: !!int abc'));
    }

    public function testAScalarWithALineBreakAtItsEndIsNoNumber(): void
    {
        self::assertSame('1:4: the tag !!int does not take "12\n"', self::refused("a: !!int |\n  12\n"));
        self::assertSame('1:4: the tag !!int does not take "12\n"', self::refused('a: !!int "12\n"'));
        self::assertStringStartsWith('1:4: the tag !!int does not take', self::refused('a: !!int "0x1F\n"'));
        self::assertStringStartsWith('1:4: the tag !!float does not take', self::refused('a: !!float "1.5\n"'));
        self::assertStringStartsWith('1:4: the tag !!float does not take', self::refused('a: !!float ".inf\n"'));
    }

    public function testFloatRefusesAnIntegerTooLargeForAFloat(): void
    {
        $big = '1' . str_repeat('0', 400);
        self::assertSame("1:4: {$big} is too large for a float", self::refused("a: !!float {$big}"));
        self::assertValue(self::json("{\"a\": {$big}}"), self::yaml("a: {$big}"));
    }

    // ---- documents --------------------------------------------------------------------------

    public function testOneDocumentWithItsMarkersAndAYaml12Directive(): void
    {
        self::assertValue(self::json('{"a": 1}'), self::yaml("%YAML 1.2\n---\na: 1\n...\n"));
    }

    public function testDecodeRefusesASecondDocumentDecodeAllReadsThemAll(): void
    {
        self::assertStringStartsWith('2:1: ', self::refused("a: 1\n---\nb: 2\n"));
        self::assertValue([self::json('{"a": 1}'), self::json('{"b": 2}')], Yaml::decodeAll("a: 1\n---\nb: 2\n"));
    }

    public function testNothingAtAllIsNoDocument(): void
    {
        self::assertStringContainsString('no document', self::refused("# only a comment\n"));
    }

    public function testYaml11IsRefusedItResolvesDifferently(): void
    {
        self::assertStringStartsWith('1:1: ', self::refused("%YAML 1.1\n---\na: yes\n"));
    }

    public function testATabInIndentationIsRefused(): void
    {
        self::assertStringStartsWith('2:1: ', self::refused("a:\n\tb: 1\n"));
    }

    public function testTextThatIsNotUtf8IsRefused(): void
    {
        self::assertSame('1:1: not UTF-8 text', self::refused("a: \xff"));
    }

    public function testAnErrorSaysItsLineAndColumnInCharacters(): void
    {
        try {
            Yaml::decode("\u{e9}\u{e9}: 1\n\u{e9}\u{e9}: 2\n");
            self::fail('expected a refusal');
        } catch (YamlError $err) {
            self::assertSame("2:1: a key is written once in a mapping: \"\u{e9}\u{e9}\"", $err->getMessage());
            self::assertSame([2, 1], [$err->textLine, $err->textColumn]);
        }
        self::assertStringStartsWith('1:6: ', self::refused("\u{e9}\u{e9}: [*q]"));
    }

    // ---- the JSON-Schema-Test-Suite ---------------------------------------------------------

    public function testEveryFileOfTheJsonSchemaTestSuiteReadsAsYamlToWhatItReadsAsJson(): void
    {
        $reference = JsonSchemaSuite::reference();
        if ($reference === null) {
            self::markTestSkipped(
                'the JSON-Schema-Test-Suite is read from the reference implementation, dextrin, '
                . 'checked out beside this repository (../dextrin); it is not there',
            );
        }
        $files = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            "{$reference}/test/fixtures/json-schema-test-suite",
            \FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($walk as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.json')) {
                $files[] = $file->getPathname();
            }
        }
        $different = [];
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            if (YamlValues::canon(Yaml::decode($text)) !== YamlValues::canon(Json::decode($text))) {
                $different[] = $file;
            }
        }
        self::assertGreaterThan(100, count($files));
        self::assertSame([], $different);
    }

    // ---- generated values -------------------------------------------------------------------

    public function testGeneratedValuesWrittenAsBlockYamlReadBackTheSame(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(20261126));
        for ($i = 0; $i < 300; $i++) {
            $value = self::jsonValue($rng, 3);
            $text = self::block($value, 0);
            self::assertSame(YamlValues::canon(self::ordered($value)), YamlValues::canon(Yaml::decode($text)), $text);
        }
    }

    public function testAnyTextIsReadOrRefusedNeverThrownOnOtherwise(): void
    {
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937(20261127));
        for ($i = 0; $i < 1000; $i++) {
            $text = self::yamlIsh($rng);
            try {
                Yaml::decodeAll($text);
            } catch (YamlError) {
                // A refusal, with its position: what the reader may do.
            } catch (\Throwable $err) {
                self::fail("iteration {$i} threw " . $err::class . ': ' . $err->getMessage() . ' on ' . json_encode($text));
            }
        }
        $this->addToAssertionCount(1);
    }

    // ---- JSON Schema in YAML ----------------------------------------------------------------

    private const SCHEMA_YAML = <<<'YAML'
        title: Order
        type: object
        required: [id]
        properties:
          id: {type: integer, minimum: 1}
          note:
            type: string
            description: >
              Whatever the buyer
              wrote.

        YAML;

    private const SCHEMA_JSON = '{"title": "Order", "type": "object", "required": ["id"], "properties": {"id": {"type": "integer", "minimum": 1}, "note": {"type": "string", "description": "Whatever the buyer wrote.\n"}}}';

    public function testASchemaInYamlConvertsAsTheSameSchemaInJson(): void
    {
        self::assertEquals(
            JsonSchema::toDxns(['order.json', self::SCHEMA_JSON]),
            JsonSchema::toDxns(['order.yaml', self::SCHEMA_YAML]),
        );
    }

    public function testAYamlErrorNamesTheFileTheLineAndTheColumn(): void
    {
        try {
            JsonSchema::toDxns(['bad.yml', "a: 1\na: 2\n"]);
            self::fail('expected a refusal');
        } catch (JsonSchemaError $err) {
            self::assertSame('bad.yml:2:1: a key is written once in a mapping: "a"', $err->getMessage());
        }
    }

    public function testARefMayPointFromYamlToJson(): void
    {
        ['document' => $doc] = JsonSchema::toDxns([
            ['root.yaml', "properties:\n  m: {\$ref: money.json}\n"],
            ['money.json', '{"type": "number"}'],
        ]);
        self::assertStringContainsString('m?: money', Dextrin::encode($doc, pretty: true));
    }

    public function testARefMayPointFromJsonToYaml(): void
    {
        ['document' => $doc] = JsonSchema::toDxns([
            ['root.json', '{"properties": {"m": {"$ref": "money.yml"}}}'],
            ['money.yml', "type: number\n"],
        ]);
        self::assertStringContainsString('m?: money', Dextrin::encode($doc, pretty: true));
    }

    public function testTheCommandReadsYamlAndFindsItUnderSchemas(): void
    {
        $dir = sys_get_temp_dir() . '/dextrin-yaml-' . bin2hex(random_bytes(6));
        mkdir("{$dir}/defs", 0777, true);
        file_put_contents("{$dir}/root.yaml", "properties:\n  m: {\$ref: defs/money.yml}\n");
        file_put_contents("{$dir}/defs/money.yml", "type: number\n");
        $process = proc_open(
            [PHP_BINARY, 'bin/dextrin', 'from-json-schema', "{$dir}/root.yaml", '--schemas', "{$dir}/defs", '--out', "{$dir}/out.dxns"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $err);
        self::assertStringContainsString('m?: money', (string) file_get_contents("{$dir}/out.dxns"));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    // ---- generated values: the generators ---------------------------------------------------

    /**
     * A JSON-like value: a scalar, a list, or `['pairs', [[key, value], ...]]`
     * for a mapping (its keys distinct), `$depth` levels deep at most.
     */
    private static function jsonValue(\Random\Randomizer $rng, int $depth): mixed
    {
        if ($depth === 0 || $rng->getInt(0, 2) === 0) {
            return self::scalarValue($rng);
        }
        $count = $rng->getInt(0, 4);
        if ($rng->getInt(0, 1) === 0) {
            $items = [];
            for ($i = 0; $i < $count; $i++) {
                $items[] = self::jsonValue($rng, $depth - 1);
            }
            return $items;
        }
        $pairs = [];
        $seen = [];
        for ($i = 0; $i < $count; $i++) {
            $key = self::alphanumeric($rng, $rng->getInt(1, 6));
            if (!isset($seen["k{$key}"])) {
                $seen["k{$key}"] = true;
                $pairs[] = [$key, self::jsonValue($rng, $depth - 1)];
            }
        }
        return ['pairs', $pairs];
    }

    private static function scalarValue(\Random\Randomizer $rng): mixed
    {
        return match ($rng->getInt(0, 5)) {
            0 => null,
            1 => $rng->getInt(0, 1) === 1,
            2 => $rng->getInt(0, 3) === 0 ? $rng->getInt(PHP_INT_MIN, PHP_INT_MAX) : $rng->getInt(-1000, 1000),
            3 => self::floatValue($rng),
            4 => self::printable($rng, $rng->getInt(0, 12)),
            default => ['true', 'null', '12', '1.5', 'a: b', '- x', '#c', ' pad ', "a\nb\n", "x\n\n"][$rng->getInt(0, 9)],
        };
    }

    private static function floatValue(\Random\Randomizer $rng): float
    {
        do {
            $f = unpack('E', $rng->getBytes(8))[1];
        } while (!is_float($f) || !is_finite($f));
        return $rng->getInt(0, 1) === 0 ? $f : round($rng->getInt(-1000000, 1000000) / 1000, $rng->getInt(0, 4));
    }

    private static function alphanumeric(\Random\Randomizer $rng, int $length): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $text = '';
        for ($i = 0; $i < $length; $i++) {
            $text .= $alphabet[$rng->getInt(0, strlen($alphabet) - 1)];
        }
        return $text;
    }

    /** Printable text: ASCII, Latin-1, and some characters past the BMP. */
    private static function printable(\Random\Randomizer $rng, int $length): string
    {
        $text = '';
        for ($i = 0; $i < $length; $i++) {
            $text .= match ($rng->getInt(0, 3)) {
                0, 1 => chr($rng->getInt(0x20, 0x7E)),
                2 => mb_chr($rng->getInt(0xA1, 0x17F), 'UTF-8'),
                default => mb_chr($rng->getInt(0x1F600, 0x1F64F), 'UTF-8'),
            };
        }
        return $text;
    }

    /** The value the reader answers: a mapping a {@see JsonObject}, its keys in order. */
    private static function ordered(mixed $value): mixed
    {
        if (is_array($value) && ($value[0] ?? null) === 'pairs' && count($value) === 2 && is_array($value[1])) {
            return JsonObject::of(array_map(static fn (array $pair): array => [$pair[0], self::ordered($pair[1])], $value[1]));
        }
        if (is_array($value)) {
            return array_map(self::ordered(...), $value);
        }
        if (is_int($value)) {
            return DXNInteger::represent((string) $value);
        }
        return $value;
    }

    private static function isPairs(mixed $value): bool
    {
        return is_array($value) && ($value[0] ?? null) === 'pairs' && count($value) === 2 && is_array($value[1]);
    }

    /** Block YAML, as a person writes it: plain where it can be, quoted where it must, a literal block for text with line breaks. */
    private static function block(mixed $value, int $indent): string
    {
        if (self::isPairs($value)) {
            /** @var array{0: string, 1: list<array{0: string, 1: mixed}>} $value */
            if ($value[1] === []) {
                return "{}\n";
            }
            return implode('', array_map(
                static fn (array $pair): string => str_repeat(' ', $indent) . self::scalar($pair[0]) . ':' . self::nested($pair[1], $indent),
                $value[1],
            ));
        }
        if (is_array($value)) {
            if ($value === []) {
                return "[]\n";
            }
            return implode('', array_map(static fn (mixed $v): string => str_repeat(' ', $indent) . '-' . self::nested($v, $indent), $value));
        }
        return self::scalarBlock($value, $indent) ?? self::scalar($value) . "\n";
    }

    private static function nested(mixed $value, int $indent): string
    {
        $collection = self::isPairs($value) ? $value[1] !== [] : is_array($value) && $value !== [];
        return $collection ? "\n" . self::block($value, $indent + 2) : ' ' . self::block($value, $indent + 2);
    }

    private static function scalarBlock(mixed $value, int $indent): ?string
    {
        if (!is_string($value) || !str_contains($value, "\n") || preg_match('/^[a-z]/', $value) !== 1
            || preg_match('/[ \t]\n|[ \t]$|[\r\x00-\x08]/', $value) === 1) {
            return null;
        }
        $lines = explode("\n", $value);
        $chomp = match (true) {
            !str_ends_with($value, "\n") => '-',
            str_ends_with($value, "\n\n") => '+',
            default => '',
        };
        $body = $chomp === '-' ? $lines : array_slice($lines, 0, -1);
        return '|' . $chomp . "\n" . implode('', array_map(
            static fn (string $line): string => $line === '' ? "\n" : str_repeat(' ', $indent) . $line . "\n",
            $body,
        ));
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            is_string($value) => preg_match('/^[A-Za-z_][A-Za-z0-9_ ]*[A-Za-z0-9_]$/', $value) === 1
                && preg_match('/^(null|Null|NULL|true|True|TRUE|false|False|FALSE)$/', $value) !== 1
                    ? $value
                    : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => throw new \LogicException('no scalar'),
        };
    }

    // Text made of YAML's own pieces, so that most of it gets past the
    // first character: tags, block and flow indicators, numbers at their
    // limits, escapes, directives, and line breaks where they hurt.
    private static function yamlIsh(\Random\Randomizer $rng): string
    {
        $pieces = [
            '!!int', '!!float', '!!bool', '!!null', '!!str', '!!map', '!!seq', '!', '!<tag:yaml.org,2002:int>', '&a', '*a',
            '- ', ': ', '? ', ' ', '  ', "\n", "\t", "\r\n", '|', '|-', '|+', '>', '>2', '"', "'", '[', ']', '{', '}', ',', '#',
            "%YAML 1.2\n", "%TAG !y! tag:yaml.org,2002:\n", "---\n", "...\n", '\\u', '\\x', '\\U', '\\uD800', '\\',
            '12', '-0', '0o17', '0x', '0xfF', '1.', '.5', '1e400', '-1e-400', '.inf', '.nan', 'null', 'true', '~',
            '1' . str_repeat('0', 400), "\u{e9}", "\u{FEFF}",
        ];
        $text = '';
        $count = $rng->getInt(0, 24);
        for ($i = 0; $i < $count; $i++) {
            $text .= match ($rng->getInt(0, 2)) {
                0 => self::printable($rng, $rng->getInt(0, 4)),
                1 => $pieces[$rng->getInt(0, count($pieces) - 1)],
                default => self::taggedScalar($rng),
            };
        }
        return $text;
    }

    // A tag on a number-like scalar in each style, its text ending where a
    // conversion is likeliest to choke: a line break, an escape, a limit.
    private static function taggedScalar(\Random\Randomizer $rng): string
    {
        $tag = ['!!int', '!!float', '!!bool', '!!null', '!!str'][$rng->getInt(0, 4)];
        $numbers = ['12', '-0', '0o17', '0x1F', '1.5', '1e3', '1e400', '.inf', '.nan', 'true', 'null', '1' . str_repeat('0', 400), '0x' . str_repeat('f', 300)];
        $number = $numbers[$rng->getInt(0, count($numbers) - 1)];
        $ending = ['', ' ', "\n", "\n\n"][$rng->getInt(0, 3)];
        return match ($rng->getInt(0, 4)) {
            0 => "{$tag} {$number}{$ending}",
            1 => "{$tag} '{$number}{$ending}'",
            2 => "{$tag} \"{$number}" . str_replace("\n", '\\n', $ending) . '"',
            3 => "{$tag} |+\n  {$number}{$ending}",
            default => "{$tag} >\n  {$number}{$ending}",
        };
    }
}
