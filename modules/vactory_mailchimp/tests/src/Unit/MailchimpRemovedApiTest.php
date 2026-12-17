<?php

namespace Drupal\Tests\vactory_mailchimp\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Only MailchimpCompat calls mailchimp_get_api_object() in the profile.
 *
 * The function is deprecated in mailchimp 3.1 and removed from mailchimp
 * 4.0: \Drupal::service('mailchimp.api')->getApiObject() replaces it
 * (Redmine #72851). MailchimpCompat falls back on it for the mailchimp
 * versions without the service. The Kernel tests of the element and of the
 * campaigns service cover their calls; this test also covers the calls no
 * test runs, such as hook_node_presave() of vactory_mailchimp_newsletter.
 *
 * @group vactory_mailchimp
 */
class MailchimpRemovedApiTest extends UnitTestCase {

  /**
   * Extensions of the files searched.
   */
  private const EXTENSIONS = ['php', 'module', 'install', 'inc', 'theme', 'profile'];

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * The compat class, the only code allowed to call the function.
   */
  private const COMPAT = 'modules/vactory_mailchimp/src/MailchimpCompat.php';

  /**
   * Files allowed to name the function, relative to the profile.
   *
   * The compat class, and the fixture of its test, which declares the
   * function.
   */
  private const ALLOWED = [
    self::COMPAT,
    'modules/vactory_mailchimp/tests/fixtures/mailchimp_get_api_object.php',
  ];

  /**
   * No other file of the profile calls mailchimp_get_api_object().
   */
  public function testNoCallToMailchimpGetApiObject(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
    $filter = new \RecursiveCallbackFilterIterator($directory, function (\SplFileInfo $file): bool {
      if ($file->isDir()) {
        return !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, TRUE);
      }
      return in_array($file->getExtension(), self::EXTENSIONS, TRUE);
    });
    foreach (new \RecursiveIteratorIterator($filter) as $file) {
      $relative = substr($file->getPathname(), strlen($root) + 1);
      if (!in_array($relative, self::ALLOWED, TRUE) && $this->callsMailchimpGetApiObject(file_get_contents($file->getPathname()))) {
        $found[] = $relative;
      }
    }
    $this->assertSame([], $found, "mailchimp_get_api_object() is removed from mailchimp 4.0: use \\Drupal\\vactory_mailchimp\\MailchimpCompat::getApiObject().");
  }

  /**
   * The compat class still calls the function, for the fallback.
   */
  public function testCompatClassIsFound(): void {
    $this->assertTrue($this->callsMailchimpGetApiObject(file_get_contents(dirname(__DIR__, 5) . '/' . self::COMPAT)));
  }

  /**
   * Whether the code names the function, comments and strings aside.
   */
  private function callsMailchimpGetApiObject(string $code): bool {
    foreach (\PhpToken::tokenize($code) as $token) {
      if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && ltrim($token->text, '\\') === 'mailchimp_get_api_object') {
        return TRUE;
      }
    }
    return FALSE;
  }

}
