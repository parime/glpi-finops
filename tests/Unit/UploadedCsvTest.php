<?php

/**
 * -------------------------------------------------------------------------
 * FinOps plugin for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-finops
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Finops\Tests\Unit;

use GlpiPlugin\Finops\Import\CostImporter;
use GlpiPlugin\Finops\Import\CsvCostParser;
use GlpiPlugin\Finops\Import\UploadedCsv;
use PHPUnit\Framework\TestCase;

final class UploadedCsvTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'finops');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function error(string $content, array $values = []): string
    {
        file_put_contents($this->path, $content);

        return UploadedCsv::error($values + [
            'name' => 'vm.csv', 'tmp_name' => $this->path, 'size' => strlen($content), 'error' => UPLOAD_ERR_OK,
        ]);
    }

    public function testTextFilesAreAccepted(): void
    {
        $this->assertSame('', $this->error("name,host\nappli,HV-1\n"));
        $this->assertSame('', $this->error((string) gzencode("name,host\nappli,HV-1\n"), ['name' => 'vm.csv.gz']));
    }

    public function testOtherFilesAreRefused(): void
    {
        $this->assertNotSame('', UploadedCsv::error(null));
        $this->assertNotSame('', $this->error('', ['error' => UPLOAD_ERR_NO_FILE]));
        $this->assertNotSame(
            $this->error('', ['error' => UPLOAD_ERR_NO_FILE]),
            $this->error('', ['error' => UPLOAD_ERR_INI_SIZE])
        );
        $this->assertNotSame('', $this->error('a,b', ['name' => 'vm.exe']));
        $this->assertNotSame('', $this->error('a,b', ['size' => PHP_INT_MAX]));
        $this->assertNotSame('', $this->error("\x89PNG\r\n\x1A\n\0\0\0\rIHDR"));
        $this->assertNotSame('', $this->error((string) gzencode('a,b')), 'gzip under a .csv name');
    }

    public function testAnEmptyFileIsCalledEmpty(): void
    {
        $this->assertSame(CostImporter::errorLabel(CsvCostParser::E_EMPTY), $this->error(''));
        $this->assertNotSame(CostImporter::errorLabel(CsvCostParser::E_BINARY), $this->error(''));
    }
}
