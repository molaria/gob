<?php

namespace Drupal\gob_form\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Lets browsers reuse sheet music and sound they already have.
 *
 * Drupal sends private files in full every time, so opening a song again
 * cost a member 20-50 MB of mobile data. The browser now asks whether its
 * copy is still current. The request reaches Drupal as before, so the
 * access check runs every time and a logged-out member gets nothing.
 */
class PrivateFileRevalidationSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After core has set its headers and worked out any byte range.
    return [KernelEvents::RESPONSE => ['onResponse', -100]];
  }

  /**
   * Answers "not modified" when the browser's copy is current.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!$event->isMainRequest()
      || !$response instanceof BinaryFileResponse
      || $response->getStatusCode() !== 200
      || !in_array($event->getRequest()->attributes->get('_route'), ['system.files', 'system.private_file_download'], TRUE)) {
      return;
    }
    $response->headers->set('Cache-Control', 'private, no-cache');
    $response->isNotModified($event->getRequest());
  }

}
