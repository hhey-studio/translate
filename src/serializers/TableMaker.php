<?php
/**
 * Translate plugin for Craft CMS 5.x
 *
 * @link      https://enupal.com
 * @copyright Copyright (c) 2018 Enupal
 */

namespace enupal\translate\serializers;

use craft\base\ElementInterface;
use craft\models\Site;
use enupal\translate\base\FieldSerializer;

/**
 * Verbb Table Maker. Unlike Craft's table field, the columns are part of the
 * value, so the headings are translated along with the text cells.
 *
 * Reads both storage formats: Table Maker 5.0 stored positional lists with raw
 * strings; 5.1+ stores `colN`/`rowN` keys with explicit order lists and
 * JSON-encodes string cells (`cellEncoding: json-v1`). Values are always
 * written back as positional lists with raw strings, which every version reads
 * as the legacy format and 5.1+ re-encodes on save.
 */
class TableMaker extends FieldSerializer
{
    private const TEXT_COLUMN_TYPES = ['singleline', 'multiline'];

    public function serialize(ElementInterface $element, Site $sourceSite, Site $targetSite): mixed
    {
        $value = $this->getValue($element);

        if ($value === null) {
            return ['columns' => null, 'rows' => null];
        }

        $columns = [];
        $rows = [];

        foreach ($value['columns'] as $index => $column) {
            $columns[$index] = $column['heading'] ?? null;
        }

        foreach ($value['rows'] as $rowIndex => $row) {
            foreach ($row as $columnIndex => $cell) {
                if ($this->isTextColumn($value['columns'][$columnIndex] ?? null) && is_string($cell)) {
                    $rows[$rowIndex][$columnIndex] = $cell;
                }
            }
        }

        $serialized = ['columns' => $columns, 'rows' => $rows];

        if ($value['caption'] !== '') {
            $serialized['caption'] = $value['caption'];
        }

        return $serialized;
    }

    public function setFieldData(ElementInterface $source, ElementInterface $target, mixed $value): mixed
    {
        $sourceValue = $this->getValue($source);

        if ($sourceValue === null) {
            return null;
        }

        $translatedColumns = $value['columns'] ?? [];
        $translatedRows = $value['rows'] ?? [];

        foreach ($sourceValue['columns'] as $index => $column) {
            if (isset($translatedColumns[$index])) {
                $sourceValue['columns'][$index]['heading'] = $translatedColumns[$index];
            }
        }

        foreach ($sourceValue['rows'] as $rowIndex => $row) {
            foreach ($row as $columnIndex => $cell) {
                if (isset($translatedRows[$rowIndex][$columnIndex])
                    && $this->isTextColumn($sourceValue['columns'][$columnIndex] ?? null)) {
                    $sourceValue['rows'][$rowIndex][$columnIndex] = $translatedRows[$rowIndex][$columnIndex];
                }
            }
        }

        if (isset($value['caption']) && is_string($value['caption'])) {
            $sourceValue['caption'] = $value['caption'];
        }

        return $sourceValue;
    }

    public function appliesWithoutTranslation(): bool
    {
        // Untranslated headings and cells fall back to the source, so a table
        // without any text still mirrors the source.
        return true;
    }

    /**
     * The field value as positional columns and rows of raw cell values, plus
     * the caption, without the rendered table markup that Table Maker adds to
     * the value and rebuilds on load.
     *
     * @return array{columns: array, rows: array, caption: string}|null
     */
    private function getValue(ElementInterface $element): ?array
    {
        $value = $this->field->serializeValue($element->getFieldValue($this->field->handle), $element);

        if (!is_array($value)) {
            return null;
        }

        // An empty table is stored as {"rows": "", "columns": []}, so either key
        // can be a string instead of an array.
        $columns = is_array($value['columns'] ?? null) ? $value['columns'] : [];
        $rows = is_array($value['rows'] ?? null) ? $value['rows'] : [];
        $caption = is_string($value['caption'] ?? null) ? $value['caption'] : '';

        if ($columns === [] || array_is_list($columns)) {
            // Table Maker 5.0: positional lists, cells aligned to column order.
            return [
                'columns' => array_values($columns),
                'rows' => array_map(
                    fn($row) => is_array($row) ? array_values($row) : [],
                    array_values($rows)
                ),
                'caption' => $caption,
            ];
        }

        // Table Maker 5.1+: keyed columns and cells. JSON databases can reorder
        // object keys, so the order lists decide the display order.
        $columnKeys = $this->orderedKeys($columns, $value['columnOrder'] ?? null);
        $rowKeys = $this->orderedKeys($rows, $value['rowOrder'] ?? null);
        $jsonCells = ($value['cellEncoding'] ?? null) === 'json-v1';

        $positionalRows = [];

        foreach ($rowKeys as $rowKey) {
            $row = is_array($rows[$rowKey]) ? $rows[$rowKey] : [];
            $cells = [];

            foreach ($columnKeys as $columnKey) {
                $cell = $row[$columnKey] ?? null;
                $cells[] = $jsonCells ? $this->decodeCell($cell) : $cell;
            }

            $positionalRows[] = $cells;
        }

        return [
            'columns' => array_map(fn($key) => $columns[$key], $columnKeys),
            'rows' => $positionalRows,
            'caption' => $caption,
        ];
    }

    /**
     * The keys of $items in the stored order, followed by any keys the order
     * list misses, so no column or row is dropped.
     */
    private function orderedKeys(array $items, mixed $order): array
    {
        $keys = [];

        if (is_array($order)) {
            foreach ($order as $key) {
                if ((is_string($key) || is_int($key)) && array_key_exists($key, $items)) {
                    $keys[] = $key;
                }
            }
        }

        foreach (array_keys($items) as $key) {
            if (!in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Table Maker 5.1+ stores string cells as JSON strings, so a literal
     * backslash or shortcode survives. Other cell values are stored as is.
     */
    private function decodeCell(mixed $cell): mixed
    {
        if (!is_string($cell)) {
            return $cell;
        }

        $decoded = json_decode($cell, true);

        return is_string($decoded) ? $decoded : $cell;
    }

    private function isTextColumn(?array $column): bool
    {
        return in_array($column['type'] ?? 'singleline', self::TEXT_COLUMN_TYPES, true);
    }
}
