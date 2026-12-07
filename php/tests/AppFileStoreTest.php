<?php

declare(strict_types=1);

namespace AltchaService\Tests;

/** The endpoints once more, with the JSON file a host without pdo_sqlite gets. */
final class AppFileStoreTest extends AppTest
{
    protected const STORE = 'file';
}
