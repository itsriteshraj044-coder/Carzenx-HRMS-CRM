<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Response;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Generates real CSV / XLSX / PDF files from tabular data. */
final class Exporter
{
    public static function send(string $format, string $title, array $headers, iterable $rows, array $meta = []): never
    {
        $base = preg_replace('/[^A-Za-z0-9]+/', '-', strtolower($title)) . '-' . date('Ymd-His');
        $format = in_array($format, ['csv', 'xlsx', 'pdf'], true) ? $format : 'csv';
        if ($format === 'xlsx' && !class_exists(\ZipArchive::class)) $format = 'csv'; // PHP zip extension missing
        match ($format) {
            'xlsx' => Response::stream(self::xlsx($title, $headers, $rows), $base . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            'pdf' => Response::stream(self::pdf($title, $headers, $rows, $meta), $base . '.pdf', 'application/pdf'),
            default => Response::stream(self::csv($headers, $rows), $base . '.csv', 'text/csv; charset=utf-8'),
        };
    }

    public static function csv(array $headers, iterable $rows): string
    {
        $h = fopen('php://temp', 'w+');
        fwrite($h, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens Indian names / ₹ correctly
        fputcsv($h, $headers, ',', '"', '\\');
        foreach ($rows as $r) {
            // Neutralise spreadsheet formula injection
            $r = array_map(fn($v) => is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($v) ? "'" . $v : $v, $r);
            fputcsv($h, $r, ',', '"', '\\');
        }
        rewind($h);
        $out = (string) stream_get_contents($h);
        fclose($h);
        return $out;
    }

    public static function xlsx(string $title, array $headers, iterable $rows): string
    {
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '', $title) ?: 'Export', 0, 31));
        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);
        $r = 2;
        foreach ($rows as $row) {
            $c = 1;
            foreach ($row as $v) {
                $cell = $sheet->getCell([$c, $r]);
                if (is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && !is_numeric($v)) {
                    $cell->setValueExplicit($v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                } else {
                    $cell->setValue($v);
                }
                $c++;
            }
            $r++;
        }
        foreach (range(1, count($headers)) as $i) $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
        $sheet->freezePane('A2');
        ob_start();
        (new Xlsx($ss))->save('php://output');
        return (string) ob_get_clean();
    }

    public static function pdf(string $title, array $headers, iterable $rows, array $meta = []): string
    {
        $html = '<h1>' . e($title) . '</h1><p class="meta">' . e(app_name()) . ' · Generated ' . e(date('d M Y, h:i A'));
        foreach ($meta as $k => $v) $html .= ' · ' . e($k) . ': ' . e($v);
        $html .= '</p><table><thead><tr>';
        foreach ($headers as $h) $html .= '<th>' . e($h) . '</th>';
        $html .= '</tr></thead><tbody>';
        $n = 0;
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $v) $html .= '<td>' . e($v) . '</td>';
            $html .= '</tr>';
            if (++$n >= 3000) { $html .= '<tr><td colspan="' . count($headers) . '">Truncated at 3,000 rows - use Excel/CSV export for the full data set.</td></tr>'; break; }
        }
        $html .= '</tbody></table>';
        return Pdf::render($html, count($headers) > 6 ? 'landscape' : 'portrait');
    }
}
