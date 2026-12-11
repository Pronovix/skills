<?php

namespace Drupal\acme_api\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class SyncSubscriber implements EventSubscriberInterface {
  public static function getSubscribedEvents(): array { return ['kernel.request' => 'onRequest']; }
  public function onRequest(): void {}
}
