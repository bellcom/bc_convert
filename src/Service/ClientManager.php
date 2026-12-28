<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Service;

use Drupal\Core\Lock\LockBackendInterface;

/**
 * Serializes token lifecycle operations for a registered client.
 */
final class ClientManager {

  public function __construct(
    private readonly ClientRegistry $registry,
    private readonly TokenStore $tokens,
    private readonly LockBackendInterface $lock,
  ) {}

  private function withLock(string $id, callable $operation): mixed {
    if (!ClientRegistry::validId($id)) {
      throw new \InvalidArgumentException('Invalid client ID.');
    }
    $name = 'bc_convert.client.' . $id;
    if (!$this->lock->acquire($name, 30.0)) {
      throw new \RuntimeException('Client is being modified. Try again.');
    }
    try {
      return $operation();
    }
    finally {
      $this->lock->release($name);
    }
  }

  public function create(string $id, string $label, string $policy = 'strip'): void {
    $this->withLock($id, function () use ($id, $label, $policy): void {
      if ($this->registry->get($id) !== NULL) {
        throw new \DomainException('Client already exists.');
      }
      // Do not reactivate an orphaned verifier after uninstall or restoration.
      $this->tokens->revoke($id);
      $this->registry->create($id, $label, $policy);
    });
  }

  public function issue(string $id): string {
    return $this->withLock($id, function () use ($id): string {
      if ($this->registry->get($id) === NULL) {
        throw new \DomainException('Unknown client.');
      }
      return $this->tokens->issue($id);
    });
  }

  public function revoke(string $id): void {
    $this->withLock($id, function () use ($id): void {
      if ($this->registry->get($id) === NULL) {
        throw new \DomainException('Unknown client.');
      }
      $this->tokens->revoke($id);
    });
  }

}
