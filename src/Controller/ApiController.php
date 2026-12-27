<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Controller;

use Drupal\bc_convert\Service\ClientRegistry;
use Drupal\bc_convert\Service\TokenAuthenticator;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Authenticated HTTP API. Conversion operations are not exposed in phase one.
 */
final class ApiController implements ContainerInjectionInterface {

  public function __construct(
    private readonly TokenAuthenticator $authenticator,
    private readonly ClientRegistry $registry,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('bc_convert.authenticator'), $container->get('bc_convert.registry'));
  }

  public function status(Request $request): JsonResponse {
    $headers = ['Cache-Control' => 'private, no-store', 'Vary' => 'Authorization'];
    $authorization = $request->headers->all('authorization');
    try {
      $client = count($authorization) === 1 ? $this->authenticator->authenticate($authorization[0]) : NULL;
      if ($client === NULL) {
        $headers['WWW-Authenticate'] = 'Bearer realm="BC Convert"';
        return new JsonResponse(['error' => 'unauthorized'], 401, $headers);
      }
      $this->registry->recordCall($client['id']);
    }
    catch (\Exception) {
      // Never include token values, file paths or database details in errors.
      return new JsonResponse(['error' => 'service_unavailable'], 503, $headers);
    }
    return new JsonResponse([
      'api_version' => '1',
      'status' => 'ok',
      'client_id' => $client['id'],
      'conversion_available' => FALSE,
    ], 200, $headers);
  }

}
