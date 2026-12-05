<?php
/**
 * Legacy User Management module redirect.
 *
 * The staff account creation functionality formerly lived here (and on the
 * Overview / index.php). It has been moved to the dedicated Created Accounts
 * module at /modules/created_account/index.php. This file preserves backward
 * compatibility by redirecting any saved links or scripts to the new module.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../includes/auth.php';
requireRole(['admin']);

header('Location: /modules/created_account/index.php', true, 301);
exit;
