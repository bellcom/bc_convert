<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Form;

use Drupal\bc_convert\Service\ClientManager;
use Drupal\bc_convert\Service\ClientRegistry;
use Drupal\bc_convert\Service\WorkerClient;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Creates and edits client metadata; never handles raw tokens.
 */
final class ClientForm extends FormBase {

  public function __construct(
    protected ClientRegistry $registry,
    protected ClientManager $manager,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_convert.registry'), $container->get('bc_convert.client_manager'));
  }

  public function getFormId(): string {
    return 'bc_convert_client_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?string $client_id = NULL): array {
    $client = $client_id === NULL ? NULL : $this->registry->get($client_id);
    if ($client_id !== NULL && $client === NULL) {
      throw new NotFoundHttpException();
    }
    $form_state->set('existing_client', $client_id);
    $form['label'] = [
      '#type' => 'textfield', '#title' => $this->t('Client name'),
      '#default_value' => $client['label'] ?? '', '#required' => TRUE, '#maxlength' => 255,
    ];
    $form['client_id'] = [
      '#type' => 'textfield', '#title' => $this->t('Client ID'),
      '#default_value' => $client_id ?? '', '#required' => TRUE, '#maxlength' => 64,
      '#disabled' => $client_id !== NULL,
      '#description' => $this->t('Use 3–64 lowercase letters, digits or underscores, starting with a letter. The ID cannot be changed.'),
    ];
    $form['metadata_policy'] = [
      '#type' => 'radios', '#title' => $this->t('Document metadata'), '#required' => TRUE,
      '#default_value' => $client['metadata_policy'] ?? 'strip',
      '#options' => ['strip' => $this->t('Remove document properties and XMP'), 'preserve' => $this->t('Preserve exported metadata')],
      '#description' => $this->t('Applies to API conversions. Does not redact visible contents or all hidden PDF structures.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Save client'), '#button_type' => 'primary'];
    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!in_array($form_state->getValue('metadata_policy'), WorkerClient::POLICIES, TRUE)) {
      $form_state->setErrorByName('metadata_policy', $this->t('Select a valid metadata policy.'));
    }
    if (trim((string) $form_state->getValue('label')) === '') {
      $form_state->setErrorByName('label', $this->t('Enter a client name.'));
    }
    if ($form_state->get('existing_client') === NULL) {
      $id = (string) $form_state->getValue('client_id');
      if (!ClientRegistry::validId($id)) {
        $form_state->setErrorByName('client_id', $this->t('Invalid client ID.'));
      }
      elseif ($this->registry->get($id) !== NULL) {
        $form_state->setErrorByName('client_id', $this->t('Client ID already exists.'));
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $label = trim((string) $form_state->getValue('label'));
    $existing = $form_state->get('existing_client');
    $policy = (string) $form_state->getValue('metadata_policy');
    try {
      if ($existing === NULL) {
        $this->manager->create((string) $form_state->getValue('client_id'), $label, $policy);
      }
      else {
        $this->registry->rename($existing, $label, $policy);
      }
      $this->messenger()->addStatus($this->t('Client saved.'));
      $form_state->setRedirect('bc_convert.dashboard');
    }
    catch (\Exception) {
      $this->messenger()->addError($this->t('Client could not be saved. Check the client ID and token storage configuration.'));
      $form_state->setRebuild();
    }
  }

}
