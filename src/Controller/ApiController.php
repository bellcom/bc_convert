<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Controller;

use Drupal\bc_convert\Service\ClientRegistry;
use Drupal\bc_convert\Service\ConversionException;
use Drupal\bc_convert\Service\TokenAuthenticator;
use Drupal\bc_convert\Service\WorkerClient;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticated HTTP API; all client authorization stays in Drupal.
 */
final class ApiController implements ContainerInjectionInterface {

  private const HEADERS = ['Cache-Control' => 'private, no-store', 'Vary' => 'Authorization'];

  public function __construct(
    private readonly TokenAuthenticator $authenticator,
    private readonly ClientRegistry $registry,
    private readonly WorkerClient $worker,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_convert.authenticator'), $container->get('bc_convert.registry'), $container->get('bc_convert.worker'));
  }

  private function authenticate(Request $request): ?array {
    $authorization = $request->headers->all('authorization');
    $client = count($authorization) === 1 ? $this->authenticator->authenticate($authorization[0]) : NULL;
    if ($client !== NULL) {
      $this->registry->recordCall($client['id']);
    }
    return $client;
  }

  private function unauthorized(): JsonResponse {
    return new JsonResponse(['error' => 'unauthorized'], 401, self::HEADERS + ['WWW-Authenticate' => 'Bearer realm="BC Convert"']);
  }

  public function status(Request $request): JsonResponse {
    try {
      $client = $this->authenticate($request);
      if ($client === NULL) {
        return $this->unauthorized();
      }
      return new JsonResponse([
        'api_version' => '1',
        'status' => 'ok',
        'client_id' => $client['id'],
        'conversion_available' => $this->worker->apiEnabled(),
      ], 200, self::HEADERS);
    }
    catch (\Exception) {
      return new JsonResponse(['error' => 'service_unavailable'], 503, self::HEADERS);
    }
  }

  public function convert(Request $request): Response {
    try {
      $client = $this->authenticate($request);
      if ($client === NULL) {
        return $this->unauthorized();
      }
      if (!$this->worker->apiEnabled()) {
        return new JsonResponse(['error' => 'service_unavailable'], 503, self::HEADERS);
      }
      // Do not accept per-request policy overrides. The administrator owns it.
      $file = $request->files->all()['file'] ?? NULL;
      try {
        $this->worker->validateUpload($file);
      }
      catch (ConversionException $e) {
        return new JsonResponse(['error' => $e->reason], $e->statusCode(), self::HEADERS);
      }
      $policy = ($client['metadata_policy'] ?? 'strip') === 'preserve' ? 'preserve' : 'strip';
      $this->registry->recordAttempt($client['id']);
      $start = hrtime(TRUE);
      try {
        $result = $this->worker->convert($file, $policy);
      }
      catch (ConversionException $e) {
        $this->registry->recordResult($client['id'], (int) ((hrtime(TRUE) - $start) / 1000000), $e->reason);
        return new JsonResponse(['error' => $e->reason], $e->statusCode(), self::HEADERS);
      }
      $this->registry->recordResult($client['id'], $result['duration_ms']);
      return $this->worker->download($result);
    }
    catch (\Exception) {
      // Never include tokens, uploaded filenames or utility output in errors.
      return new JsonResponse(['error' => 'service_unavailable'], 503, self::HEADERS);
    }
  }

}
