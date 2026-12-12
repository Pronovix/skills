<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 Pronovix and contributors
 *
 * For the full copyright and license information, please view
 * the LICENSE.md file that was distributed with this source code.
 *
 * @see https://github.com/Pronovix/skills/blob/main/LICENSE.md
 *
 */

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    // Allowlist: add every PHP file outside skills/ here (see CODING_STANDARDS.md).
    ->withPaths([
        __DIR__ . '/skills',
        __DIR__ . '/tests',
        __DIR__ . '/.php-cs-fixer.dist.php',
        __DIR__ . '/rector.php',
        __DIR__ . '/phpstan.php-version.php',
        __DIR__ . '/phpstan.drupal.php',
    ])
    // A Drupal site that tests/drupal-discover-features/site-smoke.php builds: Drupal
    // code, not skill code.
    ->withSkip([__DIR__ . '/tests/drupal-discover-features/site'])
    // No argument: Rector targets the lower bound of composer.json "require.php",
    // the minimum PHP version that skill scripts support.
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        codingStyle: true,
        typeDeclarations: true,
    );
