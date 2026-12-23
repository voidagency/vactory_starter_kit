<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\path_redirect_import\Drush\Commands\PathRedirectImportCommands;
use Drupal\redirect\Entity\Redirect;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The Drush import command of path_redirect_import loads and imports.
 *
 * Patch of the profile (Redmine #72410): with migrate_tools 6.1.5, the class
 * extended a class that no longer exists, so it could not be loaded and Drush
 * dropped "prii" and "prie" without a message. The command is built as Drush
 * builds it (static create()), then imports a CSV file.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class PathRedirectImportCommandsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'link',
    'path_alias',
    'views',
    'redirect',
    'migrate',
    'migrate_tools',
    'migrate_source_csv',
    'path_redirect_import',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installConfig(['redirect']);
    $this->installSchema('migrate_tools', ['migrate_tools_sync_source_ids']);
  }

  /**
   * The command class loads, and "prii" imports, then updates, redirects.
   */
  public function testImportCommand(): void {
    $this->assertTrue(class_exists(PathRedirectImportCommands::class), 'The command class of path_redirect_import loads.');
    $file = $this->container->get('file_system')->getTempDirectory() . '/redirects-' . $this->randomMachineName() . '.csv';
    file_put_contents($file, "source,destination,language,status_code\n/ancienne-page,/node,und,301\n/autre-ancienne,https://example.com/,und,302\n");

    $this->command()->importRedirects($file);
    $this->assertSame([
      'ancienne-page' => ['base:node', 301],
      'autre-ancienne' => ['https://example.com/', 302],
    ], $this->redirects());

    // A second run updates the redirects already imported.
    file_put_contents($file, "source,destination,language,status_code\n/ancienne-page,/user,und,301\n/autre-ancienne,https://example.com/,und,302\n");
    $this->command()->importRedirects($file);
    $this->assertSame('internal:/user', $this->redirects()['ancienne-page'][0]);
    $this->assertCount(2, $this->redirects());
  }

  /**
   * Builds the command as Drush does.
   */
  private function command(): PathRedirectImportCommands {
    $command = PathRedirectImportCommands::create($this->container);
    $command->setLogger(new DrushLoggerManager());
    $command->setOutput(new BufferedOutput());
    return $command;
  }

  /**
   * Redirects keyed by source path: destination URI and status code.
   */
  private function redirects(): array {
    $redirects = [];
    foreach (Redirect::loadMultiple() as $redirect) {
      $redirects[$redirect->getSource()['path']] = [$redirect->getRedirect()['uri'], (int) $redirect->getStatusCode()];
    }
    ksort($redirects);
    return $redirects;
  }

}
