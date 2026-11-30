<?php
declare(strict_types=1);

namespace Inventory;

use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class ReportExporter
{
    public function send(string $kind, string $format, array $report): void
    {
        $filename = ($kind === 'stock' ? 'existencias' : 'movimientos') . '-' . date('Y-m-d');
        [$content, $mime, $extension] = match ($format) {
            'csv' => [$this->csv($report), 'text/csv; charset=UTF-8', 'csv'],
            'xlsx' => [$this->xlsx($report), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx'],
            'pdf' => [$this->pdf($filename, $report), 'application/pdf', 'pdf'],
            default => throw new HttpError(404, 'Formato de archivo desconocido.'),
        };
        header("Content-Type: $mime");
        header("Content-Disposition: attachment; filename=\"$filename.$extension\"");
        header('Content-Length: ' . strlen($content));
        echo $content;
    }

    private function csv(array $report): string
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $report['headings'], ',', '"', '');
        foreach ($report['rows'] as $row) {
            $values = array_map(
                fn ($value) => is_string($value) && preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $value) ? "'" . $value : $value,
                $row,
            );
            fputcsv($stream, $values, ',', '"', '');
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        return $content;
    }

    private function xlsx(array $report): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Inventario');
        foreach ([$report['headings'], ...$report['rows']] as $row => $values) {
            foreach ($values as $column => $value) {
                $numeric = is_int($value) && abs($value) < 1_000_000_000_000_000;
                $sheet->setCellValueExplicit(
                    [$column + 1, $row + 1],
                    $numeric ? $value : (string) $value,
                    $numeric ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING,
                );
            }
        }
        $sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);
        $sheet->getDefaultColumnDimension()->setWidth(21);
        $sheet->freezePane('A2');
        $file = tmpfile();
        if (!$file) {
            throw new \RuntimeException('No se pudo crear el archivo temporal.');
        }
        try {
            (new Xlsx($book))->save($file);
            rewind($file);
            return stream_get_contents($file);
        } finally {
            fclose($file);
            $book->disconnectWorksheets();
        }
    }

    private function pdf(string $title, array $report): string
    {
        $rows = '';
        foreach ([$report['headings'], ...$report['rows']] as $index => $values) {
            $tag = $index === 0 ? 'th' : 'td';
            $cells = array_map(fn ($value) => "<$tag>" . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</$tag>", $values);
            $row = '<tr>' . implode('', $cells) . '</tr>';
            $rows .= $index === 0 ? "<thead>$row</thead><tbody>" : $row;
        }
        $dompdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']));
        $dompdf->setPaper('letter', 'landscape');
        $dompdf->loadHtml('<!doctype html><html lang="es"><meta charset="UTF-8"><style>
            body{color:#18342d;font-size:10px} h1{font-size:21px;text-transform:capitalize}
            table{border-collapse:collapse;width:100%;table-layout:fixed}
            th,td{border:1px solid #cbdcd4;text-align:left;padding:5px;overflow-wrap:break-word}
            th{background:#e3f0e9} thead{display:table-header-group}
            </style><h1>' . htmlspecialchars($title) . "</h1><table>$rows</tbody></table></html>", 'UTF-8');
        $dompdf->render();
        return $dompdf->output();
    }
}
