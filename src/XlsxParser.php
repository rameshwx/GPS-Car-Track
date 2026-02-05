<?php
declare(strict_types=1);

namespace App;

use ZipArchive;

final class XlsxParser
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /**
     * @return array{headers: list<string>, rows: list<array<string, mixed>>}
     */
    public function parse(string $filePath): array
    {
        $zip = new ZipArchive();
        $opened = $zip->open($filePath);

        if ($opened !== true) {
            throw new ValidationException('Unable to open .xlsx file.');
        }

        try {
            $sharedStrings = $this->readSharedStrings($zip);
            $sheetPath = $this->resolveFirstSheetPath($zip);
            $sheetXml = $zip->getFromName($sheetPath);

            if ($sheetXml === false) {
                throw new ValidationException('Could not read worksheet from the .xlsx file.');
            }

            $sheet = simplexml_load_string($sheetXml, 'SimpleXMLElement', LIBXML_NONET);
            if ($sheet === false) {
                throw new ValidationException('Worksheet XML is invalid.');
            }

            $sheet->registerXPathNamespace('main', self::NS_MAIN);
            $rowNodes = $sheet->xpath('/main:worksheet/main:sheetData/main:row');
            if ($rowNodes === false || count($rowNodes) === 0) {
                throw new ValidationException('Worksheet has no rows.');
            }

            /** @var array<string, string> $headersByColumn */
            $headersByColumn = [];
            $headers = [];
            $rows = [];

            foreach ($rowNodes as $rowIndex => $rowNode) {
                $cellValuesByColumn = [];
                foreach ($rowNode->c as $cell) {
                    $cellRef = (string) $cell['r'];
                    $column = preg_replace('/\d+/', '', $cellRef);
                    if ($column === null || $column === '') {
                        continue;
                    }

                    $cellValuesByColumn[$column] = $this->parseCellValue($cell, $sharedStrings);
                }

                uksort($cellValuesByColumn, static function (string $a, string $b): int {
                    return self::columnToIndex($a) <=> self::columnToIndex($b);
                });

                if ($rowIndex === 0) {
                    foreach ($cellValuesByColumn as $column => $value) {
                        $header = trim((string) ($value ?? ''));
                        if ($header === '') {
                            continue;
                        }
                        $headersByColumn[$column] = $header;
                        $headers[] = $header;
                    }
                    continue;
                }

                if ($headersByColumn === []) {
                    throw new ValidationException('Header row is missing.');
                }

                $row = [];
                $hasValue = false;
                foreach ($headersByColumn as $column => $header) {
                    $value = $cellValuesByColumn[$column] ?? null;
                    if ($value !== null && $value !== '') {
                        $hasValue = true;
                    }
                    $row[$header] = $value;
                }

                if ($hasValue) {
                    $rows[] = $row;
                }
            }

            return [
                'headers' => $headers,
                'rows' => $rows,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * @return list<string>
     */
    private function readSharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }

        $sharedStringsXml = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        if ($sharedStringsXml === false) {
            return [];
        }

        $sharedStringsXml->registerXPathNamespace('main', self::NS_MAIN);
        $stringItems = $sharedStringsXml->xpath('/main:sst/main:si');
        if ($stringItems === false) {
            return [];
        }

        $values = [];
        foreach ($stringItems as $item) {
            $textNodes = $item->xpath('.//*[local-name()="t"]');
            if ($textNodes === false || $textNodes === []) {
                $values[] = '';
                continue;
            }

            $text = '';
            foreach ($textNodes as $textNode) {
                $text .= (string) $textNode;
            }

            $values[] = $text;
        }

        return $values;
    }

    private function resolveFirstSheetPath(ZipArchive $zip): string
    {
        $workbookXml = $zip->getFromName('xl/workbook.xml');
        if ($workbookXml === false) {
            return 'xl/worksheets/sheet1.xml';
        }

        $workbook = simplexml_load_string($workbookXml, 'SimpleXMLElement', LIBXML_NONET);
        if ($workbook === false) {
            return 'xl/worksheets/sheet1.xml';
        }

        $workbook->registerXPathNamespace('main', self::NS_MAIN);
        $workbook->registerXPathNamespace('rel', self::NS_REL);
        $sheetNodes = $workbook->xpath('/main:workbook/main:sheets/main:sheet[1]');

        if ($sheetNodes === false || $sheetNodes === []) {
            return 'xl/worksheets/sheet1.xml';
        }

        $relationId = (string) $sheetNodes[0]->attributes(self::NS_REL)->id;
        if ($relationId === '') {
            return 'xl/worksheets/sheet1.xml';
        }

        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($relsXml === false) {
            return 'xl/worksheets/sheet1.xml';
        }

        $rels = simplexml_load_string($relsXml, 'SimpleXMLElement', LIBXML_NONET);
        if ($rels === false) {
            return 'xl/worksheets/sheet1.xml';
        }

        $rels->registerXPathNamespace('pkg', self::NS_PKG_REL);
        $relationshipNodes = $rels->xpath('/pkg:Relationships/pkg:Relationship');
        if ($relationshipNodes === false) {
            return 'xl/worksheets/sheet1.xml';
        }

        foreach ($relationshipNodes as $relationshipNode) {
            if ((string) $relationshipNode['Id'] !== $relationId) {
                continue;
            }

            $target = (string) $relationshipNode['Target'];
            if ($target === '') {
                break;
            }

            if (str_starts_with($target, '/')) {
                return $this->normalizeZipPath(ltrim($target, '/'));
            }

            return $this->normalizeZipPath('xl/' . ltrim($target, '/'));
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * @param \SimpleXMLElement $cell
     * @param list<string> $sharedStrings
     */
    private function parseCellValue(\SimpleXMLElement $cell, array $sharedStrings): mixed
    {
        $cellType = (string) $cell['t'];

        if ($cellType === 'inlineStr') {
            $inlineTextNodes = $cell->xpath('.//*[local-name()="t"]');
            if ($inlineTextNodes === false || $inlineTextNodes === []) {
                return null;
            }

            $text = '';
            foreach ($inlineTextNodes as $inlineTextNode) {
                $text .= (string) $inlineTextNode;
            }

            return $text;
        }

        if (!isset($cell->v)) {
            return null;
        }

        $rawValue = (string) $cell->v;
        if ($cellType === 's') {
            $index = (int) $rawValue;
            return $sharedStrings[$index] ?? null;
        }

        if ($cellType === 'b') {
            return $rawValue === '1';
        }

        return $rawValue;
    }

    private static function columnToIndex(string $column): int
    {
        $index = 0;
        $length = strlen($column);

        for ($i = 0; $i < $length; $i++) {
            $char = ord(strtoupper($column[$i]));
            $index = ($index * 26) + ($char - 64);
        }

        return $index;
    }

    private function normalizeZipPath(string $path): string
    {
        $segments = explode('/', str_replace('\\', '/', $path));
        $normalized = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($normalized);
                continue;
            }

            $normalized[] = $segment;
        }

        return implode('/', $normalized);
    }
}
