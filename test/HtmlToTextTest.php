<?php

//============================================================+
// File name   : HtmlToTextTest.php
// Begin       : 2026-12-17
//
// Description : Unit tests for the HTML to text and TSV converters
//               (shared/code/tce_functions_html2txt.php and
//               shared/code/tce_functions_general.php).
//
// License:
//    Copyright (C) 2004-2026 Nicola Asuni - Tecnick.com LTD
//    See LICENSE file for more information.
//============================================================+

namespace Test;

use PHPUnit\Framework\TestCase;

/**
 * @file
 * Tests for F_html_to_text() and F_html_to_TSV(). F_html_to_text() loads its dependencies with
 * paths relative to an application code directory, so the tests run from admin/code.
 * @package com.tecnick.tcexam.test
 */
final class HtmlToTextTest extends TestCase
{
    private string $cwd = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        chdir(__DIR__ . '/../admin/code');
        require_once __DIR__ . '/../shared/code/tce_functions_html2txt.php';
    }

    #[\Override]
    protected function tearDown(): void
    {
        chdir($this->cwd);
    }

    public function testHtmlToTextKeepsBackslashes(): void
    {
        $this->assertSame('a\\b [tex]\\frac{1}{2}[/tex]', \F_html_to_text('<p>a\\b [tex]\\frac{1}{2}[/tex]</p>'));
    }

    public function testHtmlToTsvKeepsBackslashes(): void
    {
        $this->assertSame('C:\\dir \\\'x\\\'', \F_html_to_TSV('C:\\dir \\\'x\\\''));
    }
}
