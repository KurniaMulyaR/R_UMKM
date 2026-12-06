<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Membaca CSV dari Excel atau Google Sheets: BOM, pemisah koma/titik koma/tab, dan Windows-1252 dikenali otomatis.
 */
class CsvTable
{
    public const MAX_ROWS = 2000;

    /**
     * @param  array<string, string>  $aliases
     * @return array{header: list<string>, rows: list<array{line: int, cells: array<string, string>}>}
     */
    public static function read(string $path, array $aliases = []): array
    {
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $firstLine = strtok($content, "\n") ?: '';
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn ($candidate) => substr_count($firstLine, $candidate))->first();
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        $header = null;
        $rows = [];
        $line = 0;
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($header === null) {
                if (count(array_filter($cells, fn ($cell) => trim((string) $cell) !== '')) === 0) {
                    continue;
                }
                $header = array_map(fn ($name) => self::normalizeHeader((string) $name, $aliases), $cells);

                continue;
            }
            if (count(array_filter($cells, fn ($cell) => trim((string) $cell) !== '')) === 0) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                fclose($handle);
                throw ValidationException::withMessages(['file' => 'File terlalu besar. Maksimal '.self::MAX_ROWS.' baris per import; pecah file menjadi beberapa bagian.']);
            }
            $assoc = [];
            foreach ($header as $index => $name) {
                $assoc[$name] = trim((string) ($cells[$index] ?? ''));
            }
            $rows[] = ['line' => $line, 'cells' => $assoc];
        }
        fclose($handle);
        if ($header === null) {
            throw ValidationException::withMessages(['file' => 'File kosong atau tidak berisi baris judul kolom.']);
        }

        return ['header' => $header, 'rows' => $rows];
    }

    /**
     * @param  array<string, string>  $aliases
     */
    public static function normalizeHeader(string $name, array $aliases = []): string
    {
        $key = trim(mb_strtolower($name));
        $key = preg_replace('/[\s\-\.]+/', '_', $key) ?? $key;

        return $aliases[$key] ?? $key;
    }

    /**
     * Angka gaya Indonesia atau internasional: "Rp 15.000", "15000", "1.500,50", "1,500.50".
     */
    public static function number(string $value): ?float
    {
        $clean = trim(preg_replace('/^(rp\.?|idr)\s*/i', '', trim($value)) ?? '');
        $clean = str_replace(' ', '', $clean);
        if ($clean === '' || ! preg_match('/^-?[\d.,]+$/', $clean)) {
            return null;
        }
        $hasDot = str_contains($clean, '.');
        $hasComma = str_contains($clean, ',');
        if ($hasDot && $hasComma) {
            $decimal = strrpos($clean, ',') > strrpos($clean, '.') ? ',' : '.';
            $thousands = $decimal === ',' ? '.' : ',';
            $clean = str_replace($thousands, '', $clean);
            $clean = str_replace($decimal, '.', $clean);
        } elseif ($hasComma) {
            $clean = preg_match('/^-?\d{1,3}(,\d{3})+$/', $clean) ? str_replace(',', '', $clean) : str_replace(',', '.', $clean);
        } elseif ($hasDot && preg_match('/^-?\d{1,3}(\.\d{3})+$/', $clean)) {
            $clean = str_replace('.', '', $clean);
        }

        return is_numeric($clean) ? (float) $clean : null;
    }
}
