<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Generic report -> xlsx. Rows/headings are already flattened by ReportsApiController,
 * so this stays report-agnostic.
 */
class ReportExport implements FromArray, WithHeadings, WithStyles, WithTitle, ShouldAutoSize
{
    public function __construct(
        private array $rows,
        private array $headings,
        private string $title,
        /** Admin theme colour (#rrggbb) so the sheet matches the panel's branding. */
        private string $themeColor = '#435ebe',
    ) {}

    public function array(): array
    {
        return array_map(fn ($row) => array_map([self::class, 'safeCell'], (array) $row), $this->rows);
    }

    /**
     * Text that starts like a formula (= + - @, tab, CR) is prefixed with a quote, so a
     * customer's name or address cannot run as a formula on the admin's computer when
     * the report is opened. Real numbers are left as numbers.
     */
    public static function safeCell($value)
    {
        if (!is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    public function headings(): array
    {
        return $this->headings;
    }

    public function title(): string
    {
        // Excel sheet names cap at 31 chars and reject a few characters.
        return substr(preg_replace('/[\\\\\/\*\?\:\[\]]/', '', $this->title), 0, 31) ?: 'Report';
    }

    public function styles(Worksheet $sheet): array
    {
        // PhpSpreadsheet wants a bare RRGGBB, not a CSS #rrggbb.
        $rgb = strtoupper(ltrim($this->themeColor, '#'));
        if (!preg_match('/^[0-9A-F]{6}$/', $rgb)) {
            $rgb = '435EBE';
        }

        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => $rgb]],
            ],
        ];
    }
}
