<?php

namespace Drupal\acme_api\Routing;

use Symfony\Component\Routing\Route;

class DynamicRoutes {
  public function routes(): array {
    return [
      'acme_api.partner' => new Route('/partner/{partner}', ['_controller' => '\Drupal\acme_api\Controller\ProductsController::list'], ['_role' => 'partner']),
      'acme.service_products' => new Route('/service-products', ['_controller' => 'acme.products_controller:list'], ['_permission' => 'access acme api']),
    ];
  }
}
