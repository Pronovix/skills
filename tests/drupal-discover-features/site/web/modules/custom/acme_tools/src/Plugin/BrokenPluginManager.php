<?php

declare(strict_types=1);

namespace Drupal\acme_tools\Plugin;

/**
 * Plugin manager fixture whose discovery throws, verifying graceful inventory warnings.
 */
final class BrokenPluginManager
{
    protected string $subdir = 'Plugin/AcmeBroken';

    /**
     * @return array<string, mixed>
     */
    public function getDefinitions(): array
    {
        throw new \RuntimeException('Simulated broken plugin deriver.');
    }
}
