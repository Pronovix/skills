<?php

namespace Drupal\acme_api\Plugin\QueueWorker;

use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

#[QueueWorker(id: 'acme_import', title: new TranslatableMarkup('ACME import'), cron: ['time' => 30])]
class ImportWorker extends QueueWorkerBase {
  public function processItem($data) {}
}
