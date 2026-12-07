<?php

namespace App\Support;

use Generator;
use InvalidArgumentException;
use RuntimeException;

/**
 * Encrypts backup files with AES-256-CBC and an HMAC-SHA-256 over the whole file (encrypt-then-MAC).
 * Works in pieces, so a large database never has to fit in memory or be written unencrypted.
 * The key is BACKUP_KEY, not APP_KEY: whoever runs the website cannot read the backups.
 *
 * File: "SOCBACKUP1" | 16-byte IV | ciphertext | 32-byte HMAC of everything before it.
 */
final class BackupCipher
{
    private const MAGIC = 'SOCBACKUP1';

    private const BLOCK = 16;

    private const MAC = 32;

    private const PIECE = 1048576; // a multiple of BLOCK

    private string $encryptionKey;

    private string $macKey;

    public function __construct(#[\SensitiveParameter] ?string $base64Key)
    {
        $key = base64_decode((string) $base64Key, true);
        if ($key === false || strlen($key) !== 32) {
            throw new InvalidArgumentException('BACKUP_KEY must be 32 random bytes in base64 (openssl rand -base64 32).');
        }
        $this->encryptionKey = hash_hkdf('sha256', $key, 32, 'soc-backup-encryption');
        $this->macKey = hash_hkdf('sha256', $key, 32, 'soc-backup-mac');
    }

    /** @param  iterable<string>  $plain */
    public function encrypt(iterable $plain, string $path): void
    {
        $out = fopen($path, 'wb') ?: throw new RuntimeException("Cannot write {$path}.");
        $mac = hash_init('sha256', HASH_HMAC, $this->macKey);
        $write = function (string $bytes) use ($out, $mac) {
            if (fwrite($out, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('The backup could not be written. Is the disk full?');
            }
            hash_update($mac, $bytes);
        };

        try {
            $iv = random_bytes(self::BLOCK);
            $write(self::MAGIC.$iv);

            $buffer = '';
            foreach ($plain as $piece) {
                $buffer .= $piece;
                while (strlen($buffer) >= self::PIECE) {
                    // CBC across pieces: the last block of one is the IV of the next.
                    $cipher = $this->crypt('openssl_encrypt', substr($buffer, 0, self::PIECE), $iv, OPENSSL_ZERO_PADDING);
                    $iv = substr($cipher, -self::BLOCK);
                    $buffer = substr($buffer, self::PIECE);
                    $write($cipher);
                }
            }
            $write($this->crypt('openssl_encrypt', $buffer, $iv, 0)); // the last piece carries the padding

            $tag = hash_final($mac, true);
            if (fwrite($out, $tag) !== self::MAC || ! fflush($out)) {
                throw new RuntimeException('The backup could not be written. Is the disk full?');
            }
        } finally {
            fclose($out);
        }
    }

    /** The whole file is authenticated before the first piece is returned. @return Generator<string> */
    public function decrypt(string $path): Generator
    {
        $header = strlen(self::MAGIC) + self::BLOCK;
        $in = @fopen($path, 'rb') ?: throw new RuntimeException("Cannot read {$path}.");
        try {
            $size = fstat($in)['size'];
            $length = $size - $header - self::MAC;
            if ($length < self::BLOCK || $length % self::BLOCK !== 0) {
                throw new RuntimeException('Not a backup file, or it is damaged.');
            }

            $mac = hash_init('sha256', HASH_HMAC, $this->macKey);
            hash_update_stream($mac, $in, $size - self::MAC);
            if (! hash_equals(hash_final($mac, true), (string) stream_get_contents($in))) {
                throw new RuntimeException('The backup is damaged, was changed, or was made with another BACKUP_KEY.');
            }

            rewind($in);
            $start = stream_get_contents($in, $header);
            if (! str_starts_with($start, self::MAGIC)) {
                throw new RuntimeException('Not a backup file.');
            }
            $iv = substr($start, -self::BLOCK);

            while ($length > 0) {
                $cipher = stream_get_contents($in, min(self::PIECE, $length));
                $length -= strlen($cipher);
                $plain = $this->crypt('openssl_decrypt', $cipher, $iv, $length > 0 ? OPENSSL_ZERO_PADDING : 0);
                $iv = substr($cipher, -self::BLOCK);
                yield $plain;
            }
        } finally {
            fclose($in);
        }
    }

    private function crypt(string $function, string $data, string $iv, int $padding): string
    {
        $result = $function($data, 'aes-256-cbc', $this->encryptionKey, OPENSSL_RAW_DATA | $padding, $iv);

        return $result === false ? throw new RuntimeException('Encryption failed.') : $result;
    }
}
