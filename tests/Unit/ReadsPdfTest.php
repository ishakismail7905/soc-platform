<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsPdf;

/** The PDF reader used by the leak tests: text it cannot read is text it cannot check. */
class ReadsPdfTest extends TestCase
{
    use ReadsPdf;

    public function test_reads_a_page_whose_compressed_bytes_end_in_a_carriage_return(): void
    {
        for ($i = 0; $i < 20000; $i++) {
            $stream = gzcompress("BT /F1 12 Tf (CASE-{$i}) Tj ET");
            if (str_ends_with($stream, "\r")) {
                break;
            }
        }
        $this->assertStringEndsWith("\r", $stream);

        $this->assertStringContainsString("CASE-{$i}", $this->pdfText("%PDF-1.7\n1 0 obj\nstream\n{$stream}\nendstream\nendobj\n"));
    }
}
