<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Membaca lembar pertama file .xlsx tanpa paket tambahan (berkas xlsx adalah zip berisi XML) dan mengubahnya
 * menjadi CSV UTF-8 agar memakai jalur impor yang sama. Rumus dibaca sebagai hasil terakhir yang tersimpan di berkas.
 */
class XlsxReader
{
    private const MAX_PART_BYTES = 20 * 1024 * 1024;

    /** @return list<list<string>> */
    public static function rows(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages(['file' => 'Server belum bisa membaca .xlsx. Simpan dari Excel sebagai CSV UTF-8.']);
        }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw ValidationException::withMessages(['file' => 'File .xlsx tidak bisa dibuka. Pastikan file tidak rusak atau simpan sebagai CSV UTF-8.']);
        }
        try {
            $sheetPath = self::firstSheetPath($zip);
            $shared = self::sharedStrings($zip);
            $dateStyles = self::dateStyles($zip);
            $xml = self::part($zip, $sheetPath);
            if ($xml === null) {
                throw ValidationException::withMessages(['file' => 'Lembar pertama di file .xlsx tidak ditemukan.']);
            }
        } finally {
            $zip->close();
        }
        $sheet = self::xml($xml);
        $rows = [];
        foreach ($sheet->sheetData->row ?? [] as $row) {
            $cells = [];
            foreach ($row->c as $cell) {
                $index = self::columnIndex((string) $cell['r']);
                $type = (string) $cell['t'];
                $value = match ($type) {
                    's' => $shared[(int) $cell->v] ?? '',
                    'inlineStr' => self::richText($cell->is),
                    'b' => (string) $cell->v === '1' ? 'ya' : 'tidak',
                    default => (string) $cell->v,
                };
                if (($type === '' || $type === 'n') && $value !== '' && is_numeric($value) && isset($dateStyles[(int) $cell['s']])) {
                    $value = gmdate('Y-m-d', (int) round(((float) $value - 25569) * 86400));
                }
                $cells[$index] = $value;
            }
            if ($cells === []) {
                $rows[] = [];

                continue;
            }
            $line = [];
            for ($i = 0; $i <= max(array_keys($cells)); $i++) {
                $line[] = $cells[$i] ?? '';
            }
            $rows[] = $line;
            if (count($rows) > CsvTable::MAX_ROWS + 50) {
                throw ValidationException::withMessages(['file' => 'File terlalu besar. Maksimal '.CsvTable::MAX_ROWS.' baris per import; pecah file menjadi beberapa bagian.']);
            }
        }

        return $rows;
    }

    /** Menulis isi lembar pertama ke berkas CSV sementara dan mengembalikan path-nya (pemanggil menghapusnya). */
    public static function toCsvFile(string $path): string
    {
        $target = tempnam(sys_get_temp_dir(), 'xlsx');
        $handle = fopen($target, 'w');
        foreach (self::rows($path) as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        fclose($handle);

        return $target;
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = self::part($zip, 'xl/workbook.xml');
        $rels = self::part($zip, 'xl/_rels/workbook.xml.rels');
        if ($workbook !== null && $rels !== null) {
            $book = self::xml($workbook);
            $book->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $sheets = $book->xpath('//m:sheets/m:sheet') ?: [];
            if ($sheets !== []) {
                $rid = (string) $sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach (self::xml($rels)->Relationship ?? [] as $relationship) {
                    if ((string) $relationship['Id'] === $rid) {
                        $target = ltrim((string) $relationship['Target'], '/');

                        return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** @return list<string> */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $xml = self::part($zip, 'xl/sharedStrings.xml');
        if ($xml === null) {
            return [];
        }
        $strings = [];
        foreach (self::xml($xml)->si ?? [] as $item) {
            $strings[] = self::richText($item);
        }

        return $strings;
    }

    private static function richText(?SimpleXMLElement $element): string
    {
        if ($element === null) {
            return '';
        }
        if (isset($element->t)) {
            return (string) $element->t;
        }
        $text = '';
        foreach ($element->r ?? [] as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }

    /** @return array<int, true> indeks gaya sel yang berformat tanggal */
    private static function dateStyles(ZipArchive $zip): array
    {
        $xml = self::part($zip, 'xl/styles.xml');
        if ($xml === null) {
            return [];
        }
        $styles = self::xml($xml);
        $custom = [];
        foreach ($styles->numFmts->numFmt ?? [] as $format) {
            $code = mb_strtolower(preg_replace('/"[^"]*"|\[[^\]]*\]/', '', (string) $format['formatCode']) ?? '');
            $custom[(int) $format['numFmtId']] = (bool) preg_match('/[dy]/', $code) && ! preg_match('/[#0]/', $code);
        }
        $result = [];
        $index = 0;
        foreach ($styles->cellXfs->xf ?? [] as $xf) {
            $id = (int) $xf['numFmtId'];
            if (($id >= 14 && $id <= 17) || ($custom[$id] ?? false)) {
                $result[$index] = true;
            }
            $index++;
        }

        return $result;
    }

    private static function part(ZipArchive $zip, string $name): ?string
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            return null;
        }
        if ($stat['size'] > self::MAX_PART_BYTES) {
            throw ValidationException::withMessages(['file' => 'Isi file .xlsx terlalu besar. Pecah menjadi beberapa file.']);
        }

        return $zip->getFromName($name) ?: null;
    }

    private static function xml(string $content): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw ValidationException::withMessages(['file' => 'Isi file .xlsx tidak valid.']);
        }

        return $xml;
    }

    private static function columnIndex(string $reference): int
    {
        preg_match('/^[A-Z]+/', strtoupper($reference), $match);
        $index = 0;
        foreach (str_split($match[0] ?? 'A') as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }
}
