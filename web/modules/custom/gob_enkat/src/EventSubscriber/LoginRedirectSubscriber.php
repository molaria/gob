<?php

namespace Drupal\gob_enkat\EventSubscriber;

use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Skickar anonyma besökare på enkäten till inloggningen och tillbaka.
 *
 * Rutten kräver _user_is_logged_in, som annars bara ger 403.
 */
class LoginRedirectSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected AccountInterface $currentUser,
    protected UrlGeneratorInterface $urlGenerator,
  ) {}

  public static function getSubscribedEvents(): array {
    // Före Drupals egen 403-hantering.
    return [KernelEvents::EXCEPTION => ['onException', 100]];
  }

  public function onException(ExceptionEvent $event): void {
    if (!$this->currentUser->isAnonymous()
      || !($event->getThrowable() instanceof AccessDeniedHttpException)
      || $event->getRequest()->attributes->get('_route') !== 'gob_enkat.form') {
      return;
    }
    $destination = $this->urlGenerator->generateFromRoute('gob_enkat.form');
    $login = $this->urlGenerator->generateFromRoute('user.login', [], [
      'query' => ['destination' => $destination],
    ]);
    $event->setResponse(new RedirectResponse($login));
  }

}
