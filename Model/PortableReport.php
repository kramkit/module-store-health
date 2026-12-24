<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

final class PortableReport
{
    public static function html(array $report): string
    {
        $e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];
        $counts = Review::counts($checks);
        $title = $e(__('Store Health report'));
        $out = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $title . '</title>';
        $out .= '<style>body{font:16px/1.5 system-ui,sans-serif;margin:0;color:#163536;background:#f1f7f6}header{background:#103c3c;color:white;padding:2rem}main{max-width:70rem;margin:auto;padding:1.5rem}h1,h2,h3{line-height:1.2}.summary{display:flex;flex-wrap:wrap;gap:.7rem}.badge,article{background:white;border:1px solid #c6dcda;border-radius:.5rem;padding:1rem}article{margin:1rem 0;border-left:5px solid #287b75}.status{text-transform:uppercase;font-weight:bold}dt{font-weight:bold}dd{margin:0 0 .7rem}footer{margin-top:2rem}@media print{body{background:white}header{color:#000;background:white;border-bottom:2px solid #103c3c}article{break-inside:avoid}}</style></head><body><header><h1>' . $title . '</h1><p>';
        $out .= $e(__('Scan %1 · %2 UTC · %3 ms', (int)($report['scan_id'] ?? 0), $report['created_at'] ?? '', (int)($report['duration_ms'] ?? 0))) . '</p></header><main><h2>' . $e(__('Summary')) . '</h2><div class="summary">';
        foreach (['critical' => __('Critical'), 'warning' => __('Warning'), 'unknown' => __('Unknown'), 'passed' => __('Passed')] as $key => $label) {
            $out .= '<div class="badge">' . $e($label) . ': <strong>' . (int)$counts[$key] . '</strong></div>';
        }
        $out .= '</div><h2>' . $e(__('Findings')) . '</h2>';
        foreach ($checks as $check) {
            $out .= '<article><h3>' . $e($check['title'] ?? '') . '</h3><p class="status">' . $e($check['status'] ?? '') . '</p><p>' . $e(__('Scope: %1', (int)($check['store'] ?? 0))) . '</p><dl><dt>' . $e(__('Evidence')) . '</dt><dd>' . nl2br($e($check['evidence'] ?? '')) . '</dd><dt>' . $e(__('Next step')) . '</dt><dd>' . nl2br($e($check['action'] ?? '')) . '</dd></dl></article>';
        }
        return $out . '</main></body></html>';
    }

    public static function csv(array $report): string
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF");
        $write = static function (array $row) use ($stream): void {
            $row = array_map(static function ($value): string {
                $value = (string)$value;
                return preg_match('/^[\\s\\x{FEFF}]*[=+@\\-]/u', $value) || preg_match('/^[\\t\\r\\n]/', $value)
                    ? "'" . $value : $value;
            }, $row);
            fputcsv($stream, $row, ',', '"', '');
        };
        $write([(string)__('Scan ID'), (string)__('Created at (UTC)'), (string)__('Origin'), (string)__('Duration (ms)'), (string)__('Scope'), (string)__('Status'), (string)__('Finding'), (string)__('Evidence'), (string)__('Next step')]);
        foreach (($report['checks'] ?? []) as $check) {
            $write([(int)($report['scan_id'] ?? 0), $report['created_at'] ?? '', $report['origin'] ?? '', (int)($report['duration_ms'] ?? 0), (int)($check['store'] ?? 0), $check['status'] ?? '', $check['title'] ?? '', $check['evidence'] ?? '', $check['action'] ?? '']);
        }
        rewind($stream);
        $result = stream_get_contents($stream);
        fclose($stream);
        return $result === false ? '' : $result;
    }
}
