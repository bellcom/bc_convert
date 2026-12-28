<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Service;

/**
 * A safe, fixed error code; never contains a document name or utility output.
 */
final class ConversionException extends \RuntimeException {

  public function __construct(public readonly string $reason) {
    parent::__construct($reason);
  }

  public function statusCode(): int {
    return match ($this->reason) {
      'invalid_size' => 413,
      'unsupported_format' => 415,
      'invalid_request', 'incomplete_upload', 'invalid_document' => 400,
      'conversion_timeout' => 504,
      'conversion_failed', 'invalid_output' => 422,
      default => 503,
    };
  }

}
