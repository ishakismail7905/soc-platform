<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The CSP allows no inline script or style, so such code in a view silently stops working on staging
 * while development (CSP off) still looks fine. This fails the build instead.
 */
class InlineCodeTest extends TestCase
{
    public function test_no_view_has_inline_code(): void
    {
        $found = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            // The PDF template is rendered by dompdf and never sent to a browser.
            if ($file->getRelativePathname() !== 'reports/pdf.blade.php') {
                foreach ($this->inlineCode($file->getContents()) as $code) {
                    $found[] = $file->getRelativePathname().': '.$code;
                }
            }
        }

        $this->assertSame([], $found);
    }

    public function test_the_check_recognises_inline_code(): void
    {
        foreach (['<script>alert(1)</script>', '<SCRIPT type="module">x</SCRIPT>', '<style>a{}</style>', '<p style="color:red">', "<a\n  onclick=\"x()\">",
            '<a href="javascript:x()">', '<img src=x onerror=x>'] as $bad) {
            $this->assertNotSame([], $this->inlineCode($bad), $bad);
        }
        foreach (['<script type="application/json" id="x">{}</script>', '<script src="/a.js"></script>', '<p class="style">Based on = this</p>'] as $good) {
            $this->assertSame([], $this->inlineCode($good), $good);
        }
    }

    /** @return list<string> */
    private function inlineCode(string $blade): array
    {
        $html = preg_replace('/\{\{--.*?--\}\}/s', '', $blade);
        preg_match_all('~<script(?![^>]*\b(?:src=|type="application/json"))[^>]*>|<style\b|<[a-z][^<>]*\s(?:style|on[a-z]+)\s*=|javascript:~i', $html, $matches);

        return $matches[0];
    }
}
