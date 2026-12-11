<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Core\Exceptions\HttpException;
use App\Core\Str;

/**
 * RFC 4180 CSV reader/writer.
 *
 * - Detects the delimiter (comma, semicolon as written by Dutch/German Excel, tab).
 * - Strips a UTF-8 BOM and converts Windows-1252 input to UTF-8.
 * - Handles quoted fields containing delimiters, quotes and newlines.
 * - Writer neutralises spreadsheet formula injection (=, +, -, @ prefixes).
 */
final class CsvParser
{
    private const DELIMITERS = [',', ';', "\t"];
    private const FORMULA_PREFIXES = ['=', '+', '-', '@'];

    /**
     * @return array{headers: array<int, string>, rows: array<int, array<string, string>>, delimiter: string}
     */
    public function parse(string $content, int $maxRows = 5000): array
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        $content = Str::toUtf8($content);
        if (trim($content) === '') {
            throw new HttpException(422, 'empty_csv', 'The CSV file is empty.');
        }

        $delimiter = $this->detectDelimiter($content);
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new HttpException(500, 'csv_error', 'Could not open a temporary stream for CSV parsing.');
        }
        fwrite($stream, $content);
        rewind($stream);

        $headers = null;
        $rows = [];
        while (($record = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($record === [null] || $record === ['']) {
                continue; // blank line
            }
            if ($headers === null) {
                $headers = array_map(static fn ($h): string => Str::clean((string) $h), $record);
                if (count(array_filter($headers, static fn (string $h): bool => $h !== '')) === 0) {
                    throw new HttpException(422, 'invalid_csv', 'The first CSV line must contain column headers.');
                }
                continue;
            }
            if (count($rows) >= $maxRows) {
                fclose($stream);
                throw new HttpException(422, 'too_many_rows', sprintf('CSV files may contain at most %d data rows.', $maxRows));
            }
            $row = [];
            foreach ($headers as $i => $header) {
                if ($header === '') {
                    continue;
                }
                $row[$header] = isset($record[$i]) ? (string) $record[$i] : '';
            }
            $rows[] = $row;
        }
        fclose($stream);

        if ($headers === null) {
            throw new HttpException(422, 'invalid_csv', 'The CSV file has no header line.');
        }

        return ['headers' => $headers, 'rows' => $rows, 'delimiter' => $delimiter];
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, array<int|string, mixed>> $rows each row in header order or keyed by header
     */
    public function write(array $headers, array $rows): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new HttpException(500, 'csv_error', 'Could not open a temporary stream for CSV output.');
        }
        fputcsv($stream, $headers, ',', '"', '');
        foreach ($rows as $row) {
            $line = [];
            foreach ($headers as $i => $header) {
                $value = array_key_exists($header, $row) ? $row[$header] : ($row[$i] ?? null);
                $line[] = self::cell($value);
            }
            fputcsv($stream, $line, ',', '"', '');
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }

    /**
     * Reverses the writer's formula protection ("'=SUM" -> "=SUM").
     */
    public static function unescapeCell(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === "'" && in_array($value[1], self::FORMULA_PREFIXES, true)) {
            return substr($value, 1);
        }
        return $value;
    }

    private static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $value = (string) $value;
        if ($value !== '' && in_array($value[0], self::FORMULA_PREFIXES, true) && !is_numeric($value)) {
            return "'" . $value;
        }
        return $value;
    }

    private function detectDelimiter(string $content): string
    {
        // Judge by the header line (first non-empty line).
        $firstLine = '';
        foreach (preg_split('/\R/', $content, 20) ?: [] as $line) {
            if (trim($line) !== '') {
                $firstLine = $line;
                break;
            }
        }
        $best = ',';
        $bestCount = 0;
        foreach (self::DELIMITERS as $delimiter) {
            $count = count(str_getcsv($firstLine, $delimiter, '"', '')) - 1;
            if ($count > $bestCount) {
                $best = $delimiter;
                $bestCount = $count;
            }
        }
        return $best;
    }
}
