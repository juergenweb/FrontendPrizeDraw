<?php

declare(strict_types=1);

namespace FrontendPrizeDraw;

/**
 * A small PDF writer for reports: A4 portrait, text, lines and filled rectangles. Coordinates are in points from the
 * top left corner of the page. No external library is needed, the PDF is created on the server.
 *
 * Fonts: Liberation Sans (assets/fonts, SIL Open Font License) is embedded with only the characters used in the
 * document, so Latin (also Central and Eastern European), Greek and Cyrillic text works. Without the font files the
 * standard fonts Helvetica and Helvetica-Bold are used (Windows-1252: Western European characters, others become "?").
 */
final class PdfDocument
{
    public const WIDTH = 595.28; // A4 in points
    public const HEIGHT = 841.89;

    /** Widths of the characters in 1/1000 of the font size (Adobe font metrics, WinAnsiEncoding) */
    private const WIDTHS = [
        'regular' => [ // byte 32 to 255
            278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
            556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
            1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
            667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
            333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
            556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 350,
            556, 350, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350,
            350, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 350, 500, 667,
            278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333,
            400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611,
            667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
            722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
            556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278,
            556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500,
        ],
        'bold' => [ // byte 32 to 255
            278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
            556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
            975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
            667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
            333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
            611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 350,
            556, 350, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 350, 611, 350,
            350, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 350, 500, 667,
            278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333,
            400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611,
            722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
            722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
            556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278,
            611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556,
        ],
    ];

    /** @var string[] content streams of the pages */
    private array $pages = [];

    private string $title;

    private bool $compress;

    /** page that setPage() chose, null = the last page */
    private ?int $current = null;

    /** @var array<string, TrueTypeFont> embedded fonts: regular and bold; empty: Helvetica */
    private array $fonts = [];

    /** @var array<string, array<int, int>> used glyphs per font: glyph id => unicode code point */
    private array $used = ['regular' => [], 'bold' => []];

    /** Font files shipped with the module */
    public const FONT_FILES = [
        'regular' => __DIR__ . '/../assets/fonts/LiberationSans-Regular.ttf',
        'bold' => __DIR__ . '/../assets/fonts/LiberationSans-Bold.ttf',
    ];

    /**
     * @param string $title document title (properties of the PDF)
     * @param bool $compress compress the page contents (false: readable, for tests)
     * @param array|false|null $fonts ['regular' => file, 'bold' => file]; null: the fonts of the module (FONT_FILES);
     *     false: the standard fonts Helvetica (Western European characters only)
     */
    public function __construct(string $title = '', bool $compress = true, array|false|null $fonts = null)
    {
        $this->title = $title;
        $this->compress = $compress && function_exists('gzcompress');
        $files = $fonts === false ? [] : ($fonts ?? self::FONT_FILES);
        if (isset($files['regular'], $files['bold']) && TrueTypeFont::isReadable($files['regular']) && TrueTypeFont::isReadable($files['bold'])) {
            try {
                $this->fonts = ['regular' => new TrueTypeFont($files['regular']), 'bold' => new TrueTypeFont($files['bold'])];
            } catch (\RuntimeException) {
                $this->fonts = []; // damaged font file: the standard fonts
            }
        }
    }

    /** Are the Unicode fonts embedded (all languages with Latin, Greek or Cyrillic letters)? */
    public function hasUnicodeFonts(): bool
    {
        return (bool)$this->fonts;
    }

    /**
     * Width of a text in points, with the font of this document
     * @param string $text UTF-8
     * @param float $size
     * @param bool $bold
     * @return float
     */
    public function width(string $text, float $size, bool $bold = false): float
    {
        if (!$this->fonts) {
            return self::textWidth($text, $size, $bold);
        }
        $font = $this->fonts[$bold ? 'bold' : 'regular'];
        $sum = 0.0;
        foreach (mb_str_split(str_replace(["\r", "\n"], ['', ' '], $text)) as $char) {
            $sum += $font->advance($font->glyph(mb_ord($char)));
        }
        return $sum * $size / 1000;
    }

    /**
     * Break a text into lines that fit into a width, with the font of this document
     * @param string $text UTF-8, line breaks are kept
     * @param float $width points
     * @param float $size
     * @param bool $bold
     * @return string[]
     */
    public function lines(string $text, float $width, float $size, bool $bold = false): array
    {
        return self::breakLines($text, $width, fn(string $line) => $this->width($line, $size, $bold));
    }

    /**
     * Start a new page; the following drawing goes to this page
     * @return int number of the page (1 = first)
     */
    public function addPage(): int
    {
        $this->pages[] = '';
        return count($this->pages);
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /**
     * Draw on a certain page (e.g. the footer with the number of pages at the end)
     * @param int $page 1 = first page
     * @return void
     */
    public function setPage(int $page): void
    {
        if (!isset($this->pages[$page - 1])) {
            throw new \InvalidArgumentException('No page ' . $page);
        }
        $this->current = $page - 1;
    }

    private function append(string $operators): void
    {
        if (!$this->pages) {
            $this->addPage();
        }
        $index = $this->current ?? count($this->pages) - 1;
        $this->pages[$index] .= $operators . "\n";
    }

    /** Back to the last page after setPage() */
    public function resetPage(): void
    {
        $this->current = null;
    }

    /**
     * UTF-8 to Windows-1252 (the encoding of the standard fonts)
     * @param string $text
     * @return string
     */
    public static function encode(string $text): string
    {
        $text = str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);
        $converted = @mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        return is_string($converted) ? $converted : preg_replace('/[^\x20-\x7E]/', '?', $text);
    }

    /**
     * Width of a text in points
     * @param string $text UTF-8
     * @param float $size font size
     * @param bool $bold
     * @return float
     */
    public static function textWidth(string $text, float $size, bool $bold = false): float
    {
        $widths = self::WIDTHS[$bold ? 'bold' : 'regular'];
        $sum = 0;
        $encoded = self::encode($text);
        for ($i = 0, $n = strlen($encoded); $i < $n; $i++) {
            $byte = ord($encoded[$i]);
            $sum += $byte >= 32 ? $widths[$byte - 32] : 0;
        }
        return $sum * $size / 1000;
    }

    /**
     * Break a text into lines that fit into a width (at spaces; a word that is too long is cut)
     * @param string $text UTF-8, line breaks are kept
     * @param float $width points
     * @param float $size
     * @param bool $bold
     * @return string[]
     */
    public static function wrap(string $text, float $width, float $size, bool $bold = false): array
    {
        return self::breakLines($text, $width, fn(string $line) => self::textWidth($line, $size, $bold));
    }

    /**
     * @param string $text
     * @param float $width
     * @param callable $measure width of a text in points
     * @return string[]
     */
    private static function breakLines(string $text, float $width, callable $measure): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($text)) as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $candidate = $line === '' ? $word : $line . ' ' . $word;
                if ($measure($candidate) <= $width) {
                    $line = $candidate;
                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                // a single word longer than the line
                while ($measure($word) > $width && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word) - 1;
                    while ($cut > 1 && $measure(mb_substr($word, 0, $cut)) > $width) {
                        $cut--;
                    }
                    $lines[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $line = $word;
            }
            $lines[] = $line;
        }
        return $lines ?: [''];
    }

    /**
     * Write a line of text
     * @param float $x left edge (align left), right edge (align right) or center (align center)
     * @param float $y baseline, from the top of the page
     * @param string $text UTF-8
     * @param float $size
     * @param bool $bold
     * @param array $color RGB 0 to 1
     * @param string $align left, right or center
     * @return void
     */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, array $color = [0, 0, 0], string $align = 'left'): void
    {
        if ($align !== 'left') {
            $width = $this->width($text, $size, $bold);
            $x -= $align === 'right' ? $width : $width / 2;
        }
        $text = str_replace(["\r", "\n"], ['', ' '], $text);
        if ($this->fonts) {
            // glyph ids as hex (Identity-H), the glyphs are remembered for the subset and the text extraction
            $style = $bold ? 'bold' : 'regular';
            $font = $this->fonts[$style];
            $string = '<';
            foreach (mb_str_split($text) as $char) {
                $code = mb_ord($char);
                $glyph = $font->glyph($code);
                if ($glyph) {
                    $this->used[$style][$glyph] = $code;
                }
                $string .= sprintf('%04X', $glyph);
            }
            $string .= '>';
        } else {
            $string = '(' . strtr(self::encode($text), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ')';
        }
        $this->append(sprintf('BT %s rg /%s %s Tf %s %s Td %s Tj ET',
            self::color($color), $bold ? 'F2' : 'F1', self::num($size), self::num($x), self::num(self::HEIGHT - $y), $string));
    }

    /**
     * Filled rectangle
     * @param float $x
     * @param float $y top edge
     * @param float $width
     * @param float $height
     * @param array $color RGB 0 to 1
     * @return void
     */
    public function rect(float $x, float $y, float $width, float $height, array $color): void
    {
        $this->append(sprintf('%s rg %s %s %s %s re f', self::color($color),
            self::num($x), self::num(self::HEIGHT - $y - $height), self::num($width), self::num($height)));
    }

    /**
     * Line
     * @param float $x1
     * @param float $y1
     * @param float $x2
     * @param float $y2
     * @param array $color RGB 0 to 1
     * @param float $width line width
     * @return void
     */
    public function line(float $x1, float $y1, float $x2, float $y2, array $color = [0, 0, 0], float $width = 0.5): void
    {
        $this->append(sprintf('%s RG %s w %s %s m %s %s l S', self::color($color), self::num($width),
            self::num($x1), self::num(self::HEIGHT - $y1), self::num($x2), self::num(self::HEIGHT - $y2)));
    }

    /**
     * The complete PDF file
     * @return string
     */
    public function output(): string
    {
        if (!$this->pages) {
            $this->addPage();
        }
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        // 2 = pages, 3 and 4 = fonts, 5 = info, then content and page objects
        if (!$this->fonts) {
            $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
            $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        }
        $title = '<FEFF' . strtoupper(bin2hex(mb_convert_encoding($this->title, 'UTF-16BE', 'UTF-8'))) . '>'; // any characters
        $objects[5] = '<< /Title ' . $title . ' /Producer (FrontendPrizeDraw) /CreationDate (D:' . date('YmdHis') . ') >>';
        $kids = [];
        $next = 6;
        foreach ($this->pages as $content) {
            $stream = $this->compress ? gzcompress($content) : $content;
            $filter = $this->compress ? ' /Filter /FlateDecode' : '';
            $objects[$next] = '<< /Length ' . strlen($stream) . $filter . " >>\nstream\n" . $stream . "\nendstream";
            $objects[$next + 1] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::num(self::WIDTH) . ' ' . self::num(self::HEIGHT) . ']'
                . ' /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $next . ' 0 R >>';
            $kids[] = ($next + 1) . ' 0 R';
            $next += 2;
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        if ($this->fonts) {
            foreach (['regular' => 3, 'bold' => 4] as $style => $number) {
                $objects[$number] = $this->fontObjects($style, $objects, $next);
            }
        }
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return $pdf;
    }

    /**
     * Objects of an embedded font (Type0 with a TrueType subset): descendant font, descriptor, font file, ToUnicode
     * @param string $style regular or bold
     * @param array $objects the objects so far, the new ones are added
     * @param int $next next free object number, moved on
     * @return string the Type0 font dictionary
     */
    private function fontObjects(string $style, array &$objects, int &$next): string
    {
        $font = $this->fonts[$style];
        $used = $this->used[$style];
        ksort($used);
        $tag = $style === 'bold' ? 'FPDAAB' : 'FPDAAA'; // subset tag (6 capital letters)
        $name = $tag . '+' . $font->postScriptName;

        $file = $font->subset(array_keys($used));
        $data = $this->compress ? gzcompress($file) : $file;
        $fileNumber = $next++;
        $objects[$fileNumber] = '<< /Length ' . strlen($data) . ' /Length1 ' . strlen($file) . ($this->compress ? ' /Filter /FlateDecode' : '')
            . " >>\nstream\n" . $data . "\nendstream";

        $bbox = implode(' ', array_map(fn($v) => $font->scale($v), $font->bbox));
        $descriptor = $next++;
        $objects[$descriptor] = '<< /Type /FontDescriptor /FontName /' . $name . ' /Flags 32 /FontBBox [' . $bbox . ']'
            . ' /ItalicAngle 0 /Ascent ' . $font->scale($font->ascent) . ' /Descent ' . $font->scale($font->descent)
            . ' /CapHeight ' . $font->scale($font->capHeight) . ' /StemV ' . ($style === 'bold' ? 120 : 80) . ' /FontFile2 ' . $fileNumber . ' 0 R >>';

        $widths = '';
        foreach (array_keys($used) as $glyph) {
            $widths .= $glyph . ' [' . self::num($font->advance($glyph)) . '] ';
        }
        $cid = $next++;
        $objects[$cid] = '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /' . $name
            . ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor ' . $descriptor . ' 0 R'
            . ' /DW ' . self::num($font->advance(0)) . ' /W [' . trim($widths) . '] /CIDToGIDMap /Identity >>';

        // ToUnicode: copy and search the text in the PDF viewer
        $map = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk($used, 100, true) as $chunk) {
            $map .= count($chunk) . " beginbfchar\n";
            foreach ($chunk as $glyph => $code) {
                $map .= sprintf('<%04X> <%s>', $glyph, strtoupper(bin2hex(mb_convert_encoding(mb_chr($code), 'UTF-16BE', 'UTF-8')))) . "\n";
            }
            $map .= "endbfchar\n";
        }
        $map .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
        $unicode = $next++;
        $mapData = $this->compress ? gzcompress($map) : $map;
        $objects[$unicode] = '<< /Length ' . strlen($mapData) . ($this->compress ? ' /Filter /FlateDecode' : '') . " >>\nstream\n" . $mapData . "\nendstream";

        return '<< /Type /Font /Subtype /Type0 /BaseFont /' . $name . ' /Encoding /Identity-H /DescendantFonts [' . $cid . ' 0 R]'
            . ' /ToUnicode ' . $unicode . ' 0 R >>';
    }

    private static function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') ?: '0';
    }

    private static function color(array $rgb): string
    {
        return implode(' ', array_map(fn($c) => self::num((float)$c), array_pad(array_slice($rgb, 0, 3), 3, 0)));
    }
}
