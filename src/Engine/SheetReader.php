<?php

namespace AskRex\Engine;

/**
 * Reads an Excel (xlsx, xls) or CSV file attached to an Ask REX question into rows of text per sheet. Values are
 * read as shown in Excel (dates stay "18-11-2026", not a serial number); formulas give their calculated value.
 * At most MAX_ROWS rows and MAX_COLS columns per sheet; empty rows at the end are dropped. Per sheet it also notes
 * whether it is the active sheet (the one the REX import reads) and which cells hold a formula (the import refuses those).
 */
class SheetReader
{
    public const MAX_ROWS = 20000;
    public const MAX_COLS = 60;
    private const MAX_SHEETS = 10;

    /**
     * Whether the bytes are a spreadsheet this class can read: an xlsx (zip), an xls (OLE) or a CSV (text) file.
     * Excel files need PhpSpreadsheet, which the backoffice has and the field app does not.
     */
    public static function accepts(string $extension, string $bytes): bool
    {
        if ($extension !== 'csv' && !class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
            return false;
        }
        if ($extension === 'xlsx') {
            return strncmp($bytes, "PK\x03\x04", 4) === 0;
        }
        if ($extension === 'xls') {
            return strncmp($bytes, "\xD0\xCF\x11\xE0", 4) === 0;
        }
        return $extension === 'csv' && strpos(substr($bytes, 0, 8192), "\0") === false;
    }

    /**
     * @return array<string, array{rows: array<int, array<int, string>>, total: int, active: bool, formulas: string[], formula_count: int}>
     *         sheet name => rows (first row usually the header), the number of rows in the sheet before the MAX_ROWS cut,
     *         whether it is the active sheet, and the first formula cells (e.g. "C5") with their count
     */
    public static function read(string $extension, string $bytes): array
    {
        if ($extension === 'csv') {
            return ['CSV' => self::csv($bytes)];
        }
        $file = tempnam(sys_get_temp_dir(), 'askrex') . '.' . $extension;
        file_put_contents($file, $bytes);
        try {
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader($extension === 'xls' ? 'Xls' : 'Xlsx');
            $spreadsheet = $reader->load($file);
            $sheets = [];
            $active = $spreadsheet->getActiveSheetIndex();
            foreach (array_slice($spreadsheet->getAllSheets(), 0, self::MAX_SHEETS) as $index => $sheet) {
                $highestRow = $sheet->getHighestDataRow();
                $highestColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(
                    min(self::MAX_COLS, \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()))
                );
                $lastRow = min($highestRow, self::MAX_ROWS);
                $rows = $lastRow < 1 ? [] : $sheet->rangeToArray("A1:$highestColumn$lastRow", '', true, true, false);
                [$formulas, $formulaCount] = self::formulas($sheet);
                $sheets[$sheet->getTitle()] = [
                    'rows' => self::clean($rows), 'total' => $highestRow, 'active' => $index === $active,
                    'formulas' => $formulas, 'formula_count' => $formulaCount,
                ];
            }
            $spreadsheet->disconnectWorksheets();
            return $sheets;
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('The Excel file could not be read: ' . $e->getMessage());
        } finally {
            @unlink($file);
        }
    }

    /**
     * The first 10 formula cells of a sheet and the number of formula cells.
     *
     * @return array{0: string[], 1: int}
     */
    private static function formulas(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array
    {
        $cells = [];
        $count = 0;
        foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            if ($cell->isFormula()) {
                $count++;
                if (count($cells) < 10) {
                    $cells[] = $coordinate;
                }
            }
        }
        return [$cells, $count];
    }

    /**
     * @return array{rows: array<int, array<int, string>>, total: int, active: bool, formulas: string[], formula_count: int}
     */
    private static function csv(string $bytes): array
    {
        $text = mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        // The separator that splits the first line into the most columns: ; (Dutch Excel), comma or tab.
        $first = (string) ($lines[0] ?? '');
        $counts = [';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t")];
        arsort($counts);
        $separator = (string) key($counts);
        $rows = [];
        foreach (array_slice($lines, 0, self::MAX_ROWS) as $line) {
            $rows[] = array_slice(str_getcsv($line, $separator), 0, self::MAX_COLS);
        }
        return ['rows' => self::clean($rows), 'total' => count($lines), 'active' => true, 'formulas' => [], 'formula_count' => 0];
    }

    /**
     * Cells as trimmed text; empty rows at the end removed.
     *
     * @param array<int, array<int, mixed>> $rows
     * @return array<int, array<int, string>>
     */
    private static function clean(array $rows): array
    {
        $rows = array_map(function ($row) {
            return array_map(function ($cell) {
                return trim((string) $cell);
            }, array_values((array) $row));
        }, $rows);
        while (!empty($rows) && implode('', end($rows)) === '') {
            array_pop($rows);
        }
        return $rows;
    }
}
