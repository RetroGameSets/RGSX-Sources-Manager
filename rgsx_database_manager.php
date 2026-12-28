<?php

declare(strict_types=1);

define('RGSX_SOURCES_MANAGER_LIBRARY', true);
require_once __DIR__ . '/rgsx_sources_manager.php';

function rgsx_db_h(mixed $value): string {
  return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rgsx_db_sort_header(string $label, string $sort, string $activeSort, string $direction, callable $urlBuilder): string {
  $ariaSort = $sort === $activeSort ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none';
  $indicator = $sort !== $activeSort ? '&varr;' : ($direction === 'asc' ? '&uarr;' : '&darr;');
  return '<th scope="col" aria-sort="' . $ariaSort . '"><a class="table-sort" href="'
    . rgsx_db_h($urlBuilder($sort)) . '">' . rgsx_db_h($label)
    . ' <span aria-hidden="true">' . $indicator . '</span></a></th>';
}

function rgsx_db_storage_platform_name(string $name, string $source): string {
  $name = trim($name);
  $source = trim($source);
  if ($name === '' || $source === '') {
    return $name;
  }
  $existingSource = rgsx_platform_source_from_name($name);
  if ($existingSource !== '') {
    $name = rgsx_platform_display_name($name, $existingSource);
  }
  return $name . ' (' . $source . ')';
}

function rgsx_db_platform_label(array $platform): string {
  $name = rgsx_platform_display_name($platform['platform_name'] ?? '', $platform['source'] ?? '');
  $source = trim((string)($platform['source'] ?? ''));
  return $source !== '' ? $name . ' [' . $source . ']' : $name;
}
function rgsx_db_flash(string $message = '', string $error = ''): void { 
  if ($message !== '') {
    $_SESSION['rgsx_db_flash_message'] = $message;
  }
  if ($error !== '') {
    $_SESSION['rgsx_db_flash_error'] = $error;
  }
}

function rgsx_db_redirect(string $tab = 'database', array $params = []): never {
  $params = array_merge(['tab' => $tab], $params);
  $query = http_build_query($params);
  header('Location: ' . ($_SERVER['SCRIPT_NAME'] ?? 'rgsx_database_manager.php') . ($query !== '' ? '?' . $query : ''));
  exit;
}

function rgsx_db_csrf_token(): string {
  if (!isset($_SESSION['rgsx_manager_csrf']) || !is_string($_SESSION['rgsx_manager_csrf'])) {
    $_SESSION['rgsx_manager_csrf'] = bin2hex(random_bytes(32));
  }
  return $_SESSION['rgsx_manager_csrf'];
}

function rgsx_db_csrf_field(): string {
  return '<input type="hidden" name="csrf_token" value="' . rgsx_db_h(rgsx_db_csrf_token()) . '">';
}

function rgsx_db_validate_connection(array $values): array {
  $hostValue = $values['host'] ?? null;
  $databaseValue = $values['database'] ?? null;
  $userValue = $values['user'] ?? null;
  $portRaw = $values['port'] ?? null;
  if (!is_string($hostValue) || !is_string($databaseValue) || !is_string($userValue)
    || (!is_string($portRaw) && !is_int($portRaw))) {
    throw new InvalidArgumentException('Paramètres de connexion invalides.');
  }
  $host = trim($hostValue);
  $database = trim($databaseValue);
  $user = trim($userValue);
  $portValue = trim((string)$portRaw);
  if ($host === '' || strlen($host) > 255 || preg_match('/[\x00-\x20;\/]/', $host)) {
    throw new InvalidArgumentException('Adresse du serveur invalide.');
  }
  if ($database === '' || strlen($database) > 64 || preg_match('/[\x00-\x20;]/', $database)) {
    throw new InvalidArgumentException('Nom de base invalide.');
  }
  if ($user === '' || strlen($user) > 128 || preg_match('/[\x00-\x20;]/', $user)) {
    throw new InvalidArgumentException('Nom d’utilisateur MariaDB invalide.');
  }
  if (!preg_match('/^\d{1,5}$/', $portValue) || (int)$portValue < 1 || (int)$portValue > 65535) {
    throw new InvalidArgumentException('Le port doit être compris entre 1 et 65535.');
  }
  return ['host' => $host, 'port' => $portValue, 'database' => $database, 'user' => $user];
}

function rgsx_db_remember_cookie_path(): string {
  $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
  $directory = rtrim(dirname($script), '/');
  return $directory === '' ? '/' : $directory . '/';
}

function rgsx_db_remember_cookie_options(int $expires): array {
  $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
  return [
    'expires' => $expires,
    'path' => rgsx_db_remember_cookie_path(),
    'secure' => $https,
    'httponly' => true,
    'samesite' => 'Strict',
  ];
}

function rgsx_db_set_session_cookie_lifetime(int $lifetime): void {
  $parameters = session_get_cookie_params();
  $options = [
    'expires' => $lifetime > 0 ? time() + $lifetime : 0,
    'path' => (string)($parameters['path'] ?? '/'),
    'secure' => (bool)($parameters['secure'] ?? false),
    'httponly' => (bool)($parameters['httponly'] ?? true),
    'samesite' => (string)($parameters['samesite'] ?? 'Lax'),
  ];
  if ((string)($parameters['domain'] ?? '') !== '') {
    $options['domain'] = (string)$parameters['domain'];
  }
  if (!setcookie(session_name(), session_id(), $options)) {
    throw new RuntimeException('Impossible de régler la durée du cookie de session.');
  }
}

function rgsx_db_clear_remembered_connection(): void {
  if (!setcookie('rgsx_manager_connection', '', rgsx_db_remember_cookie_options(time() - 3600))) {
    throw new RuntimeException('Impossible de supprimer le cookie de connexion mémorisée.');
  }
  unset($_COOKIE['rgsx_manager_connection']);
}

function rgsx_db_remember_key(): string {
  if (!function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')) {
    throw new RuntimeException('OpenSSL est requis pour chiffrer la connexion mémorisée.');
  }
  $configuredKey = trim(rgsx_manager_setting('RGSX_MANAGER_REMEMBER_KEY'));
  if ($configuredKey !== '') {
    return hash('sha256', $configuredKey, true);
  }

  $identity = realpath(__DIR__) ?: __DIR__;
  $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR . 'rgsx-manager-' . substr(hash('sha256', $identity), 0, 24);
  if (is_link($directory)) {
    throw new RuntimeException('Répertoire de clé de connexion non sécurisé.');
  }
  if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
    throw new RuntimeException('Impossible de créer le répertoire privé de clé de connexion.');
  }
  if (DIRECTORY_SEPARATOR !== '\\' && !@chmod($directory, 0700)) {
    throw new RuntimeException('Impossible de protéger le répertoire privé de clé de connexion.');
  }

  $keyPath = $directory . DIRECTORY_SEPARATOR . 'remember.key';
  if (is_link($keyPath)) {
    throw new RuntimeException('Fichier de clé de connexion non sécurisé.');
  }
  $handle = @fopen($keyPath, 'c+b');
  if ($handle === false) {
    throw new RuntimeException('Impossible d’ouvrir le fichier privé de clé de connexion.');
  }
  try {
    if (!flock($handle, LOCK_EX)) {
      throw new RuntimeException('Impossible de verrouiller la clé de connexion.');
    }
    rewind($handle);
    $key = stream_get_contents($handle);
    if (!is_string($key)) {
      throw new RuntimeException('Impossible de lire la clé de connexion.');
    }
    if ($key === '') {
      $key = random_bytes(32);
      rewind($handle);
      if (fwrite($handle, $key) !== 32 || !ftruncate($handle, 32) || !fflush($handle)) {
        throw new RuntimeException('Impossible d’enregistrer la clé de connexion.');
      }
    } elseif (strlen($key) !== 32) {
      throw new RuntimeException('Le fichier de clé de connexion est invalide.');
    }
    flock($handle, LOCK_UN);
  } finally {
    fclose($handle);
  }
  if (DIRECTORY_SEPARATOR !== '\\' && !@chmod($keyPath, 0600)) {
    throw new RuntimeException('Impossible de protéger le fichier privé de clé de connexion.');
  }
  return $key;
}

function rgsx_db_save_remembered_connection(array $connection): void {
  $password = (string)($connection['password'] ?? '');
  try {
    $payload = json_encode([
      'version' => 1,
      'host' => $connection['host'],
      'port' => (string)$connection['port'],
      'database' => $connection['database'],
      'user' => $connection['user'],
      'password' => $password,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  } catch (JsonException $exception) {
    throw new RuntimeException('Les paramètres ne peuvent pas être encodés pour le cookie.', 0, $exception);
  }
  $nonce = random_bytes(12);
  $tag = '';
  $ciphertext = openssl_encrypt(
    $payload,
    'aes-256-gcm',
    rgsx_db_remember_key(),
    OPENSSL_RAW_DATA,
    $nonce,
    $tag,
    'rgsx-manager-connection-v1',
    16
  );
  if (!is_string($ciphertext)) {
    throw new RuntimeException('Impossible de chiffrer la connexion mémorisée.');
  }
  $token = rtrim(strtr(base64_encode($nonce . $tag . $ciphertext), '+/', '-_'), '=');
  if (strlen($token) > 3800) {
    throw new RuntimeException('Les paramètres de connexion dépassent la taille maximale du cookie.');
  }
  if (!setcookie('rgsx_manager_connection', $token, rgsx_db_remember_cookie_options(time() + 60 * 60 * 24 * 30))) {
    throw new RuntimeException('Impossible d’enregistrer le cookie de connexion mémorisée.');
  }
  $_COOKIE['rgsx_manager_connection'] = $token;
}

function rgsx_db_read_remembered_connection(): ?array {
  $token = $_COOKIE['rgsx_manager_connection'] ?? '';
  if (!is_string($token) || $token === '') {
    return null;
  }
  $invalidate = static function(): ?array {
    rgsx_db_clear_remembered_connection();
    $GLOBALS['rgsx_db_remember_error'] = 'La connexion mémorisée est invalide ou illisible. Saisissez à nouveau les paramètres.';
    return null;
  };
  if (strlen($token) > 3800) {
    return $invalidate();
  }
  $encoded = strtr($token, '-_', '+/');
  $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
  $raw = base64_decode($encoded, true);
  if (!is_string($raw) || strlen($raw) < 29) {
    return $invalidate();
  }
  $plaintext = openssl_decrypt(
    substr($raw, 28),
    'aes-256-gcm',
    rgsx_db_remember_key(),
    OPENSSL_RAW_DATA,
    substr($raw, 0, 12),
    substr($raw, 12, 16),
    'rgsx-manager-connection-v1'
  );
  if (!is_string($plaintext)) {
    return $invalidate();
  }
  $payload = json_decode($plaintext, true);
  if (!is_array($payload) || ($payload['version'] ?? null) !== 1 || !is_string($payload['password'] ?? null)) {
    return $invalidate();
  }
  try {
    $connection = rgsx_db_validate_connection($payload);
  } catch (InvalidArgumentException) {
    return $invalidate();
  }
  if (strlen($payload['password']) > 2048) {
    return $invalidate();
  }
  $connection['password'] = $payload['password'];
  return $connection;
}

function rgsx_db_store_image_upload(string $field): ?array {
  $upload = $_FILES[$field] ?? null;
  if (!is_array($upload) || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    return null;
  }
  if ((int)($upload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
    throw new RuntimeException('Le transfert de l’image a échoué.');
  }
  $name = basename((string)($upload['name'] ?? 'platform.png'));
  $tmp = (string)($upload['tmp_name'] ?? '');
  $data = $tmp !== '' ? @file_get_contents($tmp) : false;
  if ($data === false || $data === '') {
    throw new RuntimeException('L’image sélectionnée est vide ou illisible.');
  }
  return [
    'name' => $name,
    'data' => $data,
    'mime' => (string)($upload['type'] ?? guess_mime_from_ext($name)),
  ];
}

function rgsx_db_read_links_upload(): array {
  $upload = $_FILES['urls_file'] ?? null;
  if (!is_array($upload) || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    return [];
  }
  if ((int)($upload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
    throw new RuntimeException('Le fichier de liens n’a pas pu être lu.');
  }
  $contents = @file_get_contents((string)($upload['tmp_name'] ?? ''));
  if ($contents === false) {
    throw new RuntimeException('Le fichier de liens n’a pas pu être lu.');
  }
  return array_values(array_filter(array_map('trim', preg_split('/\R+/', $contents) ?: [])));
}

function rgsx_db_read_json_upload(): ?array {
  $upload = $_FILES['games_json_file'] ?? null;
  if (!is_array($upload) || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    return null;
  }
  if ((int)($upload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
    throw new RuntimeException('Le fichier JSON n’a pas pu être lu.');
  }
  $contents = @file_get_contents((string)($upload['tmp_name'] ?? ''));
  if ($contents === false) {
    throw new RuntimeException('Le fichier JSON n’a pas pu être lu.');
  }
  if (str_starts_with($contents, "\xEF\xBB\xBF")) {
    $contents = substr($contents, 3);
  }
  $decoded = json_decode($contents, true);
  if (!is_array($decoded)) {
    throw new RuntimeException('Le fichier JSON est invalide : ' . json_last_error_msg());
  }
  $sourceRows = is_array($decoded['games'] ?? null) ? $decoded['games'] : $decoded;
  $rows = [];
  foreach ($sourceRows as $sourceRow) {
    if (!is_array($sourceRow)) {
      continue;
    }
    $name = trim((string)($sourceRow[0] ?? $sourceRow['name'] ?? $sourceRow['title'] ?? ''));
    $url = trim((string)($sourceRow[1] ?? $sourceRow['url'] ?? $sourceRow['link'] ?? ''));
    $size = trim((string)($sourceRow[2] ?? $sourceRow['size'] ?? ''));
    if ($name !== '') {
      $rows[] = [$name, $url, $size];
    }
  }
  if (!$rows) {
    throw new RuntimeException('Le fichier JSON ne contient aucune ligne de jeu exploitable.');
  }
  return [
    'label' => 'Fichier JSON : ' . basename((string)($upload['name'] ?? 'jeux.json')),
    'rows' => $rows,
    'status' => 'ok',
  ];
}

function rgsx_db_scrape_extensions(string $raw): array {
  $default = '7z,bin,chd,cso,cue,exe,iso,nca,nes,nsp,nro,nsz,rom,rvz,sfc,smc,squashfs,torrent,wia,wsquashfs,xci,zip';
  $raw = trim($raw) !== '' ? $raw : $default;
  return array_values(array_filter(array_unique(array_map(static function(string $extension): string {
    return strtolower(trim($extension, " .\t\r\n"));
  }, preg_split('/[,;\s]+/', $raw) ?: []))));
}

function rgsx_db_is_theromdepot_documentation_url(string $url): bool {
  $parts = parse_url(trim($url));
  if (!is_array($parts)
    || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
    || strtolower((string)($parts['host'] ?? '')) !== 'theromdepot.com'
    || isset($parts['user'])
    || isset($parts['pass'])
    || isset($parts['query'])
    || isset($parts['fragment'])
    || (isset($parts['port']) && (int)$parts['port'] !== 443)) {
    return false;
  }

  return rtrim(rawurldecode((string)($parts['path'] ?? '')), '/') === '/[Documentation]';
}

function rgsx_db_theromdepot_cookie_from_upload(): string {
  $upload = $_FILES['theromdepot_session_file'] ?? null;
  if (!is_array($upload) || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    throw new RuntimeException('Pour scraper TheRomDepot, dépose le fichier theromdepot_session.json.');
  }
  if ((int)($upload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
    throw new RuntimeException('Le fichier de session TheRomDepot n’a pas pu être transféré.');
  }
  if (strtolower((string)pathinfo((string)($upload['name'] ?? ''), PATHINFO_EXTENSION)) !== 'json') {
    throw new RuntimeException('La session TheRomDepot doit être un fichier JSON.');
  }

  $temporaryPath = (string)($upload['tmp_name'] ?? '');
  $fileSize = $temporaryPath !== '' ? @filesize($temporaryPath) : false;
  if (!is_string($temporaryPath) || $temporaryPath === '' || $fileSize === false || $fileSize > 65536) {
    throw new RuntimeException('Le fichier de session TheRomDepot est invalide ou trop volumineux (maximum 64 Ko).');
  }
  $contents = @file_get_contents($temporaryPath);
  if (!is_string($contents) || $contents === '') {
    throw new RuntimeException('Le fichier de session TheRomDepot est vide ou illisible.');
  }
  try {
    $payload = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
  } catch (JsonException $exception) {
    throw new RuntimeException('Le fichier de session TheRomDepot contient un JSON invalide.');
  }
  if (!is_array($payload) || ($payload['version'] ?? null) !== 1 || !is_array($payload['cookies'] ?? null)) {
    throw new RuntimeException('Format de session TheRomDepot non reconnu.');
  }

  $pairs = [];
  $allowedDomains = ['theromdepot.com', 'www.theromdepot.com'];
  foreach ($payload['cookies'] as $cookie) {
    if (!is_array($cookie)) {
      continue;
    }
    $name = $cookie['name'] ?? null;
    $value = $cookie['value'] ?? null;
    $domain = strtolower(ltrim((string)($cookie['domain'] ?? ''), '.'));
    $path = (string)($cookie['path'] ?? '/');
    $expires = $cookie['expires'] ?? null;
    if (!is_string($name)
      || !preg_match('/^[A-Za-z0-9!#$%&*+\-.^_`|~]+$/D', $name)
      || !is_string($value)
      || preg_match('/[\x00-\x20\x7f;]/', $value)
      || !in_array($domain, $allowedDomains, true)
      || ($path !== '/' && !str_starts_with($path, '/api'))
      || ($expires !== null && (!is_numeric($expires) || (int)$expires <= time()))) {
      continue;
    }
    $pairs[$name] = $value;
  }
  if (!$pairs) {
    throw new RuntimeException('Aucun cookie TheRomDepot valide n’a été trouvé dans le fichier.');
  }
  return implode('; ', array_map(
    static fn(string $name, string $value): string => $name . '=' . $value,
    array_keys($pairs),
    array_values($pairs)
  ));
}

function rgsx_db_theromdepot_documentation_rows(array $catalog): array {
  $rootChildren = $catalog['children'] ?? null;
  if (!is_array($rootChildren)) {
    throw new RuntimeException('Le catalogue TheRomDepot ne contient pas de liste de fichiers.');
  }
  $documentation = null;
  foreach ($rootChildren as $child) {
    if (is_array($child)
      && ($child['name'] ?? '') === '[Documentation]'
      && ($child['type'] ?? '') === 'directory') {
      $documentation = $child;
      break;
    }
  }
  if (!is_array($documentation)) {
    throw new RuntimeException('Le dossier [Documentation] est absent du catalogue TheRomDepot.');
  }

  $rows = [];
  $visited = 0;
  $walk = static function(array $node, int $depth) use (&$walk, &$rows, &$visited): void {
    if ($depth > 32 || ++$visited > 50000) {
      throw new RuntimeException('Le catalogue TheRomDepot dépasse les limites de parcours.');
    }

    if (($node['type'] ?? '') === 'file') {
      $rawPath = str_replace('\\', '/', (string)($node['path'] ?? ''));
      $segments = array_values(array_filter(explode('/', trim($rawPath, '/')), static fn(string $part): bool => $part !== ''));
      if (($segments[0] ?? '') === 'files') {
        array_shift($segments);
      }
      if (($segments[0] ?? '') !== '[Documentation]'
        || count($segments) < 2
        || strtolower((string)pathinfo((string)end($segments), PATHINFO_EXTENSION)) !== 'txt'
        || in_array('.', $segments, true)
        || in_array('..', $segments, true)) {
        return;
      }

      $relativeSegments = array_slice($segments, 1);
      $fileName = (string)end($relativeSegments);
      $name = implode(' - ', $relativeSegments);
      if ($fileName === '' || $name === '') {
        return;
      }
      $downloadPath = implode('/', array_map('rawurlencode', $segments));
      $downloadUrl = 'https://theromdepot.com/api/download/' . $downloadPath;
      $size = is_numeric($node['size'] ?? null) ? format_bytes((float)$node['size']) : '';
      $rows[] = [$name, $downloadUrl, $size];
      if (count($rows) > 5000) {
        throw new RuntimeException('Le dossier TheRomDepot contient trop de fichiers texte à traiter.');
      }
      return;
    }

    $children = $node['children'] ?? [];
    if (!is_array($children)) {
      return;
    }
    foreach ($children as $child) {
      if (is_array($child)) {
        $walk($child, $depth + 1);
      }
    }
  };
  $walk($documentation, 0);
  return $rows;
}

function rgsx_db_scrape_theromdepot_documentation(string $cookieHeader): array {
  $headers = ['Accept: application/json', 'Cookie: ' . $cookieHeader];
  $auth = http_fetch('https://theromdepot.com/api/checkLoginStatus', 20, $headers);
  $authStatus = (int)($auth['status'] ?? 0);
  $authPayload = json_decode((string)($auth['body'] ?? ''), true);
  if ($authStatus !== 200 || !is_array($authPayload) || trim((string)($authPayload['username'] ?? '')) === '') {
    throw new RuntimeException(
      'La session TheRomDepot est invalide ou expirée (HTTP ' . $authStatus . '). Dépose un fichier theromdepot_session.json à jour.'
    );
  }

  $response = http_fetch('https://theromdepot.com/api/getContents', 45, $headers);
  $status = (int)($response['status'] ?? 0);
  $body = (string)($response['body'] ?? '');
  if ($status !== 200 || $body === '') {
    throw new RuntimeException('Impossible de lire le catalogue TheRomDepot (HTTP ' . $status . ').');
  }
  if (strlen($body) > 67108864) {
    throw new RuntimeException('La réponse du catalogue TheRomDepot dépasse la limite de 64 Mo.');
  }
  try {
    $catalog = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
  } catch (JsonException $exception) {
    throw new RuntimeException('La réponse du catalogue TheRomDepot n’est pas un JSON valide.');
  }
  if (!is_array($catalog)) {
    throw new RuntimeException('Format de catalogue TheRomDepot non reconnu.');
  }
  return rgsx_db_theromdepot_documentation_rows($catalog);
}

function rgsx_db_scrape(array $post): array {
  $validExtensions = rgsx_db_scrape_extensions((string)($post['extensions'] ?? ''));
  $urls = trim((string)($post['urls'] ?? ''));
  $inputs = $urls !== '' ? array_values(array_filter(array_map('trim', preg_split('/\R+|,/', $urls) ?: []))) : [];
  $inputs = array_merge($inputs, rgsx_db_read_links_upload());
  $results = [];
  $directRows = [];
  $jsonResult = rgsx_db_read_json_upload();
  if ($jsonResult !== null) {
    $results[] = $jsonResult;
  }
  $scrapePassword = trim((string)($post['scrape_password'] ?? ''));
  $cookies = trim((string)($post['scrape_cookies'] ?? ''));
  $headers = $cookies !== '' ? ['Cookie: ' . $cookies] : [];
  if (!empty($post['remember_cookies']) && $cookies !== '') {
    $_SESSION['scrape_cookies'] = $cookies;
  }

  $torrentUpload = $_FILES['torrent_file'] ?? null;
  if (is_array($torrentUpload) && (int)($torrentUpload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
    $torrentName = basename((string)($torrentUpload['name'] ?? 'source.torrent'));
    $torrentBytes = @file_get_contents((string)($torrentUpload['tmp_name'] ?? ''));
    if ($torrentBytes === false || $torrentBytes === '') {
      throw new RuntimeException('Le fichier torrent est vide ou illisible.');
    }
    $torrentDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'rgsx_torrents_' . session_id();
    if (!is_dir($torrentDir)) {
      @mkdir($torrentDir, 0700, true);
    }
    $safeTorrentName = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $torrentName);
    $torrentPath = $torrentDir . DIRECTORY_SEPARATOR . $safeTorrentName;
    @file_put_contents($torrentPath, $torrentBytes);
    $_SESSION['torrents'][] = ['name' => $safeTorrentName, 'tmp' => $torrentPath];
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8088';
    $script = $_SERVER['SCRIPT_NAME'] ?? '/data/rgsx_database_manager.php';
    $torrentUrl = $scheme . '://' . $host . $script . '?serve_torrent=' . rawurlencode($safeTorrentName);
    $entries = rgsx_extract_torrent_entries_from_bytes($torrentBytes, $torrentUrl);
    $rows = rgsx_torrent_entries_to_rows($entries, $torrentUrl, $validExtensions);
    if ($rows) {
      $results[] = ['label' => 'Fichier torrent : ' . $torrentName, 'rows' => $rows, 'status' => 'ok'];
    }
  }

  $theromDepotScraped = false;
  foreach ($inputs as $input) {
    if (rgsx_db_is_theromdepot_documentation_url($input)) {
      if ($theromDepotScraped) {
        continue;
      }
      $theromDepotScraped = true;
      $label = 'TheRomDepot [Documentation] (.txt)';
      try {
        $cookieHeader = rgsx_db_theromdepot_cookie_from_upload();
        $rows = rgsx_db_scrape_theromdepot_documentation($cookieHeader);
        $results[] = [
          'label' => $label,
          'rows' => $rows,
          'status' => $rows ? 'ok' : 'Aucun fichier .txt dans [Documentation]',
        ];
      } catch (Throwable $exception) {
        $results[] = ['label' => $label, 'rows' => [], 'status' => $exception->getMessage()];
      }
      continue;
    }

    $piped = parse_piped_source_row($input, $validExtensions);
    if (is_array($piped)) {
      $directRows[] = $piped;
      continue;
    }
    if (is_url($input) && is_torrent_url($input)) {
      try {
        $entries = rgsx_fetch_torrent_entries_php($input);
        $rows = rgsx_torrent_entries_to_rows($entries, $input, $validExtensions);
        if ($rows) {
          $results[] = ['label' => $input, 'rows' => $rows, 'status' => 'ok'];
        }
      } catch (Throwable $exception) {
        $results[] = ['label' => $input, 'rows' => [], 'status' => $exception->getMessage()];
      }
      continue;
    }
    $inputPath = parse_url($input, PHP_URL_PATH);
    $inputExtension = is_string($inputPath) ? strtolower((string)pathinfo($inputPath, PATHINFO_EXTENSION)) : '';
    if ($inputExtension !== '' && in_array($inputExtension, $validExtensions, true)) {
      $direct = parse_direct_source_url_row($input, $validExtensions, $validExtensions);
      if (is_array($direct)) {
        $directRows[] = $direct;
        continue;
      }
    }
    $isHtml = (bool)is_html_block($input);
    $normalized = $isHtml ? $input : normalize_archiveorg_scrape_url(normalize_url_like($input));
    $isUrl = is_url($normalized);
    if (!$isUrl && !$isHtml) {
      continue;
    }
    $label = build_scrape_input_label($normalized, count($results), $isHtml);
    try {
      if ($isUrl) {
        $parsedUrl = parse_url($normalized);
        $host = strtolower((string)($parsedUrl['host'] ?? ''));
        $path = (string)($parsedUrl['path'] ?? '');
        if ($scrapePassword === '' && strpos($host, '1fichier.com') !== false && str_starts_with($path, '/dir/')) {
          $scrapePassword = resolve_scrape_password_for_url($normalized);
        }
        if ($scrapePassword !== '' && strpos($host, '1fichier.com') !== false && str_starts_with($path, '/dir/')) {
          $response = http_fetch_1fichier_with_password($normalized, $scrapePassword, 45);
        } else {
          $response = http_fetch($normalized, 45, $headers);
        }
        $html = (string)($response['body'] ?? '');
        $status = (int)($response['status'] ?? 0);
        if ($html === '') {
          $results[] = ['label' => $label, 'rows' => [], 'status' => (string)($response['error'] ?? ('HTTP ' . $status))];
          continue;
        }
        $rows = parse_auto($html, $label, true, (string)($response['effective_url'] ?? $normalized), $validExtensions);
      } else {
        $status = 200;
        $rows = parse_auto($normalized, $label, false, '', $validExtensions);
      }
      $rows = is_array($rows) ? array_values(array_filter($rows, static fn($row): bool => is_array($row) && trim((string)($row[0] ?? '')) !== '')) : [];
      if ($rows) {
        $results[] = ['label' => $label, 'rows' => $rows, 'status' => 'ok'];
      } else {
        $results[] = ['label' => $label, 'rows' => [], 'status' => 'Aucun fichier reconnu'];
      }
    } catch (Throwable $exception) {
      $results[] = ['label' => $label, 'rows' => [], 'status' => $exception->getMessage()];
    }
  }

  if ($directRows) {
    array_unshift($results, ['label' => 'Liens directs', 'rows' => $directRows, 'status' => 'ok']);
  }
  $results = group_vimm_results($results);
  $_SESSION['rgsx_db_last_scrape'] = $results;
  $total = 0;
  foreach ($results as $result) {
    $total += count(is_array($result['rows'] ?? null) ? $result['rows'] : []);
  }
  return [$results, $total];
}

function rgsx_db_merge_result(int $platformId, int $resultIndex, string $mode): int {
  $results = $_SESSION['rgsx_db_last_scrape'] ?? [];
  $rows = $results[$resultIndex]['rows'] ?? [];
  if (!is_array($rows)) {
    throw new RuntimeException('Résultat de scrape introuvable.');
  }
  return rgsx_catalog_db_merge_games($platformId, $rows, $mode === 'append' ? 'append' : 'upsert');
}

function rgsx_db_merge_all(int $platformId, string $mode): int {
  $results = $_SESSION['rgsx_db_last_scrape'] ?? [];
  $rows = [];
  foreach ($results as $result) {
    if (is_array($result['rows'] ?? null)) {
      $rows = array_merge($rows, $result['rows']);
    }
  }
  return rgsx_catalog_db_merge_games($platformId, $rows, $mode === 'append' ? 'append' : 'upsert');
}

function rgsx_db_batocera_systems(): array {
  static $systems = null;
  if (is_array($systems)) {
    return $systems;
  }

  $path = __DIR__ . '/assets/batocera_systems.json';
  $json = file_get_contents($path);
  if ($json === false) {
    throw new RuntimeException('Impossible de lire le catalogue Batocera : ' . $path);
  }
  $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
  if (!is_array($decoded)) {
    throw new RuntimeException('Le catalogue Batocera doit contenir une liste JSON.');
  }
  while ($decoded !== [] && is_array($decoded[0] ?? null) && !array_key_exists('name', $decoded[0])) {
    $flattened = [];
    foreach ($decoded as $group) {
      if (is_array($group)) {
        array_push($flattened, ...$group);
      }
    }
    $decoded = $flattened;
  }

  $systems = [];
  foreach ($decoded as $index => $entry) {
    if (!is_array($entry)) {
      throw new RuntimeException('Entrée Batocera invalide à la position ' . $index . '.');
    }
    $slug = strtolower(trim((string)($entry['slug'] ?? $entry['folder'] ?? '')));
    $name = trim((string)($entry['name'] ?? ''));
    $folder = trim((string)($entry['folder'] ?? ''));
    if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug)
      || !preg_match('/^[a-z0-9][a-z0-9._-]*$/i', $folder)
      || $name === '') {
      throw new RuntimeException('Entrée Batocera invalide à la position ' . $index . '.');
    }
    if (isset($systems[$slug])) {
      throw new RuntimeException('Identifiant Batocera dupliqué : ' . $slug);
    }
    $systems[$slug] = ['slug' => $slug, 'name' => $name, 'folder' => $folder];
  }
  if ($systems === []) {
    throw new RuntimeException('Le catalogue Batocera ne contient aucune plateforme.');
  }

  return $systems;
}

function rgsx_db_resolve_merge_platform_id(string $target): int {
  $target = trim($target);
  if (ctype_digit($target)) {
    $platformId = (int)$target;
    if ($platformId > 0 && rgsx_catalog_db_platform_by_id($platformId) !== null) {
      return $platformId;
    }
    throw new InvalidArgumentException('La plateforme cible sélectionnée n’existe plus.');
  }

  if (!str_starts_with($target, 'batocera:')) {
    throw new InvalidArgumentException('Plateforme cible invalide.');
  }
  $slug = substr($target, strlen('batocera:'));
  $system = rgsx_db_batocera_systems()[$slug] ?? null;
  if ($system === null) {
    throw new InvalidArgumentException('Le système Batocera sélectionné est introuvable.');
  }

  $existingId = rgsx_catalog_db_find_platform_id_by_name($system['name']);
  if ($existingId !== null) {
    return $existingId;
  }
  $platformId = rgsx_catalog_db_create_or_update_platform([
    'platform_name' => $system['name'],
    'source' => '',
    'folder' => $system['folder'],
    'platform_image' => '',
  ]);
  if ($platformId <= 0) {
    throw new RuntimeException('Impossible de créer la plateforme Batocera sélectionnée.');
  }

  return $platformId;
}

function rgsx_db_process_action(string $action): void {
  switch ($action) {
    case 'platform_save':
      $platformId = (int)($_POST['platform_id'] ?? 0);
      $current = $platformId > 0 ? rgsx_catalog_db_platform_by_id($platformId) : null;
      $imageName = trim((string)($_POST['platform_image'] ?? ($current['platform_image'] ?? '')));
      $selectedImagePlatformId = (int)($_POST['platform_image_existing'] ?? 0);
      $selectedImage = $selectedImagePlatformId > 0
        ? rgsx_catalog_db_platform_image_by_id($selectedImagePlatformId)
        : null;
      if ($selectedImagePlatformId > 0 && $selectedImage === null) {
        throw new InvalidArgumentException('L’image sélectionnée n’existe plus dans le catalogue.');
      }
      $image = rgsx_db_store_image_upload('platform_image_file');
      if (is_array($image)) {
        $imageName = $image['name'];
      } elseif (is_array($selectedImage)) {
        $imageName = basename((string)$selectedImage['file_name']);
      }
      $requestedDisplayName = trim((string)($_POST['platform_name'] ?? ''));
      $requestedSource = trim((string)($_POST['source'] ?? ($current['source'] ?? '')));
      $requestedName = rgsx_db_storage_platform_name($requestedDisplayName, $requestedSource);
      $fileName = $current['file_name'] ?? '';
      if ($current && strcasecmp((string)($current['platform_name'] ?? ''), $requestedName) !== 0) {
        $fileName = '';
      }
      $savedId = rgsx_catalog_db_create_or_update_platform([
        'platform_name' => $requestedName,
        'source' => $requestedSource,
        'folder' => $_POST['folder'] ?? '',
        'platform_image' => $imageName,
        'file_name' => $fileName,
        'screenscraper_system_id' => $_POST['screenscraper_system_id'] ?? '',
      ], $platformId > 0 ? $platformId : null);
      if (is_array($image)) {
        rgsx_catalog_db_upsert_platform_image($savedId, $image['name'], $image['data'], $image['mime']);
      } elseif (is_array($selectedImage)) {
        rgsx_catalog_db_upsert_platform_image(
          $savedId,
          basename((string)$selectedImage['file_name']),
          $selectedImage['data'],
          (string)($selectedImage['mime_type'] ?? '')
        );
      }
      rgsx_db_flash($platformId > 0 ? 'Plateforme mise à jour.' : 'Plateforme créée.');
      rgsx_db_redirect('platforms');
      break;
    case 'platform_delete':
      rgsx_catalog_db_delete_platform_by_id((int)($_POST['platform_id'] ?? 0));
      rgsx_db_flash('Plateforme et ses jeux supprimés.');
      rgsx_db_redirect('platforms');
      break;
    case 'screenscraper_matches_save':
      $rawMatches = $_POST['screenscraper_matches'] ?? '';
      if (!is_string($rawMatches) || strlen($rawMatches) > 131072) {
        throw new InvalidArgumentException('Les correspondances ScreenScraper sont invalides ou trop volumineuses.');
      }
      $matches = json_decode($rawMatches, true, 512, JSON_THROW_ON_ERROR);
      if (!is_array($matches)) {
        throw new InvalidArgumentException('Les correspondances ScreenScraper sont invalides.');
      }
      $savedMatches = rgsx_catalog_db_apply_screenscraper_matches($matches);
      $savedMessage = $savedMatches === 1
        ? '1 ID ScreenScraper associé.'
        : $savedMatches . ' ID ScreenScraper associés.';
      rgsx_db_flash($savedMessage . ' Les ID déjà renseignés ont été conservés.');
      rgsx_db_redirect('platforms');
      break;
    case 'catalog_visibility':
      $entityType = (string)($_POST['entity_type'] ?? '');
      $entityKey = (string)($_POST['entity_key'] ?? '');
      $visibleValue = (string)($_POST['visible'] ?? '');
      if (!in_array($visibleValue, ['0', '1'], true)) {
        throw new InvalidArgumentException('État de visibilité invalide.');
      }
      $visible = $visibleValue === '1';
      rgsx_catalog_db_set_visibility($entityType, $entityKey, $visible);
      $target = $entityType === 'source' ? 'Source' : 'Plateforme';
      rgsx_db_flash($target . ($visible ? ' réactivée.' : ' masquée du catalogue RGSX.'));
      rgsx_db_redirect('platforms');
      break;
    case 'game_add':
      rgsx_catalog_db_add_game((int)($_POST['platform_id'] ?? 0), (string)($_POST['game_name'] ?? ''), (string)($_POST['game_url'] ?? ''), (string)($_POST['game_size'] ?? ''));
      rgsx_db_flash('Jeu ajouté ou mis à jour.');
      rgsx_db_redirect('games', ['platform_id' => (int)($_POST['platform_id'] ?? 0)]);
      break;
    case 'game_update':
      rgsx_catalog_db_update_game((int)($_POST['game_id'] ?? 0), (string)($_POST['game_name'] ?? ''), (string)($_POST['game_url'] ?? ''), (string)($_POST['game_size'] ?? ''));
      rgsx_db_flash('Jeu mis à jour.');
      rgsx_db_redirect('games', ['platform_id' => (int)($_POST['platform_id'] ?? 0)]);
      break;
    case 'game_delete':
      rgsx_catalog_db_delete_game((int)($_POST['game_id'] ?? 0));
      rgsx_db_flash('Jeu supprimé.');
      rgsx_db_redirect('games', ['platform_id' => (int)($_POST['platform_id'] ?? 0)]);
      break;
    case 'game_clear':
      rgsx_catalog_db()->prepare('DELETE FROM games WHERE platform_id = ?')->execute([(int)($_POST['platform_id'] ?? 0)]);
      rgsx_db_flash('Jeux de la plateforme supprimés.');
      rgsx_db_redirect('games', ['platform_id' => (int)($_POST['platform_id'] ?? 0)]);
      break;
    case 'scrape':
      [, $total] = rgsx_db_scrape($_POST);
      rgsx_db_flash('Scrape terminé : ' . $total . ' entrée(s) détectée(s).');
      rgsx_db_redirect('scrape');
      break;
    case 'scrape_merge':
      $resultIndex = (int)($_POST['result_index'] ?? -1);
      $resultRows = $_SESSION['rgsx_db_last_scrape'][$resultIndex]['rows'] ?? null;
      if (!is_array($resultRows) || $resultRows === []) {
        throw new RuntimeException('Aucun jeu valide dans ce résultat de scrape.');
      }
      $platformId = rgsx_db_resolve_merge_platform_id((string)($_POST['platform_id'] ?? ''));
      $count = rgsx_db_merge_result($platformId, $resultIndex, (string)($_POST['merge_mode'] ?? 'upsert'));
      rgsx_db_flash($count . ' entrée(s) ajoutée(s) ou mise(s) à jour.');
      rgsx_db_redirect('scrape');
      break;
    case 'scrape_merge_all':
      $scrapeResults = $_SESSION['rgsx_db_last_scrape'] ?? [];
      $hasScrapeRows = false;
      foreach (is_array($scrapeResults) ? $scrapeResults : [] as $result) {
        if (is_array($result['rows'] ?? null) && $result['rows'] !== []) {
          $hasScrapeRows = true;
          break;
        }
      }
      if (!$hasScrapeRows) {
        throw new RuntimeException('Aucun jeu valide à fusionner.');
      }
      $platformId = rgsx_db_resolve_merge_platform_id((string)($_POST['platform_id'] ?? ''));
      $count = rgsx_db_merge_all($platformId, (string)($_POST['merge_mode'] ?? 'upsert'));
      rgsx_db_flash($count . ' entrée(s) ajoutée(s) ou mise(s) à jour.');
      rgsx_db_redirect('scrape');
      break;
    case 'scrape_clear':
      unset($_SESSION['rgsx_db_last_scrape']);
      rgsx_db_flash('Résultats de scrape effacés.');
      rgsx_db_redirect('scrape');
      break;
  }
}

function rgsx_db_login_page(string $error = ''): never {
  $config = rgsx_mysql_config();
  $hasSessionConnection = is_array($_SESSION['rgsx_manager_mysql_connection'] ?? null);
  $remembered = null;
  $rememberError = (string)($GLOBALS['rgsx_db_remember_error'] ?? '');
  try {
    $remembered = rgsx_db_read_remembered_connection();
  } catch (RuntimeException $exception) {
    $rememberError = 'Impossible de lire la connexion mémorisée : ' . $exception->getMessage();
  }
  if (!$hasSessionConnection && $remembered !== null) {
    $config = array_merge($config, $remembered);
  }
  $safeError = $error !== '' ? '<div class="alert alert-danger">' . rgsx_db_h($error) . '</div>' : '';
  if ($rememberError !== '') {
    $safeError .= '<div class="alert alert-warning">' . rgsx_db_h($rememberError) . '</div>';
  }
  header('Cache-Control: no-store, private');
  ?>
  <!doctype html>
  <html lang="fr">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Connexion RGSX Manager</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>body{background:#f4f7f5}.login{max-width:560px;margin:8vh auto}.panel{background:#fff;border:1px solid #d7e2df;border-radius:14px;box-shadow:0 12px 35px rgba(23,33,43,.08)}</style>
  </head>
  <body>
    <main class="login px-3">
      <section class="panel p-4">
        <div class="text-uppercase small fw-semibold text-secondary">RGSX / catalogue central</div>
        <h1 class="h3 mb-2">Connexion MariaDB</h1>
        <p class="text-secondary">Saisissez les paramètres de la base et les identifiants du compte Manager.</p>
        <?php echo $safeError; ?>
        <form method="post" autocomplete="on">
          <?php echo rgsx_db_csrf_field(); ?>
          <input type="hidden" name="action" value="manager_login">
          <div class="row g-3">
            <div class="col-sm-8">
              <label class="form-label" for="mysql_host">Serveur / hôte MariaDB</label>
              <input class="form-control" id="mysql_host" name="mysql_host" value="<?php echo rgsx_db_h($config['host']); ?>" placeholder="db.example.com" maxlength="255" required autofocus>
            </div>
            <div class="col-sm-4">
              <label class="form-label" for="mysql_port">Port</label>
              <input class="form-control" id="mysql_port" name="mysql_port" type="number" min="1" max="65535" value="<?php echo (int)$config['port']; ?>" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label" for="mysql_database">Base de données</label>
              <input class="form-control" id="mysql_database" name="mysql_database" value="<?php echo rgsx_db_h($config['database']); ?>" maxlength="64" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label" for="mysql_user">Utilisateur</label>
              <input class="form-control" id="mysql_user" name="mysql_user" value="<?php echo rgsx_db_h($config['user']); ?>" maxlength="128" autocomplete="username" required>
            </div>
            <div class="col-12">
              <label class="form-label" for="db_password">Mot de passe</label>
              <input class="form-control" id="db_password" name="db_password" type="password" value="<?php echo rgsx_db_h($hasSessionConnection ? '' : ($remembered['password'] ?? '')); ?>" maxlength="2048" autocomplete="current-password" required>
            </div>
            <div class="col-12">
              <div class="form-check">
                <input class="form-check-input" id="remember_connection" name="remember_connection" type="checkbox" value="1" <?php echo $remembered !== null ? 'checked' : ''; ?>>
                <label class="form-check-label" for="remember_connection">Mémoriser cette connexion sur ce navigateur pendant 30 jours</label>
              </div>
              <div class="form-text">Les identifiants mémorisés sont chiffrés dans un cookie HttpOnly. Décochez cette case pour ne pas les conserver.</div>
            </div>
            <div class="col-12"><button class="btn btn-primary w-100">Se connecter</button></div>
          </div>
        </form>
      </section>
    </main>
  </body>
  </html>
  <?php
  exit;
}

function rgsx_db_authenticate_manager(): void {
  if (($_POST['action'] ?? '') === 'manager_logout') {
    unset($_SESSION['rgsx_manager_mysql_password'], $_SESSION['rgsx_manager_mysql_connection']);
    $GLOBALS['rgsx_catalog_db_pdo'] = null;
    session_regenerate_id(true);
    try {
      rgsx_db_set_session_cookie_lifetime(0);
    } catch (RuntimeException $exception) {
      rgsx_db_flash('', $exception->getMessage());
    }
    rgsx_db_redirect('database');
  }
  if (rgsx_mysql_enabled()) {
    return;
  }
  if (($_POST['action'] ?? '') === 'manager_login') {
    $passwordValue = $_POST['db_password'] ?? '';
    if (!is_string($passwordValue)) {
      rgsx_db_login_page('Le mot de passe transmis est invalide.');
    }
    $password = $passwordValue;
    try {
      $connection = rgsx_db_validate_connection([
        'host' => $_POST['mysql_host'] ?? '',
        'port' => $_POST['mysql_port'] ?? '',
        'database' => $_POST['mysql_database'] ?? '',
        'user' => $_POST['mysql_user'] ?? '',
      ]);
    } catch (InvalidArgumentException $exception) {
      rgsx_db_login_page($exception->getMessage());
    }
    if ($password === '' || strlen($password) > 2048) {
      rgsx_db_login_page('Le mot de passe est obligatoire et ne doit pas dépasser 2048 caractères.');
    }
    $_SESSION['rgsx_manager_mysql_connection'] = $connection;
    $_SESSION['rgsx_manager_mysql_password'] = $password;
    try {
      rgsx_mysql_pdo()->query('SELECT 1');
    } catch (Throwable $exception) {
      $config = rgsx_mysql_config();
      rgsx_debug_log('manager_login_failed', [
        'type' => get_class($exception),
        'code' => (string)$exception->getCode(),
        'message' => $exception->getMessage(),
        'host' => $config['host'],
        'database' => $config['database'],
        'user' => $config['user'],
      ]);
      unset($_SESSION['rgsx_manager_mysql_password']);
      $GLOBALS['rgsx_catalog_db_pdo'] = null;
      rgsx_db_login_page('Connexion refusée. Vérifie le serveur, la base, le compte et le mot de passe MariaDB.');
    }

    session_regenerate_id(true);
    $rememberStored = false;
    if (($_POST['remember_connection'] ?? '') === '1') {
      try {
        rgsx_db_save_remembered_connection($connection + ['password' => $password]);
        $rememberStored = true;
      } catch (RuntimeException $exception) {
        rgsx_db_flash('', 'Connexion réussie, mais impossible de mémoriser les identifiants : ' . $exception->getMessage());
      }
    } else {
      try {
        rgsx_db_clear_remembered_connection();
      } catch (RuntimeException $exception) {
        rgsx_db_flash('', 'Connexion réussie, mais impossible d’effacer les identifiants mémorisés : ' . $exception->getMessage());
      }
    }
    try {
      rgsx_db_set_session_cookie_lifetime($rememberStored ? 60 * 60 * 24 * 30 : 0);
    } catch (RuntimeException $exception) {
      rgsx_db_flash('', $exception->getMessage());
    }
    rgsx_db_redirect('database');
  }
  rgsx_db_login_page();
}

$csrfToken = rgsx_db_csrf_token();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  $submittedToken = $_POST['csrf_token'] ?? '';
  if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid request token. Reload the page and try again.';
    exit;
  }
}

rgsx_db_authenticate_manager();

if (isset($_GET['preview_db_image'])) {
  try {
    $stmt = rgsx_catalog_db()->prepare("SELECT file_name, mime_type, data FROM platform_assets WHERE platform_id = ? AND asset_type = 'platform_image'");
    $stmt->execute([(int)$_GET['preview_db_image']]);
    $row = $stmt->fetch();
    if (!is_array($row)) {
      http_response_code(404);
      exit;
    }
    header('Content-Type: ' . ((string)$row['mime_type'] ?: 'application/octet-stream'));
    header('Cache-Control: private, max-age=3600');
    echo $row['data'];
  } catch (Throwable) {
    http_response_code(404);
  }
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    rgsx_db_process_action((string)($_POST['action'] ?? ''));
  } catch (Throwable $exception) {
    rgsx_db_flash('', 'Erreur : ' . $exception->getMessage());
    rgsx_db_redirect((string)($_POST['tab'] ?? 'database'));
  }
}

$message = (string)($_SESSION['rgsx_db_flash_message'] ?? '');
$error = (string)($_SESSION['rgsx_db_flash_error'] ?? '');
unset($_SESSION['rgsx_db_flash_message'], $_SESSION['rgsx_db_flash_error']);
$activeTab = (string)($_GET['tab'] ?? 'database');
if (!in_array($activeTab, ['database', 'platforms', 'games', 'scrape'], true)) {
  $activeTab = 'database';
}
$dbReady = false;
$mysqlMode = true;
$dbPath = rgsx_mysql_display_uri();
$dbError = '';
$platformsAll = [];
$platformTemplateOptions = [];
$sourceRows = [];
$platformImageOptions = [];
$platformImageOptionIds = [];
try {
  rgsx_catalog_db();
  $dbReady = true;
  $platformsAll = rgsx_catalog_db_platform_summary('', 1000, 0);
  $platformTemplateOptions = rgsx_catalog_db_platforms();
  $sourceRows = rgsx_catalog_db_source_summary();
  $platformImageOptions = rgsx_catalog_db_platform_image_options();
  $platformImageOptionIds = array_fill_keys(array_map(
    static fn(array $option): int => (int)$option['id'],
    $platformImageOptions
  ), true);
} catch (Throwable $exception) {
  $dbError = $exception->getMessage();
}

$platformSearch = trim((string)($_GET['platform_search'] ?? ''));
$platformPage = max(1, (int)($_GET['platform_page'] ?? 1));
$platformSortOptions = ['name' => 'Plateforme', 'source' => 'Source', 'visibility' => 'Visibilité', 'folder' => 'Dossier', 'screenscraper' => 'ID ScreenScraper', 'image' => 'Image', 'game_count' => 'Jeux'];
$platformSort = (string)($_GET['platform_sort'] ?? 'sort_order');
if (!array_key_exists($platformSort, $platformSortOptions) && $platformSort !== 'sort_order') {
  $platformSort = 'sort_order';
}
$platformDirection = strtolower((string)($_GET['platform_order'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
$platformPerPageOptions = ['50' => '50', '100' => '100', 'all' => 'Tous'];
$platformPerPageChoice = (string)($_GET['platform_per_page'] ?? ($_SESSION['rgsx_db_platform_per_page'] ?? '50'));
if (!array_key_exists($platformPerPageChoice, $platformPerPageOptions)) {
  $platformPerPageChoice = '50';
}
$_SESSION['rgsx_db_platform_per_page'] = $platformPerPageChoice;
$platformTotal = $dbReady ? rgsx_catalog_db_platform_count($platformSearch) : 0;
$platformPerPage = $platformPerPageChoice === 'all' ? max(1, $platformTotal) : (int)$platformPerPageChoice;
$platformPages = max(1, (int)ceil($platformTotal / $platformPerPage));
$platformPage = min($platformPage, $platformPages);
$platformRows = $dbReady ? rgsx_catalog_db_platform_summary($platformSearch, $platformPerPage, ($platformPage - 1) * $platformPerPage, $platformSort, $platformDirection) : [];
$screenscraperMatchPlatforms = array_map(
  static fn(array $platform): array => [
    'id' => (int)$platform['id'],
    'name' => rgsx_platform_display_name($platform['platform_name'] ?? '', $platform['source'] ?? ''),
    'label' => rgsx_db_platform_label($platform),
    'screenscraper_system_id' => $platform['screenscraper_system_id'] ?? null,
  ],
  $platformTemplateOptions
);
$platformSortUrl = static function (string $sort) use ($platformSearch, $platformSort, $platformDirection): string {
  $direction = $sort === $platformSort && $platformDirection === 'asc' ? 'desc' : 'asc';
  return '?' . http_build_query([
    'tab' => 'platforms',
    'platform_search' => $platformSearch,
    'platform_sort' => $sort,
    'platform_order' => $direction,
  ]);
};
$platformPageUrl = static function (int $page) use ($platformSearch, $platformSort, $platformDirection): string {
  return '?' . http_build_query([
    'tab' => 'platforms',
    'platform_search' => $platformSearch,
    'platform_sort' => $platformSort,
    'platform_order' => $platformDirection,
    'platform_page' => $page,
  ]);
};
$selectedPlatformId = (int)($_GET['platform_id'] ?? ($platformsAll[0]['id'] ?? 0));
$selectedPlatform = $dbReady && $selectedPlatformId > 0 ? rgsx_catalog_db_platform_by_id($selectedPlatformId) : null;
$gameSearch = trim((string)($_GET['game_search'] ?? ''));
$gamePage = max(1, (int)($_GET['game_page'] ?? 1));
$gameSort = (string)($_GET['game_sort'] ?? ($_SESSION['rgsx_db_game_sort'] ?? 'name'));
$gameSortOptions = ['name' => 'Nom', 'url' => 'URL', 'size' => 'Taille', 'updated_at' => 'Mis à jour'];
if (!array_key_exists($gameSort, $gameSortOptions)) {
  $gameSort = 'name';
}
$gameDirection = strtolower((string)($_GET['game_order'] ?? ($_SESSION['rgsx_db_game_order'] ?? 'asc'))) === 'desc' ? 'desc' : 'asc';
$_SESSION['rgsx_db_game_sort'] = $gameSort;
$_SESSION['rgsx_db_game_order'] = $gameDirection;
$gamePerPageOptions = ['50' => '50', '100' => '100', 'all' => 'Tous'];
$gamePerPageChoice = (string)($_GET['game_per_page'] ?? ($_SESSION['rgsx_db_game_per_page'] ?? '50'));
if (!array_key_exists($gamePerPageChoice, $gamePerPageOptions)) {
  $gamePerPageChoice = '50';
}
$_SESSION['rgsx_db_game_per_page'] = $gamePerPageChoice;
$gameTotal = $selectedPlatform ? rgsx_catalog_db_games_count_by_platform($selectedPlatformId, $gameSearch) : 0;
$gamePerPage = $gamePerPageChoice === 'all' ? max(1, $gameTotal) : (int)$gamePerPageChoice;
$gamePages = max(1, (int)ceil($gameTotal / $gamePerPage));
$gamePage = min($gamePage, $gamePages);
$gameRows = $selectedPlatform ? rgsx_catalog_db_games_page($selectedPlatformId, $gameSearch, $gamePerPage, ($gamePage - 1) * $gamePerPage, $gameSort, $gameDirection) : [];
foreach ($gameRows as &$gameRow) {
  $gameRow['size'] = rgsx_catalog_db_format_size($gameRow['size'] ?? '');
}
unset($gameRow);
$gameSortUrl = static function (string $sort) use ($selectedPlatformId, $gameSearch, $gameSort, $gameDirection): string {
  $direction = $sort === $gameSort && $gameDirection === 'asc' ? 'desc' : 'asc';
  return '?' . http_build_query([
    'tab' => 'games',
    'platform_id' => $selectedPlatformId,
    'game_search' => $gameSearch,
    'game_sort' => $sort,
    'game_order' => $direction,
  ]);
};
$gamePageUrl = static function (int $page) use ($selectedPlatformId, $gameSearch, $gameSort, $gameDirection): string {
  return '?' . http_build_query([
    'tab' => 'games',
    'platform_id' => $selectedPlatformId,
    'game_search' => $gameSearch,
    'game_sort' => $gameSort,
    'game_order' => $gameDirection,
    'game_page' => $page,
  ]);
};
$lastScrape = is_array($_SESSION['rgsx_db_last_scrape'] ?? null) ? $_SESSION['rgsx_db_last_scrape'] : [];
$baseUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8088') . ($_SERVER['SCRIPT_NAME'] ?? '/data/rgsx_database_manager.php');
$batoceraSystems = [];
$batoceraSystemsError = '';
try {
  $batoceraSystems = rgsx_db_batocera_systems();
} catch (Throwable $exception) {
  $batoceraSystemsError = $exception->getMessage();
}
$existingPlatformNames = [];
foreach ($platformsAll as $platform) {
  $existingPlatformNames[strtolower(trim((string)($platform['platform_name'] ?? '')))] = true;
}
$batoceraMergeSystems = array_filter(
  $batoceraSystems,
  static fn(array $system): bool => !isset($existingPlatformNames[strtolower($system['name'])])
);
?>
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>RGSX MariaDB Sources Manager</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>
    :root { --rgsx-ink:#17212b; --rgsx-blue:#176b87; --rgsx-mint:#d8f3e8; --rgsx-paper:#f4f7f5; }
    body { background: radial-gradient(circle at top right, #e2f4ef 0, transparent 32rem), var(--rgsx-paper); color:var(--rgsx-ink); }
    .shell { max-width: 1500px; }
    .brand { letter-spacing:.04em; }
    .status-bar, .panel { border:1px solid #d7e2df; box-shadow:0 12px 35px rgba(23,33,43,.06); }
    .status-bar { background:#fff; border-radius:14px; }
    .panel { background:rgba(255,255,255,.92); border-radius:14px; }
    .nav-pills .nav-link { color:#42606a; }
    .nav-pills .nav-link.active { background:var(--rgsx-blue); }
    .stat { border-left:4px solid #65b89b; background:#f7fbf9; }
    .url-cell { max-width:440px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
    .table > :not(caption) > * > * { vertical-align:middle; }
    .table-sort { color:inherit; text-decoration:none; white-space:nowrap; }
    .table-sort:hover { color:var(--rgsx-blue); text-decoration:underline; }
    .table-sort-button { padding:0; border:0; background:none; color:inherit; font:inherit; font-weight:600; text-align:left; white-space:nowrap; }
    .table-sort-button:hover { color:var(--rgsx-blue); text-decoration:underline; }
    .result-card { border:1px solid #d8e5e1; border-radius:12px; background:#fff; }
    .result-rows { max-height:260px; overflow:auto; }
    .sticky-tools { position:sticky; top:12px; z-index:5; }
    .platforms-heading { align-items:flex-end; }
    .platforms-search-form { width:min(100%, 390px); }
    .platforms-search-form input { min-width:0; }
    .platform-editor { border:1px solid #d7e2df; border-radius:16px; background:#f8fbfa; }
    .platform-editor-title { display:flex; align-items:flex-start; gap:.75rem; }
    .platform-editor-title-icon { display:grid; width:2.5rem; height:2.5rem; flex:0 0 2.5rem; place-items:center; border-radius:12px; background:#e2f4ef; color:#176b87; font-size:1.2rem; }
    .platform-editor-section { padding:1rem; border:1px solid #e0e9e6; border-radius:12px; background:rgba(255,255,255,.78); }
    .platform-editor-section-title { margin-bottom:.75rem; color:#42606a; font-size:.78rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; }
    .platform-template-help { display:flex; align-items:flex-start; gap:.45rem; margin-top:.5rem; color:#64777b; font-size:.82rem; }
    .platform-image-preview { min-height:56px; padding:.5rem .75rem; border:1px dashed #c7d9d3; border-radius:10px; background:#f8fbfa; }
    .platform-image-preview img { width:48px; height:48px; object-fit:contain; border:1px solid #d7e2df; border-radius:8px; background:#fff; padding:3px; }
    .source-visibility-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,250px),1fr)); gap:.65rem; }
    .source-visibility-card { min-width:0; border:1px solid #e0e9e6; border-radius:11px; background:#fff; }
    .source-visibility-card form { display:flex; min-height:100%; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.65rem; padding:.75rem; }
    .source-visibility-name { min-width:0; overflow-wrap:anywhere; }
    @media (max-width: 575.98px) {
      .platforms-heading { align-items:stretch; }
      .platforms-search-form { width:100%; }
      .platforms-search-form .btn { flex:0 0 auto; }
      .platform-editor { padding:1rem !important; }
      .source-visibility-card form .btn { width:100%; }
    }
  </style>
</head>
<body>
<main class="container-fluid shell py-4">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
    <div>
      <div class="text-uppercase small fw-semibold text-secondary">RGSX / catalogue central</div>
      <h1 class="brand h2 mb-1">MariaDB Sources Manager</h1>
      <p class="text-secondary mb-0">Modifie directement le catalogue actif et fusionne les nouveaux résultats de scraping.</p>
    </div>
    <form method="get" class="d-flex gap-2 align-items-center">
      <input type="hidden" name="tab" value="<?php echo rgsx_db_h($activeTab); ?>">
      <select name="lang" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Langue">
        <option value="fr">FR</option><option value="en">EN</option>
      </select>
    </form>
  </div>

  <section class="status-bar p-3 mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
      <div class="d-flex align-items-center gap-2">
        <span class="badge <?php echo $dbReady ? 'text-bg-success' : 'text-bg-danger'; ?>"><?php echo $dbReady ? 'BASE OUVERTE' : 'BASE INDISPONIBLE'; ?></span>
        <strong><?php echo rgsx_db_h(basename($dbPath)); ?></strong>
        <span class="text-secondary small"><?php echo rgsx_db_h($dbPath); ?></span>
      </div>
      <?php if ($mysqlMode): ?><form method="post" class="m-0"><input type="hidden" name="action" value="manager_logout"><button class="btn btn-sm btn-outline-secondary">Se déconnecter / changer de base</button></form><?php endif; ?>
      <?php if ($dbReady): ?>
        <div class="d-flex flex-wrap gap-2 small">
          <span class="stat px-3 py-2">Plateformes <strong><?php echo count($platformsAll); ?></strong></span>
          <span class="stat px-3 py-2">Jeux <strong><?php echo array_sum(array_map(static fn(array $row): int => (int)$row['game_count'], $platformsAll)); ?></strong></span>
        </div>
      <?php endif; ?>
    </div>
  </section>

  <?php if ($message !== ''): ?><div class="alert alert-success"><?php echo rgsx_db_h($message); ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="alert alert-danger"><?php echo rgsx_db_h($error); ?></div><?php endif; ?>
  <?php if ($dbError !== '' && $error === ''): ?><div class="alert alert-warning">Base non ouverte : <?php echo rgsx_db_h($dbError); ?></div><?php endif; ?>
  <?php if ($batoceraSystemsError !== ''): ?><div class="alert alert-warning">Catalogue Batocera indisponible : <?php echo rgsx_db_h($batoceraSystemsError); ?></div><?php endif; ?>

  <nav class="nav nav-pills gap-2 mb-3">
    <?php foreach (['database' => 'Base', 'platforms' => 'Plateformes', 'games' => 'Jeux', 'scrape' => 'Scraper'] as $tab => $label): ?>
      <a class="nav-link <?php echo $activeTab === $tab ? 'active' : ''; ?>" href="?tab=<?php echo $tab; ?>"><?php echo $label; ?></a>
    <?php endforeach; ?>
  </nav>

  <?php if ($activeTab === 'database'): ?>
    <section class="panel p-4">
      <h2 class="h4">Base MariaDB centrale</h2>
      <p class="text-secondary">Le Manager est connecté à MariaDB. Les plateformes, jeux et images sont modifiés directement dans la base centrale.</p>
      <dl class="row mb-0">
        <dt class="col-sm-3">Serveur</dt><dd class="col-sm-9"><code><?php echo rgsx_db_h(rgsx_mysql_config()['host']); ?></code></dd>
        <dt class="col-sm-3">Base</dt><dd class="col-sm-9"><code><?php echo rgsx_db_h(rgsx_mysql_config()['database']); ?></code></dd>
        <dt class="col-sm-3">Utilisateur</dt><dd class="col-sm-9"><code><?php echo rgsx_db_h(rgsx_mysql_config()['user']); ?></code></dd>
      </dl>
    </section>
  <?php endif; ?>

  <?php if ($activeTab === 'platforms'): ?>
    <section class="panel p-4">
      <div class="platforms-heading d-flex flex-wrap justify-content-between gap-3 mb-3">
        <div><h2 class="h4 mb-1">Plateformes</h2><div class="text-secondary small">Métadonnées, images et compteurs lus directement depuis MariaDB.</div></div>
        <form method="get" class="platforms-search-form d-flex gap-2"><input type="hidden" name="tab" value="platforms"><input type="hidden" name="platform_sort" value="<?php echo rgsx_db_h($platformSort); ?>"><input type="hidden" name="platform_order" value="<?php echo rgsx_db_h($platformDirection); ?>"><input class="form-control" name="platform_search" value="<?php echo rgsx_db_h($platformSearch); ?>" placeholder="Rechercher..."><button class="btn btn-outline-secondary">Filtrer</button></form>
      </div>
      <div class="platform-editor p-4 mb-4">
        <div class="platform-editor-title mb-3">
          <span class="platform-editor-title-icon" aria-hidden="true">＋</span>
          <div><h3 class="h5 mb-1">Ajouter une plateforme</h3><p class="small text-secondary mb-0">Renseigne le système, sa source et son illustration.</p></div>
        </div>
        <form id="add-platform-form" method="post" enctype="multipart/form-data" class="row g-3">
          <input type="hidden" name="action" value="platform_save"><input type="hidden" name="tab" value="platforms">
          <div class="col-12">
            <div class="platform-editor-section">
              <div class="platform-editor-section-title">Démarrage rapide <span class="badge rounded-pill text-bg-light">Facultatif</span></div>
              <label class="form-label small" for="platform-template">Copier les paramètres d’une plateforme existante</label>
              <select class="form-select" id="platform-template">
                <option value="">Aucun modèle — saisir les informations manuellement</option>
                <?php foreach ($platformTemplateOptions as $platform): ?>
                  <option value="<?php echo (int)$platform['id']; ?>"
                    data-folder="<?php echo rgsx_db_h($platform['folder']); ?>"
                    data-source="<?php echo rgsx_db_h($platform['source'] ?? ''); ?>"
                    data-image-id="<?php echo isset($platformImageOptionIds[(int)$platform['id']]) ? (int)$platform['id'] : ''; ?>">
                    <?php echo rgsx_db_h(rgsx_db_platform_label($platform)); ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <div class="platform-template-help"><span aria-hidden="true">ℹ</span><span>Le dossier, la source et l’image sont repris si disponibles ; le nom reste à saisir.</span></div>
              <label class="form-label small mt-3" for="batocera-platform-template">Ou choisir un système dans le catalogue Batocera</label>
              <select class="form-select" id="batocera-platform-template">
                <option value="">Choisir un système Batocera</option>
                <?php foreach ($batoceraSystems as $system): ?>
                  <option value="<?php echo rgsx_db_h($system['slug']); ?>"
                    data-name="<?php echo rgsx_db_h($system['name']); ?>"
                    data-folder="<?php echo rgsx_db_h($system['folder']); ?>">
                    <?php echo rgsx_db_h($system['name']); ?> — <?php echo rgsx_db_h($system['folder']); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <div class="col-12">
            <div class="platform-editor-section">
              <div class="platform-editor-section-title">Informations de la plateforme</div>
              <div class="row g-3">
                <div class="col-12 col-lg-5"><label class="form-label small" for="new-platform-name">Nom du système</label><input id="new-platform-name" class="form-control" name="platform_name" placeholder="Ex. PlayStation 2" required></div>
                <div class="col-12 col-md-6 col-lg-2"><label class="form-label small" for="new-platform-source">Source</label><input id="new-platform-source" class="form-control" name="source" list="existing-platform-sources" placeholder="Choisir ou saisir"></div>
                <div class="col-12 col-md-6 col-lg-3"><label class="form-label small" for="new-platform-folder">Dossier ROM</label><input id="new-platform-folder" class="form-control" name="folder" placeholder="Ex. ps2" required></div>
                <div class="col-12 col-md-6 col-lg-2"><label class="form-label small" for="new-platform-screenscraper-id">ID ScreenScraper</label><input id="new-platform-screenscraper-id" class="form-control" type="number" name="screenscraper_system_id" min="1" step="1" inputmode="numeric" placeholder="Facultatif"></div>
              </div>
            </div>
          </div>
          <div class="col-12">
            <div class="platform-editor-section">
              <div class="platform-editor-section-title">Image de la plateforme</div>
              <div class="row g-3 align-items-end">
                <div class="col-12 col-lg-7">
                  <label class="form-label small" for="new-platform-image-existing">Réutiliser une image du catalogue</label>
                  <select id="new-platform-image-existing" class="form-select" name="platform_image_existing">
                    <option value="">Aucune image existante</option>
                    <?php foreach ($platformImageOptions as $imageOption): ?>
                      <option value="<?php echo (int)$imageOption['id']; ?>">
                        <?php echo rgsx_db_h(rgsx_db_platform_label($imageOption)); ?> — <?php echo rgsx_db_h($imageOption['asset_file_name'] ?: $imageOption['platform_image']); ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="col-12 col-lg-5"><label class="form-label small" for="new-platform-image-file">Importer un nouveau fichier</label><input id="new-platform-image-file" class="form-control" type="file" name="platform_image_file" accept="image/*"></div>
                <div class="col-12">
                  <div id="new-platform-image-preview" class="platform-image-preview d-none align-items-center gap-2 small text-secondary">
                    <img alt="Aperçu de l’image sélectionnée"><span></span>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="col-12 d-flex flex-wrap justify-content-end align-items-center gap-2">
            <datalist id="existing-platform-sources"><?php foreach ($sourceRows as $sourceRow): ?><option value="<?php echo rgsx_db_h($sourceRow['source']); ?>"><?php echo (int)$sourceRow['platform_count']; ?> plateforme(s)</option><?php endforeach; ?></datalist>
            <button class="btn btn-primary px-4">Créer la plateforme</button>
          </div>
        </form>
      </div>
      <?php if ($sourceRows): ?>
        <div class="panel p-3 p-md-4 mb-4" style="box-shadow:none;background:#f8fbfa">
          <h3 class="h6 mb-1">Visibilité des sources</h3>
          <p class="small text-secondary mb-3">Masquer une source retire temporairement ses plateformes et leurs jeux du catalogue synchronisé. Les données restent dans MariaDB.</p>
          <div class="source-visibility-grid">
            <?php foreach ($sourceRows as $sourceRow): ?>
              <article class="source-visibility-card">
                <form method="post">
                  <input type="hidden" name="action" value="catalog_visibility"><input type="hidden" name="tab" value="platforms">
                  <input type="hidden" name="entity_type" value="source"><input type="hidden" name="entity_key" value="<?php echo rgsx_db_h($sourceRow['source']); ?>">
                  <span class="source-visibility-name"><strong><?php echo rgsx_db_h($sourceRow['source']); ?></strong><span class="d-block small text-secondary"><?php echo (int)$sourceRow['platform_count']; ?> plateformes</span></span>
                  <?php if ((bool)$sourceRow['is_visible']): ?>
                    <input type="hidden" name="visible" value="0"><button class="btn btn-sm btn-outline-warning">Masquer</button>
                  <?php else: ?>
                    <input type="hidden" name="visible" value="1"><button class="btn btn-sm btn-outline-success">Réactiver</button>
                  <?php endif; ?>
                </form>
              </article>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>
      <section class="panel p-3 p-md-4 mb-4" id="screenscraper-match-tool">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
          <div>
            <h3 class="h6 mb-1">Association ScreenScraper</h3>
            <p class="small text-secondary mb-0">Compare les noms et noms courts officiels. Les correspondances uniques sont présélectionnées ; les suggestions approximatives restent à vérifier. Les ID déjà renseignés ne seront pas remplacés.</p>
          </div>
          <button class="btn btn-outline-primary" id="screenscraper-match-start" type="button">Proposer des correspondances</button>
        </div>
        <div class="small mt-3" id="screenscraper-match-status" role="status" aria-live="polite"></div>
        <form method="post" id="screenscraper-match-save" class="d-none mt-3">
          <input type="hidden" name="action" value="screenscraper_matches_save">
          <input type="hidden" name="tab" value="platforms">
          <input type="hidden" name="screenscraper_matches" id="screenscraper-matches-json" value="">
          <div class="table-responsive" id="screenscraper-match-results"></div>
          <div class="d-flex justify-content-end mt-3">
            <button class="btn btn-success" id="screenscraper-match-submit" type="submit">Enregistrer les associations sélectionnées</button>
          </div>
        </form>
      </section>
      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead><tr><?php echo rgsx_db_sort_header('Plateforme', 'name', $platformSort, $platformDirection, $platformSortUrl); ?><?php echo rgsx_db_sort_header('Source', 'source', $platformSort, $platformDirection, $platformSortUrl); ?><?php echo rgsx_db_sort_header('Visibilité', 'visibility', $platformSort, $platformDirection, $platformSortUrl); ?><?php echo rgsx_db_sort_header('Dossier', 'folder', $platformSort, $platformDirection, $platformSortUrl); ?><?php echo rgsx_db_sort_header('ID ScreenScraper', 'screenscraper', $platformSort, $platformDirection, $platformSortUrl); ?><?php echo rgsx_db_sort_header('Image', 'image', $platformSort, $platformDirection, $platformSortUrl); ?><th class="text-end" scope="col" aria-sort="<?php echo $platformSort === 'game_count' ? ($platformDirection === 'asc' ? 'ascending' : 'descending') : 'none'; ?>"><a class="table-sort" href="<?php echo rgsx_db_h($platformSortUrl('game_count')); ?>">Jeux <span aria-hidden="true"><?php echo $platformSort === 'game_count' ? ($platformDirection === 'asc' ? '&uarr;' : '&darr;') : '&varr;'; ?></span></a></th><th class="text-end" scope="col">Actions</th></tr></thead>
          <tbody>
          <?php foreach ($platformRows as $row): ?>
            <tr>
              <td><strong><?php echo rgsx_db_h(rgsx_platform_display_name($row['platform_name'], $row['source'] ?? '')); ?></strong><div class="small text-secondary">ID <?php echo (int)$row['id']; ?></div></td>
              <td><?php echo rgsx_db_h($row['source'] ?? ''); ?></td>
              <td>
                <?php if (!(bool)$row['source_visible']): ?><span class="badge text-bg-secondary">Masquée par la source</span>
                <?php elseif (!(bool)$row['platform_visible']): ?><span class="badge text-bg-warning">Plateforme masquée</span>
                <?php else: ?><span class="badge text-bg-success">Visible</span><?php endif; ?>
                <form method="post" class="mt-1">
                  <input type="hidden" name="action" value="catalog_visibility"><input type="hidden" name="tab" value="platforms">
                  <input type="hidden" name="entity_type" value="platform"><input type="hidden" name="entity_key" value="<?php echo (int)$row['id']; ?>">
                  <?php if ((bool)$row['platform_visible']): ?>
                    <input type="hidden" name="visible" value="0"><button class="btn btn-sm btn-outline-warning">Masquer cette plateforme</button>
                  <?php else: ?>
                    <input type="hidden" name="visible" value="1"><button class="btn btn-sm btn-outline-success">Réactiver cette plateforme</button>
                  <?php endif; ?>
                </form>
              </td>
              <td><?php echo rgsx_db_h($row['folder']); ?></td>
              <td><?php echo isset($row['screenscraper_system_id']) ? (int)$row['screenscraper_system_id'] : '-'; ?></td>
              <td><?php if ((string)$row['platform_image'] !== ''): ?><a href="?preview_db_image=<?php echo (int)$row['id']; ?>" target="_blank"><?php echo rgsx_db_h($row['platform_image']); ?></a><?php else: ?>-<?php endif; ?></td>
              <td class="text-end"><a href="?tab=games&platform_id=<?php echo (int)$row['id']; ?>" class="badge text-bg-light text-decoration-none"><?php echo (int)$row['game_count']; ?></a></td>
              <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="?tab=games&platform_id=<?php echo (int)$row['id']; ?>">Jeux</a> <button class="btn btn-sm btn-outline-secondary" type="button" onclick="document.getElementById('edit-<?php echo (int)$row['id']; ?>').classList.toggle('d-none')">Modifier</button> <form method="post" class="d-inline" onsubmit="return confirm('Supprimer cette plateforme et ses jeux ?')"><input type="hidden" name="action" value="platform_delete"><input type="hidden" name="tab" value="platforms"><input type="hidden" name="platform_id" value="<?php echo (int)$row['id']; ?>"><button class="btn btn-sm btn-outline-danger">Supprimer</button></form></td>
            </tr>
            <tr id="edit-<?php echo (int)$row['id']; ?>" class="d-none"><td colspan="8">
              <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end bg-light p-3 rounded">
                <input type="hidden" name="action" value="platform_save"><input type="hidden" name="tab" value="platforms"><input type="hidden" name="platform_id" value="<?php echo (int)$row['id']; ?>"><input type="hidden" name="platform_image" value="<?php echo rgsx_db_h($row['platform_image']); ?>">
                <div class="col-lg-3"><label class="form-label small">Nom</label><input class="form-control" name="platform_name" value="<?php echo rgsx_db_h(rgsx_platform_display_name($row['platform_name'], $row['source'] ?? '')); ?>" required></div>
                <div class="col-lg-2"><label class="form-label small">Source</label><input class="form-control" name="source" list="existing-platform-sources" value="<?php echo rgsx_db_h($row['source'] ?? ''); ?>"></div>
                <div class="col-lg-2"><label class="form-label small">Dossier</label><input class="form-control" name="folder" value="<?php echo rgsx_db_h($row['folder']); ?>" required></div>
                <div class="col-lg-2"><label class="form-label small">ID ScreenScraper</label><input class="form-control" type="number" name="screenscraper_system_id" min="1" step="1" inputmode="numeric" value="<?php echo isset($row['screenscraper_system_id']) ? (int)$row['screenscraper_system_id'] : ''; ?>" placeholder="Facultatif"></div>
                <div class="col-lg-3"><label class="form-label small">Remplacer l’image</label><input class="form-control" type="file" name="platform_image_file" accept="image/*"></div>
                <div class="col-lg-3"><label class="form-label small">Choisir une image du catalogue</label><select class="form-select" name="platform_image_existing"><option value="">Conserver l’image actuelle</option><?php foreach ($platformImageOptions as $imageOption): ?><option value="<?php echo (int)$imageOption['id']; ?>"><?php echo rgsx_db_h(rgsx_db_platform_label($imageOption)); ?> — <?php echo rgsx_db_h($imageOption['asset_file_name'] ?: $imageOption['platform_image']); ?></option><?php endforeach; ?></select></div>
                <div class="col-lg-2"><button class="btn btn-success w-100">Enregistrer</button></div>
              </form>
            </td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2"><div class="d-flex flex-wrap align-items-center gap-3"><span class="small text-secondary"><?php echo $platformTotal ? (($platformPage - 1) * $platformPerPage + 1) . ' à ' . min($platformPage * $platformPerPage, $platformTotal) . ' sur ' . $platformTotal : 'Aucune plateforme'; ?></span><form method="get" class="d-flex align-items-center gap-2"><input type="hidden" name="tab" value="platforms"><input type="hidden" name="platform_search" value="<?php echo rgsx_db_h($platformSearch); ?>"><input type="hidden" name="platform_sort" value="<?php echo rgsx_db_h($platformSort); ?>"><input type="hidden" name="platform_order" value="<?php echo rgsx_db_h($platformDirection); ?>"><label class="small text-secondary" for="platform-per-page">Par page</label><select class="form-select form-select-sm w-auto" id="platform-per-page" name="platform_per_page" onchange="this.form.submit()"><?php foreach ($platformPerPageOptions as $perPageValue => $perPageLabel): ?><option value="<?php echo rgsx_db_h((string)$perPageValue); ?>" <?php echo $platformPerPageChoice === (string)$perPageValue ? 'selected' : ''; ?>><?php echo rgsx_db_h($perPageLabel); ?></option><?php endforeach; ?></select></form></div><div class="btn-group"><a class="btn btn-sm btn-outline-secondary <?php echo $platformPage <= 1 ? 'disabled' : ''; ?>" href="<?php echo rgsx_db_h($platformPageUrl(max(1, $platformPage - 1))); ?>">Précédent</a><span class="btn btn-sm btn-secondary">Page <?php echo $platformPage; ?>/<?php echo $platformPages; ?></span><a class="btn btn-sm btn-outline-secondary <?php echo $platformPage >= $platformPages ? 'disabled' : ''; ?>" href="<?php echo rgsx_db_h($platformPageUrl(min($platformPages, $platformPage + 1))); ?>">Suivant</a></div></div>
    </section>
  <?php endif; ?>

  <?php if ($activeTab === 'games'): ?>
    <section class="panel p-4">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><div><h2 class="h4 mb-1">Jeux</h2><div class="text-secondary small">Ajout, mise à jour et suppression d’une ligne sans recharger tout le catalogue.</div></div><form method="get" class="d-flex gap-2"><input type="hidden" name="tab" value="games"><input type="hidden" name="game_sort" value="<?php echo rgsx_db_h($gameSort); ?>"><input type="hidden" name="game_order" value="<?php echo rgsx_db_h($gameDirection); ?>"><select class="form-select" name="platform_id" onchange="this.form.submit()"><option value="">Choisir une plateforme</option><?php foreach ($platformsAll as $platform): ?><option value="<?php echo (int)$platform['id']; ?>" <?php echo $selectedPlatformId === (int)$platform['id'] ? 'selected' : ''; ?>><?php echo rgsx_db_h(rgsx_db_platform_label($platform)); ?> (<?php echo (int)$platform['game_count']; ?>)</option><?php endforeach; ?></select><input class="form-control" name="game_search" value="<?php echo rgsx_db_h($gameSearch); ?>" placeholder="Rechercher"><button class="btn btn-outline-secondary">Filtrer</button></form></div>
      <?php if ($selectedPlatform): ?>
        <form method="get" class="row g-2 align-items-end mb-3"><input type="hidden" name="tab" value="games"><input type="hidden" name="platform_id" value="<?php echo $selectedPlatformId; ?>"><input type="hidden" name="game_search" value="<?php echo rgsx_db_h($gameSearch); ?>"><div class="col-sm-4 col-md-3"><label class="form-label small mb-1" for="game-sort">Trier par</label><select class="form-select form-select-sm" id="game-sort" name="game_sort"><?php foreach ($gameSortOptions as $sortKey => $sortLabel): ?><option value="<?php echo rgsx_db_h($sortKey); ?>" <?php echo $gameSort === $sortKey ? 'selected' : ''; ?>><?php echo rgsx_db_h($sortLabel); ?></option><?php endforeach; ?></select></div><div class="col-sm-4 col-md-3"><label class="form-label small mb-1" for="game-order">Ordre</label><select class="form-select form-select-sm" id="game-order" name="game_order"><option value="asc" <?php echo $gameDirection === 'asc' ? 'selected' : ''; ?>>Croissant</option><option value="desc" <?php echo $gameDirection === 'desc' ? 'selected' : ''; ?>>Décroissant</option></select></div><div class="col-sm-4 col-md-2"><button class="btn btn-sm btn-outline-primary w-100">Trier</button></div></form>
        <div class="panel p-3 mb-3" style="box-shadow:none;background:#f8fbfa"><div class="d-flex justify-content-between align-items-center mb-2"><h3 class="h6 mb-0">Ajouter dans <?php echo rgsx_db_h(rgsx_db_platform_label($selectedPlatform)); ?></h3><form method="post" onsubmit="return confirm('Supprimer tous les jeux de cette plateforme ?')"><input type="hidden" name="action" value="game_clear"><input type="hidden" name="tab" value="games"><input type="hidden" name="platform_id" value="<?php echo $selectedPlatformId; ?>"><button class="btn btn-sm btn-outline-danger">Vider la plateforme</button></form></div><form method="post" class="row g-2 align-items-end"><input type="hidden" name="action" value="game_add"><input type="hidden" name="tab" value="games"><input type="hidden" name="platform_id" value="<?php echo $selectedPlatformId; ?>"><div class="col-lg-4"><label class="form-label small">Nom</label><input class="form-control" name="game_name" required></div><div class="col-lg-5"><label class="form-label small">URL</label><input class="form-control" name="game_url"></div><div class="col-lg-2"><label class="form-label small">Taille</label><input class="form-control" name="game_size"></div><div class="col-lg-1"><button class="btn btn-primary w-100">Ajouter</button></div></form></div>
        <div class="table-responsive"><table class="table table-sm table-hover"><thead><tr><?php echo rgsx_db_sort_header('Nom', 'name', $gameSort, $gameDirection, $gameSortUrl); ?><?php echo rgsx_db_sort_header('URL', 'url', $gameSort, $gameDirection, $gameSortUrl); ?><?php echo rgsx_db_sort_header('Taille', 'size', $gameSort, $gameDirection, $gameSortUrl); ?><?php echo rgsx_db_sort_header('Mis à jour', 'updated_at', $gameSort, $gameDirection, $gameSortUrl); ?><th scope="col">Actions</th></tr></thead><tbody><?php foreach ($gameRows as $game): ?><tr><td><?php echo rgsx_db_h($game['name']); ?></td><td class="url-cell" title="<?php echo rgsx_db_h($game['url']); ?>"><?php echo rgsx_db_h($game['url']); ?></td><td><?php echo rgsx_db_h($game['size']); ?></td><td class="small text-secondary"><?php echo rgsx_db_h($game['updated_at']); ?></td><td class="text-end"><details><summary class="btn btn-sm btn-outline-secondary">Modifier</summary><form method="post" class="row g-2 mt-2 text-start"><input type="hidden" name="action" value="game_update"><input type="hidden" name="tab" value="games"><input type="hidden" name="game_id" value="<?php echo (int)$game['id']; ?>"><input type="hidden" name="platform_id" value="<?php echo $selectedPlatformId; ?>"><div class="col-12"><input class="form-control form-control-sm" name="game_name" value="<?php echo rgsx_db_h($game['name']); ?>" required></div><div class="col-12"><input class="form-control form-control-sm" name="game_url" value="<?php echo rgsx_db_h($game['url']); ?>"></div><div class="col-8"><input class="form-control form-control-sm" name="game_size" value="<?php echo rgsx_db_h($game['size']); ?>"></div><div class="col-4"><button class="btn btn-sm btn-success w-100">Sauver</button></div></form></details> <form method="post" class="d-inline" onsubmit="return confirm('Supprimer cette ligne ?')"><input type="hidden" name="action" value="game_delete"><input type="hidden" name="tab" value="games"><input type="hidden" name="game_id" value="<?php echo (int)$game['id']; ?>"><input type="hidden" name="platform_id" value="<?php echo $selectedPlatformId; ?>"><button class="btn btn-sm btn-outline-danger">Supprimer</button></form></td></tr><?php endforeach; ?></tbody></table></div>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2"><div class="d-flex flex-wrap align-items-center gap-3"><span class="small text-secondary"><?php echo $gameTotal ? (($gamePage - 1) * $gamePerPage + 1) . ' à ' . min($gamePage * $gamePerPage, $gameTotal) . ' sur ' . $gameTotal : 'Aucun jeu'; ?></span><form method="get" class="d-flex align-items-center gap-2"><input type="hidden" name="tab" value="games"><input type="hidden" name="platform_id" value="<?php echo $selectedPlatformId; ?>"><input type="hidden" name="game_search" value="<?php echo rgsx_db_h($gameSearch); ?>"><input type="hidden" name="game_sort" value="<?php echo rgsx_db_h($gameSort); ?>"><input type="hidden" name="game_order" value="<?php echo rgsx_db_h($gameDirection); ?>"><label class="small text-secondary" for="game-per-page">Par page</label><select class="form-select form-select-sm w-auto" id="game-per-page" name="game_per_page" onchange="this.form.submit()"><?php foreach ($gamePerPageOptions as $perPageValue => $perPageLabel): ?><option value="<?php echo rgsx_db_h((string)$perPageValue); ?>" <?php echo $gamePerPageChoice === (string)$perPageValue ? 'selected' : ''; ?>><?php echo rgsx_db_h($perPageLabel); ?></option><?php endforeach; ?></select></form></div><div class="btn-group"><a class="btn btn-sm btn-outline-secondary <?php echo $gamePage <= 1 ? 'disabled' : ''; ?>" href="<?php echo rgsx_db_h($gamePageUrl(max(1, $gamePage - 1))); ?>">Précédent</a><span class="btn btn-sm btn-secondary">Page <?php echo $gamePage; ?>/<?php echo $gamePages; ?></span><a class="btn btn-sm btn-outline-secondary <?php echo $gamePage >= $gamePages ? 'disabled' : ''; ?>" href="<?php echo rgsx_db_h($gamePageUrl(min($gamePages, $gamePage + 1))); ?>">Suivant</a></div></div>
      <?php else: ?><div class="alert alert-info">Ouvre une base contenant des plateformes pour commencer.</div><?php endif; ?>
    </section>
  <?php endif; ?>

  <?php if ($activeTab === 'scrape'): ?>
    <section class="panel p-4">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><div><h2 class="h4 mb-1">Scraper et fusionner</h2><div class="text-secondary">Les résultats restent en attente jusqu’à ce que tu choisisses leur plateforme cible.</div></div><?php if ($lastScrape): ?><form method="post"><input type="hidden" name="action" value="scrape_clear"><input type="hidden" name="tab" value="scrape"><button class="btn btn-sm btn-outline-secondary">Effacer les résultats</button></form><?php endif; ?></div>
      <form method="post" enctype="multipart/form-data" class="row g-3 mb-4"><input type="hidden" name="action" value="scrape"><input type="hidden" name="tab" value="scrape"><div class="col-lg-8"><label class="form-label">URLs, HTML ou lignes nom|title_id|url</label><textarea class="form-control" name="urls" rows="7" placeholder="Une URL par ligne"></textarea><div class="form-text">Les pages Archive.org, 1fichier, Myrient, EdgeEmu, Vimm et les torrents restent pris en charge. Pour TheRomDepot, ajoute https://theromdepot.com/[Documentation] et dépose la session ci-contre ; seuls les fichiers .txt sont listés.</div></div><div class="col-lg-4"><label class="form-label">Fichier JSON de jeux</label><input type="file" class="form-control mb-3" name="games_json_file" accept=".json,application/json"><label class="form-label">Fichier de liens</label><input type="file" class="form-control mb-3" name="urls_file" accept=".txt,.csv,.list,text/plain"><label class="form-label">Fichier torrent local</label><input type="file" class="form-control mb-3" name="torrent_file" accept=".torrent,application/x-bittorrent"><label class="form-label">Session TheRomDepot (si URL [Documentation])</label><input type="file" class="form-control mb-1" name="theromdepot_session_file" accept=".json,application/json"><div class="form-text mb-3">Dépose le fichier theromdepot_session.json de RGSX. Le cookie est utilisé pour ce scrape uniquement et n’est pas affiché ni mémorisé.</div><label class="form-label">Extensions à garder</label><input class="form-control mb-3" name="extensions" value="7z,bin,chd,cso,cue,exe,iso,nca,nes,nsp,nro,rom,rvz,sfc,smc,squashfs,wia,wsquashfs,xci,zip"><label class="form-label">Mot de passe 1fichier</label><input class="form-control mb-3" type="password" name="scrape_password"><label class="form-label">Cookies optionnels</label><textarea class="form-control" name="scrape_cookies" rows="2"><?php echo rgsx_db_h($_SESSION['scrape_cookies'] ?? ''); ?></textarea><div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="remember_cookies" id="remember-cookies"><label class="form-check-label" for="remember-cookies">Mémoriser pour cette session</label></div></div><div class="col-12"><button class="btn btn-primary">Lancer le scrape</button></div></form>
      <?php if ($lastScrape): ?>
        <div class="d-flex flex-wrap gap-2 mb-3"><?php $scrapeTotal = 0; foreach ($lastScrape as $result) { $scrapeTotal += count($result['rows'] ?? []); } ?><span class="badge text-bg-light"><?php echo count($lastScrape); ?> source(s)</span><span class="badge text-bg-success"><?php echo $scrapeTotal; ?> entrée(s)</span></div>
        <div class="result-card p-3 mb-3"><form method="post" class="row g-2 align-items-end"><input type="hidden" name="action" value="scrape_merge_all"><input type="hidden" name="tab" value="scrape"><div class="col-lg-5"><label class="form-label small">Fusionner tous les résultats dans</label><select class="form-select" name="platform_id" required><option value="">Choisir une plateforme</option><?php foreach ($platformsAll as $platform): ?><option value="<?php echo (int)$platform['id']; ?>"><?php echo rgsx_db_h(rgsx_db_platform_label($platform)); ?></option><?php endforeach; ?></select></div><div class="col-lg-3"><label class="form-label small">Mode</label><select class="form-select" name="merge_mode"><option value="upsert">Ajouter et mettre à jour</option><option value="append">Ajouter uniquement les nouveaux</option></select></div><div class="col-lg-4"><button class="btn btn-success w-100">Fusionner tous les résultats</button></div></form></div>
        <?php foreach ($lastScrape as $index => $result): ?><article class="result-card p-3 mb-3"><div class="d-flex flex-wrap justify-content-between gap-2"><div><strong><?php echo rgsx_db_h($result['label'] ?? 'Source'); ?></strong><div class="small text-secondary"><?php echo count($result['rows'] ?? []); ?> entrée(s) · <?php echo rgsx_db_h($result['status'] ?? ''); ?></div></div><form method="post" class="d-flex flex-wrap gap-2 align-items-end"><input type="hidden" name="action" value="scrape_merge"><input type="hidden" name="tab" value="scrape"><input type="hidden" name="result_index" value="<?php echo (int)$index; ?>"><select class="form-select form-select-sm" name="platform_id" required><option value="">Plateforme cible</option><?php foreach ($platformsAll as $platform): ?><option value="<?php echo (int)$platform['id']; ?>"><?php echo rgsx_db_h(rgsx_db_platform_label($platform)); ?></option><?php endforeach; ?></select><select class="form-select form-select-sm" name="merge_mode"><option value="upsert">Ajouter / mettre à jour</option><option value="append">Ajouter seulement</option></select><button class="btn btn-sm btn-success">Fusionner</button></form></div><div class="result-rows mt-3"><table class="table table-sm mb-0 js-client-sortable"><thead><tr><th scope="col" aria-sort="none"><button type="button" class="table-sort-button" data-sort-label="Nom" aria-label="Trier par Nom">Nom <span data-sort-indicator aria-hidden="true">&varr;</span></button></th><th scope="col" aria-sort="none"><button type="button" class="table-sort-button" data-sort-label="URL" aria-label="Trier par URL">URL <span data-sort-indicator aria-hidden="true">&varr;</span></button></th><th scope="col" aria-sort="none"><button type="button" class="table-sort-button" data-sort-label="Taille" aria-label="Trier par Taille">Taille <span data-sort-indicator aria-hidden="true">&varr;</span></button></th></tr></thead><tbody><?php foreach (array_slice($result['rows'] ?? [], 0, 50) as $row): ?><tr><td><?php echo rgsx_db_h($row[0] ?? ''); ?></td><td class="url-cell" title="<?php echo rgsx_db_h($row[1] ?? ''); ?>"><?php echo rgsx_db_h($row[1] ?? ''); ?></td><td><?php echo rgsx_db_h($row[2] ?? ''); ?></td></tr><?php endforeach; ?></tbody></table><?php if (count($result['rows'] ?? []) > 50): ?><div class="small text-secondary p-2">Aperçu limité aux 50 premières entrées.</div><?php endif; ?></div></article><?php endforeach; ?>
      <?php else: ?><div class="alert alert-light border">Aucun résultat en attente. Lance un scrape pour remplir cette zone.</div><?php endif; ?>
    </section>
  <?php endif; ?>
</main>
<script>
  const managerCsrfToken = <?php echo json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
  const batoceraMergeSystems = <?php echo json_encode(array_values($batoceraMergeSystems), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
  const screenscraperMatchPlatforms = <?php echo json_encode($screenscraperMatchPlatforms, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
  const screenScraperMatchStart = document.getElementById('screenscraper-match-start');
  const screenScraperMatchStatus = document.getElementById('screenscraper-match-status');
  const screenScraperMatchForm = document.getElementById('screenscraper-match-save');
  const screenScraperMatchResults = document.getElementById('screenscraper-match-results');

  function screenScraperNormalize(value) {
    return String(value || '')
      .normalize('NFKD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '');
  }

  function screenScraperSimilarity(left, right) {
    const leftKey = screenScraperNormalize(left);
    const rightKey = screenScraperNormalize(right);
    if (!leftKey || !rightKey) return 0;
    if (leftKey === rightKey) return 1;
    if (Math.min(leftKey.length, rightKey.length) >= 4 && (leftKey.includes(rightKey) || rightKey.includes(leftKey))) return 0.78;

    const words = value => new Set(String(value || '')
      .normalize('NFKD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .split(/[^a-z0-9]+/)
      .filter(word => word.length > 1));
    const leftWords = words(left);
    const rightWords = words(right);
    if (!leftWords.size || !rightWords.size) return 0;
    let overlap = 0;
    leftWords.forEach(word => { if (rightWords.has(word)) overlap += 1; });
    return (2 * overlap) / (leftWords.size + rightWords.size);
  }

  function screenScraperCandidateLabel(system) {
    const names = [system.name, system.short_name].filter(Boolean);
    return `#${system.id} — ${names.join(' / ')}`;
  }

  function screenScraperCandidatesFor(platform, systems, exactIndex) {
    const key = screenScraperNormalize(platform.name);
    const exactIds = key ? Array.from(exactIndex.get(key) || []) : [];
    if (exactIds.length) {
      return {
        exact: true,
        candidates: exactIds.map(id => systems.get(id)).filter(Boolean),
      };
    }

    const candidates = [];
    systems.forEach(system => {
      const score = Math.max(
        screenScraperSimilarity(platform.name, system.name),
        screenScraperSimilarity(platform.name, system.short_name)
      );
      if (score >= 0.4) candidates.push({ system, score });
    });
    candidates.sort((left, right) => right.score - left.score || left.system.name.localeCompare(right.system.name));
    return {
      exact: false,
      candidates: candidates.slice(0, 5).map(item => item.system),
      scores: new Map(candidates.slice(0, 5).map(item => [item.system.id, item.score])),
    };
  }

  function screenScraperRenderMatches(sourceSystems) {
    const systems = new Map();
    const exactIndex = new Map();
    sourceSystems.forEach(raw => {
      const id = Number(raw.id);
      if (!Number.isSafeInteger(id) || id <= 0) return;
      const system = {
        id,
        name: String(raw.name || ''),
        short_name: String(raw.short_name || ''),
      };
      systems.set(id, system);
      [system.name, system.short_name].forEach(name => {
        const key = screenScraperNormalize(name);
        if (!key) return;
        if (!exactIndex.has(key)) exactIndex.set(key, new Set());
        exactIndex.get(key).add(id);
      });
    });

    const missing = screenscraperMatchPlatforms.filter(platform => !(Number(platform.screenscraper_system_id) > 0));
    screenScraperMatchForm.classList.remove('d-none');
    screenScraperMatchResults.replaceChildren();
    if (!missing.length) {
      screenScraperMatchStatus.textContent = 'Toutes les plateformes ont déjà un ID ScreenScraper.';
      screenScraperMatchForm.classList.add('d-none');
      return;
    }

    const table = document.createElement('table');
    table.className = 'table table-sm table-hover align-middle mb-0';
    table.innerHTML = '<thead><tr><th>Plateforme</th><th>Évaluation</th><th>Association proposée / à valider</th></tr></thead>';
    const body = document.createElement('tbody');
    let exactCount = 0;
    let reviewCount = 0;
    let unmatchedCount = 0;

    missing.forEach(platform => {
      const match = screenScraperCandidatesFor(platform, systems, exactIndex);
      const candidates = match.candidates;
      const isExact = match.exact && candidates.length === 1;
      if (isExact) exactCount += 1;
      else if (candidates.length) reviewCount += 1;
      else unmatchedCount += 1;

      const row = document.createElement('tr');
      row.dataset.platformId = String(platform.id);
      row.dataset.exact = isExact ? '1' : '0';
      const nameCell = document.createElement('td');
      nameCell.textContent = platform.label || platform.name;
      const statusCell = document.createElement('td');
      statusCell.textContent = isExact
        ? 'Correspondance exacte unique'
        : match.exact ? 'Correspondances exactes multiples — à valider'
        : candidates.length ? 'Suggestion à vérifier' : 'Aucune proposition';
      const choiceCell = document.createElement('td');
      if (candidates.length) {
        const controls = document.createElement('div');
        controls.className = 'd-flex flex-wrap align-items-center gap-2';
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'form-check-input mt-0';
        checkbox.checked = isExact;
        checkbox.setAttribute('aria-label', `Associer ${platform.label || platform.name}`);
        const select = document.createElement('select');
        select.className = 'form-select form-select-sm';
        select.dataset.systemId = '';
        if (!isExact) select.add(new Option('Choisir pour valider', ''));
        candidates.forEach(system => {
          const score = match.scores?.get(system.id);
          const label = score === undefined ? screenScraperCandidateLabel(system) : `${screenScraperCandidateLabel(system)} — suggestion ${Math.round(score * 100)} %`;
          select.add(new Option(label, String(system.id)));
        });
        if (isExact) select.value = String(candidates[0].id);
        controls.append(checkbox, select);
        choiceCell.append(controls);
      } else {
        choiceCell.textContent = 'À renseigner manuellement';
      }
      row.append(nameCell, statusCell, choiceCell);
      body.append(row);
    });

    table.append(body);
    screenScraperMatchResults.append(table);
    screenScraperMatchStatus.textContent = `${exactCount} correspondance(s) exacte(s) pré-cochée(s), ${reviewCount} suggestion(s) à vérifier, ${unmatchedCount} plateforme(s) sans proposition. Vérifie les sélections avant de les enregistrer.`;
  }

  if (screenScraperMatchStart && screenScraperMatchStatus && screenScraperMatchForm && screenScraperMatchResults) {
    screenScraperMatchStart.addEventListener('click', async () => {
      screenScraperMatchStart.disabled = true;
      screenScraperMatchStatus.textContent = 'Récupération de la liste officielle des systèmes ScreenScraper…';
      screenScraperMatchForm.classList.add('d-none');
      const proxyUrl = new URL('rgsx_screenscraper_api.php', window.location.href);
      const requestId = window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(16).slice(2)}`;
      const controller = new AbortController();
      const timeout = window.setTimeout(() => controller.abort(), 30000);
      try {
        console.info('[RGSX ScreenScraper matcher] Requête envoyée au proxy', { endpoint: proxyUrl.href, requestId });
        const response = await fetch(proxyUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          cache: 'no-store',
          signal: controller.signal,
          body: JSON.stringify({ action: 'system_list', request_id: requestId }),
        });
        const responseText = await response.text();
        let payload;
        try {
          payload = JSON.parse(responseText);
        } catch {
          throw new Error(`Réponse non JSON (HTTP ${response.status}, ${response.headers.get('content-type') || 'type inconnu'}).`);
        }
        if (!payload || typeof payload !== 'object') {
          throw new Error(`Réponse ScreenScraper invalide (HTTP ${response.status}).`);
        }
        if (!response.ok) {
          throw new Error(`HTTP ${response.status}${payload.error ? ` : ${payload.error}` : ''}`);
        }
        if (payload.success !== true || !Array.isArray(payload.systems) || payload.systems.length === 0) {
          throw new Error(payload.error || `HTTP ${response.status}`);
        }
        console.info(`[RGSX ScreenScraper matcher] ${payload.systems.length} systèmes reçus.`);
        screenScraperRenderMatches(payload.systems);
      } catch (error) {
        const detail = error?.name === 'AbortError'
          ? 'Délai dépassé après 30 secondes.'
          : error instanceof Error ? error.message : String(error);
        console.error('[RGSX ScreenScraper matcher] Échec de la requête', { endpoint: proxyUrl.href, requestId, error });
        screenScraperMatchStatus.textContent = `Impossible de récupérer la liste ScreenScraper : ${detail} (proxy : ${proxyUrl.pathname}, référence : ${requestId}). Tu peux réessayer.`;
      } finally {
        window.clearTimeout(timeout);
        screenScraperMatchStart.disabled = false;
      }
    });

    screenScraperMatchForm.addEventListener('submit', event => {
      const matches = [];
      let missingChoice = false;
      screenScraperMatchForm.querySelectorAll('tbody tr').forEach(row => {
        const checkbox = row.querySelector('input[type="checkbox"]');
        if (!checkbox?.checked) return;
        const select = row.querySelector('select');
        const systemId = Number(select?.value);
        if (!Number.isSafeInteger(systemId) || systemId <= 0) {
          missingChoice = true;
          return;
        }
        matches.push({ platform_id: Number(row.dataset.platformId), system_id: systemId });
      });
      if (missingChoice || matches.length === 0) {
        event.preventDefault();
        screenScraperMatchStatus.textContent = missingChoice
          ? 'Choisis un système ScreenScraper pour chaque ligne cochée.'
          : 'Coche au moins une association à enregistrer.';
        return;
      }
      document.getElementById('screenscraper-matches-json').value = JSON.stringify(matches);
    });
  }

  document.querySelectorAll('form').forEach(form => {
    const action = form.querySelector('input[name="action"]')?.value;
    if (action !== 'scrape_merge' && action !== 'scrape_merge_all') return;
    const select = form.querySelector('select[name="platform_id"]');
    if (!select || !batoceraMergeSystems.length) return;
    const group = document.createElement('optgroup');
    group.label = 'Créer à partir du catalogue Batocera';
    for (const system of batoceraMergeSystems) {
      const option = document.createElement('option');
      option.value = 'batocera:' + system.slug;
      option.textContent = 'Créer : ' + system.name + ' — ' + system.folder;
      group.appendChild(option);
    }
    select.appendChild(group);
  });
  const platformTemplate = document.getElementById('platform-template');
  const batoceraPlatformTemplate = document.getElementById('batocera-platform-template');
  const newPlatformName = document.getElementById('new-platform-name');
  const newPlatformFolder = document.getElementById('new-platform-folder');
  const platformImageSelect = document.getElementById('new-platform-image-existing');
  const platformImagePreview = document.getElementById('new-platform-image-preview');

  if (batoceraPlatformTemplate) {
    batoceraPlatformTemplate.addEventListener('change', () => {
      const selected = batoceraPlatformTemplate.selectedOptions[0];
      if (!selected?.value) return;
      if (newPlatformName) newPlatformName.value = selected.dataset.name || '';
      if (newPlatformFolder) newPlatformFolder.value = selected.dataset.folder || '';
    });
  }

  if (platformTemplate) {
    platformTemplate.addEventListener('change', () => {
      const selected = platformTemplate.selectedOptions[0];
      if (!selected?.value) return;

      const folder = document.getElementById('new-platform-folder');
      const source = document.getElementById('new-platform-source');
      if (folder) folder.value = selected.dataset.folder || '';
      if (source) source.value = selected.dataset.source || '';
      if (platformImageSelect) {
        platformImageSelect.value = selected.dataset.imageId || '';
        platformImageSelect.dispatchEvent(new Event('change'));
      }
    });
  }

  if (platformImageSelect && platformImagePreview) {
    platformImageSelect.addEventListener('change', () => {
      const selected = platformImageSelect.selectedOptions[0];
      const imageId = Number(platformImageSelect.value);
      if (!imageId) {
        platformImagePreview.classList.add('d-none');
        platformImagePreview.classList.remove('d-flex');
        return;
      }

      const image = platformImagePreview.querySelector('img');
      const label = platformImagePreview.querySelector('span');
      image.src = `?preview_db_image=${encodeURIComponent(imageId)}`;
      image.onerror = () => {
        platformImagePreview.classList.add('d-none');
        platformImagePreview.classList.remove('d-flex');
      };
      label.textContent = selected.textContent.trim();
      platformImagePreview.classList.remove('d-none');
      platformImagePreview.classList.add('d-flex');
    });
  }

  document.querySelectorAll('table.js-client-sortable').forEach((table) => {
    const headers = Array.from(table.tHead.rows[0].cells);
    headers.forEach((header, column) => {
      const button = header.querySelector('.table-sort-button');
      if (!button) return;
      button.addEventListener('click', () => {
        const sameColumn = table.dataset.sortColumn === String(column);
        const direction = sameColumn && table.dataset.sortDirection === 'asc' ? 'desc' : 'asc';
        table.dataset.sortColumn = String(column);
        table.dataset.sortDirection = direction;
        const rows = Array.from(table.tBodies[0].rows).map((row, index) => ({
          row,
          index,
          value: row.cells[column].textContent.trim(),
        }));
        rows.sort((left, right) => {
          const result = left.value.localeCompare(right.value, undefined, { numeric: true, sensitivity: 'base' });
          return (direction === 'asc' ? result : -result) || left.index - right.index;
        });
        rows.forEach(({ row }) => table.tBodies[0].appendChild(row));
        headers.forEach((item) => {
          item.setAttribute('aria-sort', 'none');
          const indicator = item.querySelector('[data-sort-indicator]');
          if (indicator) indicator.textContent = '\u2195';
        });
        header.setAttribute('aria-sort', direction === 'asc' ? 'ascending' : 'descending');
        const indicator = button.querySelector('[data-sort-indicator]');
        if (indicator) indicator.textContent = direction === 'asc' ? '\u2191' : '\u2193';
        button.setAttribute('aria-label', `Trier par ${button.dataset.sortLabel}, ordre ${direction === 'asc' ? 'croissant' : 'décroissant'}`);
      });
    });
  });
  document.querySelectorAll('form[method="post"]').forEach((form) => {
    const token = document.createElement('input');
    token.type = 'hidden';
    token.name = 'csrf_token';
    token.value = managerCsrfToken;
    form.appendChild(token);
  });
</script>
</body>
</html>
