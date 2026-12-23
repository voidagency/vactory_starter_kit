<?php

namespace Drupal\Tests\vactory_core\Unit;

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
