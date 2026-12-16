<?php

/**
 * @file
 * Builds the content structure of the fixture site. Run it once on a fresh
 * minimal install, then export the configuration to config/sync:
 *
 *   drush site:install minimal --db-url=sqlite://sites/default/files/.ht.sqlite -y
 *   drush php:script setup.php
 *   drush config:export -y
 */

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\workflows\Entity\Workflow;

\Drupal::service('module_installer')->install(['node', 'taxonomy', 'image', 'content_moderation', 'paragraphs', 'config_split', 'eck', 'group', 'gnode', 'samlauth', 'views', 'acme_api', 'acme_tools']);
\Drupal::service('theme_installer')->install(['olivero', 'acme_theme']);

NodeType::create(['type' => 'api_product', 'name' => 'API product'])->save();
NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();
ParagraphsType::create(['id' => 'cta', 'label' => 'Call to action'])->save();
Vocabulary::create(['vid' => 'regions', 'name' => 'Regions'])->save();
$storage = \Drupal::entityTypeManager();
$storage->getStorage('eck_entity_type')->create(['id' => 'thing', 'label' => 'Thing'])->save();
$storage->getStorage('thing_type')->create(['type' => 'gadget', 'name' => 'Gadget'])->save();

FieldStorageConfig::create(['field_name' => 'field_external_id', 'entity_type' => 'node', 'type' => 'string'])->save();
FieldConfig::create(['field_name' => 'field_external_id', 'entity_type' => 'node', 'bundle' => 'api_product', 'label' => 'External ID'])->save();
FieldStorageConfig::create(['field_name' => 'field_plan', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'acme_subscription']])->save();
FieldConfig::create(['field_name' => 'field_plan', 'entity_type' => 'node', 'bundle' => 'api_product', 'label' => 'Plan'])->save();
FieldStorageConfig::create(['field_name' => 'field_image', 'entity_type' => 'paragraph', 'type' => 'image'])->save();
FieldConfig::create(['field_name' => 'field_image', 'entity_type' => 'paragraph', 'bundle' => 'cta', 'label' => 'Image'])->save();

$workflow = Workflow::create(['id' => 'editorial', 'label' => 'Editorial', 'type' => 'content_moderation']);
// The content_moderation type adds the draft and published states, and the
// create_new_draft and publish transitions.
$workflow->getTypePlugin()->addState('archived', 'Archived');
$workflow->getTypePlugin()->addTransition('archive', 'Archive', ['published'], 'archived');
$workflow->getTypePlugin()->addEntityTypeAndBundle('node', 'api_product');
$workflow->save();

Role::create(['id' => 'partner', 'label' => 'Partner'])
  ->grantPermission('access acme api')
  ->grantPermission('manage acme partner')
  ->save();

$storage->getStorage('config_split')->create([
  'id' => 'local',
  'label' => 'Local',
  'folder' => '../config/local',
  'status' => TRUE,
  'module' => ['acme_tools' => 0],
  'theme' => [],
])->save();

$storage->getStorage('group_type')->create([
  'id' => 'partner_org',
  'label' => 'Partner organization',
])->save();

$storage->getStorage('group_role')->create([
  'id' => 'partner_org-member',
  'label' => 'Member',
  'group_type' => 'partner_org',
  'scope' => 'insider',
  'global_role' => 'authenticated',
  'permissions' => ['view group', 'edit own group'],
])->save();

\Drupal::configFactory()->getEditable('samlauth.authentication')
  ->set('idp_entity_id', 'https://idp.example.com/saml')
  ->set('map_users', TRUE)
  ->save();
