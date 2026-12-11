<?php

namespace Drupal\acme_api\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

#[ContentEntityType(
  id: 'acme_subscription',
  label: new TranslatableMarkup('Subscription'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'bundle' => 'type', 'label' => 'label'],
  base_table: 'acme_subscription',
  bundle_entity_type: 'acme_subscription_type',
  handlers: ['route_provider' => ['html' => 'Drupal\Core\Entity\Routing\AdminHtmlRouteProvider']],
  links: ['canonical' => '/subscription/{acme_subscription}'],
  admin_permission: 'administer acme subscriptions',
)]
class Subscription extends ContentEntityBase {
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type) {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['label'] = BaseFieldDefinition::create('string')->setLabel('Label');
    $fields['external_id'] = BaseFieldDefinition::create('string')->setLabel('External ID');
    $fields['owner'] = BaseFieldDefinition::create('entity_reference')->setLabel('Owner')->setSetting('target_type', 'user');
    return $fields;
  }
}
