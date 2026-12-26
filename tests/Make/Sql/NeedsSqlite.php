<?php

/**
 * This file is part of Milpa DevTools — the generate-verify-inspect developer loop of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */
declare(strict_types=1);

namespace Milpa\DevTools\Tests\Make\Sql;

use PHPUnit\Framework\Attributes\Before;

/**
 * These tests ask a real database. Without its driver they are skipped on a workstation and FAIL in CI, where a
 * skip would read as a pass.
 */
trait NeedsSqlite
{
    #[Before]
    protected function sqliteIsHere(): void
    {
        if (\extension_loaded('pdo_sqlite')) {
            return;
        }
        if (getenv('CI') !== false) {
            self::fail('pdo_sqlite is missing in CI, so nothing below was checked');
        }
        self::markTestSkipped('pdo_sqlite is not installed');
    }
}
