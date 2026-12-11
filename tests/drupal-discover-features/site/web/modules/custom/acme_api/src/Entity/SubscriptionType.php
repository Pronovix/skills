<?php

namespace Drupal\acme_api\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBundleBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

#[ConfigEntityType(
  id: 'acme_subscription_type',
  label: new TranslatableMarkup('Subscription type'),
  config_prefix: 'type',
  bundle_of: 'acme_subscription',
  entity_keys: ['id' => 'id', 'label' => 'label'],
  config_export: ['id', 'label'],
)]
class SubscriptionType extends ConfigEntityBundleBase {
  protected $id;
  protected $label;
}
