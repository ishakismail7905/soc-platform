<?php

namespace Tests\Support;

/**
 * Reads the text out of a PDF made by dompdf, so a test can check the file itself and not only the
 * HTML it was made from. Page streams are zlib-compressed; the text in them is UTF-16BE strings.
 */
trait ReadsPdf
{
    /** The page text, one line per text run, with the document info (title and so on) at the end. */
    protected function pdfText(string $pdf): string
    {
        $this->assertStringStartsWith('%PDF-', $pdf);
        $text = '';

        // dompdf writes plain \n here. Allowing \r too would cut off compressed data that ends in that byte.
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $streams);
        foreach ($streams[1] as $stream) {
            $content = @gzuncompress($stream);
            $content = $content === false ? $stream : $content;
            if (! str_contains($content, ' Tf')) {
                continue; // a font or a character map, not a page
            }
            $text .= $this->pdfStrings($content);
        }

        $outside = preg_replace('/stream\n.*?\nendstream/s', '', $pdf);

        return $text.$this->pdfStrings($outside);
    }

    private function pdfStrings(string $content): string
    {
        $out = '';
        preg_match_all('/\(((?:[^\\\\()]|\\\\.)*)\)/s', $content, $strings);
        foreach ($strings[1] as $string) {
            $bytes = preg_replace_callback('/\\\\(.)/s', fn ($m) => match ($m[1]) {
                'r' => "\r", 'n' => "\n", 't' => "\t", default => $m[1],
            }, $string);
            $utf16 = strlen($bytes) % 2 === 0 && str_contains($bytes, "\0");
            $out .= ($utf16 ? mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE') : $bytes)."\n";
        }

        return $out;
    }
}
