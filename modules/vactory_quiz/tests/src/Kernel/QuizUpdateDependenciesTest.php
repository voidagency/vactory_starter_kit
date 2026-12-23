<?php

namespace Drupal\Tests\vactory_quiz\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the update enables the dependencies declared in 3.3.0.
 *
 * @group vactory_quiz
 */
#[RunTestsInSeparateProcesses]
class QuizUpdateDependenciesTest extends KernelTestBase {

  /**
   * A site from before 3.3.0: vactory_quiz without its new dependencies.
   *
   * @var string[]
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'node',
    'views',
    'vactory_quiz',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The modules of the profile are only discovered when the profile is the
    // install profile, as on the sites of the projects.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
  }

  /**
   * The update enables the missing modules, then does nothing.
   *
   * It is found and run by the update system of core, as "drush updb" does.
   */
  public function testUpdateEnablesMissingDependencies(): void {
    $module_handler = $this->container->get('module_handler');
    $this->assertFalse($module_handler->moduleExists('views_autocomplete_filters'));
    $this->assertFalse($module_handler->moduleExists('vactory_views'));

    // Before this PR, vactory_quiz had no update: its schema version is the
    // one Drupal records for a module without hook_update_N().
    $this->container->get('update.update_hook_registry')->setInstalledVersion('vactory_quiz', 8000);
    $result = $this->runQuizUpdate(10001);

    $module_handler = $this->container->get('module_handler');
    $this->assertTrue($module_handler->moduleExists('views_autocomplete_filters'));
    $this->assertTrue($module_handler->moduleExists('vactory_views'));
    $this->assertSame('Enabled for Vactory Quiz: views_autocomplete_filters, vactory_views.', (string) $result);

    // Run again, the modules being enabled: nothing to do.
    $this->container->get('update.update_hook_registry')->setInstalledVersion('vactory_quiz', 10000);
    $this->assertSame('The modules required by Vactory Quiz are already enabled.', (string) $this->runQuizUpdate(10001));
  }

  /**
   * Runs one update of vactory_quiz through the update system of core.
   *
   * @param int $number
   *   The update number.
   *
   * @return mixed
   *   The value returned by the update.
   */
  protected function runQuizUpdate(int $number) {
    require_once $this->root . '/core/includes/update.inc';
    // As drush updb, which loads the .install files of the enabled modules
    // (drupal_load_updates()) before listing the updates.
    \Drupal::moduleHandler()->loadInclude('vactory_quiz', 'install');
    $pending = update_get_update_list()['vactory_quiz']['pending'] ?? [];
    $this->assertArrayHasKey($number, $pending, 'Update ' . $number . ' of vactory_quiz is not pending.');

    // As the batch of drush updb: finished unless the update says otherwise.
    $context = ['sandbox' => [], 'finished' => 1];
    update_do_one('vactory_quiz', $number, [], $context);
    $results = $context['results']['vactory_quiz'][$number] ?? [];
    $this->assertTrue($results['results']['success'] ?? FALSE, 'Update ' . $number . ' failed.');
    $this->assertSame($number, (int) \Drupal::service('update.update_hook_registry')->getInstalledVersion('vactory_quiz'));
    return $results['results']['query'];
  }

}
