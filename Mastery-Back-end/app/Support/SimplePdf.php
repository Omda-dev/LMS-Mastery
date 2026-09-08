<?php

namespace App\Support;

/**
 * Minimal dependency-free PDF writer for plain-text reports (A4, Courier).
 * Handles line wrapping and automatic pagination; not a general-purpose engine.
 */
class SimplePdf
{
    private const PAGE_WIDTH = 595;

    private const PAGE_HEIGHT = 842;

    private const MARGIN = 40;

    private const FONT_SIZE = 8.5;

    private const LEADING = 11.5;

    private const WRAP_CHARS = 118;

    private const LINES_PER_PAGE = 66;

    /** @var list<string> */
    private array $lines = [];

    public function line(string $text = ''): self
    {
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $text);

        foreach (explode("\n", $text) as $paragraph) {
            $paragraph = $this->toAscii($paragraph);

            if ($paragraph === '') {
                $this->lines[] = '';

                continue;
            }

            foreach (mb_str_split($paragraph, self::WRAP_CHARS) as $chunk) {
                $this->lines[] = $chunk;
            }
        }

        return $this;
    }

    public function rule(): self
    {
        return $this->line(str_repeat('-', self::WRAP_CHARS));
    }

    public function render(): string
    {
        $pages = array_chunk($this->lines ?: [''], self::LINES_PER_PAGE);
        $pageCount = count($pages);

        // Object layout: 1 catalog, 2 pages tree, 3 font, then a page + a
        // content object per rendered page.
        $pageObjectIds = range(4, 3 + $pageCount);
        $contentObjectIds = range(4 + $pageCount, 3 + 2 * $pageCount);

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['
            .implode(' ', array_map(fn ($id) => "{$id} 0 R", $pageObjectIds))
            ."] /Count {$pageCount} >>";
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>';

        foreach ($pages as $index => $pageLines) {
            $contentId = $contentObjectIds[$index];
            $objects[$pageObjectIds[$index]] = '<< /Type /Page /Parent 2 0 R'
                .' /MediaBox [0 0 '.self::PAGE_WIDTH.' '.self::PAGE_HEIGHT.']'
                .' /Resources << /Font << /F1 3 0 R >> >>'
                ." /Contents {$contentId} 0 R >>";

            $stream = "BT\n/F1 ".self::FONT_SIZE." Tf\n"
                .self::MARGIN.' '.(self::PAGE_HEIGHT - self::MARGIN)." Td\n"
                .self::LEADING." TL\n";

            foreach ($pageLines as $line) {
                $stream .= '('.$this->escape($line).") Tj T*\n";
            }

            $stream .= 'ET';

            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
        }

        return $this->assemble($objects);
    }

    /**
     * @param  array<int, string>  $objects
     */
    private function assemble(array $objects): string
    {
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;

        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($id = 1; $id < $count; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF";

        return $pdf;
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    private function toAscii(string $text): string
    {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

        return preg_replace('/[^\x20-\x7E]/', '?', $converted !== false ? $converted : $text);
    }
}
