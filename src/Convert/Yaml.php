<?php

declare(strict_types=1);

namespace JOetjen\Dextrin\Convert;

use JOetjen\Dextrin\Value\DXNInteger;

/**
 * A YAML 1.2 reader with the core schema (T675, dextrin's design/yaml.md),
 * for JSON Schema written in YAML. A port of `Dextrin.Convert.Yaml`.
 *
 * It answers the value the same document would have as JSON, in the shape
 * {@see Json::decode()} answers: a mapping is a {@see JsonObject} with its
 * keys in the order written, a sequence a PHP list, an integer an `int`
 * (a {@see DXNInteger} past 64 bits), a float a `float`, and strings,
 * booleans and `null`.
 *
 * It reads block and flow collections, every scalar style, comments,
 * `---`/`...`, the `%YAML 1.2` and `%TAG` directives, anchors and aliases
 * (an alias is a copy of its node), and the core schema's tags. It refuses
 * what JSON cannot say: a collection or alias as a key, any other tag,
 * `.inf` and `.nan`, YAML 1.1's `<<` merge key; and every error YAML
 * defines. A refusal is a {@see YamlError}, `"LINE:COLUMN: message"`, both
 * counted from 1, the column in characters; nothing else is thrown.
 *
 * It is hand-written, as Dextrin's other readers are, and depends on
 * nothing (dextrin's design/yaml.md, "Decisions").
 *
 * **How it is written.** It follows the reference function for function: a
 * reading position ({@see YamlState}) is a value, never changed in place,
 * so a look ahead is a position thrown away, as the reference's is.
 * Positions count bytes, as the reference's do. The reference's loops are
 * recursion; here, where one runs once per character, line or entry, it
 * is a loop.
 *
 * @phpstan-type Tag array{0: string, 1: YamlState}
 * @phpstan-type Props array{anchor?: string, tag?: ?Tag}
 * @phpstan-type Raw array{0: 's', 1: string, 2: string, 3: YamlState}|array{0: 'v', 1: mixed}|array{0: 'e'}
 */
final class Yaml
{
    /** What {@see self::peek()} answers at the end of a line: no line holds a line break. */
    private const EOL = "\n";

    /** What {@see self::peek()} answers past the last line. */
    private const EOF = '';

    // Aliases may copy this many nodes in all, so a few lines cannot stand
    // for more nodes than memory holds ("billion laughs").
    private const MAX_ALIAS_NODES = 1_000_000;

    private const CORE = 'tag:yaml.org,2002:';
    private const HANDLES = ['!' => '!', '!!' => self::CORE];
    private const CORE_KINDS = ['str', 'int', 'float', 'bool', 'null', 'map', 'seq'];

    /** The tag `!`. */
    private const NONSPECIFIC = '!';

    private const FLOW_INDICATORS = ',[]{}';
    private const NOT_PLAIN_START = "-?:,[]{}#&*!|>'\"%@`";

    private const COMPLEX_KEY = 'a mapping or a sequence as a key: a JSON key is a string';
    private const EXPLICIT_KEY = 'an explicit key (? key): write the key before its :, on one line';

    private const ESCAPES = [
        '0' => "\x00", 'a' => "\x07", 'b' => "\x08", 't' => "\t", "\t" => "\t", 'n' => "\n", 'v' => "\x0B",
        'f' => "\x0C", 'r' => "\r", 'e' => "\x1B", ' ' => ' ', '"' => '"', '/' => '/', '\\' => '\\',
        'N' => "\u{85}", '_' => "\u{A0}", 'L' => "\u{2028}", 'P' => "\u{2029}",
    ];

    private function __construct()
    {
    }

    /**
     * `$text` read as one YAML document.
     *
     * @param string $text the YAML text, UTF-8
     * @return mixed the document's value
     * @throws YamlError `"LINE:COLUMN: message"`, for text that is not YAML, that holds no
     *         document or more than one, or that says something JSON cannot
     */
    public static function decode(string $text): mixed
    {
        $docs = self::read($text, 1);
        if ($docs === []) {
            throw new YamlError('1:1: no document: the text holds only comments and blank lines', 1, 1);
        }
        return $docs[0];
    }

    /**
     * Every document in `$text`, in order.
     *
     * @param string $text the YAML text, UTF-8
     * @return list<mixed> each document's value
     * @throws YamlError `"LINE:COLUMN: message"`, as {@see self::decode()}
     */
    public static function decodeAll(string $text): array
    {
        return self::read($text, PHP_INT_MAX);
    }

    // ---- the stream ------------------------------------------------------------

    /** @return list<mixed> */
    private static function read(string $text, int $max): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new YamlError('1:1: not UTF-8 text', 1, 1);
        }
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }
        $lines = array_map(static fn (string $l): string => rtrim($l, "\r"), explode("\n", $text));
        // The text after the last line break is no line when it is empty: a
        // block scalar kept with + would count it.
        if ($lines[count($lines) - 1] === '') {
            array_pop($lines);
        }
        $st = new YamlState($lines, count($lines), 0, 0, [], self::HANDLES, null, self::MAX_ALIAS_NODES);
        return self::stream($st, $max);
    }

    /**
     * A refusal at `$st`.
     *
     * @throws YamlError
     */
    private static function fail(YamlState $st, string $why): never
    {
        $column = self::column($st->lines, $st->li, $st->col);
        throw new YamlError(($st->li + 1) . ":{$column}: {$why}", $st->li + 1, $column);
    }

    /**
     * The column a person counts: characters (grapheme clusters, as the
     * reference's `String.length/1`), not bytes, from 1.
     *
     * @param list<string> $lines
     */
    private static function column(array $lines, int $li, int $col): int
    {
        if ($lines === []) {
            return 1;
        }
        $line = $lines[min($li, count($lines) - 1)];
        $before = substr($line, 0, min($col, strlen($line)));
        $n = preg_match_all('/\X/u', $before);
        return ($n === false ? mb_strlen($before, 'UTF-8') : $n) + 1;
    }

    /**
     * Documents, one after the other. Directives come before a `---`; a
     * document ends at `...`, at the next `---`, or at the end.
     *
     * @return list<mixed>
     */
    private static function stream(YamlState $st, int $max): array
    {
        $docs = [];
        while (true) {
            $st = self::skipSpace($st);
            if (self::eof($st)) {
                return $docs;
            }
            if (self::marker($st, '...')) {
                $st = self::afterEndMarker($st);
                continue;
            }
            $start = $st;
            [$st, $seen] = self::directives($st->withDirectives(self::HANDLES, null));
            $explicit = false;
            if (self::marker($st, '---')) {
                $st = $st->at(3);
                $explicit = true;
            } elseif ($seen) {
                self::fail($st, 'a directive needs a --- line after it');
            }
            if (count($docs) === $max) {
                self::fail($start, 'a second document: one file is one schema (decodeAll() reads several)');
            }
            [$value, $st] = self::node($st, -1, $explicit ? 'doc' : 'none');
            $st = self::skipSpace($st);
            $docs[] = $value;
            if (self::eof($st)) {
                return $docs;
            }
            if (self::marker($st, '...')) {
                $st = self::afterEndMarker($st);
                continue;
            }
            if (self::marker($st, '---')) {
                continue;
            }
            self::fail($st, "more content after the document's value");
        }
    }

    private static function afterEndMarker(YamlState $st): YamlState
    {
        $st = self::skipInline($st->at(3));
        $c = self::peek($st);
        if ($c === self::EOL || $c === '#') {
            return $st->nextLine();
        }
        if ($c === self::EOF) {
            return $st;
        }
        self::fail($st, 'only a comment may follow ... on its line');
    }

    /** @return array{0: YamlState, 1: bool} */
    private static function directives(YamlState $st): array
    {
        $seen = false;
        while (!self::eof($st) && $st->col === 0 && self::peek($st) === '%') {
            $words = preg_split('/[ \t]/', (string) preg_replace('/[ \t]+#.*\z/', '', self::line($st)));
            $words = array_values(array_filter($words === false ? [] : $words, static fn (string $w): bool => $w !== ''));
            $st = self::directive($st, $words);
            $st = self::skipSpace($st->nextLine());
            $seen = true;
        }
        return [$st, $seen];
    }

    /** @param list<string> $words */
    private static function directive(YamlState $st, array $words): YamlState
    {
        $word = $words[0] ?? '';
        $args = array_slice($words, 1);
        if ($word === '%YAML') {
            if ($st->version !== null) {
                self::fail($st, 'a second %YAML directive');
            }
            if (count($args) !== 1) {
                self::fail($st, '%YAML takes one version, as in %YAML 1.2');
            }
            $version = $args[0];
            if (preg_match('/^1\.([0-9]+)\z/', $version, $m) !== 1) {
                self::fail($st, "%YAML {$version}: this reader reads YAML 1.2");
            }
            if (strlen($m[1]) > 1 || strcmp($m[1], '2') >= 0) {
                return $st->withDirectives($st->handles, $version);
            }
            self::fail($st, "YAML {$version} resolves yes, on and octals differently: this reader reads YAML 1.2");
        }
        if ($word === '%TAG') {
            if (count($args) !== 2) {
                self::fail($st, '%TAG takes a handle and a prefix, as in %TAG !e! tag:example.com,2000:');
            }
            [$handle, $prefix] = $args;
            if (preg_match('/^!([0-9A-Za-z-]*!)?\z/', $handle) !== 1) {
                self::fail($st, "{$handle} is no tag handle: !, !! or !name!");
            }
            if (($st->handles[$handle] ?? null) !== (self::HANDLES[$handle] ?? null)) {
                self::fail($st, "a second %TAG directive for {$handle}");
            }
            return $st->withDirectives([...$st->handles, $handle => $prefix], $st->version);
        }
        // Reserved directives are ignored, as YAML says.
        return $st;
    }

    // ---- block nodes -----------------------------------------------------------

    /**
     * A node whose parent is indented `$n`, after `$ctx`: `none` (it starts
     * a line), `doc` (after `---`), `key` (after `key:`) or `seq` (after
     * `- `). A node on a later line must be indented more than its parent,
     * but a mapping's value may be a sequence at the key's column.
     *
     * @return array{0: mixed, 1: YamlState}
     */
    private static function node(YamlState $st, int $n, string $ctx): array
    {
        $st = self::skipSpace($st);
        if (self::ended($st)) {
            return [null, $st];
        }
        if (self::fresh($st)) {
            if ($st->col > $n) {
                return self::content($st, $n, $ctx, 'fresh');
            }
            if ($st->col === $n && $ctx === 'key' && self::dash($st)) {
                self::noTab($st);
                return self::blockSeq($st, $n);
            }
            return [null, $st];
        }
        return self::content($st, $n, $ctx, 'inline');
    }

    /**
     * What a block mapping or sequence may start: everything at the start
     * of a line and after `- `; only a scalar or a flow collection after
     * `key:`, `---`, or properties on the same line.
     *
     * @return array{0: mixed, 1: YamlState}
     */
    private static function content(YamlState $st, int $n, string $ctx, string $where): array
    {
        $start = $st;
        [$p, $st] = self::props($st, false);
        $open = $where === 'fresh' || $ctx === 'seq';
        if ($p === []) {
            return self::withProps($st, ['tag' => null], static fn (YamlState $s): array => self::raw($s, $n, $open ? 'all' : 'scalar'));
        }
        [$p, $st] = self::moreProps($p, self::skipSpace($st), $n);
        if (self::ended($st)) {
            return self::withProps($st, $p, static fn (YamlState $s): array => [['e'], $s]);
        }
        if (self::fresh($st) && ($st->col > $n || ($st->col === $n && $ctx === 'key' && self::dash($st)))) {
            self::noAlias($st);
            return self::withProps($st, $p, static fn (YamlState $s): array => self::raw($s, $n, 'all'));
        }
        if (self::fresh($st)) {
            return self::withProps($st, $p, static fn (YamlState $s): array => [['e'], $s]);
        }
        if ($open && self::implicitKey($st, $n)) {
            // The properties are the first key's: `&a key: value`.
            return self::blockMapping($start, $start->col);
        }
        self::noAlias($st);
        return self::withProps($st, $p, static fn (YamlState $s): array => self::raw($s, $n, 'scalar'));
    }

    /**
     * Properties may take several lines before their node: `&anchor` on
     * one, `!!str` on the next. Those that start a line with a key after
     * them are the key's.
     *
     * @param Props $p
     * @return array{0: Props, 1: YamlState}
     */
    private static function moreProps(array $p, YamlState $st, int $n): array
    {
        while (!self::ended($st) && self::fresh($st) && $st->col > $n
            && (self::peek($st) === '&' || self::peek($st) === '!') && !self::keyWithProps($st, $n)) {
            [$more, $afterProps] = self::props($st, false);
            if (isset($more['anchor']) && isset($p['anchor'])) {
                self::fail($st, 'a node has one anchor');
            }
            if (array_key_exists('tag', $more) && array_key_exists('tag', $p)) {
                self::fail($st, 'a node has one tag');
            }
            $p = [...$p, ...$more];
            $st = self::skipSpace($afterProps);
        }
        return [$p, $st];
    }

    private static function keyWithProps(YamlState $st, int $n): bool
    {
        [, $afterProps] = self::props($st, false);
        $ahead = self::skipInline($afterProps);
        $c = self::peek($ahead);
        return $c !== self::EOL && $c !== self::EOF && self::implicitKey($ahead, $n);
    }

    private static function noAlias(YamlState $st): void
    {
        if (self::peek($st) === '*') {
            [, $afterName] = self::name($st->advance(1), true);
            if (self::keyFollows($afterName)) {
                self::fail($st, 'an alias as a key: a JSON key is a string');
            }
            self::fail($st, 'an alias has no anchor or tag of its own');
        }
    }

    /**
     * The node at `$st`, before its tag is applied: a scalar's text, its
     * style and where it was; a collection's or an alias's value; or
     * nothing.
     *
     * @return array{0: Raw, 1: YamlState}
     */
    private static function raw(YamlState $st, int $n, string $allow): array
    {
        $c = self::peek($st);
        switch ($c) {
            case '&':
            case '!':
                // Only a key's properties are left here (moreProps).
                if ($allow === 'all' && self::keyWithProps($st, $n)) {
                    return self::mappingHere($st, $allow);
                }
                self::fail($st, 'a block mapping cannot start on this line: put it on the next one');
            case '-':
                return self::dash($st) ? self::seqHere($st, $allow) : self::plainNode($st, $n, $allow);
            case '|':
            case '>':
                return self::blockScalar($st, $n);
            case '[':
            case '{':
                [$v, $afterFlow] = self::flow($st, $n);
                if (self::keyFollows($afterFlow)) {
                    self::fail($st, self::COMPLEX_KEY);
                }
                return [['v', $v], $afterFlow];
            case '*':
                [$v, $afterAlias] = self::readAlias($st);
                if (self::keyFollows($afterAlias)) {
                    self::fail($st, 'an alias as a key: a JSON key is a string');
                }
                return [['v', $v], $afterAlias];
            case '?':
                if (self::indicator($st)) {
                    self::fail($st, self::EXPLICIT_KEY);
                }
                return self::plainNode($st, $n, $allow);
            case '"':
            case "'":
                [$text, $afterQuote] = self::quoted($st, $n);
                if (self::keyFollows($afterQuote)) {
                    return self::mappingHere($st, $allow);
                }
                return [['s', $text, 'quoted', $st], $afterQuote];
            default:
                return self::plainNode($st, $n, $allow);
        }
    }

    /** @return array{0: Raw, 1: YamlState} */
    private static function seqHere(YamlState $st, string $allow): array
    {
        if ($allow !== 'all') {
            self::fail($st, 'a block sequence cannot start on this line: put it on the next one');
        }
        if (self::fresh($st)) {
            self::noTab($st);
        } else {
            self::noTabBefore($st);
        }
        [$v, $after] = self::blockSeq($st, $st->col);
        return [['v', $v], $after];
    }

    /** @return array{0: Raw, 1: YamlState} */
    private static function mappingHere(YamlState $st, string $allow): array
    {
        if ($allow !== 'all') {
            self::fail($st, 'a block mapping cannot start on this line: put it on the next one');
        }
        if (self::fresh($st)) {
            self::noTab($st);
        } else {
            self::noTabBefore($st);
        }
        [$v, $after] = self::blockMapping($st, $st->col);
        return [['v', $v], $after];
    }

    /** @return array{0: Raw, 1: YamlState} */
    private static function plainNode(YamlState $st, int $n, string $allow): array
    {
        self::plainStart($st, false);
        if (self::scan(self::line($st), $st->col, false)[1] === 'colon') {
            return self::mappingHere($st, $allow);
        }
        [$text, $afterPlain] = self::plain($st, $n, false);
        return [['s', $text, 'plain', $st], $afterPlain];
    }

    /** Whether a key starts at `$st` on this line: a scalar and `:`. */
    private static function implicitKey(YamlState $st, int $n): bool
    {
        $c = self::peek($st);
        if ($c === '"' || $c === "'") {
            return self::keyFollows(self::quoted($st, $n)[1]);
        }
        if (in_array($c, ['[', '{', '*', '|', '>', '&', '!', self::EOL, self::EOF], true)) {
            return false;
        }
        return self::scan(self::line($st), $st->col, false)[1] === 'colon';
    }

    /** @return array{0: JsonObject, 1: YamlState} */
    private static function blockMapping(YamlState $st, int $m): array
    {
        $map = new JsonObject();
        while (true) {
            [$key, $at, $afterKey] = self::blockKey($st, $m);
            if ($map->has($key)) {
                self::fail($at, 'a key is written once in a mapping: ' . self::inspect($key));
            }
            [$value, $st] = self::node($afterKey, $m, 'key');
            $map->set($key, $value);
            $st = self::skipSpace($st);
            if (self::ended($st)) {
                return [$map, $st];
            }
            if (!self::fresh($st)) {
                self::fail($st, 'more on this line after the value');
            }
            if ($st->col === $m) {
                self::noTab($st);
                continue;
            }
            if ($st->col < $m) {
                return [$map, $st];
            }
            self::fail($st, 'this line is indented more than the keys of its mapping');
        }
    }

    /**
     * A block mapping's key: properties, then a scalar on one line, then
     * `:`. Answers the key, where it was, and the position after `:`.
     *
     * @return array{0: string, 1: YamlState, 2: YamlState}
     */
    private static function blockKey(YamlState $st, int $m): array
    {
        [$p, $st] = self::props($st, false);
        $st = self::skipInline($st);
        $at = $st;
        $c = self::peek($st);
        if ($c === '"' || $c === "'") {
            [$text, $afterQuote] = self::quoted($st, $m);
            if ($afterQuote->li !== $st->li) {
                self::fail($st, 'a key fits on one line');
            }
            $read = ['s', $text, 'quoted', $st];
            $st = $afterQuote;
        } elseif ($c === '[' || $c === '{') {
            self::fail($st, self::COMPLEX_KEY);
        } elseif ($c === '*') {
            self::fail($st, 'an alias as a key: a JSON key is a string');
        } elseif ($c === self::EOL || $c === self::EOF) {
            self::fail($st, 'a key fits on one line with its properties');
        } else {
            if ($c === '?' && self::indicator($st)) {
                self::fail($st, self::EXPLICIT_KEY);
            }
            self::plainStart($st, false);
            [$e, $why] = self::scan(self::line($st), $st->col, false);
            if ($why !== 'colon') {
                self::fail($st, 'a key needs a : after it');
            }
            $read = ['s', self::slice($st, $e), 'plain', $st];
            $st = $st->at($e);
        }
        $key = self::keyOf($read, $at);
        [, $st] = self::withProps($st, $p, static fn (YamlState $s): array => [$read, $s]);
        $st = self::skipInline($st);
        if (self::peek($st) === ':' && self::indicator($st)) {
            return [$key, $at, $st->advance(1)];
        }
        self::fail($st, 'a key needs a : after it, and a space after the :');
    }

    /** @param Raw $raw */
    private static function keyOf(array $raw, YamlState $at): string
    {
        if ($raw[0] === 's') {
            if ($raw[1] === '<<' && $raw[2] === 'plain') {
                self::fail($at, "<< is YAML 1.1's merge key, which YAML 1.2 does not have: quote it to mean the string \"<<\"");
            }
            return $raw[1];
        }
        return '';
    }

    /** @return array{0: list<mixed>, 1: YamlState} */
    private static function blockSeq(YamlState $st, int $m): array
    {
        $items = [];
        while (true) {
            [$value, $st] = self::node($st->advance(1), $m, 'seq');
            $items[] = $value;
            $st = self::skipSpace($st);
            if (self::ended($st)) {
                return [$items, $st];
            }
            if (!self::fresh($st)) {
                self::fail($st, 'more on this line after the entry');
            }
            if ($st->col === $m && self::dash($st)) {
                self::noTab($st);
                continue;
            }
            if ($st->col <= $m) {
                return [$items, $st];
            }
            self::fail($st, 'this line is indented more than the entries of its sequence');
        }
    }

    // ---- properties, anchors and aliases ---------------------------------------

    /**
     * An anchor and a tag, in either order, each at most once.
     *
     * @param Props $acc
     * @return array{0: Props, 1: YamlState}
     */
    private static function props(YamlState $st, bool $flow, array $acc = []): array
    {
        $c = self::peek($st);
        if ($c === '&') {
            if (isset($acc['anchor'])) {
                self::fail($st, 'a node has one anchor');
            }
            [$anchor, $afterName] = self::name($st->advance(1), $flow);
            if ($anchor === '') {
                self::fail($st, 'an anchor needs a name');
            }
            return self::nextProp($afterName, $flow, [...$acc, 'anchor' => $anchor]);
        }
        if ($c === '!') {
            if (array_key_exists('tag', $acc)) {
                self::fail($st, 'a node has one tag');
            }
            [$tag, $afterTag] = self::tag($st, $flow);
            return self::nextProp($afterTag, $flow, [...$acc, 'tag' => [$tag, $st]]);
        }
        return [$acc, $st];
    }

    /**
     * @param Props $acc
     * @return array{0: Props, 1: YamlState}
     */
    private static function nextProp(YamlState $st, bool $flow, array $acc): array
    {
        $c = self::peek($st);
        if ($c === ' ' || $c === "\t") {
            $ahead = self::skipInline($st);
            $d = self::peek($ahead);
            return $d === '&' || $d === '!' ? self::props($ahead, $flow, $acc) : [$acc, $st];
        }
        if ($c === self::EOL || $c === self::EOF) {
            return [$acc, $st];
        }
        if ($flow && ($c === ',' || $c === ']' || $c === '}')) {
            return [$acc, $st];
        }
        self::fail($st, 'a space after an anchor or a tag');
    }

    /** @return array{0: string, 1: YamlState} */
    private static function name(YamlState $st, bool $flow): array
    {
        $e = self::nameEnd(self::line($st), $st->col, $flow);
        return [self::slice($st, $e), $st->at($e)];
    }

    private static function nameEnd(string $text, int $i, bool $flow): int
    {
        $length = strlen($text);
        while ($i < $length) {
            $c = $text[$i];
            if ($c === ' ' || $c === "\t" || ($flow && str_contains(self::FLOW_INDICATORS, $c))) {
                return $i;
            }
            $i++;
        }
        return $i;
    }

    /**
     * Registers the node's anchor (pending while the node is read, so an
     * alias inside it is a cycle) and applies its tag.
     *
     * @param Props $p
     * @param \Closure(YamlState): array{0: Raw, 1: YamlState} $fun
     * @return array{0: mixed, 1: YamlState}
     */
    private static function withProps(YamlState $st, array $p, \Closure $fun): array
    {
        $anchor = $p['anchor'] ?? null;
        if ($anchor !== null) {
            $st = $st->withAnchor($anchor, false);
        }
        [$raw, $st] = $fun($st);
        $value = self::finish($raw, $p['tag'] ?? null);
        if ($anchor !== null) {
            $st = $st->withAnchor($anchor, [$value, self::size($value)]);
        }
        return [$value, $st];
    }

    /** @return array{0: mixed, 1: YamlState} */
    private static function readAlias(YamlState $st): array
    {
        [$alias, $afterName] = self::name($st->advance(1), true);
        if ($alias === '') {
            self::fail($st, 'an alias needs a name');
        }
        $anchor = $st->anchors[$alias] ?? null;
        if ($anchor === null) {
            self::fail($st, "an alias to an anchor not defined: *{$alias}");
        }
        if ($anchor === false) {
            self::fail($st, "an alias inside the node its anchor names (a cycle): *{$alias}");
        }
        $budget = $afterName->budget - $anchor[1];
        if ($budget < 0) {
            self::fail($st, 'aliases copying more than a million nodes: the document is too large');
        }
        return [self::copy($anchor[0]), $afterName->withBudget($budget)];
    }

    private static function size(mixed $value): int
    {
        if ($value instanceof JsonObject) {
            $n = 1;
            foreach ($value->pairs() as [, $v]) {
                $n += 1 + self::size($v);
            }
            return $n;
        }
        if (is_array($value)) {
            $n = 1;
            foreach ($value as $v) {
                $n += self::size($v);
            }
            return $n;
        }
        return 1;
    }

    /**
     * An alias is a copy of its node, never the node itself: the value is a
     * tree, as the reference's immutable one is.
     */
    private static function copy(mixed $value): mixed
    {
        if ($value instanceof JsonObject) {
            return JsonObject::of(array_map(static fn (array $pair): array => [$pair[0], self::copy($pair[1])], $value->pairs()));
        }
        if (is_array($value)) {
            return array_map(self::copy(...), $value);
        }
        return $value;
    }

    // ---- tags ------------------------------------------------------------------

    /** @return array{0: string, 1: YamlState} */
    private static function tag(YamlState $st, bool $flow): array
    {
        $text = self::line($st);
        $col = $st->col;
        if (substr_compare($text, '!<', $col, 2) === 0) {
            $e = strpos($text, '>', $col + 2);
            if ($e === false) {
                self::fail($st, 'a verbatim tag !<...> is not closed');
            }
            return [self::resolveTag(substr($text, $col + 2, $e - $col - 2), $st), $st->at($e + 1)];
        }
        $e = self::nameEnd($text, $col, $flow);
        return [self::tagOf(self::slice($st, $e), $st), $st->at($e)];
    }

    private static function tagOf(string $token, YamlState $st): string
    {
        if ($token === '!') {
            return self::NONSPECIFIC;
        }
        preg_match('/^(!(?:[0-9A-Za-z-]*!)?)(.*)\z/', $token, $m);
        $handle = $m[1] ?? '!';
        $suffix = $m[2] ?? '';
        $prefix = $st->handles[$handle] ?? null;
        if ($prefix === null) {
            self::fail($st, "the tag handle {$handle} is not defined");
        }
        if ($suffix === '') {
            self::fail($st, "a tag {$handle} needs a suffix");
        }
        // As the reference's URI.decode/1: %XX is that byte, a % without
        // two hexadecimal digits stays as written, and + stays a +.
        return self::resolveTag($prefix . rawurldecode($suffix), $st);
    }

    private static function resolveTag(string $tag, YamlState $st): string
    {
        if (str_starts_with($tag, self::CORE) && in_array(substr($tag, strlen(self::CORE)), self::CORE_KINDS, true)) {
            return substr($tag, strlen(self::CORE));
        }
        self::fail($st, "the tag {$tag}: no JSON value means it, and JSON Schema reads none");
    }

    /**
     * A node's value: a plain scalar resolved by the core schema, any other
     * scalar a string, and a tag checked against what it tags.
     *
     * @param Raw $raw
     * @param ?Tag $tag
     */
    private static function finish(array $raw, ?array $tag): mixed
    {
        if ($raw[0] === 'e') {
            return $tag === null ? null : self::finish(['s', '', 'plain', $tag[1]], $tag);
        }
        if ($raw[0] === 'v') {
            $v = $raw[1];
            if ($tag === null || $tag[0] === self::NONSPECIFIC) {
                return $v;
            }
            [$kind, $at] = $tag;
            if (($kind === 'map' && $v instanceof JsonObject) || ($kind === 'seq' && is_array($v))) {
                return $v;
            }
            self::fail($at, "the tag !!{$kind} does not take this collection");
        }
        $text = $raw[1];
        if ($tag === null) {
            return $raw[2] === 'plain' ? self::resolve($text, $raw[3]) : $text;
        }
        [$kind, $at] = $tag;
        if ($kind === self::NONSPECIFIC || $kind === 'str') {
            return $text;
        }
        if ($kind === 'map' || $kind === 'seq') {
            self::fail($at, "the tag !!{$kind} does not take the scalar " . self::inspect($text));
        }
        $value = self::resolve($text, $at);
        $integer = is_int($value) || $value instanceof DXNInteger;
        return match (true) {
            $kind === 'int' && $integer => $value,
            $kind === 'float' && ($integer || is_float($value)) => self::toFloat($value, $text, $at),
            $kind === 'bool' && is_bool($value) => $value,
            $kind === 'null' && $value === null => null,
            default => self::fail($at, "the tag !!{$kind} does not take " . self::inspect($text)),
        };
    }

    /** An integer past the largest float is refused, as a float written that large is. */
    private static function toFloat(int|float|DXNInteger $v, string $text, YamlState $at): float
    {
        $f = $v instanceof DXNInteger ? (float) $v->toString() : (float) $v;
        if (!is_finite($f)) {
            self::fail($at, "{$text} is too large for a float");
        }
        return $f;
    }

    /**
     * YAML 1.2's core schema (10.3.2). Every pattern here ends at `\z`: `$`
     * also matches before a final line break, which a quoted or block
     * scalar under a tag can end with.
     */
    private static function resolve(string $text, YamlState $at): mixed
    {
        return match (true) {
            in_array($text, ['', '~', 'null', 'Null', 'NULL'], true) => null,
            in_array($text, ['true', 'True', 'TRUE'], true) => true,
            in_array($text, ['false', 'False', 'FALSE'], true) => false,
            preg_match('/^[-+]?[0-9]+\z/', $text) === 1 => DXNInteger::represent(ltrim($text, '+')),
            preg_match('/^0o[0-7]+\z/', $text) === 1 => self::integer(substr($text, 2), 8),
            preg_match('/^0x[0-9a-fA-F]+\z/', $text) === 1 => self::integer(substr($text, 2), 16),
            preg_match('/^[-+]?(\.[0-9]+|[0-9]+(\.[0-9]*)?)([eE][-+]?[0-9]+)?\z/', $text) === 1 => self::float($text, $at),
            preg_match('/^([-+]?\.(inf|Inf|INF)|\.(nan|NaN|NAN))\z/', $text) === 1 => self::fail($at, "{$text} has no JSON value: JSON has no infinite numbers and no NaN"),
            default => $text,
        };
    }

    /** The integer `$digits` say in `$base`, of any size. */
    private static function integer(string $digits, int $base): int|DXNInteger
    {
        $decimal = '0';
        foreach (str_split(strtolower($digits)) as $digit) {
            $decimal = bcadd(bcmul($decimal, (string) $base), (string) hexdec($digit));
        }
        return DXNInteger::represent($decimal);
    }

    private static function float(string $text, YamlState $at): float
    {
        preg_match('/^([-+]?)([0-9]*)\.?([0-9]*)(.*)\z/', $text, $m);
        $int = ($m[2] ?? '') === '' ? '0' : $m[2];
        $frac = ($m[3] ?? '') === '' ? '0' : $m[3];
        $sign = ($m[1] ?? '') === '-' ? '-' : '';
        $f = (float) ("{$sign}{$int}.{$frac}" . ($m[4] ?? ''));
        if (!is_finite($f)) {
            self::fail($at, "{$text} is too large for a float");
        }
        return $f;
    }

    // ---- scalars ---------------------------------------------------------------

    private static function plainStart(YamlState $st, bool $flow): void
    {
        $c = self::peek($st);
        if (($c === '-' || $c === '?' || $c === ':') && self::safeNext($st, $flow)) {
            return;
        }
        if (strlen($c) === 1 && str_contains(self::NOT_PLAIN_START, $c)) {
            self::fail($st, "a plain scalar cannot start with {$c}: quote it");
        }
    }

    private static function safeNext(YamlState $st, bool $flow): bool
    {
        $c = self::peek($st->advance(1));
        if ($c === self::EOL || $c === self::EOF || $c === ' ' || $c === "\t") {
            return false;
        }
        return !($flow && str_contains(self::FLOW_INDICATORS, $c));
    }

    /**
     * A plain scalar, over as many lines as are indented more than `$n`:
     * each line break between two lines is a space, each empty line a line
     * break.
     *
     * @return array{0: string, 1: YamlState}
     */
    private static function plain(YamlState $st, int $n, bool $flow): array
    {
        [$e, $why] = self::scan(self::line($st), $st->col, $flow);
        $text = self::slice($st, $e);
        $st = $st->at($e);
        if ($why !== 'eol') {
            return [$text, $st];
        }
        while (true) {
            $next = self::continuation($st->li + 1, $st, $n);
            if ($next === null) {
                return [$text, $st];
            }
            [$li, $col, $empties] = $next;
            $line = $st->lines[$li];
            [$e, $why] = self::scan($line, $col, $flow);
            if ($e === $col) {
                return [$text, $st];
            }
            $text .= ($empties === 0 ? ' ' : str_repeat("\n", $empties)) . substr($line, $col, $e - $col);
            $st = $st->atLine($li, $e);
            if ($why !== 'eol') {
                return [$text, $st];
            }
        }
    }

    /**
     * The next line a plain scalar continues on, with the empty lines
     * before it: null when the scalar ends.
     *
     * @return ?array{0: int, 1: int, 2: int}
     */
    private static function continuation(int $li, YamlState $st, int $n): ?array
    {
        $empties = 0;
        for (; $li < $st->count; $li++) {
            $line = $st->lines[$li];
            $lead = strspn($line, ' ');
            $start = $lead + strspn($line, " \t", $lead);
            if ($start === strlen($line)) {
                $empties++;
                continue;
            }
            if (self::markerLine($line) || $lead <= $n || $line[$start] === '#') {
                return null;
            }
            return [$li, $start, $empties];
        }
        return null;
    }

    /**
     * Where a plain scalar's text ends on `$text` from `$i`, without the
     * white space before the end, and why: `eol`, `colon` (a key),
     * `comment`, or `flow` (a flow indicator).
     *
     * @return array{0: int, 1: string}
     */
    private static function scan(string $text, int $i, bool $flow): array
    {
        $last = $i;
        $length = strlen($text);
        while (true) {
            if ($i >= $length) {
                return [$last, 'eol'];
            }
            $c = $text[$i];
            if ($c === ':') {
                if ($i + 1 === $length) {
                    return [$last, 'colon'];
                }
                $d = $text[$i + 1];
                if ($d === ' ' || $d === "\t" || ($flow && str_contains(self::FLOW_INDICATORS, $d))) {
                    return [$last, 'colon'];
                }
            }
            if ($c === ' ' || $c === "\t") {
                if (($text[$i + 1] ?? '') === '#') {
                    return [$last, 'comment'];
                }
                $i++;
                continue;
            }
            if ($flow && str_contains(self::FLOW_INDICATORS, $c)) {
                return [$last, 'flow'];
            }
            $i++;
            $last = $i;
        }
    }

    /** @return array{0: string, 1: YamlState} */
    private static function quoted(YamlState $st, int $n): array
    {
        return self::peek($st) === '"' ? self::double($st->advance(1), $n, $st) : self::single($st->advance(1), $n, $st);
    }

    /**
     * A double-quoted scalar's text. `$ws` is the white space not yet known
     * to be inside the line (it is dropped at a line break).
     *
     * @return array{0: string, 1: YamlState}
     */
    private static function double(YamlState $st, int $n, YamlState $start): array
    {
        $acc = '';
        $ws = '';
        while (true) {
            $c = self::peek($st);
            if ($c === self::EOF) {
                self::fail($start, 'a double-quoted scalar is not closed');
            }
            if ($c === self::EOL) {
                [$empties, $st] = self::fold($st, $n, $start);
                $acc .= self::folded($empties);
                $ws = '';
            } elseif ($c === '"') {
                return [$acc . $ws, $st->advance(1)];
            } elseif ($c === '\\') {
                $acc .= $ws;
                $ws = '';
                [$piece, $st] = self::escape($st->advance(1), $n, $start, $st);
                $acc .= $piece;
            } elseif ($c === ' ' || $c === "\t") {
                $ws .= $c;
                $st = $st->advance(1);
            } else {
                [$char, $st] = self::char($st);
                $acc .= $ws . $char;
                $ws = '';
            }
        }
    }

    /** @return array{0: string, 1: YamlState} */
    private static function escape(YamlState $st, int $n, YamlState $start, YamlState $at): array
    {
        $c = self::peek($st);
        if ($c === self::EOL) {
            // An escaped line break: nothing for it, and the next line's
            // leading white space dropped.
            [$empties, $after] = self::fold($st, $n, $start);
            return [str_repeat("\n", $empties), $after];
        }
        if ($c === 'x' || $c === 'u' || $c === 'U') {
            $digits = ['x' => 2, 'u' => 4, 'U' => 8][$c];
            [$code, $afterHex] = self::hex($st->advance(1), $digits, $at);
            [$code, $after] = self::surrogate($code, $afterHex, $at);
            return [(string) mb_chr($code, 'UTF-8'), $after];
        }
        if (!array_key_exists($c, self::ESCAPES)) {
            // The whole character after the backslash, where the reference
            // writes its first byte.
            self::fail($at, 'no such escape in a double-quoted scalar: \\' . self::char($st)[0]);
        }
        return [self::ESCAPES[$c], $st->advance(1)];
    }

    /** @return array{0: int, 1: YamlState} */
    private static function hex(YamlState $st, int $digits, YamlState $at): array
    {
        $text = substr(self::line($st), $st->col, $digits);
        if (strlen($text) === $digits && preg_match('/^[0-9a-fA-F]+\z/', $text) === 1) {
            return [(int) hexdec($text), $st->advance($digits)];
        }
        self::fail($at, "an escape needs {$digits} hexadecimal digits");
    }

    /**
     * A UTF-16 surrogate pair written as two \u escapes is one character, as
     * JSON reads it; a lone surrogate is no character.
     *
     * @return array{0: int, 1: YamlState}
     */
    private static function surrogate(int $code, YamlState $st, YamlState $at): array
    {
        if ($code >= 0xD800 && $code <= 0xDBFF) {
            $text = self::line($st);
            $digits = substr($text, $st->col + 2, 4);
            if (substr_compare($text, '\\u', $st->col, 2) === 0 && strlen($digits) === 4
                && preg_match('/^[0-9a-fA-F]{4}\z/', $digits) === 1) {
                $low = (int) hexdec($digits);
                if ($low >= 0xDC00 && $low <= 0xDFFF) {
                    return [0x10000 + ($code - 0xD800) * 0x400 + ($low - 0xDC00), $st->advance(6)];
                }
            }
            self::fail($at, 'a lone UTF-16 surrogate is no character');
        }
        if (($code >= 0xDC00 && $code <= 0xDFFF) || $code > 0x10FFFF) {
            self::fail($at, strtoupper(dechex($code)) . ' is no character');
        }
        return [$code, $st];
    }

    /** @return array{0: string, 1: YamlState} */
    private static function single(YamlState $st, int $n, YamlState $start): array
    {
        $acc = '';
        $ws = '';
        while (true) {
            $c = self::peek($st);
            if ($c === self::EOF) {
                self::fail($start, 'a single-quoted scalar is not closed');
            }
            if ($c === self::EOL) {
                [$empties, $st] = self::fold($st, $n, $start);
                $acc .= self::folded($empties);
                $ws = '';
            } elseif ($c === "'") {
                if (self::peek($st->advance(1)) === "'") {
                    $acc .= $ws . "'";
                    $ws = '';
                    $st = $st->advance(2);
                } else {
                    return [$acc . $ws, $st->advance(1)];
                }
            } elseif ($c === ' ' || $c === "\t") {
                $ws .= $c;
                $st = $st->advance(1);
            } else {
                [$char, $st] = self::char($st);
                $acc .= $ws . $char;
                $ws = '';
            }
        }
    }

    private static function folded(int $empties): string
    {
        return $empties === 0 ? ' ' : str_repeat("\n", $empties);
    }

    /**
     * From the end of a line inside a quoted scalar to the next line with
     * text, which must be indented more than `$n`: the empty lines between,
     * and the position after the next line's leading white space.
     *
     * @return array{0: int, 1: YamlState}
     */
    private static function fold(YamlState $st, int $n, YamlState $start): array
    {
        $empties = 0;
        while (true) {
            $st = $st->nextLine();
            if (self::eof($st)) {
                self::fail($start, 'a quoted scalar is not closed');
            }
            $line = self::line($st);
            if (self::markerLine($line)) {
                self::fail($st, 'a document marker inside a quoted scalar');
            }
            $lead = strspn($line, ' ');
            $first = $lead + strspn($line, " \t", $lead);
            if ($first === strlen($line)) {
                $st = $st->at(strlen($line));
                $empties++;
                continue;
            }
            if ($lead <= $n) {
                self::fail($st->at($first), "a quoted scalar's lines are indented more than its parent");
            }
            return [$empties, $st->at($first)];
        }
    }

    /** @return array{0: Raw, 1: YamlState} */
    private static function blockScalar(YamlState $st, int $n): array
    {
        [$style, $chomp, $explicit, $st] = self::header($st);
        $indent = $explicit !== null ? max($n, 0) + $explicit : self::detect($st->li + 1, $st, $n);
        [$lines, $st] = self::blockLines($st->li + 1, $st, $indent);
        $trailing = 0;
        while ($trailing < count($lines) && $lines[count($lines) - 1 - $trailing] === '') {
            $trailing++;
        }
        $body = array_slice($lines, 0, count($lines) - $trailing);
        $text = $style === 'literal' ? implode("\n", $body) : self::foldBlock($body);
        if ($body === []) {
            $text = $chomp === 'keep' ? str_repeat("\n", $trailing) : '';
        } elseif ($chomp === 'clip') {
            $text .= "\n";
        } elseif ($chomp === 'keep') {
            $text .= "\n" . str_repeat("\n", $trailing);
        }
        return [['s', $text, 'block', $st], $st];
    }

    /** @return array{0: string, 1: string, 2: ?int, 3: YamlState} */
    private static function header(YamlState $st): array
    {
        $style = self::peek($st) === '|' ? 'literal' : 'folded';
        $chomp = 'clip';
        $explicit = null;
        $st = $st->advance(1);
        while (true) {
            $c = self::peek($st);
            if ($c === '-' && $chomp === 'clip') {
                $chomp = 'strip';
            } elseif ($c === '+' && $chomp === 'clip') {
                $chomp = 'keep';
            } elseif (strlen($c) === 1 && $c >= '1' && $c <= '9' && $explicit === null) {
                $explicit = (int) $c;
            } else {
                break;
            }
            $st = $st->advance(1);
        }
        $afterHeader = self::skipInline($st);
        $c = self::peek($afterHeader);
        if ($c === self::EOL || $c === self::EOF || ($c === '#' && $afterHeader->col > $st->col)) {
            return [$style, $chomp, $explicit, $afterHeader];
        }
        self::fail($afterHeader, "only a comment may follow a block scalar's header");
    }

    /**
     * The content's indentation, from its first line with text: more than
     * the parent's, and no less than any empty line before it.
     */
    private static function detect(int $li, YamlState $st, int $n): int
    {
        $longest = 0;
        for (; $li < $st->count; $li++) {
            $line = $st->lines[$li];
            $lead = strspn($line, ' ');
            if ($lead === strlen($line)) {
                $longest = max($longest, $lead);
                continue;
            }
            if ($lead <= $n || ($lead === 0 && self::markerLine($line))) {
                return $n + 1;
            }
            if ($longest > $lead) {
                self::fail($st->atLine($li, 0), 'an empty line at the start of a block scalar is indented more than its first line');
            }
            return $lead;
        }
        return max($n + 1, $longest);
    }

    /**
     * The block scalar's lines: those indented `$indent` or more (without
     * it), and the empty ones between, as "".
     *
     * @return array{0: list<string>, 1: YamlState}
     */
    private static function blockLines(int $li, YamlState $st, int $indent): array
    {
        $acc = [];
        for (; $li < $st->count; $li++) {
            $line = $st->lines[$li];
            $lead = strspn($line, ' ');
            if ($indent === 0 && self::markerLine($line)) {
                break;
            }
            if ($lead >= $indent) {
                $acc[] = substr($line, $indent);
            } elseif ($lead === strlen($line)) {
                $acc[] = '';
            } elseif (self::blank($line)) {
                self::fail($st->atLine($li, $lead), "a tab in a block scalar's indentation");
            } else {
                break;
            }
        }
        return [$acc, $st->atLine($li, 0)];
    }

    /** Whether `$text` is white space only, as the reference's `String.trim/1` sees it. */
    private static function blank(string $text): bool
    {
        return preg_match('/^[\t\n\x{0B}\f\r \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]*\z/u', $text) === 1;
    }

    /**
     * Folding (8.1.3): a line break between two lines of text is a space,
     * and every empty line a line break; around a more indented line, the
     * line breaks are kept.
     *
     * @param list<string> $lines
     */
    private static function foldBlock(array $lines): string
    {
        $out = '';
        $prev = null;
        $empties = 0;
        foreach ($lines as $line) {
            if ($line === '') {
                $empties++;
                continue;
            }
            $kind = $line[0] === ' ' || $line[0] === "\t" ? 'more' : 'text';
            $out .= match (true) {
                $prev === null => str_repeat("\n", $empties),
                $prev === 'text' && $kind === 'text' => self::folded($empties),
                default => str_repeat("\n", $empties + 1),
            } . $line;
            $prev = $kind;
            $empties = 0;
        }
        return $out;
    }

    // ---- flow collections ------------------------------------------------------

    /** @return array{0: mixed, 1: YamlState} */
    private static function flow(YamlState $st, int $n): array
    {
        return self::peek($st) === '['
            ? self::flowSeq(self::skipFlow($st->advance(1), $n, $st), $n, $st)
            : self::flowMap(self::skipFlow($st->advance(1), $n, $st), $n, $st);
    }

    /** @return array{0: list<mixed>, 1: YamlState} */
    private static function flowSeq(YamlState $st, int $n, YamlState $open): array
    {
        $items = [];
        while (true) {
            $c = self::peek($st);
            if ($c === ']') {
                return [$items, $st->advance(1)];
            }
            if ($c === ',') {
                self::fail($st, 'an empty entry in a flow sequence');
            }
            if ($c === '?' && self::indicator($st, true)) {
                self::fail($st, self::EXPLICIT_KEY);
            }
            [$item, $st] = self::flowSeqEntry($st, $n, $open);
            $st = self::skipFlow($st, $n, $open);
            $items[] = $item;
            $d = self::peek($st);
            if ($d === ',') {
                $st = self::skipFlow($st->advance(1), $n, $open);
            } elseif ($d === ']') {
                return [$items, $st->advance(1)];
            } else {
                self::fail($st, 'a flow sequence needs a , or a ] here');
            }
        }
    }

    /**
     * An entry, or a single pair `key: value`, which is a map of one entry.
     *
     * @return array{0: mixed, 1: YamlState}
     */
    private static function flowSeqEntry(YamlState $st, int $n, YamlState $open): array
    {
        [$value, $afterValue] = self::flowNode($st, $n, $open);
        $ahead = self::skipFlow($afterValue, $n, $open);
        if (self::peek($ahead) !== ':') {
            return [$value, $afterValue];
        }
        if ($ahead->li !== $st->li) {
            self::fail($ahead, 'a key fits on one line with its :');
        }
        [$key, $s] = self::flowKey($st, $n, $open);
        $s = self::skipFlow(self::skipFlow($s, $n, $open)->advance(1), $n, $open);
        $v = null;
        $c = self::peek($s);
        if ($c !== ',' && $c !== ']') {
            [$v, $s] = self::flowNode($s, $n, $open);
        }
        return [JsonObject::of([[$key, $v]]), $s];
    }

    /** @return array{0: JsonObject, 1: YamlState} */
    private static function flowMap(YamlState $st, int $n, YamlState $open): array
    {
        $map = new JsonObject();
        while (true) {
            $c = self::peek($st);
            if ($c === '}') {
                return [$map, $st->advance(1)];
            }
            if ($c === ',') {
                self::fail($st, 'an empty entry in a flow mapping');
            }
            if ($c === '?' && self::indicator($st, true)) {
                self::fail($st, self::EXPLICIT_KEY);
            }
            $at = $st;
            [$key, $st] = self::flowKey($st, $n, $open);
            if ($map->has($key)) {
                self::fail($at, 'a key is written once in a mapping: ' . self::inspect($key));
            }
            $st = self::skipFlow($st, $n, $open);
            $value = null;
            $d = self::peek($st);
            if ($d === ':') {
                $st = self::skipFlow($st->advance(1), $n, $open);
                $e = self::peek($st);
                if ($e !== ',' && $e !== '}') {
                    [$value, $st] = self::flowNode($st, $n, $open);
                }
            } elseif ($d !== ',' && $d !== '}') {
                self::fail($st, 'a flow mapping needs a :, a , or a } here');
            }
            $st = self::skipFlow($st, $n, $open);
            $map->set($key, $value);
            $e = self::peek($st);
            if ($e === ',') {
                $st = self::skipFlow($st->advance(1), $n, $open);
            } elseif ($e === '}') {
                return [$map, $st->advance(1)];
            } else {
                self::fail($st, 'a flow mapping needs a , or a } here');
            }
        }
    }

    /** @return array{0: string, 1: YamlState} */
    private static function flowKey(YamlState $st, int $n, YamlState $open): array
    {
        [$p, $st] = self::props($st, true);
        if ($p !== []) {
            $st = self::skipFlow($st, $n, $open);
        }
        $at = $st;
        $c = self::peek($st);
        if ($c === '"' || $c === "'") {
            [$text, $afterQuote] = self::quoted($st, $n);
            $read = ['s', $text, 'quoted', $at];
            $st = $afterQuote;
        } elseif ($c === '[' || $c === '{') {
            self::fail($st, self::COMPLEX_KEY);
        } elseif ($c === '*') {
            self::fail($st, 'an alias as a key: a JSON key is a string');
        } elseif ($c === ':' || $c === ',' || $c === '}' || $c === ']') {
            if ($p === []) {
                self::fail($st, 'a key with no text: a JSON key is a string, write it in quotes');
            }
            $read = ['e'];
        } else {
            self::plainStart($st, true);
            [$text, $afterPlain] = self::plain($st, $n, true);
            $read = ['s', $text, 'plain', $at];
            $st = $afterPlain;
        }
        $key = self::keyOf($read, $at);
        [, $st] = self::withProps($st, $p, static fn (YamlState $s): array => [$read, $s]);
        return [$key, $st];
    }

    /** @return array{0: mixed, 1: YamlState} */
    private static function flowNode(YamlState $st, int $n, YamlState $open): array
    {
        [$p, $st] = self::props($st, true);
        if ($p !== []) {
            $st = self::skipFlow($st, $n, $open);
        }
        return self::withProps($st, $p, static function (YamlState $s) use ($p, $n): array {
            $c = self::peek($s);
            if ($c === '[' || $c === '{') {
                [$v, $after] = self::flow($s, $n);
                return [['v', $v], $after];
            }
            if ($c === '"' || $c === "'") {
                [$text, $afterQuote] = self::quoted($s, $n);
                return [['s', $text, 'quoted', $s], $afterQuote];
            }
            if ($c === '*') {
                if ($p !== []) {
                    self::fail($s, 'an alias has no anchor or tag of its own');
                }
                [$v, $after] = self::readAlias($s);
                return [['v', $v], $after];
            }
            if (($c === ',' || $c === ']' || $c === '}') && $p !== []) {
                return [['e'], $s];
            }
            if ($c === ':' && $p !== []) {
                return self::safeNext($s, true) ? self::plainFlow($s, $n) : [['e'], $s];
            }
            if ($c === self::EOF) {
                self::fail($s, 'a flow collection is not closed');
            }
            return self::plainFlow($s, $n);
        });
    }

    /** @return array{0: Raw, 1: YamlState} */
    private static function plainFlow(YamlState $st, int $n): array
    {
        self::plainStart($st, true);
        [$text, $afterPlain] = self::plain($st, $n, true);
        return [['s', $text, 'plain', $st], $afterPlain];
    }

    /**
     * White space, line breaks and comments inside a flow collection. Its
     * lines are indented more than the block it is in.
     */
    private static function skipFlow(YamlState $st, int $n, YamlState $open): YamlState
    {
        while (true) {
            $c = self::peek($st);
            if ($c === self::EOF) {
                self::fail($open, 'a flow collection is not closed');
            }
            if ($c === self::EOL) {
                $st = $st->nextLine();
                self::flowLine($st, $n);
            } elseif ($c === ' ' || $c === "\t") {
                $st = $st->advance(1);
            } elseif ($c === '#' && ($st->col === 0 || self::wsBefore($st))) {
                $st = $st->at(strlen(self::line($st)));
            } else {
                return $st;
            }
        }
    }

    private static function flowLine(YamlState $st, int $n): void
    {
        if (self::eof($st)) {
            return;
        }
        $line = self::line($st);
        $lead = strspn($line, ' ');
        $first = $lead + strspn($line, " \t", $lead);
        if ($first === strlen($line) || $line[$first] === '#') {
            return;
        }
        if (self::markerLine($line)) {
            self::fail($st, 'a document marker inside a flow collection');
        }
        if ($lead <= $n) {
            self::fail($st->at($first), "a flow collection's lines are indented more than its parent");
        }
    }

    // ---- positions -------------------------------------------------------------

    private static function line(YamlState $st): string
    {
        return $st->lines[$st->li];
    }

    private static function eof(YamlState $st): bool
    {
        return $st->li >= $st->count;
    }

    private static function slice(YamlState $st, int $e): string
    {
        return substr(self::line($st), $st->col, $e - $st->col);
    }

    /** The byte at `$st`, {@see self::EOL} at the end of a line, {@see self::EOF} past the last. */
    private static function peek(YamlState $st): string
    {
        if (self::eof($st)) {
            return self::EOF;
        }
        $line = self::line($st);
        return $st->col >= strlen($line) ? self::EOL : $line[$st->col];
    }

    /**
     * The character at `$st`, whole: the text is UTF-8.
     *
     * @return array{0: string, 1: YamlState}
     */
    private static function char(YamlState $st): array
    {
        $byte = ord(self::line($st)[$st->col]);
        $length = match (true) {
            $byte < 0x80 => 1,
            $byte < 0xE0 => 2,
            $byte < 0xF0 => 3,
            default => 4,
        };
        return [substr(self::line($st), $st->col, $length), $st->advance($length)];
    }

    /** Spaces, tabs and comments, over as many lines as it takes. */
    private static function skipSpace(YamlState $st): YamlState
    {
        while (true) {
            $c = self::peek($st);
            if ($c === self::EOF) {
                return $st;
            }
            if ($c === self::EOL) {
                $st = $st->nextLine();
            } elseif ($c === ' ' || $c === "\t") {
                $st = $st->advance(1);
            } elseif ($c === '#' && ($st->col === 0 || self::wsBefore($st))) {
                $st = $st->nextLine();
            } else {
                return $st;
            }
        }
    }

    /** Spaces and tabs on this line only. */
    private static function skipInline(YamlState $st): YamlState
    {
        if (self::eof($st) || $st->col >= strlen(self::line($st))) {
            return $st;
        }
        return $st->at($st->col + strspn(self::line($st), " \t", $st->col));
    }

    private static function wsBefore(YamlState $st): bool
    {
        $c = self::line($st)[$st->col - 1];
        return $c === ' ' || $c === "\t";
    }

    /** Whether only white space comes before `$st` on its line. */
    private static function fresh(YamlState $st): bool
    {
        return strspn(self::line($st), " \t", 0, $st->col) === $st->col;
    }

    private static function noTab(YamlState $st): void
    {
        $i = strpos(substr(self::line($st), 0, $st->col), "\t");
        if ($i !== false) {
            self::fail($st->at($i), 'a tab in indentation: YAML indents with spaces');
        }
    }

    /**
     * A compact collection after `- ` is indented by the spaces before it,
     * so no tab may be among them.
     */
    private static function noTabBefore(YamlState $st): void
    {
        $before = substr(self::line($st), 0, $st->col);
        $gap = substr($before, strlen(rtrim($before, " \t")));
        if (str_contains($gap, "\t")) {
            self::fail($st, 'a tab before a block collection: YAML indents with spaces');
        }
    }

    private static function ended(YamlState $st): bool
    {
        return self::eof($st) || ($st->col === 0 && self::markerLine(self::line($st)));
    }

    private static function marker(YamlState $st, string $marker): bool
    {
        return !self::eof($st) && $st->col === 0 && str_starts_with(self::line($st), $marker) && self::markerLine(self::line($st));
    }

    private static function markerLine(string $line): bool
    {
        $m = substr($line, 0, 3);
        if ($m !== '---' && $m !== '...') {
            return false;
        }
        return strlen($line) === 3 || $line[3] === ' ' || $line[3] === "\t";
    }

    /** A `-` that starts a sequence entry: a space, a tab or the end after it. */
    private static function dash(YamlState $st): bool
    {
        return self::peek($st) === '-' && self::indicator($st);
    }

    private static function indicator(YamlState $st, bool $flow = false): bool
    {
        $c = self::peek($st->advance(1));
        if ($c === self::EOL || $c === self::EOF || $c === ' ' || $c === "\t") {
            return true;
        }
        return $flow && str_contains(self::FLOW_INDICATORS, $c);
    }

    /** Whether `:` follows on this line, as after a key. */
    private static function keyFollows(YamlState $st): bool
    {
        $st = self::skipInline($st);
        return !self::eof($st) && self::peek($st) === ':' && self::indicator($st);
    }

    // ---- messages --------------------------------------------------------------

    /**
     * A string as the reference's messages write it (Elixir's `inspect/1`):
     * in double quotes, with its escapes -- or, for a string with a
     * character Elixir does not print, as its bytes, `<<97, 1>>`.
     */
    private static function inspect(string $s): string
    {
        if (!mb_check_encoding($s, 'UTF-8')
            || preg_match('/[\x{0}-\x{6}\x{E}-\x{1A}\x{1C}-\x{1F}\x{80}-\x{9F}\x{FFFE}\x{FFFF}]/u', $s) === 1) {
            return '<<' . implode(', ', array_map('ord', str_split($s))) . '>>';
        }
        $escaped = ["\x07" => '\\a', "\x08" => '\\b', "\t" => '\\t', "\n" => '\\n', "\x0B" => '\\v', "\x0C" => '\\f',
            "\r" => '\\r', "\x1B" => '\\e', '"' => '\\"', '\\' => '\\\\', "\x7F" => '\\d'];
        $chars = mb_str_split($s, 1, 'UTF-8');
        $out = '"';
        foreach ($chars as $i => $c) {
            if (isset($escaped[$c])) {
                $out .= $escaped[$c];
            } elseif ($c === '#' && ($chars[$i + 1] ?? '') === '{') {
                $out .= '\\#';
            } elseif (preg_match('/^[\x{A0}\x{34F}\x{61C}\x{2000}-\x{200F}\x{2028}-\x{202E}\x{205F}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{FFF9}-\x{FFFC}]\z/u', $c) === 1) {
                $out .= sprintf('\\u%04X', mb_ord($c, 'UTF-8'));
            } else {
                $out .= $c;
            }
        }
        return $out . '"';
    }
}
