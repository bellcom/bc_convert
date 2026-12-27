<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Form;

use Drupal\bc_convert\Service\ClientManager;
use Drupal\bc_convert\Service\ClientRegistry;
use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Explicit confirmation before issuing or revoking a client token.
 */
final class ClientTokenForm extends FormBase {

  public function __construct(
    protected ClientRegistry $registry,
    protected ClientManager $manager,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_convert.registry'), $container->get('bc_convert.client_manager'));
  }

  public function getFormId(): string {
    return 'bc_convert_client_token_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?string $client_id = NULL, ?string $operation = NULL): array {
    $client = $client_id === NULL ? NULL : $this->registry->get($client_id);
    if ($client === NULL || !in_array($operation, ['issue', 'revoke'], TRUE)) {
      throw new NotFoundHttpException();
    }
    $form_state->set('client_id', $client_id);
    $form_state->set('operation', $operation);
    $form['message'] = [
      '#plain_text' => $operation === 'issue'
        ? $this->t('Issue a new token for @client? Any previous token will immediately stop working.', ['@client' => $client['label']])
        : $this->t('Revoke the token for @client? The client will no longer be able to call the API.', ['@client' => $client['label']]),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit', '#button_type' => 'primary',
      '#value' => $operation === 'issue' ? $this->t('Issue new token') : $this->t('Revoke token'),
    ];
    $form['actions']['cancel'] = ['#type' => 'link', '#title' => $this->t('Cancel'), '#url' => Url::fromRoute('bc_convert.dashboard')];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = (string) $form_state->get('client_id');
    $operation = $form_state->get('operation');
    try {
      if ($operation === 'revoke') {
        $this->manager->revoke($id);
        $this->messenger()->addStatus($this->t('Token revoked.'));
        $form_state->setRedirect('bc_convert.dashboard');
        return;
      }
      if ($operation !== 'issue') {
        throw new \InvalidArgumentException('Invalid operation.');
      }
      // Prepare the response before issuing so a URL generation failure cannot
      // leave an unshown token. Never put the secret into form state or messages.
      $back = Html::escape(Url::fromRoute('bc_convert.dashboard')->toString());
      $title = Html::escape((string) $this->t('New API token'));
      $instructions = Html::escape((string) $this->t('Copy this token now. It cannot be retrieved again.'));
      $backLabel = Html::escape((string) $this->t('Back to BC Convert'));
      $token = $this->manager->issue($id);
      $html = '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title></head><body><main><h1>' . $title . '</h1><p>' . $instructions . '</p><pre>' . Html::escape($token) . '</pre><p><a href="' . $back . '">' . $backLabel . '</a></p></main></body></html>';
      $form_state->setResponse(new Response($html, 200, [
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        'X-Content-Type-Options' => 'nosniff',
      ]));
    }
    catch (\Exception) {
      $this->messenger()->addError($this->t('The token operation failed. Verify the private token storage and try again.'));
      $form_state->setRedirect('bc_convert.dashboard');
    }
  }

}
