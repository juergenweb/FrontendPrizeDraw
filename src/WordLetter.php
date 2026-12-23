<?php
declare(strict_types=1);

namespace FrontendPrizeDraw;

/**
 * A simple letter as Word file (.docx, Office Open XML) without an external library:
 * logo and sender on the right, the address of the recipient in the address field of DIN 5008 (form B, window
 * envelopes DL and C5/6), place and date, subject, text with an optional highlighted paragraph and closing.
 * Needs the PHP extension zip (ZipArchive).
 */
class WordLetter
{
    /** Width of A4 and the margins in twips (1 cm = 567 twips) */
    protected const PAGE_WIDTH = 11906;
    protected const PAGE_HEIGHT = 16838;
    protected const MARGIN = 1418; // 2.5 cm

    /** Top margin of the page (twips) */
    protected const TOP = 1134; // 2 cm

    /** Address field of DIN 5008 form B for window envelopes (twips, from the edge of the page; left: the margin) */
    protected const FIELD_TOP = 2552; // 45 mm
    protected const FIELD_WIDTH = 4819; // 85 mm
    protected const FIELD_HEIGHT = 2552; // 45 mm

    /** Largest size of the logo in EMU (1 cm = 360000 EMU) */
    protected const LOGO_MAX_WIDTH = 1800000; // 5 cm
    protected const LOGO_MAX_HEIGHT = 792000; // 2.2 cm (the first row up to the address field is 2.5 cm high)

    /**
     * Can Word files be created (PHP extension zip)?
     * @return bool
     */
    public static function available(): bool
    {
        return class_exists(\ZipArchive::class);
    }

    /**
     * Build the Word file
     * @param array $letter keys: sender (lines), address (lines), date (line, e.g. "Linz, 23.12.2026"), subject,
     *   body (paragraphs separated by an empty line), closing (lines), logo (path of a PNG, JPEG or GIF file, optional),
     *   title (document title, optional), language (e.g. de-AT, optional), highlight (a paragraph of the text that is
     *   shown in a box, e.g. the prize), web (web address shown with the contact details if the sender has
     *   none, e.g. "www.beispiel.at"), highlightLabel (small text above it), highlightText (more about it, e.g. the
     *   description of the prize: plain text, paragraphs separated by an empty line; in the box below the highlighted
     *   paragraph, or as normal text after the paragraph that contains it), returnAddress (one line above the address,
     *   default: from the sender)
     * @return string content of the .docx file
     * @throws \RuntimeException without the PHP extension zip or if the file cannot be written
     */
    public static function build(array $letter): string
    {
        if (!self::available()) {
            throw new \RuntimeException('The PHP extension zip is needed for Word files.');
        }
        $logo = self::logo((string)($letter['logo'] ?? ''));
        $file = tempnam(sys_get_temp_dir(), 'fpd');
        $zip = new \ZipArchive();
        if ($file === false || $zip->open($file, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The Word file could not be created.');
        }
        try {
            $zip->addFromString('[Content_Types].xml', self::contentTypes($logo));
            $zip->addFromString('_rels/.rels', self::rootRels());
            $zip->addFromString('docProps/core.xml', self::core((string)($letter['title'] ?? $letter['subject'] ?? '')));
            $zip->addFromString('word/document.xml', self::document($letter, $logo));
            $zip->addFromString('word/styles.xml', self::styles((string)($letter['language'] ?? '')));
            $zip->addFromString('word/_rels/document.xml.rels', self::documentRels($logo));
            if ($logo) {
                $zip->addFile($logo['path'], 'word/media/logo.' . $logo['extension']);
            }
            $zip->close();
            $content = (string)file_get_contents($file);
        } finally {
            @unlink($file);
        }
        return $content;
    }

    /**
     * Data of the logo: path, extension and size in EMU, null without a usable image
     * @param string $path
     * @return array|null
     */
    protected static function logo(string $path): ?array
    {
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return null;
        }
        $size = @getimagesize($path);
        $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpeg', IMAGETYPE_GIF => 'gif'];
        if (!$size || !isset($types[$size[2]]) || $size[0] < 1 || $size[1] < 1) {
            return null;
        }
        // as large as possible inside the box, the proportions stay
        $scale = min(self::LOGO_MAX_WIDTH / $size[0], self::LOGO_MAX_HEIGHT / $size[1]);
        return [
            'path' => $path,
            'extension' => $types[$size[2]],
            'width' => (int)round($size[0] * $scale),
            'height' => (int)round($size[1] * $scale),
        ];
    }

    /**
     * Text for XML: escaped, without control characters
     * @param string $text
     * @return string
     */
    protected static function xml(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '';
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * A paragraph; the lines of the text are separated by line breaks
     * @param string $text
     * @param array $options align (left, right), bold, size (half points), color, after (space after, twips)
     * @return string
     */
    protected static function paragraph(string $text, array $options = []): string
    {
        // the order of the elements is fixed by the schema: framePr, spacing, jc
        $pPr = (string)($options['frame'] ?? '');
        if (isset($options['after']) || isset($options['before'])) {
            $pPr .= '<w:spacing' . (isset($options['before']) ? ' w:before="' . (int)$options['before'] . '"' : '')
                . ' w:after="' . (int)($options['after'] ?? 0) . '"/>';
        }
        if (($options['align'] ?? '') === 'right') {
            $pPr .= '<w:jc w:val="right"/>';
        }
        $rPr = '';
        if (!empty($options['bold'])) {
            $rPr .= '<w:b/>';
        }
        if (!empty($options['underline'])) {
            $rPr .= '<w:u w:val="single"/>';
        }
        if (!empty($options['color'])) {
            $rPr .= '<w:color w:val="' . preg_replace('/[^0-9A-Fa-f]/', '', (string)$options['color']) . '"/>';
        }
        if (!empty($options['size'])) {
            $rPr .= '<w:sz w:val="' . (int)$options['size'] . '"/><w:szCs w:val="' . (int)$options['size'] . '"/>';
        }
        $runs = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $runs[] = '<w:t xml:space="preserve">' . self::xml($line) . '</w:t>';
        }
        $content = $runs ? '<w:r>' . ($rPr !== '' ? '<w:rPr>' . $rPr . '</w:rPr>' : '') . implode('<w:br/>', $runs) . '</w:r>' : '';
        return '<w:p>' . ($pPr !== '' ? '<w:pPr>' . $pPr . '</w:pPr>' : '') . $content . '</w:p>';
    }

    /**
     * Return address in one line from the sender: name and address, without email address, phone and web address
     * @param string $sender
     * @return string e.g. "Gewinnspiel GmbH · Musterweg 2 · 4020 Linz"
     */
    public static function returnAddress(string $sender): string
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/u', $sender) ?: []), fn($line) => $line !== ''
            && !self::isContact($line));
        return implode(' · ', array_slice(array_values($lines), 0, 4));
    }

    /**
     * Is a line of the sender a contact detail (email address, phone or web address)?
     * @param string $line
     * @return bool
     */
    public static function isContact(string $line): bool
    {
        $line = trim($line);
        return self::isWebAddress($line)
            || (bool)preg_match('/@|^(tel|telefon|phone|fax|mobil|e-?mail|web)\b|^\+?[\d\s\/()-]{6,}$/iu', $line);
    }

    /**
     * Is a line of the sender a web address (e.g. "https://beispiel.at", "www.beispiel.at", "beispiel.at" or "Web: ...")?
     * @param string $line
     * @return bool
     */
    public static function isWebAddress(string $line): bool
    {
        $line = trim($line);
        return (bool)preg_match('#https?:|www\.|^(web|website|homepage|internet)\b#iu', $line)
            || (!str_contains($line, '@') && (bool)preg_match('#^([\p{L}\d-]+\.)+\p{L}{2,}(/\S*)?$#u', $line));
    }

    /**
     * The prize in a box: centered, bold and large, with a small label above and more about it (e.g. the description)
     * below in normal size
     * @param string $text
     * @param string $label
     * @param array $details paragraphs below the highlighted text
     * @return string
     */
    protected static function highlight(string $text, string $label, array $details = []): string
    {
        $border = '<w:pBdr>' . implode('', array_map(fn($side) => '<w:' . $side . ' w:val="single" w:sz="6" w:space="8" w:color="98B43A"/>', ['top', 'left', 'bottom', 'right'])) . '</w:pBdr>';
        $box = $border . '<w:shd w:val="clear" w:color="auto" w:fill="F3F7E6"/>';
        $place = '<w:ind w:left="851" w:right="851"/><w:jc w:val="center"/>';
        $out = '';
        if ($label !== '') {
            $out .= '<w:p><w:pPr>' . $box . '<w:spacing w:before="240" w:after="60"/>' . $place . '</w:pPr><w:r><w:rPr><w:caps/><w:color w:val="5E7A1E"/><w:sz w:val="17"/><w:szCs w:val="17"/></w:rPr><w:t xml:space="preserve">' . self::xml($label) . '</w:t></w:r></w:p>';
        }
        $runs = array_map(fn($line) => '<w:t xml:space="preserve">' . self::xml($line) . '</w:t>', preg_split('/\R/u', $text) ?: []);
        $out .= '<w:p><w:pPr>' . $box . '<w:spacing w:before="' . ($label !== '' ? 0 : 240) . '" w:after="' . ($details ? 120 : 320) . '"/>' . $place . '</w:pPr><w:r><w:rPr><w:b/><w:sz w:val="34"/><w:szCs w:val="34"/></w:rPr>'
            . implode('<w:br/>', $runs) . '</w:r></w:p>';
        foreach (array_values($details) as $i => $detail) {
            $lines = array_map(fn($line) => '<w:t xml:space="preserve">' . self::xml($line) . '</w:t>', preg_split('/\R/u', $detail) ?: []);
            $out .= '<w:p><w:pPr>' . $box . '<w:spacing w:before="0" w:after="' . ($i === count($details) - 1 ? 320 : 100) . '"/>' . $place . '</w:pPr><w:r><w:rPr><w:color w:val="444444"/><w:sz w:val="20"/><w:szCs w:val="20"/></w:rPr>'
                . implode('<w:br/>', $lines) . '</w:r></w:p>';
        }
        return $out;
    }

    /**
     * The text of the letter as paragraphs (separated by an empty line)
     * @param string $text
     * @return array
     */
    protected static function paragraphs(string $text): array
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/u', $text) ?: []), fn($part) => $part !== ''));
    }

    /**
     * word/document.xml
     * @param array $letter
     * @param array|null $logo
     * @return string
     */
    protected static function document(array $letter, ?array $logo): string
    {
        $body = '';
        // a table without borders with rows of exact height (Word and LibreOffice place it the same way; frames are
        // placed differently by Word): row 1 from the top margin (2 cm) to 45 mm: the logo on the left, name and address
        // of the sender on the right;
        // row 2 = address field of DIN 5008 form B for window envelopes (DL, C5/6): 45 mm from the top, 85 x 45 mm,
        // 25 mm from the left, the return address small at the bottom of the first 17.7 mm and the address below it;
        // the contact details of the sender on the right of the address field
        $logoXml = '';
        if ($logo) {
            $logoXml = '<w:r><w:drawing>'
                . '<wp:inline distT="0" distB="0" distL="0" distR="0">'
                . '<wp:extent cx="' . $logo['width'] . '" cy="' . $logo['height'] . '"/>'
                . '<wp:docPr id="1" name="Logo"/>'
                . '<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>'
                . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>'
                . '<pic:nvPicPr><pic:cNvPr id="0" name="logo.' . $logo['extension'] . '"/><pic:cNvPicPr/></pic:nvPicPr>'
                . '<pic:blipFill><a:blip r:embed="rIdLogo"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
                . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $logo['width'] . '" cy="' . $logo['height'] . '"/></a:xfrm>'
                . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
                . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
        }
        $sender = trim((string)($letter['sender'] ?? ''));
        $return = trim((string)($letter['returnAddress'] ?? self::returnAddress($sender)));
        // sender: name and address next to the logo, contact details (email, phone, web) next to the address field
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $sender) ?: []), fn($line) => $line !== ''));
        $postal = implode("\n", array_filter($lines, fn($line) => !self::isContact($line)));
        $contactLines = array_values(array_filter($lines, fn($line) => self::isContact($line)));
        // the web address of the website, if the sender has none: after the email address
        $web = trim((string)($letter['web'] ?? ''));
        if ($web !== '' && !array_filter($contactLines, fn($line) => self::isWebAddress($line))) {
            $at = 0;
            foreach ($contactLines as $i => $line) {
                if (str_contains($line, '@')) {
                    $at = $i + 1;
                }
            }
            array_splice($contactLines, $at ?: count($contactLines), 0, [$web]);
        }
        $contact = implode("\n", $contactLines);
        $textWidth = self::PAGE_WIDTH - 2 * self::MARGIN;
        $right = $textWidth - self::FIELD_WIDTH;
        $cell = fn(int $width, string $content) => '<w:tc><w:tcPr><w:tcW w:w="' . $width . '" w:type="dxa"/><w:vAlign w:val="top"/></w:tcPr>'
            . ($content !== '' ? $content : '<w:p/>') . '</w:tc>';
        $row = fn(int $height, string $cells) => '<w:tr><w:trPr><w:cantSplit/><w:trHeight w:val="' . $height . '" w:hRule="exact"/></w:trPr>' . $cells . '</w:tr>';
        $none = fn(string $side) => '<w:' . $side . ' w:val="nil"/>';
        $body .= '<w:tbl><w:tblPr><w:tblW w:w="' . $textWidth . '" w:type="dxa"/><w:tblInd w:w="0" w:type="dxa"/>'
            . '<w:tblBorders>' . implode('', array_map($none, ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])) . '</w:tblBorders>'
            . '<w:tblLayout w:type="fixed"/>'
            . '<w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="0" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="0" w:type="dxa"/></w:tblCellMar>'
            . '<w:tblLook w:val="0000"/></w:tblPr>'
            . '<w:tblGrid><w:gridCol w:w="' . self::FIELD_WIDTH . '"/><w:gridCol w:w="' . $right . '"/></w:tblGrid>'
            . $row(self::FIELD_TOP - self::TOP, $cell(self::FIELD_WIDTH, $logoXml !== '' ? '<w:p><w:pPr><w:spacing w:after="0"/></w:pPr>' . $logoXml . '</w:p>' : '')
                . $cell($right, $postal !== '' ? self::paragraph($postal, ['align' => 'right', 'size' => 20, 'color' => '333333', 'before' => 300, 'after' => 0]) : ''))
            . $row(self::FIELD_HEIGHT, $cell(self::FIELD_WIDTH,
                    self::paragraph($return, ['size' => 14, 'color' => '555555', 'underline' => $return !== '', 'before' => 730, 'after' => 110])
                    . self::paragraph(trim((string)($letter['address'] ?? '')), ['after' => 0]))
                . $cell($right, $contact !== '' ? self::paragraph($contact, ['align' => 'right', 'size' => 18, 'color' => '555555', 'before' => 240, 'after' => 0]) : ''))
            . '</w:tbl>';

        if (trim((string)($letter['date'] ?? '')) !== '') {
            $body .= self::paragraph(trim((string)$letter['date']), ['align' => 'right', 'before' => 360, 'after' => 480]);
        }
        if (trim((string)($letter['subject'] ?? '')) !== '') {
            $body .= self::paragraph(trim((string)$letter['subject']), ['bold' => true, 'after' => 360]);
        }
        $highlight = trim((string)($letter['highlight'] ?? ''));
        $details = self::paragraphs((string)($letter['highlightText'] ?? ''));
        foreach (self::paragraphs((string)($letter['body'] ?? '')) as $part) {
            if ($highlight !== '' && $part === $highlight) {
                $body .= self::highlight($part, trim((string)($letter['highlightLabel'] ?? '')), $details);
                $details = [];
                continue;
            }
            $body .= self::paragraph($part, ['after' => 200]);
            if ($details && $highlight !== '' && mb_strpos($part, $highlight) !== false) {
                // not alone in a paragraph: the details as normal text after it
                foreach ($details as $detail) {
                    $body .= self::paragraph($detail, ['after' => 200]);
                }
                $details = [];
            }
        }
        $closing = trim((string)($letter['closing'] ?? ''));
        if ($closing !== '') {
            $body .= '<w:p><w:pPr><w:spacing w:after="0"/></w:pPr></w:p>' . self::paragraph($closing, ['after' => 0]);
        }
        $body .= '<w:sectPr><w:pgSz w:w="' . self::PAGE_WIDTH . '" w:h="' . self::PAGE_HEIGHT . '"/>'
            . '<w:pgMar w:top="' . self::TOP . '" w:right="' . self::MARGIN . '" w:bottom="1134" w:left="' . self::MARGIN . '" w:header="709" w:footer="709" w:gutter="0"/></w:sectPr>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<w:body>' . $body . '</w:body></w:document>';
    }

    /**
     * word/styles.xml: font and size of the whole letter
     * @param string $language e.g. de-AT, for the spell check of Word (empty: the language of Word)
     * @return string
     */
    protected static function styles(string $language = ''): string
    {
        $language = preg_replace('/[^A-Za-z-]/', '', $language);
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:eastAsia="Arial" w:cs="Arial"/>'
            . '<w:sz w:val="22"/><w:szCs w:val="22"/>' . ($language !== '' ? '<w:lang w:val="' . $language . '"/>' : '') . '</w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="0" w:line="276" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . '</w:styles>';
    }

    /**
     * [Content_Types].xml
     * @param array|null $logo
     * @return string
     */
    protected static function contentTypes(?array $logo): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . ($logo ? '<Default Extension="' . $logo['extension'] . '" ContentType="image/' . $logo['extension'] . '"/>' : '')
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '</Types>';
    }

    /**
     * _rels/.rels
     * @return string
     */
    protected static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '</Relationships>';
    }

    /**
     * word/_rels/document.xml.rels
     * @param array|null $logo
     * @return string
     */
    protected static function documentRels(?array $logo): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . ($logo ? '<Relationship Id="rIdLogo" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/logo.' . $logo['extension'] . '"/>' : '')
            . '</Relationships>';
    }

    /**
     * docProps/core.xml: title of the document
     * @param string $title
     * @return string
     */
    protected static function core(string $title): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/"'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::xml($title) . '</dc:title>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created>'
            . '</cp:coreProperties>';
    }
}
