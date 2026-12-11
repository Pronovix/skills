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

use Ergebnis\License;

$license = License\Type\MIT::markdown(
    __DIR__ . '/LICENSE.md',
    License\Range::since(
        License\Year::fromString('2026'),
        new DateTimeZone('UTC'),
    ),
    License\Holder::fromString('Pronovix and contributors'),
    License\Url::fromString('https://github.com/Pronovix/skills/blob/main/LICENSE.md'),
);

$license->save();

// Allowlist: add every PHP file outside skills/ here (see CODING_STANDARDS.md).
$finder = PhpCsFixer\Finder::create()
    ->files()
    ->in([__DIR__ . '/skills', __DIR__ . '/tests'])
    // A Drupal site that tests/drupal-discover-features/site-smoke.php builds: Drupal
    // code, not skill code.
    ->exclude('drupal-discover-features/site')
    ->append([
        __DIR__ . '/.php-cs-fixer.dist.php',
        __DIR__ . '/rector.php',
        __DIR__ . '/phpstan.php-version.php',
        __DIR__ . '/phpstan.drupal.php',
    ]);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS' => true,
        '@PER-CS:risky' => true,
        // Migrates to the lower bound of composer.json "require.php".
        '@autoPHPMigration' => true,
        '@autoPHPMigration:risky' => true,
        'declare_strict_types' => true,
        'no_unused_imports' => true,
        'ordered_imports' => true,
        'strict_comparison' => true,
        'strict_param' => true,
        'void_return' => true,
        'header_comment' => [
            'comment_type' => 'PHPDoc',
            'header' => $license->header(),
            'location' => 'after_declare_strict',
            'separate' => 'both',
        ],
    ])
    ->setFinder($finder);
