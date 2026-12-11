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

use Composer\Semver\VersionParser;

// PHPStan reads only "config.platform.php" from composer.json, so it would
// analyse for the runtime PHP. Use the lower bound of "require.php" instead:
// skill scripts must run on the minimum PHP version.
$composer = json_decode((string) file_get_contents(__DIR__ . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
if (!is_array($composer) || !is_array($composer['require'] ?? null) || !is_string($composer['require']['php'] ?? null)) {
    throw new RuntimeException('composer.json must set "require.php".');
}

$lowerBound = (new VersionParser())->parseConstraints($composer['require']['php'])->getLowerBound()->getVersion();
[$major, $minor] = array_map(intval(...), explode('.', $lowerBound));

$phpVersion = $major * 10000 + $minor * 100;

return [
    'parameters' => [
        'phpVersion' => $phpVersion,
        // PHPStan's container cache key does not cover composer.json. A cache
        // directory per version makes a version change take effect at once.
        'tmpDir' => sys_get_temp_dir() . '/phpstan-' . $phpVersion,
    ],
];
