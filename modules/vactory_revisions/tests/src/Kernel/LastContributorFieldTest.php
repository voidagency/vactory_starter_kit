<?php

namespace Drupal\Tests\vactory_revisions\Kernel;

use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The "Last contributor" base field is not left installed where undefined.
 *
 * The install hook installed the field for every entity type, including
 * vactory_revision and notifications_entity, which
 * hook_entity_base_field_info() does not define it for: the status report then
 * showed "The Last contributor field needs to be uninstalled" for both
 * (Redmine #71781).
 *
 * @group vactory_revisions
 */
#[RunTestsInSeparateProcesses]
class LastContributorFieldTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'node',
    'text',
    'options',
    'filter',
    'language',
    'views',
    'better_exposed_filters',
    'vactory_notifications',
  ];

  /**
   * {@inheritdoc}
   *
   * The view shipped by the module uses the metatag display extender, whose
   * module is not installed here.
   */
  protected static $configSchemaCheckerExclusions = [
    'views.view.vactory_revisions',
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
    $this->installEntitySchema('node');
    $this->installEntitySchema('notifications_entity');
    $this->installConfig(['system', 'field', 'filter', 'language']);
  }

  /**
   * Installs vactory_revisions, as the module installer does on a site.
   */
  private function installModule(): void {
    $this->container->get('module_installer')->install(['vactory_revisions'], FALSE);
    $this->container = \Drupal::getContainer();
  }

  /**
   * The field storage definition of the old install hook.
   */
  private function fieldDefinition(): BaseFieldDefinition {
    return BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Last contributor'))
      ->setDescription(t('Last user who edited current entity'))
      ->setSetting('target_type', 'user')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', FALSE)
      ->setDisplayOptions('form', [
        'type' => 'entity_reference_autocomplete',
        'settings' => [
          'match_operator' => 'CONTAINS',
          'size' => 60,
          'placeholder' => '',
          'match_limit' => 10,
        ],
        'weight' => 0,
      ]);
  }

  /**
   * A fresh install leaves no change summary entry for the two entity types.
   */
  public function testFreshInstallLeavesNoChangeSummaryEntry(): void {
    $this->installModule();
    $manager = $this->container->get('entity.definition_update_manager');

    $summary = $manager->getChangeSummary();
    $this->assertArrayNotHasKey('notifications_entity', $summary, 'No change for notifications_entity: ' . implode(' ', array_map('strval', $summary['notifications_entity'] ?? [])));
    $this->assertArrayNotHasKey('vactory_revision', $summary, 'No change for vactory_revision: ' . implode(' ', array_map('strval', $summary['vactory_revision'] ?? [])));

    // The field is not installed where it is not defined.
    $this->assertNull($manager->getFieldStorageDefinition('last_contributor', 'notifications_entity'));
    $this->assertNull($manager->getFieldStorageDefinition('last_contributor', 'vactory_revision'));

    // Another entity type keeps the field, and has no change entry.
    $this->assertNotNull($manager->getFieldStorageDefinition('last_contributor', 'node'));
    $this->assertArrayNotHasKey('node', $summary, 'node: ' . implode(' ', array_map('strval', $summary['node'] ?? [])));

    // As drush updb after enabling the modules of the profile: the update
    // runs and leaves the same state.
    $this->runUpdate(10001);
    $summary = $manager->getChangeSummary();
    $this->assertArrayNotHasKey('notifications_entity', $summary);
    $this->assertArrayNotHasKey('vactory_revision', $summary);
    $this->assertArrayNotHasKey('node', $summary);
  }

  /**
   * The update removes the field the old install hook left installed.
   */
  public function testUpdateUninstallsFieldLeftByOldInstall(): void {
    $this->installModule();
    $manager = $this->container->get('entity.definition_update_manager');

    // Replay the broken state: the field installed for the two entity types
    // that hook_entity_base_field_info() does not define it for.
    foreach (['notifications_entity', 'vactory_revision'] as $entity_type_id) {
      $manager->installFieldStorageDefinition('last_contributor', $entity_type_id, 'vactory_revisions', $this->fieldDefinition());
    }
    $summary = $manager->getChangeSummary();
    $this->assertArrayHasKey('notifications_entity', $summary, 'The broken state is reproduced for notifications_entity.');
    $this->assertArrayHasKey('vactory_revision', $summary, 'The broken state is reproduced for vactory_revision.');

    $this->runUpdate(10001);

    $summary = $manager->getChangeSummary();
    $this->assertArrayNotHasKey('notifications_entity', $summary, 'No change for notifications_entity: ' . implode(' ', array_map('strval', $summary['notifications_entity'] ?? [])));
    $this->assertArrayNotHasKey('vactory_revision', $summary, 'No change for vactory_revision: ' . implode(' ', array_map('strval', $summary['vactory_revision'] ?? [])));
    $this->assertNull($manager->getFieldStorageDefinition('last_contributor', 'notifications_entity'));
    $this->assertNull($manager->getFieldStorageDefinition('last_contributor', 'vactory_revision'));

    // Another entity type keeps the field, and has no change entry.
    $this->assertNotNull($manager->getFieldStorageDefinition('last_contributor', 'node'));
    $this->assertArrayNotHasKey('node', $summary, 'node: ' . implode(' ', array_map('strval', $summary['node'] ?? [])));
  }

  /**
   * Runs an update of vactory_revisions as drush updb does.
   *
   * @param int $number
   *   The update number.
   */
  private function runUpdate(int $number): void {
    $registry = $this->container->get('update.update_hook_registry');
    $registry->setInstalledVersion('vactory_revisions', $number - 1);
    require_once $this->root . '/core/includes/update.inc';
    \Drupal::moduleHandler()->loadInclude('vactory_revisions', 'install');
    $pending = update_get_update_list()['vactory_revisions']['pending'] ?? [];
    $this->assertArrayHasKey($number, $pending, 'Update ' . $number . ' of vactory_revisions is not pending.');

    // As the batch of drush updb: finished unless the update says otherwise.
    $context = ['sandbox' => [], 'finished' => 1];
    update_do_one('vactory_revisions', $number, [], $context);
    $results = $context['results']['vactory_revisions'][$number] ?? [];
    $this->assertTrue($results['results']['success'] ?? FALSE, 'Update ' . $number . ' failed.');
    $this->assertSame($number, (int) $registry->getInstalledVersion('vactory_revisions'));
  }

}
