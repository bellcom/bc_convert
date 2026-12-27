<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Service;

use Drupal\Core\Site\Settings;

/**
 * Private file-based API token verifiers; raw tokens are never persisted.
 */
final class TokenStore {

  public function __construct(
    private readonly string $configuredDirectory,
    private readonly string $webRoot,
  ) {}

  public static function fromSettings(string $appRoot): self {
    $directory = Settings::get('bc_convert_token_directory', '');
    return new self(is_string($directory) ? $directory : '', $appRoot);
  }

  public static function parse(string $token): ?array {
    if (preg_match('/\A([a-z][a-z0-9_]{2,63})\.([a-f0-9]{64})\z/', $token, $parts) !== 1) {
      return NULL;
    }
    return ['client_id' => $parts[1]];
  }

  /**
   * Resolves the dedicated, owner-only directory; fails closed.
   */
  public function directory(): string {
    if ($this->configuredDirectory === '' || $this->configuredDirectory[0] !== '/') {
      throw new \RuntimeException('Token storage is not configured.');
    }
    $directory = realpath($this->configuredDirectory);
    $root = realpath($this->webRoot);
    if ($directory === FALSE || $root === FALSE || !is_dir($directory) || is_link($this->configuredDirectory)) {
      throw new \RuntimeException('Invalid token storage directory.');
    }
    // Do not accept the document root, its children, or its ancestors.
    if ($directory === $root || str_starts_with($directory . '/', $root . '/') || str_starts_with($root . '/', rtrim($directory, '/') . '/')) {
      throw new \RuntimeException('Token storage must be outside the web root.');
    }
    $mode = fileperms($directory);
    if ($mode === FALSE || ($mode & 0777) !== 0700 || !is_readable($directory) || !is_writable($directory)) {
      throw new \RuntimeException('Token storage requires owner-only directory permissions.');
    }
    if (function_exists('posix_geteuid') && fileowner($directory) !== posix_geteuid()) {
      throw new \RuntimeException('Token storage must belong to the PHP runtime user.');
    }
    return $directory;
  }

  private function path(string $id): string {
    if (!ClientRegistry::validId($id)) {
      throw new \InvalidArgumentException('Invalid client ID.');
    }
    return $this->directory() . '/' . $id . '.sha256';
  }

  private function readHash(string $id): ?string {
    $path = $this->path($id);
    clearstatcache(TRUE, $path);
    if (is_link($path)) {
      throw new \RuntimeException('Invalid token verifier file.');
    }
    if (!file_exists($path)) {
      return NULL;
    }
    $mode = fileperms($path);
    if (!is_file($path) || $mode === FALSE || ($mode & 0777) !== 0600) {
      throw new \RuntimeException('Invalid token verifier permissions.');
    }
    $hash = @file_get_contents($path, FALSE, NULL, 0, 66);
    if ($hash === FALSE || preg_match('/\A[a-f0-9]{64}\n\z/', $hash) !== 1) {
      throw new \RuntimeException('Invalid token verifier contents.');
    }
    return substr($hash, 0, 64);
  }

  public function exists(string $id): bool {
    return $this->readHash($id) !== NULL;
  }

  public function verify(string $token): bool {
    $parsed = self::parse($token);
    if ($parsed === NULL) {
      return FALSE;
    }
    $hash = $this->readHash($parsed['client_id']);
    return $hash !== NULL && hash_equals($hash, hash('sha256', $token));
  }

  /**
   * Creates or rotates a token; the returned value must be shown only once.
   */
  public function issue(string $id): string {
    $path = $this->path($id);
    $token = $id . '.' . bin2hex(random_bytes(32));
    $data = hash('sha256', $token) . "\n";
    $temporary = @tempnam(dirname($path), '.token-');
    if ($temporary === FALSE) {
      throw new \RuntimeException('Token could not be created.');
    }
    try {
      if (dirname($temporary) !== dirname($path) || !@chmod($temporary, 0600) || @file_put_contents($temporary, $data) !== strlen($data) || !@rename($temporary, $path)) {
        throw new \RuntimeException('Token could not be written.');
      }
      clearstatcache(TRUE, $path);
    }
    finally {
      if (file_exists($temporary)) {
        @unlink($temporary);
      }
    }
    return $token;
  }

  public function revoke(string $id): void {
    $path = $this->path($id);
    clearstatcache(TRUE, $path);
    if ((is_link($path) || file_exists($path)) && !@unlink($path)) {
      throw new \RuntimeException('Token could not be revoked.');
    }
    clearstatcache(TRUE, $path);
  }

}
