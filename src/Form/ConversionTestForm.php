<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Form;

use Drupal\bc_convert\Service\ConversionException;
use Drupal\bc_convert\Service\WorkerClient;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Administrator-only test conversion; does not affect client statistics.
 */
final class ConversionTestForm extends FormBase {

  public function __construct(protected WorkerClient $worker) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_convert.worker'));
  }

  public function getFormId(): string {
    return 'bc_convert_conversion_test';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache'] = ['max-age' => 0];
    if (!$this->worker->available()) {
      $form['unavailable'] = ['#plain_text' => $this->t('The private conversion worker is not available. Install and enable it before testing.')];
      return $form;
    }
    $form['document'] = [
      '#type' => 'file',
      '#title' => $this->t('Document to convert to PDF'),
      '#description' => $this->t('DOCX, XLSX, PPTX, ODT, ODS, ODP or UTF-8 TXT. Maximum 10 MiB. Use a test document, not production personal data.'),
      '#attributes' => ['accept' => '.docx,.xlsx,.pptx,.odt,.ods,.odp,.txt'],
    ];
    $form['metadata'] = [
      '#type' => 'radios', '#title' => $this->t('Document metadata'), '#default_value' => 'strip', '#required' => TRUE,
      '#options' => ['strip' => $this->t('Remove document properties and XMP'), 'preserve' => $this->t('Preserve exported metadata')],
      '#description' => $this->t('This does not redact page contents, comments, attachments or all hidden PDF structures.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Convert and download PDF'), '#button_type' => 'primary'];
    $form['actions']['cancel'] = ['#type' => 'link', '#title' => $this->t('Back'), '#url' => Url::fromRoute('bc_convert.dashboard')];
    return $form;
  }

  private function upload(): ?UploadedFile {
    // A single Drupal file element posts files[document]. Read Symfony's
    // original upload instead of the form value, which can cast the object
    // to an array of its properties.
    $files = \Drupal::request()->files->all()['files'] ?? NULL;
    $upload = is_array($files) ? ($files['document'] ?? NULL) : NULL;
    return $upload instanceof UploadedFile ? $upload : NULL;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    try {
      $this->worker->validateUpload($this->upload());
    }
    catch (ConversionException $e) {
      $message = match ($e->reason) {
        'invalid_size' => $this->t('The document must be non-empty and no larger than 10 MiB.'),
        'unsupported_format' => $this->t('This file extension is not supported. Select DOCX, XLSX, PPTX, ODT, ODS, ODP or TXT.'),
        default => $this->t('No valid file was received. Select a document and check the upload size limit.'),
      };
      $form_state->setErrorByName('document', $message);
    }
    if (!in_array($form_state->getValue('metadata'), WorkerClient::POLICIES, TRUE)) {
      $form_state->setErrorByName('metadata', $this->t('Select a valid metadata policy.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $result = $this->worker->convert($this->upload(), (string) $form_state->getValue('metadata'));
      $form_state->setResponse($this->worker->download($result));
    }
    catch (ConversionException $e) {
      $this->messenger()->addError($this->t('Conversion failed. Error: @code.', ['@code' => $e->reason]));
      $form_state->setRedirect('bc_convert.test');
    }
    catch (\Exception) {
      $this->messenger()->addError($this->t('Conversion failed. Check the worker status.'));
      $form_state->setRedirect('bc_convert.test');
    }
  }

}
