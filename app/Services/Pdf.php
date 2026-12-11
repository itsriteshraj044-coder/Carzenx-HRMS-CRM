<?php
declare(strict_types=1);

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;

/** Dompdf wrapper with the Carzenx document style. Remote resources are disabled. */
final class Pdf
{
    public static function render(string $bodyHtml, string $orientation = 'portrait', bool $letterhead = true): string
    {
        $opt = new Options();
        $opt->set('isRemoteEnabled', false);
        $opt->set('isPhpEnabled', false);
        $opt->set('defaultFont', 'DejaVu Sans');
        $opt->setChroot([BASE_PATH . '/public/assets']);
        $opt->set('tempDir', STORAGE_PATH . '/tmp');
        $opt->set('fontCache', STORAGE_PATH . '/cache');
        $pdf = new Dompdf($opt);
        $pdf->loadHtml(self::wrap($bodyHtml, $letterhead), 'UTF-8');
        $pdf->setPaper('A4', $orientation);
        $pdf->render();
        return (string) $pdf->output();
    }

    private static function wrap(string $body, bool $letterhead): string
    {
        $logo = BASE_PATH . '/public/assets/images/carzenx-logo.png';
        $logoTag = is_file($logo) ? '<img src="' . $logo . '" style="height:34px">' : '<strong>' . e(setting('company.name', 'Carzenx Pvt. Ltd.')) . '</strong>';
        $addr = trim((string) setting('company.address', ''));
        $head = $letterhead ? '<div class="lh"><table class="plain"><tr><td>' . $logoTag . '</td><td style="text-align:right;font-size:9px;color:#475569">'
            . e(setting('company.name', 'Carzenx Pvt. Ltd.')) . ($addr ? '<br>' . nl2br(e($addr)) : '')
            . (setting('company.gstin') ? '<br>GSTIN: ' . e(setting('company.gstin')) : '') . '</td></tr></table></div>' : '';
        return '<!doctype html><html><head><meta charset="utf-8"><style>
            @page { margin: 28px 32px; }
            body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #0f172a; }
            h1 { font-size: 16px; margin: 6px 0 2px; } h2 { font-size: 13px; margin: 14px 0 6px; }
            .meta { color: #64748b; font-size: 9px; margin: 0 0 12px; }
            table { width: 100%; border-collapse: collapse; }
            th { background: #eef2ff; color: #1e293b; text-align: left; font-size: 9px; padding: 5px 6px; border-bottom: 1px solid #c7d2fe; }
            td { padding: 5px 6px; border-bottom: 1px solid #e2e8f0; font-size: 9px; vertical-align: top; }
            table.plain td, table.plain th { border: 0; padding: 2px 0; background: none; }
            .lh { border-bottom: 3px solid #1248FF; padding-bottom: 8px; margin-bottom: 14px; }
            .right { text-align: right; } .muted { color: #64748b; } .total td { font-weight: bold; background: #f8fafc; }
            .box { border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px 10px; margin-bottom: 10px; }
            .letter { font-size: 11px; line-height: 1.6; }
        </style></head><body>' . $head . $body . '</body></html>';
    }
}
