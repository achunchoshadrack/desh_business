<?php

function loadXlsxXml(ZipArchive $archive, string $path): SimpleXMLElement
{
    $index = $archive->locateName($path);
    if ($index === false) {
        throw new RuntimeException('The Excel workbook is missing a required worksheet file.');
    }

    $entry = $archive->statIndex($index);
    if (!$entry || $entry['size'] > 10485760) {
        throw new RuntimeException('A worksheet in the Excel file is too large to import.');
    }

    $xml = $archive->getFromIndex($index);
    if ($xml === false) {
        throw new RuntimeException('Could not read the Excel worksheet.');
    }

    $document = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
    if (!$document) {
        throw new RuntimeException('The uploaded Excel file contains invalid worksheet data.');
    }

    return $document;
}

function getXlsxCellText(SimpleXMLElement $element, string $namespace): string
{
    $text = '';
    foreach ($element->children($namespace) as $child) {
        if ($child->getName() === 't') {
            $text .= (string) $child;
        } elseif ($child->getName() === 'r') {
            $text .= (string) ($child->children($namespace)->t ?? '');
        }
    }

    return $text;
}

function readFirstXlsxSheet(string $filePath): array
{
    $archive = new ZipArchive();
    if ($archive->open($filePath) !== true) {
        throw new RuntimeException('The uploaded file is not a valid .xlsx workbook.');
    }

    try {
        $workbook = loadXlsxXml($archive, 'xl/workbook.xml');
        $relationships = loadXlsxXml($archive, 'xl/_rels/workbook.xml.rels');
        $workbookNs = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relationshipNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $packageRelationshipNs = 'http://schemas.openxmlformats.org/package/2006/relationships';

        $sheets = $workbook->children($workbookNs)->sheets->children($workbookNs)->sheet;
        if (!isset($sheets[0])) {
            throw new RuntimeException('The Excel workbook does not contain a worksheet.');
        }
        $relationshipId = (string) $sheets[0]->attributes($relationshipNs)['id'];

        $relationshipTarget = '';
        foreach ($relationships->children($packageRelationshipNs)->Relationship as $relationship) {
            $relationshipAttributes = $relationship->attributes();
            if ((string) $relationshipAttributes['Id'] === $relationshipId) {
                $relationshipTarget = (string) $relationshipAttributes['Target'];
                break;
            }
        }
        if ($relationshipTarget === '' || strpos($relationshipTarget, '..') !== false) {
            throw new RuntimeException('Could not locate the first worksheet in the Excel workbook.');
        }

        $sheetPath = ltrim($relationshipTarget, '/');
        if (strpos($sheetPath, 'xl/') !== 0) {
            $sheetPath = 'xl/' . $sheetPath;
        }

        $sharedStrings = [];
        if ($archive->locateName('xl/sharedStrings.xml') !== false) {
            $sharedStringXml = loadXlsxXml($archive, 'xl/sharedStrings.xml');
            foreach ($sharedStringXml->children($workbookNs)->si as $sharedString) {
                $sharedStrings[] = getXlsxCellText($sharedString, $workbookNs);
            }
        }

        $sheet = loadXlsxXml($archive, $sheetPath);
        $rows = [];
        foreach ($sheet->children($workbookNs)->sheetData->children($workbookNs)->row as $row) {
            $values = [];
            foreach ($row->children($workbookNs)->c as $cell) {
                $cellAttributes = $cell->attributes();
                $reference = (string) $cellAttributes['r'];
                if (!preg_match('/^([A-Z]+)/', $reference, $matches)) {
                    continue;
                }

                $columnIndex = 0;
                foreach (str_split($matches[1]) as $letter) {
                    $columnIndex = ($columnIndex * 26) + ord($letter) - ord('A') + 1;
                }
                $columnIndex--;

                $cellType = (string) $cellAttributes['t'];
                $cellChildren = $cell->children($workbookNs);
                if ($cellType === 's') {
                    $sharedIndex = (int) $cellChildren->v;
                    $values[$columnIndex] = $sharedStrings[$sharedIndex] ?? '';
                } elseif ($cellType === 'inlineStr') {
                    $values[$columnIndex] = getXlsxCellText($cellChildren->is, $workbookNs);
                } else {
                    $values[$columnIndex] = (string) $cellChildren->v;
                }
            }
            if ($values) {
                ksort($values, SORT_NUMERIC);
                $rows[] = $values;
            }
            if (count($rows) > 10001) {
                throw new RuntimeException('The Excel file exceeds the 10,000-row import limit.');
            }
        }

        return $rows;
    } finally {
        $archive->close();
    }
}
