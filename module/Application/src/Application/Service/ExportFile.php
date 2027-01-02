<?php

declare(strict_types=1);

namespace Application\Service;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** A new Excel file for an export. */
final class ExportFile
{
    /**
     * Writes stored text as text. Otherwise Excel runs text that starts with "=",
     * such as =HYPERLINK(...) in a patient ID, when somebody opens the export.
     */
    public static function create(): Spreadsheet
    {
        return (new Spreadsheet())->setValueBinder(new class extends DefaultValueBinder {
            public function bindValue(Cell $cell, mixed $value): bool
            {
                if (is_string($value) && str_starts_with($value, '=')) {
                    $cell->setValueExplicit($value, DataType::TYPE_STRING);
                    return true;
                }
                return parent::bindValue($cell, $value);
            }
        });
    }
}
