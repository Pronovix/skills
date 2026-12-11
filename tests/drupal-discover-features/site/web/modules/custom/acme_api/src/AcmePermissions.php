<?php

namespace Drupal\acme_api;

class AcmePermissions {
  public function permissions(): array {
    return ['manage acme partner' => ['title' => 'Manage partner']];
  }
}
