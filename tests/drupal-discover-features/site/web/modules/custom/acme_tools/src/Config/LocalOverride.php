<?php

declare(strict_types=1);

namespace Drupal\acme_tools\Config;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryOverrideInterface;
use Drupal\Core\Config\StorageInterface;

/**
 * Local config override active when acme_tools is enabled.
 */
final class LocalOverride implements ConfigFactoryOverrideInterface {

  public function loadOverrides($names): array {
    $overrides = [];
    if (in_array('system.site', $names, TRUE)) {
      $overrides['system.site'] = ['slogan' => 'Local ACME dev'];
    }
    return $overrides;
  }

  public function getCacheSuffix(): string {
    return 'AcmeToolsLocalOverride';
  }

  public function getCacheableMetadata($name): CacheableMetadata {
    return new CacheableMetadata();
  }

  public function createConfigObject($name, $collection = StorageInterface::DEFAULT_COLLECTION) {
    return NULL;
  }

}
