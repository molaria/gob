<?php

namespace Drupal\gob_attendance\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\gob_attendance\AttendanceManager;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The last step before a binding sign-up: the member can still back out.
 */
class BindingSignupForm extends FormBase {

  public function __construct(protected AttendanceManager $manager) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('gob_attendance.manager'));
  }

  public function getFormId(): string {
    return 'gob_binding_signup';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL): array {
    if ($node->bundle() !== 'kalendarium' || $node->get('field_anmalan_mojlig')->value != 1 || $node->get('field_bindande')->value != 1) {
      throw new AccessDeniedHttpException();
    }
    $form_state->set('nid', (int) $node->id());
    $info = _gob_attendance_binding_info($node, (int) $this->currentUser()->id());
    $form['#attributes']['class'][] = 'cal-bind-confirm';
    $form['#attributes']['class'][] = 'ui-card';

    $form['title'] = [
      '#type' => 'html_tag',
      '#tag' => 'h2',
      '#value' => $this->t('@title', ['@title' => $node->label()]),
    ];
    $back = $node->toUrl();

    if ($info['bound']) {
      $form['done'] = ['#markup' => '<p>Du är redan anmäld. Anmälan är bindande.</p>'];
      $form['actions']['back'] = ['#type' => 'link', '#title' => 'Tillbaka', '#url' => $back, '#attributes' => ['class' => ['cal-bind__no']]];
      return $form;
    }

    if ($info['not_open']) {
      $form['not_open'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Anmälan öppnar @date.', ['@date' => $info['opens']]),
      ];
      $form['actions']['back'] = ['#type' => 'link', '#title' => 'Tillbaka', '#url' => $back, '#attributes' => ['class' => ['cal-bind__no']]];
      return $form;
    }

    if ($info['closed']) {
      $form['closed'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Anmälan stängde @date. Prata med körledaren om du vill följa med.', ['@date' => $info['answer_by']]),
      ];
      $form['actions']['back'] = ['#type' => 'link', '#title' => 'Tillbaka', '#url' => $back, '#attributes' => ['class' => ['cal-bind__no']]];
      return $form;
    }

    $form['warning'] = [
      '#markup' => '<p class="cal-bind-confirm__warning"><strong>Anmälan är bindande.</strong> När du trycker på den gröna knappen kan du inte ångra dig.</p>',
    ];
    if ($info['terms']) {
      $form['terms'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('@terms', ['@terms' => $info['terms']]),
      ];
    }
    if ($info['amount']) {
      $form['pay'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $info['due']
          ? $this->t('Du ska betala @amount senast @due.', ['@amount' => $info['amount'], '@due' => $info['due']])
          : $this->t('Du ska betala @amount.', ['@amount' => $info['amount']]),
      ];
    }
    if ($info['note']) {
      $form['note'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('@note', ['@note' => $info['note']]),
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => 'Ja, anmäl mig',
      '#attributes' => ['class' => ['cal-bind__yes']],
    ];
    $form['actions']['back'] = [
      '#type' => 'link',
      '#title' => 'Nej, gå tillbaka',
      '#url' => $back,
      '#attributes' => ['class' => ['cal-bind__no']],
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $nid = $form_state->get('nid');
    $this->manager->setBinding((int) $this->currentUser()->id(), $nid);
    $this->messenger()->addStatus('Tack! Din anmälan är registrerad.');
    if (\Drupal::service('gob_attendance.invoices')->issue((int) $this->currentUser()->id(), (int) $nid)) {
      $this->messenger()->addStatus('Fakturan är mejlad till dig.');
    }
    $form_state->setRedirect('entity.node.canonical', ['node' => $nid]);
  }

}
