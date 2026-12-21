<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/**
 * Reads a TrueType font (.ttf) for PdfDocument: glyph of a character, width of a glyph, metrics of the font, and a
 * subset with only the glyphs used in a PDF (the PDF stays small). The glyph ids stay the same, unused glyphs are
 * left empty. No external library.
 */
final class TrueTypeFont
{
    private string $data;

    /** @var array<string, array{0: int, 1: int}> table tag => [offset, length] */
    private array $tables = [];

    private int $unitsPerEm = 1000;

    private int $numGlyphs = 0;

    /** @var int[] advance width per glyph in font units */
    private array $advances = [];

    /** @var array<int, int> unicode code point => glyph id */
    private array $cmap = [];

    /** @var int[] glyph offsets from the table loca (numGlyphs + 1 entries) */
    private array $loca = [];

    public int $ascent = 0;

    public int $descent = 0;

    public int $capHeight = 0;

    /** @var int[] [xMin, yMin, xMax, yMax] */
    public array $bbox = [0, 0, 0, 0];

    public string $postScriptName = 'Font';

    public function __construct(string $file)
    {
        $data = @file_get_contents($file);
        if (!is_string($data) || strlen($data) < 12) {
            throw new \RuntimeException('Font not readable: ' . $file);
        }
        $this->data = $data;
        $count = $this->u16(4);
        for ($i = 0; $i < $count; $i++) {
            $entry = 12 + 16 * $i;
            $this->tables[substr($data, $entry, 4)] = [$this->u32($entry + 8), $this->u32($entry + 12)];
        }
        foreach (['head', 'hhea', 'maxp', 'hmtx', 'loca', 'glyf', 'cmap'] as $tag) {
            if (!isset($this->tables[$tag])) {
                throw new \RuntimeException('Not a TrueType font with outlines: table ' . $tag . ' is missing');
            }
        }
        $this->readMetrics();
        $this->readCmap();
        $this->readName();
    }

    /** Is the font usable on this server? */
    public static function isReadable(string $file): bool
    {
        return is_file($file) && is_readable($file);
    }

    private function u16(int $offset): int
    {
        return unpack('n', $this->data, $offset)[1];
    }

    private function i16(int $offset): int
    {
        $value = $this->u16($offset);
        return $value >= 0x8000 ? $value - 0x10000 : $value;
    }

    private function u32(int $offset): int
    {
        return unpack('N', $this->data, $offset)[1];
    }

    private function readMetrics(): void
    {
        [$head] = $this->tables['head'];
        $this->unitsPerEm = $this->u16($head + 18) ?: 1000;
        $this->bbox = [$this->i16($head + 36), $this->i16($head + 38), $this->i16($head + 40), $this->i16($head + 42)];
        $longLoca = $this->i16($head + 50) === 1;

        [$hhea] = $this->tables['hhea'];
        $this->ascent = $this->i16($hhea + 4);
        $this->descent = $this->i16($hhea + 6);
        $numberOfHMetrics = $this->u16($hhea + 34);

        $this->numGlyphs = $this->u16($this->tables['maxp'][0] + 4);

        [$hmtx] = $this->tables['hmtx'];
        $last = 0;
        for ($i = 0; $i < $this->numGlyphs; $i++) {
            if ($i < $numberOfHMetrics) {
                $last = $this->u16($hmtx + 4 * $i);
            }
            $this->advances[$i] = $last;
        }

        [$loca] = $this->tables['loca'];
        for ($i = 0; $i <= $this->numGlyphs; $i++) {
            $this->loca[$i] = $longLoca ? $this->u32($loca + 4 * $i) : 2 * $this->u16($loca + 2 * $i);
        }

        $this->capHeight = $this->ascent;
        if (isset($this->tables['OS/2']) && $this->tables['OS/2'][1] >= 90 && $this->u16($this->tables['OS/2'][0]) >= 2) {
            $this->capHeight = $this->i16($this->tables['OS/2'][0] + 88);
        }
    }

    /** Unicode to glyph: format 12 (all planes) if there, otherwise format 4 (basic plane) */
    private function readCmap(): void
    {
        [$cmap] = $this->tables['cmap'];
        $count = $this->u16($cmap + 2);
        $format4 = $format12 = null;
        for ($i = 0; $i < $count; $i++) {
            $platform = $this->u16($cmap + 4 + 8 * $i);
            $encoding = $this->u16($cmap + 6 + 8 * $i);
            $offset = $cmap + $this->u32($cmap + 8 + 8 * $i);
            $format = $this->u16($offset);
            if ($format === 12 && ($platform === 3 && $encoding === 10 || $platform === 0)) {
                $format12 = $offset;
            } elseif ($format === 4 && ($platform === 3 && $encoding === 1 || $platform === 0)) {
                $format4 = $offset;
            }
        }
        if ($format12 !== null) {
            $groups = $this->u32($format12 + 12);
            for ($g = 0; $g < $groups; $g++) {
                $entry = $format12 + 16 + 12 * $g;
                [$start, $end, $glyph] = [$this->u32($entry), $this->u32($entry + 4), $this->u32($entry + 8)];
                for ($c = $start; $c <= $end && $c <= 0x10FFFF; $c++) {
                    $this->cmap[$c] = $glyph + $c - $start;
                }
            }
            return;
        }
        if ($format4 === null) {
            return;
        }
        $segments = $this->u16($format4 + 6) >> 1;
        $ends = $format4 + 14;
        $starts = $ends + 2 * $segments + 2;
        $deltas = $starts + 2 * $segments;
        $ranges = $deltas + 2 * $segments;
        for ($s = 0; $s < $segments; $s++) {
            $end = $this->u16($ends + 2 * $s);
            $start = $this->u16($starts + 2 * $s);
            $delta = $this->u16($deltas + 2 * $s);
            $rangeOffset = $this->u16($ranges + 2 * $s);
            for ($c = $start; $c <= $end && $c !== 0xFFFF; $c++) {
                if ($rangeOffset === 0) {
                    $glyph = ($c + $delta) & 0xFFFF;
                } else {
                    $address = $ranges + 2 * $s + $rangeOffset + 2 * ($c - $start);
                    $glyph = $this->u16($address);
                    if ($glyph !== 0) {
                        $glyph = ($glyph + $delta) & 0xFFFF;
                    }
                }
                if ($glyph !== 0) {
                    $this->cmap[$c] = $glyph;
                }
            }
        }
    }

    /** PostScript name of the font (name id 6) */
    private function readName(): void
    {
        if (!isset($this->tables['name'])) {
            return;
        }
        [$name] = $this->tables['name'];
        $count = $this->u16($name + 2);
        $strings = $name + $this->u16($name + 4);
        for ($i = 0; $i < $count; $i++) {
            $record = $name + 6 + 12 * $i;
            if ($this->u16($record + 6) !== 6) {
                continue;
            }
            $platform = $this->u16($record);
            $value = substr($this->data, $strings + $this->u16($record + 10), $this->u16($record + 8));
            if ($platform === 3 || $platform === 0) {
                $value = (string)mb_convert_encoding($value, 'UTF-8', 'UTF-16BE');
            }
            $value = preg_replace('/[^A-Za-z0-9\-]/', '', $value);
            if ($value !== '') {
                $this->postScriptName = $value;
                return;
            }
        }
    }

    /**
     * Glyph of a character, 0 (the "missing" glyph) if the font does not have it
     * @param int $codePoint
     * @return int
     */
    public function glyph(int $codePoint): int
    {
        return $this->cmap[$codePoint] ?? 0;
    }

    /** Has the font this character? */
    public function hasChar(int $codePoint): bool
    {
        return isset($this->cmap[$codePoint]);
    }

    /**
     * Width of a glyph in 1/1000 of the font size
     * @param int $glyph
     * @return float
     */
    public function advance(int $glyph): float
    {
        return ($this->advances[$glyph] ?? 0) * 1000 / $this->unitsPerEm;
    }

    /** Value in font units as 1/1000 of the font size */
    public function scale(int $value): int
    {
        return (int)round($value * 1000 / $this->unitsPerEm);
    }

    /**
     * The font with only the given glyphs (plus glyph 0 and the parts of composite glyphs); same glyph ids
     * @param int[] $glyphs
     * @return string TrueType file
     */
    public function subset(array $glyphs): string
    {
        // the parts of composite glyphs (e.g. accented letters) are needed too
        $keep = [0 => true];
        $queue = array_values(array_unique(array_map('intval', $glyphs)));
        while ($queue) {
            $glyph = array_pop($queue);
            if (isset($keep[$glyph]) && $glyph !== 0 || $glyph < 0 || $glyph >= $this->numGlyphs) {
                continue;
            }
            $keep[$glyph] = true;
            foreach ($this->components($glyph) as $part) {
                if (!isset($keep[$part])) {
                    $queue[] = $part;
                }
            }
        }

        // new glyf and loca (long offsets): unused glyphs are empty
        [$glyf] = $this->tables['glyf'];
        $newGlyf = '';
        $newLoca = '';
        for ($i = 0; $i < $this->numGlyphs; $i++) {
            $newLoca .= pack('N', strlen($newGlyf));
            if (isset($keep[$i])) {
                $length = $this->loca[$i + 1] - $this->loca[$i];
                if ($length > 0) {
                    $newGlyf .= substr($this->data, $glyf + $this->loca[$i], $length);
                    $newGlyf .= str_repeat("\0", (4 - $length % 4) % 4);
                }
            }
        }
        $newLoca .= pack('N', strlen($newGlyf));

        $tables = [];
        foreach (['cmap', 'cvt ', 'fpgm', 'head', 'hhea', 'hmtx', 'maxp', 'name', 'OS/2', 'post', 'prep'] as $tag) {
            if (isset($this->tables[$tag])) {
                $tables[$tag] = substr($this->data, $this->tables[$tag][0], $this->tables[$tag][1]);
            }
        }
        $tables['glyf'] = $newGlyf;
        $tables['loca'] = $newLoca;
        // head: long loca offsets, checksum adjustment recalculated below
        $tables['head'] = substr($tables['head'], 0, 8) . "\0\0\0\0" . substr($tables['head'], 12, 38) . pack('n', 1) . substr($tables['head'], 52);
        ksort($tables, SORT_STRING);

        $count = count($tables);
        $power = 1;
        $log = 0;
        while ($power * 2 <= $count) {
            $power *= 2;
            $log++;
        }
        $font = pack('Nnnnn', 0x00010000, $count, 16 * $power, $log, 16 * $count - 16 * $power);
        $offset = 12 + 16 * $count;
        $directory = '';
        $body = '';
        $headOffset = 0;
        foreach ($tables as $tag => $table) {
            $padded = $table . str_repeat("\0", (4 - strlen($table) % 4) % 4);
            $directory .= $tag . pack('NNN', self::checksum($padded), $offset, strlen($table));
            if ($tag === 'head') {
                $headOffset = $offset;
            }
            $body .= $padded;
            $offset += strlen($padded);
        }
        $font .= $directory . $body;
        $adjustment = (0xB1B0AFBA - self::checksum($font)) & 0xFFFFFFFF;
        return substr_replace($font, pack('N', $adjustment), $headOffset + 8, 4);
    }

    /** Glyph ids used by a composite glyph */
    private function components(int $glyph): array
    {
        $length = $this->loca[$glyph + 1] - $this->loca[$glyph];
        if ($length <= 0) {
            return [];
        }
        $offset = $this->tables['glyf'][0] + $this->loca[$glyph];
        if ($this->i16($offset) >= 0) {
            return []; // simple glyph
        }
        $parts = [];
        $offset += 10;
        do {
            $flags = $this->u16($offset);
            $parts[] = $this->u16($offset + 2);
            $offset += 4 + (($flags & 0x0001) ? 4 : 2);
            if ($flags & 0x0008) {
                $offset += 2;
            } elseif ($flags & 0x0040) {
                $offset += 4;
            } elseif ($flags & 0x0080) {
                $offset += 8;
            }
        } while ($flags & 0x0020);
        return $parts;
    }

    private static function checksum(string $data): int
    {
        $data .= str_repeat("\0", (4 - strlen($data) % 4) % 4);
        $sum = 0;
        foreach (unpack('N*', $data) as $value) {
            $sum = ($sum + $value) & 0xFFFFFFFF;
        }
        return $sum;
    }
}
