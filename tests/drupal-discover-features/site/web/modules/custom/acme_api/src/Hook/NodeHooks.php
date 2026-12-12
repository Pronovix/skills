<?php

namespace Drupal\acme_api\Hook;

use Drupal\Core\Hook\Attribute\Hook;

class NodeHooks {
  #[Hook('node_access')]
  public function nodeAccess($node, $op, $account) { return \Drupal\Core\Access\AccessResult::neutral(); }

  #[Hook('entity_presave')]
  public function presave($entity): void {}
}
