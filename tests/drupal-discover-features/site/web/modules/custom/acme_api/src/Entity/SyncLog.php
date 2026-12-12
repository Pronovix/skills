<?php

namespace Drupal\acme_api\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

#[ContentEntityType(
  id: 'acme_sync_log',
  label: new TranslatableMarkup('Sync log'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  base_table: 'acme_sync_log',
  admin_permission: 'administer acme subscriptions',
)]
class SyncLog extends ContentEntityBase {
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type) {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['subscription'] = BaseFieldDefinition::create('entity_reference')->setLabel('Subscription')->setSetting('target_type', 'acme_subscription');
    return $fields;
  }
}
