<?php

namespace Oxl\Delivery\Model;

/**
 * The "tax rate - department" table of the carrier settings
 */
class TaxDepartments
{
    /**
     * The rows of the table. Econt registers the sale of an item in the main tax group of the agreement unless the
     * item names an alternative department, so the row of the main tax group has no department.
     *
     * @param mixed $value the stored value of the setting, or its rows
     * @return array ['departments' => [tax percent (2 decimals, as string) => department ('' for the main tax
     *               group)], 'errors' => string[]]
     */
    public function parse($value)
    {
        $departments = [];
        $errors = [];
        $rows = is_string($value) ? json_decode($value, true) : $value;
        if ($value !== null && $value !== '' && !is_array($rows)) {
            $errors[] = 'the table is not readable';
        }

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }

            $taxPercent = trim((string)($row['tax_percent'] ?? ''));
            if (!is_numeric($taxPercent) || (float)$taxPercent < 0) {
                $errors[] = 'the tax rate "' . $taxPercent . '" is not a number';
                continue;
            }

            $taxPercent = $this->formatTaxPercent($taxPercent);
            if (array_key_exists($taxPercent, $departments)) {
                $errors[] = 'the tax rate ' . $taxPercent . '% is listed twice';
                continue;
            }

            $departments[$taxPercent] = trim((string)($row['department'] ?? ''));
        }

        return ['departments' => $departments, 'errors' => $errors];
    }

    /**
     * @param float|string $taxPercent
     * @return string
     */
    public function formatTaxPercent($taxPercent)
    {
        return number_format((float)$taxPercent, 2, '.', '');
    }
}
