<?php

namespace Drupal\acme_api\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

#[Block(id: 'acme_partner', admin_label: new TranslatableMarkup('Partner'))]
class PartnerBlock extends BlockBase {
  public function build() { return []; }
}
