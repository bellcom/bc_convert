<?php

declare(strict_types=1);

use Drupal\bc_convert\Service\TokenStore;

require __DIR__ . '/../src/Service/ClientRegistry.php';
require __DIR__ . '/../src/Service/TokenStore.php';

function check(bool $result, string $test): void {
  if (!$result) {
    throw new RuntimeException('FAIL: ' . $test);
  }
  echo 'OK: ' . $test . PHP_EOL;
}

function rejected(callable $operation): bool {
  try {
    $operation();
  }
  catch (RuntimeException | InvalidArgumentException) {
    return TRUE;
  }
  return FALSE;
}

$base = sys_get_temp_dir() . '/bc-convert-test-' . bin2hex(random_bytes(12));
if (!mkdir($base, 0700) || !mkdir($base . '/web', 0700) || !mkdir($base . '/tokens', 0700) || !mkdir($base . '/web/tokens', 0700)) {
  throw new RuntimeException('Cannot create temporary test directories.');
}
$directory = $base . '/tokens';
$path = $directory . '/test_client.sha256';
$store = new TokenStore($directory, $base . '/web');
try {
  check(!$store->exists('test_client'), 'No token before issuance');
  $first = $store->issue('test_client');
  check(TokenStore::parse($first) === ['client_id' => 'test_client'], 'Token format');
  check($store->verify($first), 'Issued token is accepted');
  check($store->exists('test_client'), 'Verifier is present');
  check(file_get_contents($path) === hash('sha256', $first) . "\n", 'Only a hash is stored');
  check((fileperms($path) & 0777) === 0600, 'Verifier permissions are 0600');
  check(!$store->verify('test_client.' . str_repeat('0', 64)), 'Incorrect secret is rejected');
  check(!$store->verify(str_replace('test_client.', 'other_client.', $first)), 'Wrong client is rejected');
  check(!$store->verify($first . "\n"), 'Trailing characters are rejected');
  check(rejected(fn() => $store->issue('../escape')), 'Invalid client ID is rejected');
  $second = $store->issue('test_client');
  check($first !== $second && !$store->verify($first) && $store->verify($second), 'Rotation invalidates old token');
  chmod($path, 0644);
  clearstatcache(TRUE, $path);
  check(rejected(fn() => $store->verify($second)), 'Insecure verifier permissions are rejected');
  chmod($path, 0600);
  $store->revoke('test_client');
  check(!$store->exists('test_client') && !$store->verify($second), 'Revocation invalidates token');
  $store->revoke('test_client');
  check(!$store->exists('test_client'), 'Revocation is idempotent');
  check(rejected(fn() => (new TokenStore($base . '/web/tokens', $base . '/web'))->directory()), 'Public token directory is rejected');
  chmod($directory, 0755);
  clearstatcache(TRUE, $directory);
  check(rejected(fn() => $store->directory()), 'Insecure directory permissions are rejected');
  chmod($directory, 0700);
  clearstatcache(TRUE, $directory);
  if (function_exists('symlink')) {
    file_put_contents($base . '/sentinel', 'unchanged');
    chmod($base . '/sentinel', 0600);
    check(symlink($base . '/sentinel', $path), 'Create test symlink');
    check(rejected(fn() => $store->exists('test_client')), 'Symlink verifier rejected');
    $store->revoke('test_client');
    check(file_get_contents($base . '/sentinel') === 'unchanged', 'Revocation does not touch symlink target');
  }
  echo 'All token store tests passed.' . PHP_EOL;
}
finally {
  if (is_link($path) || file_exists($path)) {
    unlink($path);
  }
  if (file_exists($base . '/sentinel')) {
    unlink($base . '/sentinel');
  }
  rmdir($directory);
  rmdir($base . '/web/tokens');
  rmdir($base . '/web');
  rmdir($base);
}
