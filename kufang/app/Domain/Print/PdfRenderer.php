<?php

namespace App\Domain\Print;

use RuntimeException;
use Symfony\Component\Process\Process;

final class PdfRenderer
{
    /** @param array<array-key, mixed> $document */
    public static function render(array $document): string
    {
        $process = new Process(['/usr/bin/python3', __DIR__.'/render.py']);
        $process->setTimeout(75);
        $process->setInput(self::html($document));
        $written = 0;
        $process->run(static function (string $type, string $chunk) use ($process, &$written): void {
            if ($type === Process::OUT) {
                $written += strlen($chunk);
            }
            if ($written > 24 * 1024 * 1024) {
                $process->stop(0);
                throw new RuntimeException('PDF output exceeded worker limit');
            }
        });
        $bytes = $process->getOutput();
        if (! $process->isSuccessful() || ! str_starts_with($bytes, '%PDF-')) {
            throw new RuntimeException('PDF rendering failed');
        }

        return $bytes;
    }

    /** @param array<array-key, mixed> $document */
    private static function html(array $document): string
    {
        $text = static fn (string|int|null $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $text($document['title']);
        $state = $text($document['stateLabel']);
        $id = $text($document['id']);
        $heading = $document['kind'] === 'event' ? '业务凭证 '.$id : $title;
        $caption = $document['kind'] === 'event' ? $title.' · '.$state : $state;
        $effective = $text($document['effectiveAt'] ?? '待入账');
        $version = $document['version'] === null ? '' : '<dt>保存版本</dt><dd>'.$text($document['version']).'</dd>';
        $digest = $document['reviewDigest'] === null ? '' : '<dt>审核摘要</dt><dd>'.$text($document['reviewDigest']).'</dd>';
        $details = '';
        foreach ($document['details'] as $name => $value) {
            $details .= '<dt>'.$text($name).'</dt><dd>'.$text($value).'</dd>';
        }
        $headings = '';
        foreach ($document['headings'] as $heading) {
            $headings .= '<th scope="col">'.$text($heading).'</th>';
        }
        $rows = '';
        foreach ($document['rows'] as $row) {
            $rows .= '<tr>';
            foreach ($row as $value) {
                $rows .= '<td>'.$text($value).'</td>';
            }
            $rows .= '</tr>';
        }

        return <<<HTML
            <!doctype html>
            <html lang="zh-Hans">
            <meta charset="utf-8">
            <title>$title</title>
            <style>
              @page {
                size: Letter;
                margin: .55in;
                @top-right { content: "$state"; font: bold 11pt "Noto Sans CJK SC"; }
                @bottom-right { content: counter(page) " / " counter(pages); font: 9pt "Noto Sans CJK SC"; }
              }
              body { font: 9pt/1.42 "Noto Sans CJK SC", sans-serif; color: #17211f; }
              h1 { font-size: 19pt; margin: 0 0 .12in; }
              dl { margin: 0 0 .22in; }
              dt, dd { display: inline; margin: 0; }
              dt { font-weight: bold; }
              dt::after { content: "　"; }
              dd::after { content: ""; display: block; }
              table { border-collapse: collapse; width: 100%; table-layout: fixed; text-align: left; }
              th { background: #edf2ef; }
              th, td { border: .5pt solid #a4adaa; padding: 4pt; vertical-align: top; }
              td, dd { overflow-wrap: anywhere; white-space: pre-wrap; }
              thead { display: table-header-group; }
              footer { break-inside: avoid; margin-top: .35in; }
            </style>
            <h1>$heading</h1>
            <p>$caption</p>
            <dl><dt>编号</dt><dd>$id</dd><dt>生效时间</dt><dd>$effective</dd>$version$digest$details</dl>
            <table><thead><tr>$headings</tr></thead><tbody>$rows</tbody></table>
            <footer>签名 ___________________________　　日期 __________________</footer>
            </html>
            HTML;
    }
}
