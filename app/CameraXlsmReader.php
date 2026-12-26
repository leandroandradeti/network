<?php
declare(strict_types=1);

namespace NetworkMonitor;

use DOMDocument;
use DOMElement;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

final class CameraXlsmReader
{
    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const DOCUMENT_REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PACKAGE_REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const MAX_COMPRESSED_BYTES = 50 * 1024 * 1024;
    private const MAX_UNCOMPRESSED_BYTES = 128 * 1024 * 1024;
    private const MAX_ROWS_PER_SHEET = 25000;
    private const MAX_COLUMNS = 256;

    public function read(string $path): array
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xlsm') {
            throw new RuntimeException('A fonte de câmeras deve ser um arquivo .xlsm.');
        }
        $source = @fopen($path, 'rb');
        if (!is_resource($source)) {
            throw new RuntimeException('A planilha de câmeras não está acessível para a conta do serviço.');
        }
        $sourceStat = fstat($source);
        fclose($source);
        $fileSize = is_array($sourceStat) ? ($sourceStat['size'] ?? false) : false;
        if ($fileSize === false || $fileSize > self::MAX_COMPRESSED_BYTES) {
            throw new RuntimeException('A planilha excede o limite de 50 MB.');
        }
        if (!class_exists(PharData::class) || !class_exists(DOMDocument::class)) {
            throw new RuntimeException('As extensões Phar e DOM do PHP são necessárias para ler a planilha .xlsm.');
        }

        $temporaryBase = tempnam(sys_get_temp_dir(), 'nm-camera-');
        if ($temporaryBase === false) {
            throw new RuntimeException('Não foi possível criar uma cópia temporária segura da planilha.');
        }
        $temporaryPath = $temporaryBase . '.xlsm';
        if (!rename($temporaryBase, $temporaryPath)) {
            if (!unlink($temporaryBase)) {
                throw new RuntimeException('Não foi possível preparar nem remover a cópia temporária da planilha.');
            }
            throw new RuntimeException('Não foi possível preparar a cópia temporária da planilha.');
        }

        $workbook = null;
        $failure = null;
        try {
            if (!copy($path, $temporaryPath)) {
                throw new RuntimeException('Não foi possível copiar a planilha da origem de rede.');
            }
            $copiedSize = filesize($temporaryPath);
            if ($copiedSize === false || $copiedSize > self::MAX_COMPRESSED_BYTES) {
                throw new RuntimeException('A cópia da planilha excede o limite de 50 MB.');
            }
            $archive = new PharData($temporaryPath);
            $this->validateArchiveSize($archive);
            $workbook = $this->readWorkbook($archive);
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        unset($archive);
        if (!unlink($temporaryPath)) {
            throw new RuntimeException('Não foi possível remover a cópia temporária da planilha.', 0, $failure);
        }
        if ($failure instanceof RuntimeException) {
            throw $failure;
        }
        if ($failure !== null) {
            throw new RuntimeException('Não foi possível ler a planilha .xlsm: ' . $failure->getMessage(), 0, $failure);
        }
        if ($workbook === null) {
            throw new RuntimeException('A leitura da planilha não retornou dados.');
        }

        return $workbook;
    }

    private function validateArchiveSize(PharData $archive): void
    {
        $totalBytes = 0;
        $entries = new RecursiveIteratorIterator($archive);
        foreach ($entries as $entry) {
            if ($entry->isFile()) {
                $totalBytes += $entry->getSize();
                if ($totalBytes > self::MAX_UNCOMPRESSED_BYTES) {
                    throw new RuntimeException('O conteúdo descompactado da planilha excede 128 MB.');
                }
            }
        }
    }

    private function readWorkbook(PharData $archive): array
    {
        $workbook = $this->readXml($archive, 'xl/workbook.xml');
        $relationships = $this->readXml($archive, 'xl/_rels/workbook.xml.rels');
        $relationshipTargets = [];
        foreach ($relationships->getElementsByTagNameNS(self::PACKAGE_REL_NS, 'Relationship') as $relationship) {
            if (!$relationship instanceof DOMElement) {
                continue;
            }
            $id = $relationship->getAttribute('Id');
            $target = $relationship->getAttribute('Target');
            if ($id !== '' && $target !== '') {
                $relationshipTargets[$id] = $this->normalizeMemberPath($target);
            }
        }

        $sharedStrings = [];
        if ($this->memberExists($archive, 'xl/sharedStrings.xml')) {
            $sharedStringDocument = $this->readXml($archive, 'xl/sharedStrings.xml');
            foreach ($sharedStringDocument->getElementsByTagNameNS(self::MAIN_NS, 'si') as $item) {
                $sharedStrings[] = $item->textContent;
            }
        }

        $sheets = [];
        foreach ($workbook->getElementsByTagNameNS(self::MAIN_NS, 'sheet') as $sheet) {
            if (!$sheet instanceof DOMElement) {
                continue;
            }
            $relationshipId = $sheet->getAttributeNS(self::DOCUMENT_REL_NS, 'id');
            $member = $relationshipTargets[$relationshipId] ?? null;
            if ($member === null || !$this->memberExists($archive, $member)) {
                throw new RuntimeException('A planilha contém uma referência de aba inválida.');
            }

            $sheetDocument = $this->readXml($archive, $member);
            $rows = [];
            $rowNumbers = [];
            foreach ($sheetDocument->getElementsByTagNameNS(self::MAIN_NS, 'row') as $rowElement) {
                if (!$rowElement instanceof DOMElement) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS_PER_SHEET) {
                    throw new RuntimeException('Uma aba excede o limite de 25.000 linhas.');
                }
                $row = [];
                foreach ($rowElement->getElementsByTagNameNS(self::MAIN_NS, 'c') as $cell) {
                    if (!$cell instanceof DOMElement) {
                        continue;
                    }
                    $column = $this->columnIndex($cell->getAttribute('r'));
                    if ($column >= self::MAX_COLUMNS) {
                        throw new RuntimeException('A planilha excede o limite de 256 colunas.');
                    }
                    while (count($row) <= $column) {
                        $row[] = '';
                    }
                    $row[$column] = $this->cellValue($cell, $sharedStrings);
                }
                $rows[] = $row;
                $rowNumber = filter_var($rowElement->getAttribute('r'), FILTER_VALIDATE_INT);
                $rowNumbers[] = $rowNumber === false ? count($rowNumbers) + 1 : $rowNumber;
            }
            $sheets[] = [
                'name' => $sheet->getAttribute('name'),
                'rows' => $rows,
                'row_numbers' => $rowNumbers,
            ];
        }

        return ['sheets' => $sheets];
    }

    private function readXml(PharData $archive, string $member): DOMDocument
    {
        if (!$this->memberExists($archive, $member)) {
            throw new RuntimeException('A planilha está incompleta; não foi encontrado ' . $member . '.');
        }
        $xml = $archive[$member]->getContent();
        if (!is_string($xml) || $xml === '') {
            throw new RuntimeException('O XML ' . $member . ' está vazio ou ilegível.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new RuntimeException('A planilha contém uma declaração DOCTYPE não permitida.');
        }

        $document = new DOMDocument();
        $previousErrorMode = libxml_use_internal_errors(true);
        try {
            if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS)) {
                $error = libxml_get_last_error();
                $detail = $error === false ? '' : trim($error->message);
                throw new RuntimeException('XML inválido em ' . $member . ($detail === '' ? '.' : ': ' . $detail));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
        }

        return $document;
    }

    private function cellValue(DOMElement $cell, array $sharedStrings): string
    {
        $type = $cell->getAttribute('t');
        if ($type === 'inlineStr') {
            $inline = $cell->getElementsByTagNameNS(self::MAIN_NS, 'is')->item(0);
            return $inline?->textContent ?? '';
        }
        $value = $cell->getElementsByTagNameNS(self::MAIN_NS, 'v')->item(0)?->textContent ?? '';
        if ($type !== 's' || $value === '') {
            return $value;
        }

        $index = filter_var($value, FILTER_VALIDATE_INT);
        if ($index === false || !array_key_exists($index, $sharedStrings)) {
            throw new RuntimeException('A planilha contém um índice de texto compartilhado inválido.');
        }
        return $sharedStrings[$index];
    }

    private function columnIndex(string $reference): int
    {
        if (preg_match('/^([A-Z]+)/i', $reference, $matches) !== 1) {
            throw new RuntimeException('A planilha contém uma célula sem referência de coluna válida.');
        }
        $index = 0;
        foreach (str_split(strtoupper($matches[1])) as $character) {
            $index = ($index * 26) + ord($character) - ord('A') + 1;
            if ($index > self::MAX_COLUMNS) {
                throw new RuntimeException('A planilha excede o limite de 256 colunas.');
            }
        }
        return $index - 1;
    }

    private function normalizeMemberPath(string $target): string
    {
        $target = str_replace('\\', '/', $target);
        $path = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new RuntimeException('A planilha contém um caminho de aba inválido.');
            }
            $segments[] = $segment;
        }
        $member = implode('/', $segments);
        if (!str_starts_with($member, 'xl/')) {
            throw new RuntimeException('A planilha contém uma referência de aba inválida.');
        }
        return $member;
    }

    private function memberExists(PharData $archive, string $member): bool
    {
        return isset($archive[$member]) && $archive[$member]->isFile();
    }
}
