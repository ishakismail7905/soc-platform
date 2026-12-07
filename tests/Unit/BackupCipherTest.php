<?php

namespace Tests\Unit;

use App\Support\BackupCipher;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class BackupCipherTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'soc');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    #[DataProvider('sizes')]
    public function test_decrypts_what_it_encrypted(int $size): void
    {
        $plain = $size === 0 ? '' : random_bytes($size);
        // Uneven pieces, as they come from mysqldump.
        $this->cipher()->encrypt($plain === '' ? [] : str_split($plain, 70_001), $this->file);

        $this->assertSame(hash('sha256', $plain), hash('sha256', implode('', iterator_to_array($this->cipher()->decrypt($this->file), false))));
    }

    public static function sizes(): array
    {
        return [[0], [1], [15], [16], [17], [1_048_575], [1_048_576], [1_048_577], [3_000_000]];
    }

    public function test_file_is_unreadable_and_different_each_time(): void
    {
        $this->cipher()->encrypt([str_repeat('CLIENT A SECRET ', 1000)], $this->file);
        $first = file_get_contents($this->file);
        $this->cipher()->encrypt([str_repeat('CLIENT A SECRET ', 1000)], $this->file);

        $this->assertStringNotContainsString('SECRET', $first);
        $this->assertNotSame($first, file_get_contents($this->file));
    }

    public function test_changed_shortened_or_foreign_files_are_refused_before_anything_is_decrypted(): void
    {
        $this->cipher()->encrypt([str_repeat('x', 5000)], $this->file);
        $good = file_get_contents($this->file);
        $flipped = $good;
        $flipped[100] = chr(ord($flipped[100]) ^ 1);

        foreach ([$flipped, substr($good, 0, -1), substr($good, 0, 40), '', 'not a backup at all, but long enough to hold a header and a mac ......'] as $bad) {
            file_put_contents($this->file, $bad);
            $this->assertRefused($this->cipher());
        }
        file_put_contents($this->file, $good);
        $this->assertRefused(new BackupCipher(base64_encode(random_bytes(32))));
    }

    public function test_weak_or_missing_key_is_refused(): void
    {
        foreach ([null, '', 'short', base64_encode(random_bytes(16)), '*not base64*'] as $key) {
            try {
                new BackupCipher($key);
                $this->fail('Accepted a bad key');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('BACKUP_KEY', $e->getMessage());
            }
        }
    }

    private function assertRefused(BackupCipher $cipher): void
    {
        $pieces = 0;
        try {
            foreach ($cipher->decrypt($this->file) as $piece) {
                $pieces++;
            }
            $this->fail('A damaged file was decrypted');
        } catch (RuntimeException) {
            $this->assertSame(0, $pieces);
        }
    }

    private function cipher(): BackupCipher
    {
        return new BackupCipher('AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=');
    }
}
