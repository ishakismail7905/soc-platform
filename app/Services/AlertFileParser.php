<?php

namespace App\Services;

use App\Exceptions\InvalidAlertFile;
use App\Support\RawLog;
use Illuminate\Http\UploadedFile;

/**
 * Reads an uploaded CSV or JSON alert file into rows for AlertPayload::check.
 * It only reads; deciding what is a valid alert is AlertPayload's job.
 */
class AlertFileParser
{
    public const MAX_ROWS = 1000;

    public const REQUIRED_COLUMNS = ['source_tool', 'severity', 'title', 'event_type', 'asset', 'detected_at'];

    /**
     * @return list<array{line: int, data: array, raw: string}>
     *                                                          line: spreadsheet row number for CSV (header = row 1), position for JSON
     *
     * @throws InvalidAlertFile
     */
    public function parse(UploadedFile $file): array
    {
        $content = (string) file_get_contents($file->getRealPath());
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content); // Excel's UTF-8 byte order mark

        if (trim($content) === '') {
            throw new InvalidAlertFile('The file is empty.');
        }

        // MySQL refuses text that is not UTF-8, so a Windows-1252 file would fail half-way through.
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new InvalidAlertFile('The file must be saved as UTF-8 text. In Excel choose "CSV UTF-8 (Comma delimited)".');
        }

        $rows = strtolower($file->getClientOriginalExtension()) === 'json'
            ? $this->json($content)
            : $this->csv($content);

        if ($rows === []) {
            throw new InvalidAlertFile('The file has no alerts.');
        }

        return $rows;
    }

    private function csv(string $content): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $header = fgetcsv($stream, escape: '');
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header ?: []);
        $this->requireColumns($header);

        $rows = [];
        $line = 1;
        while (true) {
            $start = ftell($stream);
            $values = fgetcsv($stream, escape: '');
            if ($values === false) {
                break;
            }
            $line++;

            if ($values === [null]) {
                continue; // blank line
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new InvalidAlertFile('The file has more than 1,000 alerts. Split it into smaller files.');
            }

            // The raw log is the record exactly as it appears in the file.
            $raw = rtrim(substr($content, $start, ftell($stream) - $start), "\r\n");

            $data = count($values) === count($header)
                ? array_combine($header, $values)
                : ['_columns' => count($values)];

            $rows[] = ['line' => $line, 'data' => $data, 'raw' => $raw];
        }

        fclose($stream);

        return $rows;
    }

    private function json(string $content): array
    {
        try {
            $items = json_decode($content, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new InvalidAlertFile('The file is not valid JSON.');
        }

        if (! is_array($items) || ! array_is_list($items)) {
            throw new InvalidAlertFile('The JSON file must be a list of alerts: [ {...}, {...} ].');
        }
        if (count($items) > self::MAX_ROWS) {
            throw new InvalidAlertFile('The file has more than 1,000 alerts. Split it into smaller files.');
        }

        $rows = [];
        foreach ($items as $i => $item) {
            $isObject = is_array($item) && ! array_is_list($item);
            $raw = RawLog::encode($item);
            $rows[] = [
                'line' => $i + 1,
                'data' => match (true) {
                    ! $isObject => ['_not_object' => true],
                    $raw === null => ['_unencodable' => true],
                    default => $item,
                },
                'raw' => (string) $raw,
            ];
        }

        return $rows;
    }

    private function requireColumns(array $header): void
    {
        $missing = array_diff(self::REQUIRED_COLUMNS, $header);

        if ($missing !== []) {
            throw new InvalidAlertFile('The file is missing the column'.(count($missing) > 1 ? 's ' : ' ')
                .implode(', ', $missing).'. Download the template to see the expected header row.');
        }
    }
}
