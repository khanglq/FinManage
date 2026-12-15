<?php

namespace App\Services\Import;

use InvalidArgumentException;
use RuntimeException;

final class CsvBatchParser
{
    /**
     * Parse without writing data. Errors retain source line numbers for the preview.
     *
     * @param list<string> $requiredHeaders
     * @return array{rows: list<array{line: int, data: array<string, string>}>, errors: list<array{line: int, code: string}>}
     */
    public function parse(string $contents, array $requiredHeaders, int $maxRows, int $maxBytes): array
    {
        if ($maxRows < 1 || $maxBytes < 1 || $requiredHeaders === []) {
            throw new InvalidArgumentException('Invalid CSV import limits or headers.');
        }
        if (strlen($contents) > $maxBytes) {
            return ['rows' => [], 'errors' => [['line' => 0, 'code' => 'file_too_large']]];
        }
        if (preg_match('//u', $contents) !== 1 || str_contains($contents, "\0")) {
            return ['rows' => [], 'errors' => [['line' => 0, 'code' => 'invalid_encoding']]];
        }
        if (($invalidLine = $this->invalidQuoteLine($contents)) !== null) {
            return ['rows' => [], 'errors' => [['line' => $invalidLine, 'code' => 'malformed_csv']]];
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        $stream = fopen('php://memory', 'r+b');
        if ($stream === false || fwrite($stream, $contents) !== strlen($contents) || ! rewind($stream)) {
            throw new RuntimeException('Unable to read the CSV data.');
        }

        try {
            $headers = fgetcsv($stream, 0, ',', '"', '');
            if ($headers !== false && isset($headers[0])) {
                $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
            }
            if ($headers === false || in_array(null, $headers, true) || count($headers) !== count(array_unique($headers))
                || array_diff($requiredHeaders, $headers) !== []) {
                return ['rows' => [], 'errors' => [['line' => 1, 'code' => 'headers']]];
            }

            $position = ftell($stream);
            $line = 1 + substr_count(substr($contents, 0, $position), "\n");
            $rows = [];
            $errors = [];
            $dataRows = 0;
            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                $sourceLine = $line;
                $nextPosition = ftell($stream);
                $line += substr_count(substr($contents, $position, $nextPosition - $position), "\n");
                $position = $nextPosition;
                if ($row === [null]) {
                    continue;
                }
                if (++$dataRows > $maxRows) {
                    $errors[] = ['line' => $sourceLine, 'code' => 'row_limit'];
                    break;
                }
                if (count($row) !== count($headers)) {
                    $errors[] = ['line' => $sourceLine, 'code' => 'column_count'];
                    continue;
                }
                $data = array_combine($headers, array_map(fn ($value): string => trim((string) $value), $row));
                $rows[] = ['line' => $sourceLine, 'data' => $data];
            }
            if ($dataRows === 0) {
                $errors[] = ['line' => 1, 'code' => 'empty'];
            }

            return ['rows' => $rows, 'errors' => $errors];
        } finally {
            fclose($stream);
        }
    }

    /** Reject malformed quoting: fgetcsv otherwise accepts an unterminated final field. */
    private function invalidQuoteLine(string $contents): ?int
    {
        $state = 'start';
        $line = 1;
        $quoteLine = 1;
        $length = strlen($contents);
        for ($i = str_starts_with($contents, "\xEF\xBB\xBF") ? 3 : 0; $i < $length; $i++) {
            $char = $contents[$i];
            if ($state === 'quoted') {
                if ($char === '"') {
                    if ($i + 1 < $length && $contents[$i + 1] === '"') $i++;
                    else $state = 'closed';
                } elseif ($char === "\n") $line++;
                continue;
            }
            if ($char === ',' || $char === "\r" || $char === "\n") {
                if ($char === "\n") $line++;
                $state = 'start';
                continue;
            }
            if ($state === 'start' && ($char === ' ' || $char === "\t")) continue;
            if ($state === 'closed' && ($char === ' ' || $char === "\t")) continue;
            if ($char === '"') {
                if ($state !== 'start') return $line;
                $state = 'quoted';
                $quoteLine = $line;
            } elseif ($state === 'closed') {
                return $line;
            } else {
                $state = 'unquoted';
            }
        }

        return $state === 'quoted' ? $quoteLine : null;
    }
}
