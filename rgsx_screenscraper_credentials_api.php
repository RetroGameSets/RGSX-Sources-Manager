<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

function ss_credentials_response(int $status, array $payload): void {
  http_response_code($status);
  echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
}

function ss_credentials_env_values(): array {
  $values = [];
  $path = trim((string)getenv('RGSX_SCREENSCRAPER_ENV_FILE'));
  if ($path === '' || !is_file($path) || !is_readable($path)) {
    return $values;
  }
  foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $line = trim((string)$line);
    if ($line === '' || str_starts_with($line, '#')) {
      continue;
    }
    if (str_starts_with($line, 'export ')) {
      $line = trim(substr($line, 7));
    }
    $separator = strpos($line, '=');
    if ($separator === false) {
      continue;
    }
    $key = trim(substr($line, 0, $separator));
    $value = trim(substr($line, $separator + 1));
    if ($key === '') {
      continue;
    }
    if (strlen($value) >= 2 && (($value[0] === '"' && $value[-1] === '"') || ($value[0] === "'" && $value[-1] === "'"))) {
      $value = substr($value, 1, -1);
    }
    $values[$key] = $value;
  }
  return $values;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
  header('Allow: GET');
  ss_credentials_response(405, ['error' => 'method_not_allowed']);
}

$values = ss_credentials_env_values();
$devid = trim((string)($values['SCREENSCRAPER_DEV_ID'] ?? ''));
$devpassword = trim((string)($values['SCREENSCRAPER_DEV_PASSWORD'] ?? ''));
if ($devid === '' || $devpassword === '') {
  ss_credentials_response(503, ['error' => 'not_configured']);
}

ss_credentials_response(200, ['devid' => $devid, 'devpassword' => $devpassword]);
