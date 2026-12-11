<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ValidationException;

/** Reads CSV / XLSX uploads into arrays of rows (first row = header). */
final class Importer
{
    public static function read(string $path, string $ext, int $maxRows): array
    {
        if ($ext === 'xlsx') {
            if (!class_exists(\ZipArchive::class)) throw ValidationException::one('file', 'Excel import needs the PHP zip extension on this server. Save the sheet as CSV and import that instead.');
            try {
                $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx');
                $reader->setReadDataOnly(true);
                $sheet = $reader->load($path)->getActiveSheet();
            } catch (\Throwable) {
                throw ValidationException::one('file', 'The Excel file could not be read.');
            }
            $rows = [];
            foreach ($sheet->getRowIterator(1, $maxRows + 1) as $row) {
                $cells = [];
                foreach ($row->getCellIterator() as $cell) $cells[] = (string) $cell->getFormattedValue();
                $rows[] = $cells;
            }
            return $rows;
        }
        $h = fopen($path, 'r');
        if (!$h) throw ValidationException::one('file', 'Could not read the file.');
        $first = fgets($h);
        if ($first === false) return [];
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
        $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $rows = [str_getcsv(rtrim($first, "\r\n"), $delim, '"', '\\')];
        while (($r = fgetcsv($h, 0, $delim, '"', '\\')) !== false && count($rows) <= $maxRows) {
            $rows[] = array_map(fn($v) => mb_convert_encoding((string) $v, 'UTF-8', 'UTF-8, ISO-8859-1'), $r);
        }
        fclose($h);
        return $rows;
    }
}
