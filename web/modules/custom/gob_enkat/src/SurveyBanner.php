<?php

namespace Drupal\gob_enkat;

use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\gob_enkat\Form\SurveyForm;
use Drupal\user\UserDataInterface;

/**
 * Den stora knappen till enkäten för medlemmar som inte har svarat.
 */
class SurveyBanner implements TrustedCallbackInterface {

  public function __construct(
    protected UserDataInterface $userData,
    protected AccountInterface $currentUser,
  ) {}

  public static function trustedCallbacks(): array {
    return ['build'];
  }

  /**
   * Lazy builder. Tom när enkäten inte är öppen eller redan är besvarad.
   */
  public function build(): array {
    // Beror på tid och på om man har svarat, så den får aldrig cachas.
    $build = ['#cache' => ['max-age' => 0]];
    if (SurveyForm::getPeriod() !== 'open'
      || $this->userData->get(SurveyForm::MODULE, $this->currentUser->id(), SurveyForm::FLAG)) {
      return $build;
    }
    return $build + [
      '#type' => 'inline_template',
      '#template' => '<div class="gob-enkat-banner"><a class="gob-enkat-banner__link" href="{{ url }}"><span class="gob-enkat-banner__title">Svara på höstens utvärdering</span><span class="gob-enkat-banner__note">Senast söndag 20 december. Du svarar utan namn.</span></a></div>',
      '#context' => ['url' => Url::fromRoute('gob_enkat.form')->toString()],
      '#attached' => ['library' => ['gob_enkat/banner']],
    ];
  }

}
