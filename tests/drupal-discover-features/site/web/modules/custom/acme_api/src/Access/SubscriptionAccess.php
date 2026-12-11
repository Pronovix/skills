<?php

namespace Drupal\acme_api\Access;

use Drupal\Core\Access\AccessResult;

class SubscriptionAccess {
  public function access() { return AccessResult::allowed(); }
}
