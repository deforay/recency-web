<?php

declare(strict_types=1);

namespace Application\Service;

use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/** Reads a file of viral load results: sample ID, result and test date in columns A to C, from row 2. */
final class VlResultFile
{
    /**
     * The rows that have a sample ID, by row number. testDate is Y-m-d, or null if the date is missing or not clear.
     *
     * @return array<int, array{sampleId: string, result: string, testDate: ?string}>
     */
    public static function rows(string $path): array
    {
        // Without the list, the library also opens web pages and other files
        $sheet = IOFactory::load($path, 0, ['Xlsx', 'Xls', 'Csv'])->getActiveSheet();
        $rows = [];
        for ($number = 2, $last = $sheet->getHighestDataRow(); $number <= $last; $number++) {
            // As the user sees it: the number 123 can show as 00123
            $sampleId = trim($sheet->getCell('A' . $number)->getFormattedValue());
            if ($sampleId !== '') {
                $rows[$number] = [
                    'sampleId' => $sampleId,
                    'result' => self::result($sheet->getCell('B' . $number)),
                    'testDate' => self::date($sheet->getCell('C' . $number)),
                ];
            }
        }
        return $rows;
    }

    private static function result(Cell $cell): string
    {
        $value = $cell->getCalculatedValue();
        // TRUE would become 1 copy, and a date would become its number of days
        if (is_bool($value) || Date::isDateTime($cell)) {
            return '';
        }
        // The cell format can add the sign: the number 5000 can show as "< 5000"
        $shown = trim($cell->getFormattedValue());
        return preg_match('/^[<>]/', $shown) ? $shown : trim((string) $value);
    }

    /** Text such as 01/02/2027 is not clear: it is 1 February in one country and 2 January in another. */
    private static function date(Cell $cell): ?string
    {
        $value = $cell->getCalculatedValue();
        if (is_int($value) || is_float($value)) {
            // 36526 is 1 January 2000. A time without a date is less than 1.
            return Date::isDateTime($cell) && $value >= 36526 ? Date::excelToDateTimeObject($value)->format('Y-m-d') : null;
        }
        $text = trim((string) $value);
        foreach (['Y-m-d', 'd-M-Y', 'j-M-Y', 'd-M-y', 'j-M-y', 'd M Y', 'j M Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $text);
            if ($date && strcasecmp($date->format($format), $text) === 0) {
                return $date->format('Y-m-d');
            }
        }
        return null;
    }
}
