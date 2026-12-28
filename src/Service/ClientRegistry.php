<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Stores client metadata separately from token verifiers.
 */
final class ClientRegistry {

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  public static function validId(string $id): bool {
    return preg_match('/\A[a-z][a-z0-9_]{2,63}\z/', $id) === 1;
  }

  public function get(string $id): ?array {
    if (!self::validId($id)) {
      return NULL;
    }
    $row = $this->database->select('bc_convert_client', 'c')
      ->fields('c')
      ->condition('id', $id)
      ->execute()
      ->fetchAssoc();
    return $row ?: NULL;
  }

  public function all(): array {
    $result = $this->database->select('bc_convert_client', 'c')
      ->fields('c')
      ->orderBy('label')
      ->orderBy('id')
      ->execute();
    $clients = [];
    while ($row = $result->fetchAssoc()) {
      $clients[$row['id']] = $row;
    }
    return $clients;
  }

  public function create(string $id, string $label, string $policy = 'strip'): void {
    if (!self::validId($id) || trim($label) === '' || mb_strlen($label) > 255 || !in_array($policy, WorkerClient::POLICIES, TRUE)) {
      throw new \InvalidArgumentException('Invalid client metadata.');
    }
    $now = $this->time->getCurrentTime();
    $this->database->insert('bc_convert_client')
      ->fields(['id' => $id, 'label' => trim($label), 'metadata_policy' => $policy, 'created' => $now, 'changed' => $now])
      ->execute();
  }

  public function rename(string $id, string $label, string $policy = 'strip'): void {
    if (!self::validId($id) || trim($label) === '' || mb_strlen($label) > 255 || !in_array($policy, WorkerClient::POLICIES, TRUE)) {
      throw new \InvalidArgumentException('Invalid client metadata.');
    }
    $this->database->update('bc_convert_client')
      ->fields(['label' => trim($label), 'metadata_policy' => $policy, 'changed' => $this->time->getCurrentTime()])
      ->condition('id', $id)
      ->execute();
  }

  public function recordCall(string $id): void {
    $now = $this->time->getCurrentTime();
    $this->database->update('bc_convert_client')
      ->fields(['last_call' => $now])
      ->condition('id', $id)
      ->condition('last_call', $now, '<')
      ->execute();
  }

  public function recordAttempt(string $id): void {
    $this->database->update('bc_convert_client')
      ->fields(['last_attempt' => $this->time->getCurrentTime()])
      ->condition('id', $id)
      ->execute();
  }

  public function recordResult(string $id, int $duration, ?string $error = NULL): void {
    $fields = ['last_duration_ms' => max(0, min(120000, $duration))];
    if ($error === NULL) {
      $fields['last_success'] = $this->time->getCurrentTime();
    }
    else {
      $fields['last_error'] = $this->time->getCurrentTime();
      $fields['last_error_code'] = $error;
    }
    $this->database->update('bc_convert_client')->fields($fields)->condition('id', $id)->execute();
  }

}
