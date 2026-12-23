<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * The profile ships no secret.
 *
 * The repository is public and its configuration is installed as is on new
 * sites: a secret written there is exposed and may end up in production.
 * Keys are entered in the back office or read from settings.php.
 *
 * Known cases, each with its ticket, are listed in
 * tests/fixtures/secrets-known-cases.txt.
 *
 * The configuration shipped by the profile (config/install and
 * config/optional of the profile, its modules and submodules) leaves empty
 * every key named like a credential: whatever its format, such a value is
 * set per site. Keys with such a name that hold no credential are listed in
 * tests/fixtures/secret-keys-known-values.txt.
 *
 * @group vactory_core
 */
class NoSecretsInProfileTest extends UnitTestCase {

  /**
   * Secret formats searched, by label.
   */
  private const PATTERNS = [
    'Mailchimp API key' => '/\b[0-9a-f]{32}-us\d{1,2}\b/',
    'private key' => '/-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED )?PRIVATE KEY-----/',
    // Google Maps and other Google Cloud API keys (Redmine #72414).
    'Google API key' => '/AIza[0-9A-Za-z_-]{35}/',
    // SMS providers (Redmine #73176).
    'Twilio account SID' => '/\bAC[0-9a-f]{32}\b/',
    'Infobip API key' => '/\b[0-9a-f]{32}-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/',
  ];

  /**
   * Names of configuration keys that hold a credential.
   *
   * The key itself, or its last "_" part: "client_secret", "smtp_password".
   * Not "key" alone, nor "_id": "value_key", "client_id" are not secrets.
   */
  private const SECRET_KEY_NAME = '/(?:^|_)(?:secret|password|passwd|pass|token|api_?key|private_key|secret_key|access_key)$/i';

  /**
   * Extensions of the files searched.
   */
  private const EXTENSIONS = [
    'yml', 'yaml', 'php', 'module', 'install', 'inc', 'theme', 'profile',
    'js', 'json', 'twig', 'env', 'key', 'pem', 'txt', 'md',
  ];

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * No file of the profile holds a secret.
   */
  public function testNoSecret(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->files($root) as $path) {
      $contents = file_get_contents($path);
      foreach (self::PATTERNS as $label => $pattern) {
        if (preg_match($pattern, $contents)) {
          // The secret itself is never printed.
          $found[] = $label . ': ' . substr($path, strlen($root) + 1);
        }
      }
    }
    sort($found);
    $known = $this->knownCases();
    $this->assertSame([], array_values(array_diff($found, $known)), 'Secrets found in the profile; remove them and revoke them.');
    $this->assertSame([], array_values(array_diff($known, $found)), 'Fixed cases still listed in tests/fixtures/secrets-known-cases.txt: remove them.');
  }

  /**
   * Shipped configuration leaves every key named like a credential empty.
   */
  public function testNoCredentialInShippedConfig(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->shippedConfigFiles($root) as $path) {
      $data = Yaml::decode(file_get_contents($path));
      if (is_array($data)) {
        foreach ($this->filledSecretKeys($data) as $key) {
          // The value itself is never printed.
          $found[] = substr($path, strlen($root) + 1) . ': ' . $key;
        }
      }
    }
    sort($found);
    $known = $this->knownSecretKeyValues();
    $this->assertSame([], array_values(array_diff($found, $known)), 'Shipped configuration sets a credential; leave the key empty (set per site, in settings.php) and revoke the value.');
    $this->assertSame([], array_values(array_diff($known, $found)), 'Fixed cases still listed in tests/fixtures/secret-keys-known-values.txt: remove them.');
  }

  /**
   * Returns the keys named like a credential that have a value.
   *
   * Nested keys are joined with ".": "credentials.shield.pass".
   */
  private function filledSecretKeys(array $data, string $prefix = ''): array {
    $keys = [];
    foreach ($data as $name => $value) {
      $key = $prefix . $name;
      if (is_array($value)) {
        array_push($keys, ...$this->filledSecretKeys($value, $key . '.'));
      }
      elseif (is_string($name) && preg_match(self::SECRET_KEY_NAME, $name) && $this->isFilled($value)) {
        $keys[] = $key;
      }
    }
    return $keys;
  }

  /**
   * Whether a scalar configuration value is set.
   */
  private function isFilled(mixed $value): bool {
    return $value !== NULL && !is_bool($value) && (string) $value !== '';
  }

  /**
   * Lists the configuration files shipped under the given directory.
   */
  private function shippedConfigFiles(string $root): \Generator {
    foreach ($this->files($root) as $path) {
      if (preg_match('#/config/(?:install|optional)/[^/]+\.yml$#', $path)) {
        yield $path;
      }
    }
  }

  /**
   * Returns the known keys with a value: "<file>: <key>".
   */
  private function knownSecretKeyValues(): array {
    $lines = file(dirname(__DIR__, 2) . '/fixtures/secret-keys-known-values.txt', FILE_IGNORE_NEW_LINES);
    $known = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $parts = array_map('trim', explode('|', $line));
        $known[] = $parts[0] . ': ' . $parts[1];
      }
    }
    sort($known);
    return $known;
  }

  /**
   * Returns the known cases: "<label>: <file>".
   */
  private function knownCases(): array {
    $lines = file(dirname(__DIR__, 2) . '/fixtures/secrets-known-cases.txt', FILE_IGNORE_NEW_LINES);
    $known = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $parts = array_map('trim', explode('|', $line));
        $known[] = $parts[1] . ': ' . $parts[0];
      }
    }
    sort($known);
    return $known;
  }

  /**
   * Lists the files searched under the given directory.
   */
  private function files(string $root): \Generator {
    $directories = new \RecursiveCallbackFilterIterator(
      new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
      static fn(\SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, TRUE),
    );
    foreach (new \RecursiveIteratorIterator($directories) as $file) {
      if ($file->isFile() && in_array(strtolower($file->getExtension()), self::EXTENSIONS, TRUE)) {
        yield $file->getPathname();
      }
    }
  }

}
