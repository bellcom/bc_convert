<?php

declare(strict_types=1);

namespace Drupal\bc_convert\Service;

use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams a single upload to a private socket; no commands execute in Drupal.
 */
final class WorkerClient {

  public const MAX_INPUT = 10485760;
  public const MAX_OUTPUT = 26214400;
  public const FORMATS = ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'txt'];
  public const POLICIES = ['strip', 'preserve'];
  private const SOCKET = '/run/bc-convert/worker.sock';

  public function available(): bool {
    clearstatcache(TRUE, self::SOCKET);
    return Settings::get('bc_convert_worker_enabled', FALSE) === TRUE
      && !is_link(self::SOCKET) && @filetype(self::SOCKET) === 'socket'
      && is_writable(self::SOCKET);
  }

  public function apiEnabled(): bool {
    return Settings::get('bc_convert_enable_conversion_api', FALSE) === TRUE && $this->available();
  }

  public function validateUpload(mixed $upload): array {
    if (!$upload instanceof UploadedFile || !$upload->isValid()) {
      throw new ConversionException('invalid_request');
    }
    $format = strtolower($upload->getClientOriginalExtension());
    if (!in_array($format, self::FORMATS, TRUE)) {
      throw new ConversionException('unsupported_format');
    }
    $size = $upload->getSize();
    if (!is_int($size) || $size < 1 || $size > self::MAX_INPUT) {
      throw new ConversionException('invalid_size');
    }
    return [$format, $size];
  }

  private function writeAll($stream, string $data): void {
    $offset = 0;
    $length = strlen($data);
    while ($offset < $length) {
      $written = @fwrite($stream, substr($data, $offset));
      if ($written === FALSE || $written === 0) {
        throw new ConversionException('worker_unavailable');
      }
      $offset += $written;
    }
  }

  private function readHeader($socket): array {
    $line = @fgets($socket, 1026);
    if ($line === FALSE || strlen($line) > 1024 || !str_ends_with($line, "\n")) {
      throw new ConversionException('worker_unavailable');
    }
    try {
      $result = json_decode($line, TRUE, 8, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      throw new ConversionException('worker_error');
    }
    if (!is_array($result) || !is_bool($result['ok'] ?? NULL)) {
      throw new ConversionException('worker_error');
    }
    if (!$result['ok']) {
      $reason = $result['error'] ?? '';
      $allowed = ['invalid_request', 'invalid_size', 'unsupported_format', 'incomplete_upload', 'invalid_document', 'conversion_timeout', 'conversion_failed', 'invalid_output', 'worker_error'];
      throw new ConversionException(in_array($reason, $allowed, TRUE) ? $reason : 'worker_error');
    }
    if (!is_int($result['length'] ?? NULL) || $result['length'] < 1 || $result['length'] > self::MAX_OUTPUT || !is_int($result['duration_ms'] ?? NULL) || $result['duration_ms'] < 0 || $result['duration_ms'] > 120000) {
      throw new ConversionException('invalid_output');
    }
    return $result;
  }

  public function convert(mixed $upload, string $policy): array {
    [$format, $size] = $this->validateUpload($upload);
    if (!in_array($policy, self::POLICIES, TRUE)) {
      throw new ConversionException('invalid_request');
    }
    if (!$this->available()) {
      throw new ConversionException('worker_unavailable');
    }
    $source = @fopen($upload->getPathname(), 'rb');
    if ($source === FALSE) {
      throw new ConversionException('invalid_request');
    }
    $socket = NULL;
    try {
      $socket = @stream_socket_client('unix://' . self::SOCKET, $errno, $error, 2.0);
      if ($socket === FALSE) {
        throw new ConversionException('worker_unavailable');
      }
      stream_set_timeout($socket, 105);
      $header = json_encode(['version' => 1, 'format' => $format, 'metadata' => $policy, 'length' => $size], JSON_THROW_ON_ERROR);
      $this->writeAll($socket, $header . "\n");
      $remaining = $size;
      while ($remaining > 0) {
        $data = fread($source, min($remaining, 65536));
        if ($data === FALSE || $data === '') {
          throw new ConversionException('incomplete_upload');
        }
        $this->writeAll($socket, $data);
        $remaining -= strlen($data);
      }
      $result = $this->readHeader($socket);
      $remaining = $result['length'];
      $pdf = '';
      while ($remaining > 0) {
        $data = @fread($socket, min($remaining, 65536));
        if ($data === FALSE || $data === '') {
          throw new ConversionException('invalid_output');
        }
        $pdf .= $data;
        $remaining -= strlen($data);
      }
      if (!str_starts_with($pdf, '%PDF-')) {
        throw new ConversionException('invalid_output');
      }
      return ['pdf' => $pdf, 'duration_ms' => $result['duration_ms'], 'metadata' => $policy];
    }
    finally {
      fclose($source);
      if (is_resource($socket)) {
        fclose($socket);
      }
    }
  }

  public function download(array $result): Response {
    return new Response($result['pdf'], 200, [
      'Content-Type' => 'application/pdf',
      'Content-Disposition' => 'attachment; filename="converted.pdf"',
      'Cache-Control' => 'private, no-store',
      'X-Content-Type-Options' => 'nosniff',
      'X-BC-Convert-Duration-Ms' => (string) $result['duration_ms'],
      'X-BC-Convert-Metadata' => $result['metadata'],
      'Vary' => 'Authorization',
    ]);
  }

}
