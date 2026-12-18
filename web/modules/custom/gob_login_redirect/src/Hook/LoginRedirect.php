<?php

namespace Drupal\gob_login_redirect\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Redirects members to the calendar after logging in.
 *
 * Replaces the login_destination module, which had one rule: after a normal
 * login, go to /kalendarium regardless of any ?destination= in the address.
 * Registration and one-time login links (password reset) are left alone, as
 * before: a member who follows a reset link must land on the password form.
 */
class LoginRedirect {

  /**
   * The page members land on after logging in.
   */
  const DESTINATION = '/kalendarium';

  public function __construct(
    protected RequestStack $requestStack,
    protected RouteMatchInterface $routeMatch,
  ) {}

  /**
   * Implements hook_user_login().
   */
  #[Hook('user_login')]
  public function userLogin(AccountInterface $account): void {
    // A freshly registered account and a one-time login link both need the
    // default flow (the password form), so they are not redirected.
    if (!empty($account->user_is_new)) {
      return;
    }
    if ($this->routeMatch->getRouteName() === 'user.reset.login') {
      return;
    }
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL) {
      return;
    }
    // The login form's redirect handler picks this up and overrides any
    // destination that was already in the address.
    $request->query->set('destination', self::DESTINATION);
  }

}
