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

// Gives PHPStan the Drupal API for the skill scripts that run inside Drupal
// (drupal-discover-features/scripts/inventory.php). The Drupal code comes from the
// fixture site of tests/drupal-discover-features, so the root project does not install
// Drupal, and PHPStan checks the scripts against the Drupal version that the smoke
// check builds. Install it without building the site:
//
//   composer install --working-dir=tests/drupal-discover-features/site --no-plugins --no-scripts

$autoload = __DIR__ . '/tests/drupal-discover-features/site/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException("PHPStan needs the Drupal code of the fixture site. Run:\n  composer install --working-dir=tests/drupal-discover-features/site --no-plugins --no-scripts");
}

return [
    'parameters' => [
        'bootstrapFiles' => [$autoload],
    ],
];
