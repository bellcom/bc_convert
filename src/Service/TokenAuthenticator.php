<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Service;

/**
 * Shared authentication service for the status and future conversion endpoints.
 */
final class TokenAuthenticator {

  public function __construct(
    private readonly ClientRegistry $registry,
    private readonly TokenStore $tokens,
  ) {}

  public function authenticate(string $authorization): ?array {
    if (preg_match('/\A(?i:Bearer) ([a-z][a-z0-9_]{2,63}\.[a-f0-9]{64})\z/', $authorization, $parts) !== 1) {
      return NULL;
    }
    $token = $parts[1];
    $parsed = TokenStore::parse($token);
    if ($parsed === NULL) {
      return NULL;
    }
    $client = $this->registry->get($parsed['client_id']);
    if ($client === NULL || !$this->tokens->verify($token)) {
      return NULL;
    }
    return $client;
  }

}
