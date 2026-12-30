<?php

namespace Drupal\gob_attendance\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\gob_attendance\AttendanceManager;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lets an administrator undo a binding sign-up (illness, wrong button).
 */
class RevokeBindingForm extends ConfirmFormBase {

  protected NodeInterface $node;
  protected UserInterface $member;

  public function __construct(protected AttendanceManager $manager) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('gob_attendance.manager'));
  }

  public function getFormId(): string {
    return 'gob_binding_revoke';
  }

  public function getQuestion() {
    return $this->t('Häva anmälan för @name?', ['@name' => $this->member->getDisplayName()]);
  }

  public function getDescription() {
    return $this->t('@name står sedan som ”saknar besked” för @title och kan svara igen, om sista svarsdagen inte har passerat. Pengar som redan betalats får du hantera själv.', [
      '@name' => $this->member->getDisplayName(),
      '@title' => $this->node->label(),
    ]);
  }

  public function getConfirmText() {
    return 'Häv anmälan';
  }

  public function getCancelText() {
    return 'Avbryt';
  }

  public function getCancelUrl() {
    return Url::fromRoute('gob_attending.page', [], ['fragment' => 'nid-' . $this->node->id()]);
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL, ?UserInterface $user = NULL): array {
    if (!$this->manager->isBound((int) $user->id(), (int) $node->id())) {
      throw new NotFoundHttpException();
    }
    $this->node = $node;
    $this->member = $user;
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->manager->clearStatus((int) $this->member->id(), (int) $this->node->id());
    $number = \Drupal::service('gob_attendance.invoices')->revoke((int) $this->member->id(), (int) $this->node->id());
    if ($number) {
      $this->messenger()->addWarning($this->t('Faktura @number ska krediteras. Kassören har fått besked.', ['@number' => $number]));
    }
    $this->logger('gob_attendance')->notice('Bindande anmälan hävd för uid @uid, händelse @nid.', [
      '@uid' => $this->member->id(),
      '@nid' => $this->node->id(),
    ]);
    $this->messenger()->addStatus($this->t('Anmälan för @name är hävd.', ['@name' => $this->member->getDisplayName()]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
