<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Controller;

use Drupal\bc_convert\Service\ClientRegistry;
use Drupal\bc_convert\Service\TokenStore;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Administrative overview of all registered API clients.
 */
final class DashboardController extends ControllerBase {

  public function __construct(
    private readonly ClientRegistry $registry,
    private readonly TokenStore $tokens,
    private readonly DateFormatterInterface $dates,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_convert.registry'), $container->get('bc_convert.tokens'), $container->get('date.formatter'));
  }

  private function formatTimestamp(mixed $value): string {
    return (int) $value > 0 ? $this->dates->format((int) $value, 'short') : '—';
  }

  public function overview(): array {
    $storageReady = TRUE;
    try {
      $this->tokens->directory();
    }
    catch (\RuntimeException) {
      $storageReady = FALSE;
    }
    $build = ['#cache' => ['max-age' => 0]];
    if (!$storageReady) {
      $build['warning'] = ['#plain_text' => $this->t('Token storage is not ready. Configure the private token directory before creating clients.')];
    }
    $build['worker'] = ['#plain_text' => $this->t('Conversion worker: not connected.')];
    $rows = [];
    foreach ($this->registry->all() as $client) {
      $id = $client['id'];
      $valid = FALSE;
      $status = $this->t('Unavailable');
      if ($storageReady) {
        try {
          $valid = $this->tokens->exists($id);
          $status = $valid ? $this->t('Active') : $this->t('Inactive');
        }
        catch (\RuntimeException) {
          $status = $this->t('Token storage error');
        }
      }
      $links = [
        'edit' => ['title' => $this->t('Edit'), 'url' => Url::fromRoute('bc_convert.client_edit', ['client_id' => $id])],
      ];
      if ($storageReady) {
        $links['issue'] = [
          'title' => $valid ? $this->t('Rotate token') : $this->t('Issue token'),
          'url' => Url::fromRoute('bc_convert.client_token', ['client_id' => $id, 'operation' => 'issue']),
        ];
        $links['revoke'] = [
          'title' => $this->t('Revoke token'),
          'url' => Url::fromRoute('bc_convert.client_token', ['client_id' => $id, 'operation' => 'revoke']),
        ];
      }
      $rows[] = [
        ['data' => ['#plain_text' => $client['label']]],
        ['data' => ['#plain_text' => $id]],
        $status,
        $this->formatTimestamp($client['last_call']),
        $this->formatTimestamp($client['last_attempt']),
        $this->formatTimestamp($client['last_success']),
        $this->formatTimestamp($client['last_error']),
        ['data' => ['#type' => 'operations', '#links' => $links]],
      ];
    }
    $build['clients'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Client'), $this->t('ID'), $this->t('Token'),
        $this->t('Last API call'), $this->t('Last conversion attempt'),
        $this->t('Last successful conversion'), $this->t('Last conversion error'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No clients have been registered.'),
    ];
    return $build;
  }

}
