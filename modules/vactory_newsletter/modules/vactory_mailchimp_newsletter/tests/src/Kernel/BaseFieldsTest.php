<?php

namespace Drupal\Tests\vactory_mailchimp_newsletter\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\vactory_mailchimp_newsletter\Services\CampaignsService;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The newsletter test base fields: one definition, no Mailchimp call.
 *
 * The tester_email field was installed revisionable while the hook declared
 * it not, and the status report reported it as needing an update; the hook
 * also fetched the Mailchimp lists at every field definition rebuild. The
 * three fields now have a single definition and the lists are loaded by the
 * widget (Redmine #71775).
 *
 * @group vactory_mailchimp_newsletter
 */
#[RunTestsInSeparateProcesses]
class BaseFieldsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'options',
    'datetime',
    'dblog',
    'mailchimp',
    'vactory_mailchimp',
    'vactory_mailchimp_newsletter',
  ];

  /**
   * The three base fields of the newsletter node type.
   */
  private const FIELDS = ['tester_email', 'test_audience', 'send_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'node', 'filter']);
    NodeType::create(['type' => 'newsletter', 'name' => 'Newsletter'])->save();
  }

  /**
   * The status report has no "Entity/field definitions" error.
   */
  public function testStatusReportHasNoFieldDefinitionError(): void {
    $this->runInstallHook();
    $summary = \Drupal::service('entity.definition_update_manager')->getChangeSummary();
    $messages = $summary['node'] ?? [];
    foreach ($messages as $message) {
      $this->assertStringNotContainsString('Mon email', (string) $message);
      $this->assertStringNotContainsString('Test Audience', (string) $message);
      $this->assertStringNotContainsString('Envoyer un test', (string) $message);
    }
    $this->assertSame([], $messages, 'The status report reports no node change.');
  }

  /**
   * The install and the hook produce the same definition for the three fields.
   */
  public function testInstallAndHookDefinitionsIdentical(): void {
    $this->runInstallHook();
    $installed = $this->installedDefinitions();
    $hook = $this->hookDefinitions();
    foreach (self::FIELDS as $name) {
      $this->assertArrayHasKey($name, $installed, $name . ' is installed.');
      $this->assertArrayHasKey($name, $hook, $name . ' is declared by the hook.');
      $this->assertEquals($this->definitionProperties($hook[$name]),
        $this->definitionProperties($installed[$name]),
        $name . ': the install and the hook produce the same definition.');
    }
  }

  /**
   * The update aligns an existing site on the single definition.
   */
  public function testUpdateAlignsExistingSite(): void {
    $manager = \Drupal::service('entity.definition_update_manager');
    // An existing site: the three fields as the old install hook installed
    // them, tester_email revisionable and test_audience without the allowed
    // values function.
    foreach ($this->oldInstalledDefinitions() as $name => $old) {
      $manager->installFieldStorageDefinition($name, 'node', 'vactory_mailchimp_newsletter', $old);
    }
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
    $summary = $manager->getChangeSummary();
    $this->assertArrayHasKey('node', $summary,
      'The status report reports the mismatched fields.');

    require_once __DIR__ . '/../../../vactory_mailchimp_newsletter.install';
    $this->assertTrue(function_exists('vactory_mailchimp_newsletter_update_10002'),
      'The update hook exists.');
    vactory_mailchimp_newsletter_update_10002();
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();

    $installed = $this->installedDefinitions();
    $hook = $this->hookDefinitions();
    foreach (self::FIELDS as $name) {
      $this->assertEquals($this->definitionProperties($hook[$name]),
        $this->definitionProperties($installed[$name]),
        $name . ': aligned on the single definition.');
    }
    $this->assertSame([], $manager->getChangeSummary()['node'] ?? [],
      'The status report is clean after the update.');
  }

  /**
   * The update aligns an existing site whose tester_email field has data.
   */
  public function testUpdateAlignsExistingSiteWithTesterEmailData(): void {
    // A newsletter node of the existing site, saved before the update.
    $node = Node::create([
      'type' => 'newsletter',
      'title' => 'Newsletter',
    ]);
    $node->save();

    // Put the site back in the state the old install hook left: the three
    // fields installed as the old install hook installed them.
    $manager = \Drupal::service('entity.definition_update_manager');
    foreach ($this->oldInstalledDefinitions() as $name => $old) {
      $old->setName($name)
        ->setTargetEntityTypeId('node')
        ->setProvider('vactory_mailchimp_newsletter')
        ->setTargetBundle(NULL);
      $manager->updateFieldStorageDefinition($old);
    }
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();

    // The existing site has a tester email on the newsletter node, stored as
    // the old revisionable field stored it.
    $nid = $node->id();
    $vid = $node->getRevisionId();
    \Drupal::database()->update('node_field_data')
      ->fields(['tester_email' => 'tester@example.com'])
      ->condition('nid', $nid)
      ->execute();
    \Drupal::database()->update('node_field_revision')
      ->fields(['tester_email' => 'tester@example.com'])
      ->condition('vid', $vid)
      ->execute();

    $summary = $manager->getChangeSummary();
    $this->assertArrayHasKey('node', $summary,
      'The status report reports the mismatched tester_email field.');

    require_once __DIR__ . '/../../../vactory_mailchimp_newsletter.install';
    try {
      vactory_mailchimp_newsletter_update_10002();
    }
    catch (\Throwable $e) {
      $this->fail('The update hook failed on an existing site with tester_email data: ' . $e->getMessage());
    }
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();

    $this->assertSame([], $manager->getChangeSummary()['node'] ?? [],
      'The status report is clean after the update.');

    $installed = $this->installedDefinitions();
    $hook = $this->hookDefinitions();
    foreach (self::FIELDS as $name) {
      $this->assertEquals($this->definitionProperties($hook[$name]),
        $this->definitionProperties($installed[$name]),
        $name . ': aligned on the single definition.');
    }

    // The tester email of the existing newsletter is kept.
    $reloaded = Node::load($nid);
    $this->assertSame('tester@example.com', $reloaded->get('tester_email')->value,
      'The existing tester email is preserved by the update.');
  }

  /**
   * A rebuild of the field definitions calls no Mailchimp, without a key.
   */
  public function testFieldDefinitionsRebuildMakesNoMailchimpCallWithoutKey(): void {
    // The newsletter webform as the module ships it: no API key nor server
    // prefix, both empty strings.
    $this->setMailchimpConfig('', '');
    $this->clearWatchdog();
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
    \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('node');
    $this->assertSame(0, $this->mailchimpLogCount(),
      'No Mailchimp call when the field definitions are rebuilt without a key.');
  }

  /**
   * A rebuild of the field definitions calls no Mailchimp, with a key.
   */
  public function testFieldDefinitionsRebuildMakesNoMailchimpCallWithKey(): void {
    $this->setMailchimpKey();
    $this->clearWatchdog();
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
    \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('node');
    $this->assertSame(0, $this->mailchimpLogCount(),
      'No Mailchimp call when the field definitions are rebuilt with a key.');
  }

  /**
   * The hook never calls Mailchimp, even with an API key configured.
   */
  public function testHookMakesNoMailchimpCallWithKey(): void {
    $this->setMailchimpKey();
    $this->clearWatchdog();
    $entity_type = \Drupal::entityTypeManager()->getDefinition('node');
    $fields = vactory_mailchimp_newsletter_entity_base_field_info($entity_type);
    // The lists are not fetched at definition time: the field declares an
    // allowed values function instead.
    $this->assertSame([], $fields['test_audience']->getSetting('allowed_values'));
    $this->assertSame('vactory_mailchimp_newsletter_test_audience_allowed_values',
      $fields['test_audience']->getSetting('allowed_values_function'));
    $this->assertSame(0, $this->mailchimpLogCount(),
      'No Mailchimp call during the field definition rebuild.');
  }

  /**
   * The widget gets the Mailchimp lists from the cache or from Mailchimp.
   */
  public function testWidgetGetsListsFromCacheOrMailchimp(): void {
    $this->setMailchimpKey();
    $definition = $this->hookDefinitions()['test_audience'];
    $lists = ['list-1' => 'My list'];
    \Drupal::cache()->set($this->listsCacheId(), $lists, Cache::PERMANENT);
    $this->clearWatchdog();
    drupal_static_reset('options_allowed_values');
    $this->assertSame($lists, options_allowed_values($definition),
      'The widget gets the cached lists.');
    $this->assertSame(0, $this->mailchimpLogCount(),
      'No Mailchimp call when the lists are cached.');

    // Without cache, the widget loads the lists from Mailchimp. The service
    // is replaced: Mailchimp answers with a list, no network call.
    \Drupal::cache()->delete($this->listsCacheId());
    $original_service = $this->container->get('vactory_mailchimp_newsletter.campaigns.manage');
    $service = $this->createMock(CampaignsService::class);
    $service->method('mailchimpGetInfos')->willReturn([
      'api_key' => 'key-us1',
      'server_prefix' => '127.0.0.1:1/',
      'list_id' => 'list-1',
    ]);
    $service->expects($this->once())->method('getLists')
      ->with($this->callback(fn ($infos) => ($infos['api_key'] ?? '') === 'key-us1'))
      ->willReturn($lists);
    $this->container->set('vactory_mailchimp_newsletter.campaigns.manage', $service);
    $this->clearWatchdog();
    drupal_static_reset('options_allowed_values');
    $this->assertSame($lists, options_allowed_values($definition),
      'The widget gets the lists loaded from Mailchimp.');
    $this->assertSame(0, $this->mailchimpLogCount(),
      'No Mailchimp error when Mailchimp answers.');
    $cached = \Drupal::cache()->get($this->listsCacheId());
    $this->assertNotFalse($cached, 'The lists loaded from Mailchimp are cached.');
    $this->assertSame($lists, $cached->data);
    $this->assertGreaterThan(\Drupal::time()->getRequestTime() + 60, (int) $cached->expire,
      'The lists are kept more than a minute.');

    // Without cache and Mailchimp unreachable, the widget gets no list.
    $this->container->set('vactory_mailchimp_newsletter.campaigns.manage', $original_service);
    \Drupal::cache()->delete($this->listsCacheId());
    $this->clearWatchdog();
    drupal_static_reset('options_allowed_values');
    $this->assertSame([], options_allowed_values($definition),
      'The widget gets no list when Mailchimp cannot be reached.');
    $this->assertGreaterThan(0, $this->mailchimpLogCount(),
      'The widget tried to load the lists from Mailchimp.');
    $cached = \Drupal::cache()->get($this->listsCacheId());
    $this->assertNotFalse($cached, 'The missing answer is kept, not asked again at each call.');
    $this->assertLessThanOrEqual(\Drupal::time()->getRequestTime() + 60, (int) $cached->expire,
      'The missing answer is kept one minute at most.');
  }

  /**
   * Runs the install hook, as the module installer does.
   */
  private function runInstallHook(): void {
    require_once __DIR__ . '/../../../vactory_mailchimp_newsletter.install';
    vactory_mailchimp_newsletter_install(TRUE);
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
  }

  /**
   * The definitions the hook declares, keyed by field name.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   The hook definitions.
   */
  private function hookDefinitions(): array {
    $definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('node');
    return array_intersect_key($definitions, array_flip(self::FIELDS));
  }

  /**
   * The definitions installed on the site, keyed by field name.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   The last installed definitions.
   */
  private function installedDefinitions(): array {
    $definitions = \Drupal::service('entity.last_installed_schema.repository')
      ->getLastInstalledFieldStorageDefinitions('node');
    return array_intersect_key($definitions, array_flip(self::FIELDS));
  }

  /**
   * The three fields as the old install hook installed them.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   The old definitions, keyed by field name.
   */
  private function oldInstalledDefinitions(): array {
    // The tester mail, revisionable as the old install hook set it.
    $tester_email = BaseFieldDefinition::create('string')
      ->setLabel(t('Mon email'))
      ->setDescription(t('Set your email.'))
      ->setSettings([
        'max_length' => 255,
        'text_processing' => 0,
      ])
      ->setRevisionable(TRUE)
      ->setTranslatable(TRUE)
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => -10,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    // The test audience, without the allowed values function.
    $test_audience = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Test Audience'))
      ->setDescription(t('Select the Test list you want to send this submission to.'))
      ->setRevisionable(TRUE)
      ->setTranslatable(TRUE)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE)
      ->setDisplayOptions('form', [
        'type'   => 'options_select',
        'weight' => -6,
      ]);

    // Send a test, unchanged by the fix.
    $send_test = BaseFieldDefinition::create('boolean')
      ->setLabel(t('Envoyer un test'))
      ->setRevisionable(TRUE)
      ->setTranslatable(TRUE)
      ->setDisplayOptions('form', [
        'type'     => 'boolean_checkbox',
        'settings' => [
          'display_label' => TRUE,
        ],
        'weight'   => 45,
      ])
      ->setDisplayConfigurable('form', TRUE);

    return [
      'tester_email' => $tester_email,
      'test_audience' => $test_audience,
      'send_test' => $send_test,
    ];
  }

  /**
   * The properties of a definition the status report and the widget read.
   *
   * @return array
   *   The type, revisionable, translatable, cardinality, required, default
   *   value, label, description, settings and form display of the definition.
   */
  private function definitionProperties(BaseFieldDefinition $definition): array {
    return [
      'name' => $definition->getName(),
      'provider' => $definition->getProvider(),
      'target_entity_type' => $definition->getTargetEntityTypeId(),
      'target_bundle' => $definition->getTargetBundle(),
      'type' => $definition->getType(),
      'revisionable' => $definition->isRevisionable(),
      'translatable' => $definition->isTranslatable(),
      'cardinality' => $definition->getCardinality(),
      'required' => $definition->isRequired(),
      'default_value' => $this->normalize($definition->getDefaultValueLiteral()),
      'label' => (string) $definition->getLabel(),
      'description' => (string) $definition->getDescription(),
      'settings' => $this->normalize($definition->getSettings()),
      'form_display_options' => $this->normalize($definition->getDisplayOptions('form')),
      'form_configurable' => $definition->isDisplayConfigurable('form'),
      'view_configurable' => $definition->isDisplayConfigurable('view'),
      'field_configurable' => $definition->isDisplayConfigurable('field'),
    ];
  }

  /**
   * Normalizes a definition value for comparison.
   *
   * Translatable markup objects compare by identity, not by their text: they
   * are turned into strings, recursively.
   */
  private function normalize($value) {
    if (is_array($value)) {
      return array_map([$this, 'normalize'], $value);
    }
    if (is_object($value) && method_exists($value, '__toString')) {
      return (string) $value;
    }
    return $value;
  }

  /**
   * Sets a Mailchimp API key pointing to a closed local port.
   */
  private function setMailchimpKey(): void {
    $this->setMailchimpConfig('key-us1', '127.0.0.1:1/');
  }

  /**
   * Sets the Mailchimp API key and server prefix of the newsletter webform.
   */
  private function setMailchimpConfig(string $api_key, string $server_prefix): void {
    // Written to the storage directly: the webform module is not installed
    // here, so the config has no schema and the schema checker would refuse
    // a save.
    $data = \Drupal::configFactory()->get('webform.webform.newsletter')->getRawData();
    $data['handlers']['vactory_mailchimp_webform_handler']['settings'] = [
      'api_key' => $api_key,
      'server_prefix' => $server_prefix,
      'list_id' => 'list-1',
    ];
    \Drupal::service('config.storage')->write('webform.webform.newsletter', $data);
    \Drupal::configFactory()->reset('webform.webform.newsletter');
  }

  /**
   * The cache ID the allowed values function caches the lists under.
   */
  private function listsCacheId(): string {
    return 'vactory_mailchimp_newsletter:lists:' . md5('key-us1|127.0.0.1:1/');
  }

  /**
   * Empties the watchdog table.
   */
  private function clearWatchdog(): void {
    \Drupal::database()->truncate('watchdog')->execute();
  }

  /**
   * The number of Mailchimp log entries, i.e. of failed Mailchimp calls.
   */
  private function mailchimpLogCount(): int {
    return (int) \Drupal::database()->select('watchdog', 'w')
      ->condition('type', 'vactory_mailchimp')
      ->countQuery()->execute()->fetchField();
  }

}
