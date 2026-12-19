<?php

//============================================================+
// File name   : SessionFunctionsTest.php
// Begin       : 2026-06-22
//
// Description : Unit tests for the auth/security helpers in
//               shared/code/tce_functions_session.php
//
// License:
//    Copyright (C) 2004-2026 Nicola Asuni - Tecnick.com LTD
//    See LICENSE file for more information.
//============================================================+

namespace Test;

use PHPUnit\Framework\TestCase;

/**
 * @file
 * Tests for password hashing and the K_RANDOM_SECURITY fail-closed guard (H1 regression).
 * @package com.tecnick.tcexam.test
 */
final class SessionFunctionsTest extends TestCase
{
    public function testPasswordHashRoundTrip(): void
    {
        $hash = \getPasswordHash('s3cr3t-passphrase');
        $this->assertIsString($hash);
        $this->assertNotSame('s3cr3t-passphrase', $hash); // never stored in clear
        $this->assertTrue(\checkPassword('s3cr3t-passphrase', $hash));
        $this->assertFalse(\checkPassword('wrong', $hash));
    }

    /**
     * H1 regression guard: the result-access token must fail closed while K_RANDOM_SECURITY is
     * left at any shipped/insecure value, so a default install cannot be probed with forged tokens.
     */
    public function testRandomSecurityRejectsInsecureValues(): void
    {
        $this->assertFalse(\F_isRandomSecurityConfigured(''));
        $this->assertFalse(\F_isRandomSecurityConfigured('CHANGE_THIS_K_RANDOM_SECURITY'));
        $this->assertFalse(\F_isRandomSecurityConfigured('mkTzxf8WwUxwvj6w'));
    }

    public function testRandomSecurityAcceptsConfiguredSecret(): void
    {
        $this->assertTrue(\F_isRandomSecurityConfigured(\bin2hex(\random_bytes(16))));
        // the no-argument form reads the configured K_RANDOM_SECURITY from the test bootstrap
        $this->assertTrue(\F_isRandomSecurityConfigured());
    }

    /**
     * The CSRF token depends on the full session ID, whatever the length of the script path.
     */
    public function testCsrfTokenDependsOnSessionId(): void
    {
        $previous = (string) \session_id();
        \session_id(\str_repeat('a', 32));
        $token = \F_getCSRFToken();
        $this->assertTrue(\checkCSRFToken($token));
        \session_id(\str_repeat('a', 31) . 'b');
        $this->assertFalse(\checkCSRFToken($token));
        $this->assertFalse(\checkCSRFToken(null));
        \session_id($previous);
    }

    /**
     * The handler provides create_sid() and validateId(), which PHP 8.6 expects from every
     * SessionHandlerInterface implementation.
     */
    public function testSessionHandlerImplementsIdInterfaces(): void
    {
        $handler = (new \ReflectionClass('TCExamSessionHandler'))->newInstance();
        $this->assertInstanceOf(\SessionHandlerInterface::class, $handler);
        $this->assertInstanceOf(\SessionIdInterface::class, $handler);
        $this->assertInstanceOf(\SessionUpdateTimestampHandlerInterface::class, $handler);
    }

    public function testSessionHandlerCreatesWellFormedIds(): void
    {
        $handler = self::newSessionHandler();
        $first = $handler->create_sid();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $first);
        $this->assertNotSame($first, $handler->create_sid());
        $this->assertTrue($handler->validateId($first));
    }

    public function testSessionHandlerRejectsMalformedIds(): void
    {
        $handler = self::newSessionHandler();
        $this->assertTrue($handler->validateId(\str_repeat('0', 32)));
        $this->assertFalse($handler->validateId(''));
        $this->assertFalse($handler->validateId(\str_repeat('a', 31)));
        $this->assertFalse($handler->validateId(\str_repeat('a', 33)));
        $this->assertFalse($handler->validateId(\str_repeat('A', 32)));
        $this->assertFalse($handler->validateId(\str_repeat('g', 32)));
        $this->assertFalse($handler->validateId(\str_repeat('a', 32) . "\n"));
    }

    /**
     * Instantiate TCExamSessionHandler by name, typed by the session interfaces it implements.
     */
    private static function newSessionHandler(): \SessionIdInterface&\SessionUpdateTimestampHandlerInterface
    {
        $handler = (new \ReflectionClass('TCExamSessionHandler'))->newInstance();
        self::assertInstanceOf(\SessionIdInterface::class, $handler);
        self::assertInstanceOf(\SessionUpdateTimestampHandlerInterface::class, $handler);
        return $handler;
    }
}
