<?php

//============================================================+
// File name   : ConstructorReturnTest.php
// Begin       : 2026-12-19
//
// Description : Checks that the XML question importer constructor
//               (admin/code/tce_class_import_xml.php) returns no value.
//
// License:
//    Copyright (C) 2004-2026 Nicola Asuni - Tecnick.com LTD
//    See LICENSE file for more information.
//============================================================+

namespace Test;

use PHPUnit\Framework\TestCase;

/**
 * @file
 * Tests that constructors return no value, which PHP 8.6 deprecates. The constructor body is
 * scanned with the tokenizer because the class needs an uploaded file and a database to run.
 * @package com.tecnick.tcexam.test
 */
final class ConstructorReturnTest extends TestCase
{
    public function testXmlQuestionImporterConstructorReturnsNoValue(): void
    {
        $file = __DIR__ . '/../admin/code/tce_class_import_xml.php';
        $code = \file_get_contents($file);
        $this->assertIsString($code);
        $this->assertSame([], self::valueReturnsInConstructor($code));
    }

    /**
     * Return the line numbers of `return <expr>;` statements in the first __construct() body.
     * @return list<int>
     */
    private static function valueReturnsInConstructor(string $code): array
    {
        $lines = [];
        $inParams = false;
        $inBody = false;
        $parens = 0;
        $depth = 0;
        $returnLine = 0;
        foreach (\PhpToken::tokenize($code) as $tok) {
            if ($tok->isIgnorable()) {
                continue;
            }

            if ($returnLine > 0) {
                if ($tok->text !== ';') {
                    $lines[] = $returnLine;
                }

                $returnLine = 0;
            }

            if (!$inParams && !$inBody) {
                $inParams = $tok->text === '__construct';
            } elseif ($inParams) {
                if ($tok->text === '(') {
                    ++$parens;
                } elseif ($tok->text === ')' && --$parens === 0) {
                    $inParams = false;
                    $inBody = true;
                }
            } elseif ($tok->text === '{' || $tok->is(\T_DOLLAR_OPEN_CURLY_BRACES)) {
                ++$depth;
            } elseif ($tok->text === '}' && --$depth === 0) {
                break;
            } elseif ($tok->is(\T_RETURN)) {
                $returnLine = $tok->line;
            }
        }

        return $lines;
    }
}
