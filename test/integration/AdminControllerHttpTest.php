<?php

//============================================================+
// File name   : AdminControllerHttpTest.php
// Begin       : 2026-06-22
//
// Description : Authenticated HTTP-level integration tests for the admin
//               controllers converted off the register-globals emulation
//               (plan Stage 8.2). Logs in as an administrator against the
//               app-under-test container and exercises the controllers.
//
// License:
//    Copyright (C) 2004-2026 Nicola Asuni - Tecnick.com LTD
//    See LICENSE file for more information.
//============================================================+

namespace Test\Integration;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @file
 * Authenticated HTTP-level integration tests. Establishes an admin session against the
 * app-under-test container, then verifies the Stage 8.2-converted admin controllers load and
 * process input correctly through the real auth/session/CSRF machinery.
 * @package com.tecnick.tcexam.test
 */
final class AdminControllerHttpTest extends AppHttpTestCase
{
    /** Known password seeded for the 'admin' user so the test can authenticate. */
    private const string ADMIN_PW = 'itest-admin-pw-7Q2cl8k8ec';

    /**
     * Cached authenticated cookies (log in once for the whole class).
     *
     * @var array<string,string>
     */
    private static array $authCookies = [];

    /** Guard so the admin password is seeded only once. */
    private static bool $seeded = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAdminPassword();
    }

    /** Open a direct database connection via the DAL (for seeding/assertions). */
    private function dbConnect(): mixed
    {
        $type = (string) getenv('TCEXAM_DB_TYPE');
        $dal = $type === 'POSTGRESQL'
            ? __DIR__ . '/../../shared/code/tce_db_dal_postgresql.php'
            : __DIR__ . '/../../shared/code/tce_db_dal_mysqli.php';
        require_once $dal;

        return \F_db_connect(
            (string) getenv('TCEXAM_DB_HOST'),
            (string) getenv('TCEXAM_DB_PORT'),
            (string) getenv('TCEXAM_DB_USER'),
            (string) getenv('TCEXAM_DB_PASSWORD'),
            (string) getenv('TCEXAM_DB_NAME'),
        );
    }

    /** Set the 'admin' user's password to a known value via the DAL (portable bcrypt hash). */
    private function seedAdminPassword(): void
    {
        if (self::$seeded) {
            return;
        }

        $db = $this->dbConnect();
        $this->assertNotFalse($db, 'seed: database connection should open');

        $hash = password_hash(self::ADMIN_PW, PASSWORD_DEFAULT);
        $ok = \F_db_query("UPDATE tce_users SET user_password='" . $hash . "' WHERE user_name='admin'", $db);
        $this->assertNotFalse($ok, 'seed: admin password update should succeed');
        \F_db_close($db);

        self::$seeded = true;
    }

    /** Run a write/DDL statement via the DAL. */
    private function dbExec(string $sql): void
    {
        $db = $this->dbConnect();
        \F_db_query($sql, $db);
        \F_db_close($db);
    }

    /** Return the first column of the first row of a query, or null if no row. */
    private function dbScalar(string $sql): ?string
    {
        $db = $this->dbConnect();
        $res = \F_db_query($sql, $db);
        $val = null;
        if ($res !== false) {
            $row = \F_db_fetch_assoc($res);
            if (\is_array($row)) {
                $val = (string) reset($row);
            }
        }
        \F_db_close($db);

        return $val;
    }

    /** Return the id of the group with the given name, or 0 if absent. */
    private function groupIdByName(string $name): int
    {
        return (int) ($this->dbScalar("SELECT group_id FROM tce_user_groups WHERE group_name='" . $name . "'") ?? '0');
    }

    /** Ensure a group with the given name exists; return its id. */
    private function ensureGroup(string $name): int
    {
        $id = $this->groupIdByName($name);
        if ($id === 0) {
            $this->dbExec("INSERT INTO tce_user_groups (group_name) VALUES ('" . $name . "')");
            $id = $this->groupIdByName($name);
        }

        return $id;
    }

    /** Return the id of the user with the given name, or 0 if absent. */
    private function userIdByName(string $name): int
    {
        return (int) ($this->dbScalar("SELECT user_id FROM tce_users WHERE user_name='" . $name . "'") ?? '0');
    }

    /** True when the given user is linked to the given group. */
    private function userInGroup(int $userId, int $groupId): bool
    {
        $n = (int) (
            $this->dbScalar(
                'SELECT COUNT(*) FROM tce_usrgroups WHERE usrgrp_user_id='
                . $userId
                . ' AND usrgrp_group_id='
                . $groupId,
            ) ?? '0'
        );

        return $n > 0;
    }

    /** Remove a test user (and its group links) by name. */
    private function deleteUserByName(string $name): void
    {
        $id = $this->userIdByName($name);
        if ($id > 0) {
            $this->dbExec('DELETE FROM tce_usrgroups WHERE usrgrp_user_id=' . $id);
            $this->dbExec('DELETE FROM tce_users WHERE user_id=' . $id);
        }
    }

    /** Remove a test group (and its links) by id. */
    private function deleteGroupById(int $id): void
    {
        if ($id > 0) {
            $this->dbExec('DELETE FROM tce_usrgroups WHERE usrgrp_group_id=' . $id);
            $this->dbExec('DELETE FROM tce_user_groups WHERE group_id=' . $id);
        }
    }

    /**
     * Log in as admin once and cache the authenticated session cookies.
     *
     * @return array<string,string>
     */
    private function login(): array
    {
        if (self::$authCookies !== []) {
            return self::$authCookies;
        }

        // GET an admin page to obtain a session cookie, then POST the login credentials to it.
        [, , $cookies] = $this->http('GET', '/admin/code/index.php');
        [, , $cookies] = $this->http('POST', '/admin/code/index.php', $cookies, [
            'logaction' => 'login',
            'xuser_name' => 'admin',
            'xuser_password' => self::ADMIN_PW,
        ]);

        self::$authCookies = $cookies;
        return self::$authCookies;
    }

    public function testAdminLoginSucceeds(): void
    {
        $cookies = $this->login();
        [$status, $body] = $this->http('GET', '/admin/code/index.php', $cookies);

        $this->assertSame(200, $status);
        $this->assertStringNotContainsString(
            'form_login',
            $body,
            'an authenticated session should not see the login form',
        );
    }

    /**
     * The admin controllers converted off the register-globals emulation in Stage 8.2.
     *
     * @return array<string,array{0:string}>
     */
    public static function convertedAdminControllers(): array
    {
        $files = [
            'tce_edit_answer.php',
            'tce_edit_group.php',
            'tce_edit_module.php',
            'tce_edit_question.php',
            'tce_edit_subject.php',
            'tce_edit_sslcerts.php',
            'tce_filemanager.php',
            'tce_select_mediafile.php',
            'tce_edit_backup.php',
            'tce_edit_user.php',
            'tce_edit_test.php',
            'tce_edit_rating.php',
            'tce_import_users.php',
            'tce_select_users.php',
            'tce_select_tests.php',
            'tce_show_all_questions.php',
            'tce_show_result_allusers.php',
            'tce_show_result_user.php',
        ];
        $cases = [];
        foreach ($files as $f) {
            $cases[$f] = ['/admin/code/' . $f];
        }

        return $cases;
    }

    #[DataProvider('convertedAdminControllers')]
    public function testConvertedAdminControllerLoadsAuthenticated(string $path): void
    {
        $cookies = $this->login();
        [$status, $body] = $this->http('GET', $path, $cookies);

        // A converted controller's explicit $_POST reads run at load time; a fatal there (e.g. a
        // bad conversion) would surface as a 500 (display_errors is off) or a PHP error in the body.
        $this->assertLessThan(500, $status, $path . ' should load without a server error');
        $this->assertStringNotContainsStringIgnoringCase(
            'Parse error',
            $body,
            $path . ' should have no PHP parse error',
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'Fatal error',
            $body,
            $path . ' should have no PHP fatal error',
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'Uncaught',
            $body,
            $path . ' should have no uncaught exception',
        );
        // Authenticated: the page must not have bounced us back to the login form.
        $this->assertStringNotContainsString('form_login', $body, $path . ' should be reachable while authenticated');
    }

    /**
     * End-to-end exercise of a converted POST path: add a group, then delete it through the
     * confirm/forcedelete flow (which runs the Stage 8.2-converted `$_POST['forcedelete']` read),
     * going through the real menu_mode dispatch + CSRF validation.
     */
    public function testGroupAddAndForceDeleteFlow(): void
    {
        $cookies = $this->login();
        $name = 'itest_grp_http';

        // A CSRF token rendered in any form is valid for the whole session (it verifies against the
        // session's plaintext token), so one extracted token serves all the POSTs below.
        [$status, $body] = $this->http('GET', '/admin/code/tce_edit_group.php', $cookies);
        $this->assertSame(200, $status);
        $token = self::extractCsrfToken($body);
        $this->assertNotNull($token, 'the group editor should expose a CSRF token');

        // 1) Add the group (menu_mode 'add' → INSERT). The button value is irrelevant; presence
        //    of the 'add' key drives the dispatch.
        [$status] = $this->http('POST', '/admin/code/tce_edit_group.php', $cookies, [
            'add' => '1',
            'group_name' => $name,
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status, 'the add submission should be accepted');
        $id = $this->groupIdByName($name);
        $this->assertGreaterThan(0, $id, 'the group should have been created via the add POST');

        // 2) Request the delete confirmation (menu_mode 'delete') to obtain the forcedelete button
        //    value (the localized "delete" word the converted code compares against).
        [$status, $body] = $this->http('POST', '/admin/code/tce_edit_group.php', $cookies, [
            'delete' => '1',
            'group_id' => (string) $id,
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status);
        $this->assertSame(
            1,
            preg_match('/name="forcedelete"[^>]*value="([^"]+)"/', $body, $m),
            'the confirm form should render a forcedelete button',
        );
        $forceValue = $m[1];

        // 3) Confirm the deletion (menu_mode 'forcedelete' → runs the converted $_POST read).
        [$status] = $this->http('POST', '/admin/code/tce_edit_group.php', $cookies, [
            'forcedelete' => $forceValue,
            'group_id' => (string) $id,
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status, 'the forcedelete submission should be accepted');
        $this->assertSame(
            0,
            $this->groupIdByName($name),
            'the group should have been deleted via the forcedelete POST',
        );
    }

    /**
     * Regression test for the Stage 8.2 array bug fix: the `user_groups[]` multi-select was never
     * set by the old register-globals emulation (it skipped arrays via is_string), so group
     * assignment was silently broken. With the explicit `$_POST['user_groups'] ?? []` read, adding
     * a user with a selected group must actually link the user to that group.
     */
    public function testAddUserAssignsGroups(): void
    {
        $cookies = $this->login();
        $userName = 'itest_user_http';
        $groupId = $this->ensureGroup('itest_ug_grp');
        $this->assertGreaterThan(0, $groupId);
        $this->deleteUserByName($userName); // start clean

        [$status, $body] = $this->http('GET', '/admin/code/tce_edit_user.php', $cookies);
        $this->assertSame(200, $status);
        $token = self::extractCsrfToken($body);
        $this->assertNotNull($token, 'the user editor should expose a CSRF token');

        // Add a user with the group selected (user_groups[] is the multi-select array field).
        [$status] = $this->http('POST', '/admin/code/tce_edit_user.php', $cookies, [
            'add' => '1',
            'user_name' => $userName,
            'newpassword' => 'Itest-pw-123456',
            'newpassword_repeat' => 'Itest-pw-123456',
            'user_level' => '1',
            'user_groups' => [(string) $groupId],
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status, 'the add-user submission should be accepted');

        $userId = $this->userIdByName($userName);
        $this->assertGreaterThan(0, $userId, 'the user should have been created');
        $this->assertTrue(
            $this->userInGroup($userId, $groupId),
            'the user_groups[] array must be read and persisted (Stage 8.2 array bug fix)',
        );

        // Cleanup.
        $this->deleteUserByName($userName);
        $this->deleteGroupById($groupId);
    }

    /**
     * Regression test: editing a user must preserve the round-tripped system fields user_regdate
     * and user_ip (hidden form fields). They were emulation-provided; without the explicit reads
     * the UPDATE would blank them.
     */
    public function testEditUserUpdatePreservesRoundTrippedFields(): void
    {
        $cookies = $this->login();
        $name = 'itest_user_upd';
        $newName = 'itest_user_upd2';
        $this->deleteUserByName($name);
        $this->deleteUserByName($newName);

        $hash = password_hash('x', PASSWORD_DEFAULT);
        $this->dbExec(
            'INSERT INTO tce_users (user_regdate,user_ip,user_name,user_password,user_level) '
            . "VALUES ('2020-01-01 00:00:00','1.2.3.4','"
            . $name
            . "','"
            . $hash
            . "',1)",
        );
        $id = $this->userIdByName($name);
        $this->assertGreaterThan(0, $id);

        [$status, $body] = $this->http('GET', '/admin/code/tce_edit_user.php?user_id=' . $id, $cookies);
        $this->assertSame(200, $status);
        $token = self::extractCsrfToken($body);
        $this->assertNotNull($token);

        // Update the name, round-tripping the hidden system fields exactly as the browser form does.
        [$status] = $this->http('POST', '/admin/code/tce_edit_user.php', $cookies, [
            'update' => '1',
            'confirmupdate' => '1',
            'user_id' => (string) $id,
            'user_name' => $newName,
            'user_level' => '1',
            'user_regdate' => '2020-01-01 00:00:00',
            'user_ip' => '1.2.3.4',
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status);

        $this->assertSame(
            $newName,
            $this->dbScalar('SELECT user_name FROM tce_users WHERE user_id=' . $id),
            'user_name should be updated',
        );
        $this->assertStringStartsWith(
            '2020-01-01',
            (string) $this->dbScalar('SELECT user_regdate FROM tce_users WHERE user_id=' . $id),
            'user_regdate must be preserved',
        );
        $this->assertSame(
            '1.2.3.4',
            $this->dbScalar('SELECT user_ip FROM tce_users WHERE user_id=' . $id),
            'user_ip must be preserved',
        );
        $this->assertSame(
            $hash,
            $this->dbScalar('SELECT user_password FROM tce_users WHERE user_id=' . $id),
            'user_password must be preserved',
        );

        $this->deleteUserByName($newName);
        $this->deleteUserByName($name);
    }

    /** Insert a user with a known password hash and OTP key; return its id. */
    private function seedUserWithOtp(string $name, string $hash, string $otpkey): int
    {
        $this->deleteUserByName($name);
        $this->dbExec(
            'INSERT INTO tce_users (user_regdate,user_ip,user_name,user_password,user_level,user_otpkey) '
            . "VALUES ('2020-01-01 00:00:00','1.2.3.4','"
            . $name
            . "','"
            . $hash
            . "',1,'"
            . $otpkey
            . "')",
        );

        return $this->userIdByName($name);
    }

    /**
     * Load the user editor and POST an update for the given user with the given extra fields.
     *
     * @param array<string,string> $fields
     * @return array{0:int,1:string} status and response body
     */
    private function postUserUpdate(int $id, string $name, array $fields): array
    {
        $cookies = $this->login();
        [$status, $body] = $this->http('GET', '/admin/code/tce_edit_user.php?user_id=' . $id, $cookies);
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString(
            'name="user_password"',
            $body,
            'the password hash must not be sent to the browser',
        );
        $token = self::extractCsrfToken($body);
        $this->assertNotNull($token);

        [$status, $body] = $this->http('POST', '/admin/code/tce_edit_user.php', $cookies, array_merge([
            'update' => '1',
            'confirmupdate' => '1',
            'user_id' => (string) $id,
            'user_name' => $name,
            'user_level' => '1',
            'user_regdate' => '2020-01-01 00:00:00',
            'user_ip' => '1.2.3.4',
            'csrf_token' => $token,
        ], $fields));

        return [$status, $body];
    }

    /** Updating a user without a new password keeps the stored password hash and OTP key. */
    public function testEditUserUpdateKeepsPasswordAndOtpKey(): void
    {
        $name = 'itest_user_keep';
        $hash = password_hash('keep-pw-1', PASSWORD_DEFAULT);
        $otp = 'ABCDEFGHIJKLMNOP';
        $id = $this->seedUserWithOtp($name, $hash, $otp);
        $this->assertGreaterThan(0, $id);

        [$status] = $this->postUserUpdate($id, $name, ['user_firstname' => 'Changed', 'user_otpkey' => $otp]);
        $this->assertSame(200, $status);

        $this->assertSame('Changed', $this->dbScalar('SELECT user_firstname FROM tce_users WHERE user_id=' . $id));
        $this->assertSame($hash, $this->dbScalar('SELECT user_password FROM tce_users WHERE user_id=' . $id));
        $this->assertSame($otp, $this->dbScalar('SELECT user_otpkey FROM tce_users WHERE user_id=' . $id));

        $this->deleteUserByName($name);
    }

    /** An update that does not submit the OTP key field keeps the stored key. */
    public function testEditUserUpdateWithoutOtpKeyFieldKeepsKey(): void
    {
        $name = 'itest_user_nootp';
        $hash = password_hash('keep-pw-4', PASSWORD_DEFAULT);
        $otp = 'ABCDEFGHIJKLMNOP';
        $id = $this->seedUserWithOtp($name, $hash, $otp);

        [$status] = $this->postUserUpdate($id, $name, ['user_firstname' => 'NoOtpField']);
        $this->assertSame(200, $status);

        $this->assertSame('NoOtpField', $this->dbScalar('SELECT user_firstname FROM tce_users WHERE user_id=' . $id));
        $this->assertSame($otp, $this->dbScalar('SELECT user_otpkey FROM tce_users WHERE user_id=' . $id));
        $this->assertSame($hash, $this->dbScalar('SELECT user_password FROM tce_users WHERE user_id=' . $id));

        $this->deleteUserByName($name);
    }

    /** An unchanged stored OTP key is kept even when it does not match the format of new keys. */
    public function testEditUserUpdateKeepsUnchangedNonStandardOtpKey(): void
    {
        $name = 'itest_user_oldotp';
        $hash = password_hash('keep-pw-5', PASSWORD_DEFAULT);
        $otp = 'MFRGG===';
        $id = $this->seedUserWithOtp($name, $hash, $otp);

        [$status] = $this->postUserUpdate($id, $name, ['user_firstname' => 'OldOtp', 'user_otpkey' => $otp]);
        $this->assertSame(200, $status);

        $this->assertSame('OldOtp', $this->dbScalar('SELECT user_firstname FROM tce_users WHERE user_id=' . $id));
        $this->assertSame($otp, $this->dbScalar('SELECT user_otpkey FROM tce_users WHERE user_id=' . $id));

        $this->deleteUserByName($name);
    }

    /** A new OTP key entered with spaces and lowercase letters is stored normalized. */
    public function testEditUserUpdateStoresNormalizedOtpKey(): void
    {
        $name = 'itest_user_normotp';
        $hash = password_hash('keep-pw-6', PASSWORD_DEFAULT);
        $id = $this->seedUserWithOtp($name, $hash, 'ABCDEFGHIJKLMNOP');

        [$status] = $this->postUserUpdate($id, $name, ['user_otpkey' => ' jbsw y3dp ehpk 3pxp ']);
        $this->assertSame(200, $status);

        $this->assertSame(
            'JBSWY3DPEHPK3PXP',
            $this->dbScalar('SELECT user_otpkey FROM tce_users WHERE user_id=' . $id),
        );
        $this->assertSame($hash, $this->dbScalar('SELECT user_password FROM tce_users WHERE user_id=' . $id));

        $this->deleteUserByName($name);
    }

    /** Setting a new password stores a new hash and a new OTP key. */
    public function testEditUserUpdateWithNewPasswordChangesHashAndOtpKey(): void
    {
        $name = 'itest_user_newpw';
        $hash = password_hash('old-pw-1', PASSWORD_DEFAULT);
        $otp = 'ABCDEFGHIJKLMNOP';
        $id = $this->seedUserWithOtp($name, $hash, $otp);

        [$status] = $this->postUserUpdate($id, $name, [
            'newpassword' => 'New-pw-12345',
            'newpassword_repeat' => 'New-pw-12345',
            'user_otpkey' => $otp,
        ]);
        $this->assertSame(200, $status);

        $stored = (string) $this->dbScalar('SELECT user_password FROM tce_users WHERE user_id=' . $id);
        $this->assertTrue(password_verify('New-pw-12345', $stored), 'the new password must verify');
        $newOtp = (string) $this->dbScalar('SELECT user_otpkey FROM tce_users WHERE user_id=' . $id);
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{16}$/', $newOtp);
        $this->assertNotSame($otp, $newOtp, 'a new OTP key is generated with a new password');

        $this->deleteUserByName($name);
    }

    /** An empty OTP key field clears the key and keeps the password hash. */
    public function testEditUserUpdateWithEmptyOtpKeyClearsKey(): void
    {
        $name = 'itest_user_clrotp';
        $hash = password_hash('keep-pw-2', PASSWORD_DEFAULT);
        $id = $this->seedUserWithOtp($name, $hash, 'ABCDEFGHIJKLMNOP');

        [$status] = $this->postUserUpdate($id, $name, ['user_otpkey' => '']);
        $this->assertSame(200, $status);

        $this->assertNull($this->dbScalarOrNull('SELECT user_otpkey FROM tce_users WHERE user_id=' . $id));
        $this->assertSame($hash, $this->dbScalar('SELECT user_password FROM tce_users WHERE user_id=' . $id));

        $this->deleteUserByName($name);
    }

    /** An invalid OTP key is rejected and the row is left unchanged. */
    public function testEditUserUpdateWithInvalidOtpKeyIsRejected(): void
    {
        $name = 'itest_user_badotp';
        $hash = password_hash('keep-pw-3', PASSWORD_DEFAULT);
        $otp = 'ABCDEFGHIJKLMNOP';
        $id = $this->seedUserWithOtp($name, $hash, $otp);

        [$status] = $this->postUserUpdate($id, $name, ['user_firstname' => 'Rejected', 'user_otpkey' => 'abc!']);
        $this->assertSame(200, $status);

        $this->assertNotSame(
            'Rejected',
            $this->dbScalarOrNull('SELECT user_firstname FROM tce_users WHERE user_id=' . $id),
        );
        $this->assertSame($otp, $this->dbScalar('SELECT user_otpkey FROM tce_users WHERE user_id=' . $id));
        $this->assertSame($hash, $this->dbScalar('SELECT user_password FROM tce_users WHERE user_id=' . $id));

        $this->deleteUserByName($name);
    }

    /** Return the first column of the first row of a query, keeping SQL NULL as null. */
    private function dbScalarOrNull(string $sql): ?string
    {
        $db = $this->dbConnect();
        $res = \F_db_query($sql, $db);
        $val = null;
        if ($res !== false) {
            $row = \F_db_fetch_assoc($res);
            if (\is_array($row)) {
                $first = reset($row);
                $val = $first === null ? null : (string) $first;
            }
        }
        \F_db_close($db);

        return $val;
    }

    /** Regression test: adding a test via the converted edit_test controller persists it. */
    public function testEditTestAddPersists(): void
    {
        $cookies = $this->login();
        $name = 'itest_test_http';
        $this->dbExec("DELETE FROM tce_tests WHERE test_name='" . $name . "'");

        [$status, $body] = $this->http('GET', '/admin/code/tce_edit_test.php', $cookies);
        $this->assertSame(200, $status);
        $token = self::extractCsrfToken($body);
        $this->assertNotNull($token);

        // Satisfy ff_required = test_name,test_description,test_ip_range,test_duration_time,test_score_right.
        [$status] = $this->http('POST', '/admin/code/tce_edit_test.php', $cookies, [
            'add' => '1',
            'test_name' => $name,
            'test_description' => 'itest description',
            'test_ip_range' => '0.0.0.0',
            'test_duration_time' => '60',
            'test_score_right' => '1',
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status, 'the add-test submission should be accepted');

        $id = (int) ($this->dbScalar("SELECT test_id FROM tce_tests WHERE test_name='" . $name . "'") ?? '0');
        $this->assertGreaterThan(
            0,
            $id,
            'edit_test add must create the test (converted form fields read from $_REQUEST)',
        );

        $this->dbExec('DELETE FROM tce_tests WHERE test_id=' . $id);
    }

    /**
     * Regression test for the dynamic `${$keyname}` → `$_POST[$keyname]` conversion plus the
     * self-referential `$new_group_id` read: the select_users 'addgroup' action reads the selected
     * userid<N> checkbox and the target group id, both formerly emulation-provided.
     */
    public function testSelectUsersAddGroupReadsSelection(): void
    {
        $cookies = $this->login();
        $userName = 'itest_su_user';
        $this->deleteUserByName($userName);
        $groupId = $this->ensureGroup('itest_su_group');

        $hash = password_hash('x', PASSWORD_DEFAULT);
        $this->dbExec(
            'INSERT INTO tce_users (user_regdate,user_ip,user_name,user_password,user_level) '
            . "VALUES ('2020-01-01 00:00:00','0.0.0.0','"
            . $userName
            . "','"
            . $hash
            . "',1)",
        );
        $userId = $this->userIdByName($userName);
        $this->assertGreaterThan(0, $userId);
        $this->assertFalse($this->userInGroup($userId, $groupId), 'precondition: user is not yet in the group');

        // The CSRF token is bound to the entry script, so fetch it from this controller's own page.
        [, $form] = $this->http('GET', '/admin/code/tce_select_users.php', $cookies);
        $token = self::extractCsrfToken($form) ?? '';

        // 'addgroup': the position-1 checkbox (userid1) selects our user; new_group_id is the target.
        [$status] = $this->http('POST', '/admin/code/tce_select_users.php', $cookies, [
            'addgroup' => '1',
            'new_group_id' => (string) $groupId,
            'userid1' => (string) $userId,
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status);
        $this->assertTrue(
            $this->userInGroup($userId, $groupId),
            'addgroup must read the userid<N> selection ($_POST[$keyname]) and the self-ref $new_group_id',
        );

        $this->deleteUserByName($userName);
        $this->deleteGroupById($groupId);
    }

    /**
     * Regression test for the `$itemcount` count-bound loop + the dynamic `${$keyname}` →
     * `$_POST[$keyname]` conversion: show_result_allusers deletes the selected test-result rows.
     */
    public function testDeleteSelectedTestResult(): void
    {
        $cookies = $this->login();
        $adminId = $this->userIdByName('admin');

        // A real test row is required (testuser_test_id has a FK to tce_tests); none are seeded.
        // Owned by admin so the results page is authorized to render.
        $this->dbExec(
            "INSERT INTO tce_tests (test_name,test_description,test_user_id) VALUES ('itest_res_test','d',"
            . $adminId
            . ')',
        );
        $testId = (int) ($this->dbScalar("SELECT test_id FROM tce_tests WHERE test_name='itest_res_test'") ?? '0');
        $this->assertGreaterThan(0, $testId);

        $this->dbExec(
            'INSERT INTO tce_tests_users (testuser_test_id,testuser_user_id,testuser_creation_time) '
            . 'VALUES ('
            . $testId
            . ','
            . $adminId
            . ",'2020-01-01 00:00:00')",
        );
        $tid = (int) (
            $this->dbScalar(
                'SELECT testuser_id FROM tce_tests_users WHERE testuser_test_id='
                . $testId
                . ' ORDER BY testuser_id DESC',
            ) ?? '0'
        );
        $this->assertGreaterThan(0, $tid);

        // CSRF token is entry-script-bound: fetch it from this controller's own results page.
        [, $form] = $this->http('GET', '/admin/code/tce_show_result_allusers.php?test_id=' . $testId, $cookies);
        $token = self::extractCsrfToken($form);
        $this->assertNotNull($token, 'the results page should expose a CSRF token');

        // 'delete': $itemcount bounds the loop; testuserid1 is the selected row.
        [$status] = $this->http('POST', '/admin/code/tce_show_result_allusers.php', $cookies, [
            'delete' => '1',
            'itemcount' => '1',
            'testuserid1' => (string) $tid,
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status);
        $this->assertSame(
            '0',
            $this->dbScalar('SELECT COUNT(*) FROM tce_tests_users WHERE testuser_id=' . $tid),
            'delete must read $itemcount and the testuserid<N> selection',
        );
    }

    /** 1x1 PNG image. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /** Absolute cache directory of the app-under-test (see docker/test-app-entrypoint.sh). */
    private const string APP_CACHE = '/var/www/html/cache/';

    /**
     * Return a CSRF token rendered by the given page.
     *
     * @param array<string,string> $cookies Session cookies.
     */
    private function tokenFor(string $path, array $cookies): string
    {
        [, $body] = $this->http('GET', $path, $cookies);
        $token = self::extractCsrfToken($body);
        $this->assertNotNull($token, $path . ' should expose a CSRF token');

        return $token;
    }

    /**
     * Upload a file through the File Manager as the logged-in administrator.
     *
     * @param array<string,string> $cookies Session cookies.
     */
    private function uploadMedia(array $cookies, string $filename, string $content): void
    {
        $this->httpMultipart(
            '/admin/code/tce_filemanager.php',
            $cookies,
            ['sendfile' => '1', 'csrf_token' => $this->tokenFor('/admin/code/tce_filemanager.php', $cookies)],
            ['userfile' => [$filename, $content]],
        );
    }

    /**
     * Return the backup files listed by the backup page.
     *
     * @param array<string,string> $cookies Session cookies.
     *
     * @return list<string>
     */
    private function listedBackups(array $cookies): array
    {
        [, $body] = $this->http('GET', '/admin/code/tce_edit_backup.php', $cookies);
        $matches = [];
        preg_match_all('/value="(\d{14}_tcexam_backup\.(?:sql|tar)\.gz)"/', $body, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }

    public function testPostWithoutCsrfTokenIsRejected(): void
    {
        $cookies = $this->login();
        $name = 'itest_grp_nocsrf';

        foreach ([[], ['csrf_token' => 'invalid']] as $token) {
            [$status, $body] = $this->http('POST', '/admin/code/tce_edit_group.php', $cookies, [
                'add' => '1',
                'group_name' => $name,
            ] + $token);
            $this->assertSame(403, $status);
            $this->assertStringNotContainsString('form_groupeditor', $body, 'the page must stop at the CSRF check');
            $this->assertSame(0, $this->groupIdByName($name), 'the group must not be created without a valid token');
        }
    }

    public function testBackupActionsRequireTokenAndPassword(): void
    {
        $cookies = $this->login();
        $before = $this->listedBackups($cookies);

        [$status] = $this->http('POST', '/admin/code/tce_edit_backup.php', $cookies, ['backup' => '1']);
        $this->assertSame(403, $status, 'backup without a CSRF token must be rejected');

        $token = $this->tokenFor('/admin/code/tce_edit_backup.php', $cookies);
        foreach (['', 'wrong-password'] as $password) {
            [$status] = $this->http('POST', '/admin/code/tce_edit_backup.php', $cookies, [
                'backup' => '1',
                'currentpassword' => $password,
                'csrf_token' => $token,
            ]);
            $this->assertSame(200, $status);
        }

        $this->assertSame($before, $this->listedBackups($cookies), 'no backup may be created without the password');

        [$status] = $this->http('POST', '/admin/code/tce_edit_backup.php', $cookies, [
            'backup' => '1',
            'currentpassword' => self::ADMIN_PW,
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status);
        $after = $this->listedBackups($cookies);
        $this->assertCount(count($before) + 1, $after, 'the backup is created with the correct password');

        $created = array_values(array_diff($after, $before));
        $this->assertNotEmpty($created);
        $newest = $created[0];
        [$status, $body, , $headers] = $this->http('POST', '/admin/code/tce_edit_backup.php', $cookies, [
            'download' => '1',
            'backup_file' => $newest,
            'currentpassword' => 'wrong-password',
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status);
        $this->assertNull(
            self::headerValue($headers, 'Content-Disposition'),
            'the backup must not be downloaded without the password',
        );
        $this->assertStringContainsString('form_editor', $body);

        [$status, , , $headers] = $this->http('POST', '/admin/code/tce_edit_backup.php', $cookies, [
            'download' => '1',
            'backup_file' => $newest,
            'currentpassword' => self::ADMIN_PW,
            'csrf_token' => $token,
        ]);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('attachment', (string) self::headerValue($headers, 'Content-Disposition'));
    }

    public function testMediaUploadRejectsActiveContent(): void
    {
        $cookies = $this->login();
        $id = uniqid();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>document.title="TCEXAM_XSS_SVG"</script></svg>';
        $xml = '<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="data:,x"?><root/>';
        $uploads = [
            'itest_' . $id . '_a.svg' => $svg,
            'itest_' . $id . '_b.xml' => $xml,
            'itest_' . $id . '_c.png' => $svg,
            'itest_' . $id . '_d.txt' => '<!DOCTYPE html><html><script>document.title="x"</script></html>',
        ];
        foreach ($uploads as $filename => $content) {
            $this->uploadMedia($cookies, $filename, $content);
            [$status] = $this->http('GET', '/cache/' . $filename);
            $this->assertSame(404, $status, $filename . ' must not be stored');
        }
    }

    public function testMediaFileIsServedAsPassiveContent(): void
    {
        $cookies = $this->login();
        $filename = 'itest_' . uniqid() . '.png';
        $png = (string) base64_decode(self::PNG, true);
        $this->uploadMedia($cookies, $filename, $png);

        [$status, $body, , $headers] = $this->http('GET', '/cache/' . $filename);
        $this->assertSame(200, $status);
        $this->assertSame($png, $body);
        $this->assertSame('nosniff', self::headerValue($headers, 'X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string) self::headerValue($headers, 'Content-Security-Policy'));

        // an existing file is never overwritten
        $this->uploadMedia($cookies, $filename, $png . 'changed');
        [, $body] = $this->http('GET', '/cache/' . $filename);
        $this->assertSame($png, $body);

        // renaming to an active content extension is rejected
        $svgname = substr($filename, 0, -4) . '.svg';
        $this->http('POST', '/admin/code/tce_filemanager.php', $cookies, [
            'rename' => '1',
            'file' => self::APP_CACHE . $filename,
            'newname' => $svgname,
            'csrf_token' => $this->tokenFor('/admin/code/tce_filemanager.php', $cookies),
        ]);
        [$status] = $this->http('GET', '/cache/' . $svgname);
        $this->assertSame(404, $status, 'a file must not be renamed to an active content extension');
        [$status] = $this->http('GET', '/cache/' . $filename);
        $this->assertSame(200, $status);
    }

    public function testFilePreviewDoesNotEmbedDocuments(): void
    {
        $cookies = $this->login();
        $filename = 'itest_' . uniqid() . '.txt';
        $this->uploadMedia($cookies, $filename, 'plain text');

        [$status, $body] = $this->http(
            'GET',
            '/admin/code/tce_filemanager.php?d='
            . urlencode(self::APP_CACHE)
            . '&f='
            . urlencode(self::APP_CACHE . $filename)
            . '&v=0',
            $cookies,
        );
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<a href="/cache/' . $filename . '" download="">', $body);
        $this->assertStringNotContainsStringIgnoringCase('<object', $body);
    }

    public function testNewDirectoryNameWithMarkupIsRejected(): void
    {
        $cookies = $this->login();
        $marker = 'itestdir' . uniqid();
        $this->http('POST', '/admin/code/tce_filemanager.php', $cookies, [
            'newdir' => '1',
            'newdirname' => '<b>' . $marker,
            'csrf_token' => $this->tokenFor('/admin/code/tce_filemanager.php', $cookies),
        ]);

        [, $body] = $this->http(
            'GET',
            '/admin/code/tce_filemanager.php?d=' . urlencode(self::APP_CACHE) . '&v=1',
            $cookies,
        );
        $this->assertStringNotContainsString($marker, $body, 'the directory must not be created');
    }

    public function testUserImportDoesNotStoreFileInCache(): void
    {
        $cookies = $this->login();
        $filename = 'itest_' . uniqid() . '.tsv';
        [$status] = $this->httpMultipart(
            '/admin/code/tce_import_users.php',
            $cookies,
            [
                'upload' => '1',
                'file_type' => '2',
                'csrf_token' => $this->tokenFor('/admin/code/tce_import_users.php', $cookies),
            ],
            ['userfile' => [$filename, "header\n"]],
        );
        $this->assertSame(200, $status);
        [$status] = $this->http('GET', '/cache/' . $filename);
        $this->assertSame(404, $status, 'import files must not be stored in the public cache');
    }

    public function testTsvQuestionImportStoresEmptyAndInvalidPositionsAsNull(): void
    {
        $cookies = $this->login();
        $module = 'itest_tsvpos_' . uniqid();
        $tsv =
            "M\t1\t"
            . $module
            . "\n"
            . "S\t1\tsubject\n"
            . "Q\t1\tq empty position\t\tS\t1\t\t0\t0\t0\t0\n"
            . "A\t1\ta empty position\t\t1\t\t\n"
            . "Q\t1\tq text position\t\tS\t1\tabc\t0\t0\t0\t0\n"
            . "A\t1\ta text position\t\t1\t1 OR 1=1\t\n"
            . "Q\t1\tq numeric position\t\tS\t1\t2\t0\t0\t0\t0\n"
            . "A\t1\ta numeric position\t\t1\t3\t\n";
        try {
            $body = $this->importQuestionsTsv($cookies, $tsv);
            $this->assertStringNotContainsString('fgetcsv', $body, 'reading the TSV file must not raise notices');
            $mid = $this->moduleIdByName($module);
            $this->assertGreaterThan(0, $mid, 'the module must be imported');
            $this->assertSame(
                1,
                $this->countRows(
                    'SELECT COUNT(*) FROM tce_subjects WHERE subject_module_id='
                    . $mid
                    . ' AND subject_description IS NULL',
                ),
                'a subject row without description must be imported with a NULL description',
            );
            $this->assertSame(2, $this->countRows(
                'SELECT COUNT(*) FROM tce_questions, tce_subjects WHERE question_subject_id=subject_id AND subject_module_id='
                . $mid
                . ' AND question_position IS NULL',
            ));
            $this->assertSame(1, $this->countRows(
                'SELECT COUNT(*) FROM tce_questions, tce_subjects WHERE question_subject_id=subject_id AND subject_module_id='
                . $mid
                . ' AND question_position=2',
            ));
            $this->assertSame(2, $this->countRows(
                'SELECT COUNT(*) FROM tce_answers, tce_questions, tce_subjects WHERE answer_question_id=question_id'
                . ' AND question_subject_id=subject_id AND subject_module_id='
                . $mid
                . ' AND answer_position IS NULL',
            ));
            $this->assertSame(1, $this->countRows(
                'SELECT COUNT(*) FROM tce_answers, tce_questions, tce_subjects WHERE answer_question_id=question_id'
                . ' AND question_subject_id=subject_id AND subject_module_id='
                . $mid
                . ' AND answer_position=3',
            ));
        } finally {
            $this->dbExec("DELETE FROM tce_modules WHERE module_name='" . $module . "'");
        }
    }

    public function testTsvQuestionImportSkipsUnknownQuestionTypeAndContinues(): void
    {
        $body = $this->importWithInvalidQuestion("Q\t1\tq unknown type\t\tX\t1\t0\t0\t0\t0\t0\n");
        $this->assertStringContainsString('Unknown question type: X', $body);
    }

    public function testTsvQuestionImportSkipsFailedQuestionInsertAndContinues(): void
    {
        if (
            (string) getenv('TCEXAM_DB_TYPE') !== 'POSTGRESQL'
            && !str_contains((string) $this->dbScalar('SELECT @@GLOBAL.sql_mode'), 'STRICT_')
        ) {
            $this->markTestSkipped('An out-of-range value fails the insert only in MySQL strict SQL mode.');
        }

        // question_difficulty is a SMALLINT column
        $this->importWithInvalidQuestion("Q\t1\tq out of range difficulty\t\tS\t99999\t0\t0\t0\t0\t0\n");
    }

    public function testTsvQuestionExportCanBeImportedAgain(): void
    {
        $cookies = $this->login();
        $module = 'itest_tsvround_' . uniqid();
        $question = '"Quoted" [tex]\\theta \\neq \\rho[/tex] in C:\\dir';
        $answer = 'answer with \\" and "quotes"';
        $tsv =
            "M\t1\t"
            . $module
            . "\n"
            . "S\t1\tsubject\tdescription\n"
            . "Q\t1\t"
            . \F_text_to_tsv_field($question)
            . "\t\tS\t1\t\t0\t0\t0\t0\n"
            . "A\t1\t"
            . \F_text_to_tsv_field($answer)
            . "\t\t1\t\t\n";
        try {
            $this->importQuestionsTsv($cookies, $tsv);
            $mid = $this->moduleIdByName($module);
            $this->assertGreaterThan(0, $mid, 'the module must be imported');
            $sid = (int) (
                $this->dbScalar('SELECT subject_id FROM tce_subjects WHERE subject_module_id=' . $mid) ?? '0'
            );
            $this->assertSame(
                $question,
                $this->dbScalar('SELECT question_description FROM tce_questions WHERE question_subject_id=' . $sid),
            );

            [$status, $export] = $this->http(
                'GET',
                '/admin/code/tce_tsv_questions.php?expmode=2&module_id=' . $mid . '&subject_id=' . $sid,
                $cookies,
            );
            $this->assertSame(200, $status);
            $rows = [];
            foreach (explode("\n", $export) as $line) {
                $fields = explode("\t", $line);
                $rows[$fields[0]] = $fields;
            }

            $this->assertSame('0', $rows['Q'][6] ?? null, 'a missing question position must be exported as 0');
            $this->assertSame('0', $rows['A'][5] ?? null, 'a missing answer position must be exported as 0');

            $this->dbExec('DELETE FROM tce_modules WHERE module_id=' . $mid);
            $this->importQuestionsTsv($cookies, $export);
            $mid = $this->moduleIdByName($module);
            $this->assertGreaterThan(0, $mid, 'the exported module must be imported again');
            $this->assertSame(1, $this->countRows(
                'SELECT COUNT(*) FROM tce_questions, tce_subjects WHERE question_subject_id=subject_id AND subject_module_id='
                . $mid
                . ' AND question_position IS NULL',
            ));
            $this->assertSame(1, $this->countRows(
                'SELECT COUNT(*) FROM tce_answers, tce_questions, tce_subjects WHERE answer_question_id=question_id'
                . ' AND question_subject_id=subject_id AND subject_module_id='
                . $mid
                . ' AND answer_position IS NULL',
            ));
            $this->assertSame(
                $question,
                $this->dbScalar(
                    'SELECT question_description FROM tce_questions, tce_subjects WHERE question_subject_id=subject_id'
                    . ' AND subject_module_id='
                    . $mid,
                ),
                'quotes and backslashes must survive the export and import',
            );
            $this->assertSame(
                $answer,
                $this->dbScalar(
                    'SELECT answer_description FROM tce_answers, tce_questions, tce_subjects WHERE answer_question_id=question_id'
                    . ' AND question_subject_id=subject_id AND subject_module_id='
                    . $mid,
                ),
                'quotes and backslashes must survive the export and import',
            );
        } finally {
            $this->dbExec("DELETE FROM tce_modules WHERE module_name='" . $module . "'");
        }
    }

    public function testGroupNameKeepsBackslash(): void
    {
        $cookies = $this->login();
        $prefix = 'itestbs_' . uniqid();
        $name = $prefix . '\\grp';
        [, $body] = $this->http('GET', '/admin/code/tce_edit_group.php', $cookies);
        $token = self::extractCsrfToken($body);
        $this->assertNotNull($token);
        try {
            [$status] = $this->http('POST', '/admin/code/tce_edit_group.php', $cookies, [
                'add' => '1',
                'group_name' => $name,
                'csrf_token' => $token,
            ]);
            $this->assertSame(200, $status);
            $this->assertSame(
                $name,
                $this->dbScalar("SELECT group_name FROM tce_user_groups WHERE group_name LIKE '" . $prefix . "%'"),
                'the group name must be stored as entered',
            );
        } finally {
            $this->dbExec("DELETE FROM tce_user_groups WHERE group_name LIKE '" . $prefix . "%'");
        }
    }

    public function testTcecodePreviewKeepsBackslashAndPercentSequences(): void
    {
        $cookies = $this->login();
        $text = 'itestpreview a\\b 50%41 1+1';
        [$status, $body] = $this->http(
            'GET',
            '/admin/code/tce_preview_tcecode.php?tcexamcode=' . rawurlencode($text),
            $cookies,
        );
        $this->assertSame(200, $status);
        $this->assertStringContainsString('itestpreview a\\b 50%41 1+1', $body);
    }

    public function testTsvQuestionImportSkipsRowsOfInvalidParentsAndContinues(): void
    {
        $cookies = $this->login();
        $module = 'itest_tsvparent_' . uniqid();
        $orphan = 'q orphan ' . uniqid();
        $tsv =
            "M\t1\t\n"
            . "S\t1\tsubject\n"
            . "Q\t1\t"
            . $orphan
            . " 1\t\tS\t1\t0\t0\t0\t0\t0\n"
            . "A\t1\ta orphan\t\t1\t0\t\n"
            . "M\t1\t"
            . $module
            . "\n"
            . "S\t1\t\n"
            . "Q\t1\t"
            . $orphan
            . " 2\t\tS\t1\t0\t0\t0\t0\t0\n"
            . "S\t1\tsubject\n"
            . "Q\t1\tq valid\t\tS\t1\t0\t0\t0\t0\t0\n"
            . "A\t1\ta incomplete\n"
            . "A\t1\ta valid\t\t1\t0\t\n";
        try {
            $body = $this->importQuestionsTsv($cookies, $tsv);
            $this->assertStringContainsString('Missing module name', $body);
            $this->assertStringContainsString('Missing topic name', $body);
            $this->assertStringContainsString('Incomplete answer row: a incomplete', $body);
            $this->assertSame(
                0,
                $this->countRows(
                    "SELECT COUNT(*) FROM tce_questions WHERE question_description LIKE '" . $orphan . "%'",
                ),
                'rows of a skipped module or topic must not be imported',
            );
            $mid = $this->moduleIdByName($module);
            $this->assertGreaterThan(0, $mid, 'the valid module after the invalid one must be imported');
            $this->assertSame(1, $this->countRows(
                'SELECT COUNT(*) FROM tce_questions, tce_subjects WHERE question_subject_id=subject_id AND subject_module_id='
                . $mid
                . " AND question_description='q valid'",
            ));
            $this->assertSame(
                'a valid',
                $this->dbScalar(
                    'SELECT answer_description FROM tce_answers, tce_questions, tce_subjects WHERE answer_question_id=question_id'
                    . ' AND question_subject_id=subject_id AND subject_module_id='
                    . $mid,
                ),
                'only the complete answer row must be imported',
            );
        } finally {
            $this->dbExec("DELETE FROM tce_modules WHERE module_name='" . $module . "'");
        }
    }

    public function testXmlQuestionExportCanBeImportedAgain(): void
    {
        $cookies = $this->login();
        $module = 'itest_xmlround_' . uniqid();
        $description = "O'Brien's topic \\x";
        $explanation = "it's [tex]\\theta \\neq \\rho[/tex]";
        $tsv =
            "M\t1\t"
            . $module
            . "\n"
            . "S\t1\tsubject\t"
            . \F_text_to_tsv_field($description)
            . "\n"
            . "Q\t1\tq xml\t"
            . \F_text_to_tsv_field($explanation)
            . "\tS\t1\t\t0\t0\t0\t0\n"
            . "A\t1\ta xml\t"
            . \F_text_to_tsv_field($explanation)
            . "\t1\t\t\n";
        try {
            $this->importQuestionsTsv($cookies, $tsv);
            $mid = $this->moduleIdByName($module);
            $this->assertGreaterThan(0, $mid, 'the module must be imported');
            $sid = (int) (
                $this->dbScalar('SELECT subject_id FROM tce_subjects WHERE subject_module_id=' . $mid) ?? '0'
            );
            $this->assertSame(
                $explanation,
                $this->dbScalar('SELECT question_explanation FROM tce_questions WHERE question_subject_id=' . $sid),
                'the TSV import must store the explanation',
            );
            [$status, $xml] = $this->http(
                'GET',
                '/admin/code/tce_xml_questions.php?expmode=2&module_id=' . $mid . '&subject_id=' . $sid,
                $cookies,
            );
            $this->assertSame(200, $status);

            $this->dbExec('DELETE FROM tce_modules WHERE module_id=' . $mid);
            [$status] = $this->httpMultipart(
                '/admin/code/tce_import_questions.php',
                $cookies,
                [
                    'upload' => '1',
                    'type' => '1',
                    'csrf_token' => $this->tokenFor('/admin/code/tce_import_questions.php', $cookies),
                ],
                ['userfile' => ['itest_' . uniqid() . '.xml', $xml]],
            );
            $this->assertSame(200, $status);
            $mid = $this->moduleIdByName($module);
            $this->assertGreaterThan(0, $mid, 'the exported module must be imported again');
            $this->assertSame(
                $description,
                $this->dbScalar('SELECT subject_description FROM tce_subjects WHERE subject_module_id=' . $mid),
            );
            $this->assertSame($explanation, $this->dbScalar(
                'SELECT question_explanation FROM tce_questions, tce_subjects WHERE question_subject_id=subject_id'
                . ' AND subject_module_id='
                . $mid,
            ));
            $this->assertSame($explanation, $this->dbScalar(
                'SELECT answer_explanation FROM tce_answers, tce_questions, tce_subjects WHERE answer_question_id=question_id'
                . ' AND question_subject_id=subject_id AND subject_module_id='
                . $mid,
            ));
        } finally {
            $this->dbExec("DELETE FROM tce_modules WHERE module_name='" . $module . "'");
        }
    }

    public function testXmlUserImportStoresTextAndPasswordAsEntered(): void
    {
        $cookies = $this->login();
        $name = 'itest_xmluser_' . uniqid();
        $lastname = "D'Angelo \\x";
        $password = "pa'ss\\word-" . uniqid();
        $xml =
            '<?xml version="1.0" encoding="UTF-8"?>'
            . "\n"
            . '<tcexamusers><body><user>'
            . '<name>'
            . $name
            . '</name>'
            . '<password>'
            . htmlspecialchars($password, ENT_XML1)
            . '</password>'
            . '<email></email><regdate></regdate><ip></ip><firstname>first</firstname>'
            . '<lastname>'
            . htmlspecialchars($lastname, ENT_XML1)
            . '</lastname>'
            . '<birthdate></birthdate><birthplace></birthplace>'
            . '<regnumber>'
            . $name
            . '</regnumber><ssn>'
            . $name
            . '</ssn>'
            . '<level>1</level><verifycode></verifycode><otpkey></otpkey>'
            . '</user></body></tcexamusers>';
        try {
            [$status] = $this->httpMultipart(
                '/admin/code/tce_import_users.php',
                $cookies,
                [
                    'upload' => '1',
                    'file_type' => '1',
                    'csrf_token' => $this->tokenFor('/admin/code/tce_import_users.php', $cookies),
                ],
                ['userfile' => ['itest_' . uniqid() . '.xml', $xml]],
            );
            $this->assertSame(200, $status);
            $this->assertSame(
                $lastname,
                $this->dbScalar("SELECT user_lastname FROM tce_users WHERE user_name='" . $name . "'"),
            );
            $hash = (string) $this->dbScalar("SELECT user_password FROM tce_users WHERE user_name='" . $name . "'");
            $this->assertTrue(password_verify($password, $hash), 'the stored hash must match the password in the file');
        } finally {
            $this->dbExec(
                "DELETE FROM tce_usrgroups WHERE usrgrp_user_id IN (SELECT user_id FROM tce_users WHERE user_name='"
                . $name
                . "')",
            );
            $this->dbExec("DELETE FROM tce_users WHERE user_name='" . $name . "'");
        }
    }

    public function testTsvUserImportUsesExistingGroupWithQuote(): void
    {
        $cookies = $this->login();
        $name = 'itest_tsvuser_' . uniqid();
        $prefix = 'itest_grpq_' . uniqid();
        $group = $prefix . " O'Neil";
        $this->dbExec("INSERT INTO tce_user_groups (group_name) VALUES ('" . $prefix . " O''Neil')");
        $tsv =
            "header\n"
            . "0\t"
            . $name
            . "\tpw-"
            . uniqid()
            . "\t\t\t\tfirst\tlast\t\t\t"
            . $name
            . "\t"
            . $name
            . "\t1\t\t\t"
            . $group
            . "\n";
        try {
            [$status] = $this->httpMultipart(
                '/admin/code/tce_import_users.php',
                $cookies,
                [
                    'upload' => '1',
                    'file_type' => '2',
                    'csrf_token' => $this->tokenFor('/admin/code/tce_import_users.php', $cookies),
                ],
                ['userfile' => ['itest_' . uniqid() . '.tsv', $tsv]],
            );
            $this->assertSame(200, $status);
            $this->assertSame(
                1,
                $this->countRows("SELECT COUNT(*) FROM tce_user_groups WHERE group_name LIKE '" . $prefix . "%'"),
                'the existing group must be used, not a new one',
            );
            $this->assertSame($group, $this->dbScalar(
                'SELECT group_name FROM tce_user_groups, tce_usrgroups, tce_users WHERE group_id=usrgrp_group_id'
                . " AND usrgrp_user_id=user_id AND user_name='"
                . $name
                . "'",
            ));
        } finally {
            $this->dbExec(
                "DELETE FROM tce_usrgroups WHERE usrgrp_user_id IN (SELECT user_id FROM tce_users WHERE user_name='"
                . $name
                . "')",
            );
            $this->dbExec("DELETE FROM tce_users WHERE user_name='" . $name . "'");
            $this->dbExec("DELETE FROM tce_user_groups WHERE group_name LIKE '" . $prefix . "%'");
        }
    }

    /**
     * Upload a TSV file through the question importer and return the response body.
     *
     * @param array<string,string> $cookies Session cookies.
     */
    private function importQuestionsTsv(array $cookies, string $tsv): string
    {
        [$status, $body] = $this->httpMultipart(
            '/admin/code/tce_import_questions.php',
            $cookies,
            [
                'upload' => '1',
                'type' => '2',
                'csrf_token' => $this->tokenFor('/admin/code/tce_import_questions.php', $cookies),
            ],
            ['userfile' => ['itest_' . uniqid() . '.tsv', $tsv]],
        );
        $this->assertSame(200, $status);

        return $body;
    }

    /**
     * Import a module whose first question row is invalid, followed by a valid question.
     * Asserts that only the valid question and its answer are imported; returns the response body.
     */
    private function importWithInvalidQuestion(string $invalidQuestionRow): string
    {
        $cookies = $this->login();
        $module = 'itest_tsvskip_' . uniqid();
        $tsv =
            "M\t1\t"
            . $module
            . "\n"
            . "S\t1\tsubject\tdescription\n"
            . $invalidQuestionRow
            . "A\t1\ta of invalid question\t\t1\t0\t\n"
            . "Q\t1\tq valid\t\tS\t1\t0\t0\t0\t0\t0\n"
            . "A\t1\ta valid\t\t1\t0\t\n";
        try {
            $body = $this->importQuestionsTsv($cookies, $tsv);
            $mid = $this->moduleIdByName($module);
            $this->assertGreaterThan(0, $mid, 'the module must be imported');
            $this->assertSame(
                1,
                $this->countRows('SELECT COUNT(*) FROM tce_questions, tce_subjects WHERE question_subject_id=subject_id AND subject_module_id='
                . $mid),
                'only the valid question must be imported',
            );
            $this->assertSame(1, $this->countRows(
                'SELECT COUNT(*) FROM tce_questions, tce_subjects WHERE question_subject_id=subject_id AND subject_module_id='
                . $mid
                . " AND question_description='q valid'",
            ));
            $this->assertSame(
                1,
                $this->countRows(
                    'SELECT COUNT(*) FROM tce_answers, tce_questions, tce_subjects WHERE answer_question_id=question_id'
                    . ' AND question_subject_id=subject_id AND subject_module_id='
                    . $mid,
                ),
                'only the answer of the valid question must be imported',
            );
        } finally {
            $this->dbExec("DELETE FROM tce_modules WHERE module_name='" . $module . "'");
        }

        return $body;
    }

    /** Return the id of the module with the given name, or 0 if absent. */
    private function moduleIdByName(string $name): int
    {
        return (int) ($this->dbScalar("SELECT module_id FROM tce_modules WHERE module_name='" . $name . "'") ?? '0');
    }

    /** Return the integer result of a COUNT query. */
    private function countRows(string $sql): int
    {
        return (int) ($this->dbScalar($sql) ?? '0');
    }
}
