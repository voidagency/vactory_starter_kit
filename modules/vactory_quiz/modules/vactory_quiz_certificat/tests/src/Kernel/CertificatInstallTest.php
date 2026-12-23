<?php

namespace Drupal\Tests\vactory_quiz_certificat\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The certificate fields are added to the displays of the quiz on install.
 *
 * Since Drupal 11.1 the module installer installs vactory_quiz and
 * vactory_quiz_certificat in one call: the view displays of the quiz
 * (config/optional of vactory_quiz) are created after the hook_install() of
 * vactory_quiz_certificat, which failed on them ("drush en
 * vactory_quiz_certificat" on a site without vactory_quiz, Redmine #71392).
 *
 * @group vactory_quiz_certificat
 */
#[RunTestsInSeparateProcesses]
class CertificatInstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'path_alias'];

  /**
   * The install pulls modules whose config has no complete schema yet.
   *
   * For example vactory_quiz.settings, or the metatag defaults of the
   * dependencies. The schema of this module is checked by the other tests of
   * the module (Redmine #71442).
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'user']);
    $this->installSchema('user', ['users_data']);
  }

  /**
   * Installed with vactory_quiz, in one call.
   */
  public function testInstallWithQuiz(): void {
    $this->container->get('module_installer')->install(['vactory_quiz_certificat']);
    $this->assertCertificatComponents();
  }

  /**
   * Installed on a site that has vactory_quiz, as before.
   */
  public function testInstallAfterQuiz(): void {
    $this->container->get('module_installer')->install(['vactory_quiz']);
    $this->container->get('module_installer')->install(['vactory_quiz_certificat']);
    $this->assertCertificatComponents();
  }

  /**
   * Uninstalled on a site whose quiz has no card display.
   *
   * A site may delete a display of the quiz: the uninstall loaded each one
   * without checking it, and stopped on the missing one (Redmine #73059).
   */
  public function testUninstallWithoutCardDisplay(): void {
    $installer = $this->container->get('module_installer');
    $installer->install(['vactory_quiz_certificat']);
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_view_display');
    $storage->load('node.vactory_quiz.card')->delete();

    $installer->uninstall(['vactory_quiz_certificat']);

    $this->assertFalse($this->container->get('module_handler')->moduleExists('vactory_quiz_certificat'));
    $display = $this->container->get('entity_type.manager')->getStorage('entity_view_display')->load('node.vactory_quiz.default');
    $this->assertNull($display->getComponent('field_enable_certificat'), 'field_enable_certificat is removed from the default display.');
  }

  /**
   * Asserts the certificate fields are on the displays of the quiz.
   */
  protected function assertCertificatComponents(): void {
    $expected = [
      'entity_view_display' => [
        'node.vactory_quiz.default' => ['boolean', 'list_key'],
        'node.vactory_quiz.card' => ['boolean', 'list_key'],
      ],
      'entity_form_display' => [
        'node.vactory_quiz.default' => ['boolean_checkbox', 'options_select'],
      ],
    ];
    $entity_type_manager = $this->container->get('entity_type.manager');
    foreach ($expected as $entity_type_id => $displays) {
      foreach ($displays as $id => [$enable, $require]) {
        $display = $entity_type_manager->getStorage($entity_type_id)->load($id);
        $this->assertNotNull($display, "$entity_type_id $id exists.");
        $this->assertSame($enable, $display->getComponent('field_enable_certificat')['type'] ?? NULL, "$id: field_enable_certificat.");
        $this->assertSame($require, $display->getComponent('field_certificat_require')['type'] ?? NULL, "$id: field_certificat_require.");
      }
    }
  }

}
