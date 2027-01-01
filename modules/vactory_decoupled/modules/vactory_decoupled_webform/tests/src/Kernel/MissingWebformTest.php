<?php

namespace Drupal\Tests\vactory_decoupled_webform\Kernel;

use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Render\RenderContext;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_core\SlugManager;
use Drupal\vactory_decoupled\DynamicFieldManager;
use Drupal\vactory_decoupled\EditLiveModeHelper;
use Drupal\vactory_decoupled\JsonApiGenerator;
use Drupal\vactory_decoupled\MediaFilesManager;
use Drupal\webform\Entity\Webform;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * A page whose dynamic field targets a missing webform still answers.
 *
 * The "Simple" webform template of this module stores the id of a webform.
 * When the webform is not on the site (deleted, or its config not shipped),
 * the normalizer called on the id of the component threw an error, and the
 * page answered 500 (Redmine #73645). Now the component has no elements, and
 * the missing id is logged.
 *
 * Answer read by the front: DynamicFieldManager::process() on the value of
 * the field, as the JSON:API enhancer of the field does for JSON:API and the
 * router. Rendered by Drupal: the formatter of the field. vactory_decoupled is
 * not installed (its dependencies are heavy), as in TemplateDefaultsRenderTest.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class MissingWebformTest extends KernelTestBase implements LoggerInterface {

  use DeclaredDependenciesTrait;
  use RfcLoggerTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * Messages logged on the channel of the module.
   *
   * @var string[]
   */
  protected array $logged = [];

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    if (($context['channel'] ?? '') === 'vactory_decoupled_webform' && $level <= RfcLogLevel::WARNING) {
      $this->logged[] = strtr((string) $message, $context);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies(['node', 'vactory_dynamic_field']);
    // Enabled without vactory_decoupled, which vactory_decoupled_webform
    // requires: its services are not used by the normalizer (as in
    // WebformNormalizerTest).
    $modules = [
      'path_alias',
      'file_entity',
      'captcha',
      'recaptcha',
      'webform',
      'vactory_private_files_decoupled',
      'vactory_decoupled_webform',
    ];
    $this->enableModules(array_values(array_filter($modules, fn($module) => !$this->container->get('module_handler')->moduleExists($module))));
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('file_entity', ['file_metadata']);
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['webform']);
    $this->container->get('logger.factory')->addLogger($this);

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_df',
      'entity_type' => 'node',
      'type' => 'field_wysiwyg_dynamic',
    ])->save();
    FieldConfig::create(['field_name' => 'field_df', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'DF'])->save();
    // The first account is the super user: not used.
    $this->createUser();
    $this->setUpCurrentUser([], ['access content']);
  }

  /**
   * A missing webform: no elements, the page answers, the id is logged.
   */
  public function testMissingWebform(): void {
    $node = $this->page('webform_not_on_the_site');

    $component = $this->frontAnswer($node)['components'][0];
    $this->assertSame('webform_not_on_the_site', $component['webform']['id']);
    $this->assertSame([], $component['webform']['elements']);

    // Rendered by Drupal, the formatter calls the normalizer too.
    $this->renderByDrupal($node);

    $this->assertNotEmpty($this->logged);
    foreach ($this->logged as $message) {
      $this->assertStringContainsString('webform_not_on_the_site', $message);
    }
  }

  /**
   * A missing webform with the test values asked by the front (?q[test]).
   *
   * The line of the defect: the test values are asked for the id of the
   * webform.
   */
  public function testMissingWebformWithTestValues(): void {
    $this->container->get('request_stack')->getCurrentRequest()->query->set('q', ['test' => '1']);
    $node = $this->page('webform_not_on_the_site');

    $component = $this->frontAnswer($node)['components'][0];
    $this->assertSame([], $component['webform']['elements']);
  }

  /**
   * An existing webform: the elements are unchanged by the fix.
   */
  public function testExistingWebformUnchanged(): void {
    Webform::create([
      'id' => 'contact_test',
      'title' => 'Contact test',
      'elements' => [
        'message' => [
          '#type' => 'textfield',
          '#title' => 'Message',
          '#required' => TRUE,
          '#placeholder' => 'Write text',
        ],
      ],
    ])->save();
    $node = $this->page('contact_test');

    $component = $this->frontAnswer($node)['components'][0];
    $this->assertSame('contact_test', $component['webform']['id']);
    $elements = $component['webform']['elements'];
    $this->assertSame([
      'message' => [
        'validation' => ['required' => TRUE],
        'type' => 'text',
        'label' => 'Message',
        'placeholder' => 'Write text',
        'isMultiple' => FALSE,
      ],
      'buttons' => [
        'reset' => ['hidden' => TRUE, 'text' => 'Reset'],
      ],
    ], $this->withoutVolatileKeys($elements));
    $this->renderByDrupal($node);
    $this->assertSame([], $this->logged);
  }

  /**
   * Keeps the keys compared by the characterization of an existing webform.
   */
  protected function withoutVolatileKeys(array $elements): array {
    $keep = ['validation', 'type', 'label', 'placeholder', 'helperText', 'isMultiple'];
    $elements['message'] = array_intersect_key($elements['message'], array_flip($keep));
    return $elements;
  }

  /**
   * A page with the "Simple" webform template of the module.
   */
  protected function page(string $webform_id): NodeInterface {
    $node = Node::create([
      'type' => 'page',
      'title' => 'Page with a webform',
      'field_df' => [
        'widget_id' => 'vactory_decoupled_webform:webform',
        'widget_data' => json_encode([
          [
            '_weight' => 1,
            'webform' => ['id' => $webform_id, 'style' => ''],
          ],
        ]),
      ],
    ]);
    $node->save();
    return $node;
  }

  /**
   * The field rendered by Drupal.
   */
  protected function renderByDrupal(NodeInterface $node): string {
    $build = $node->get('field_df')->view(['type' => 'field_wysiwyg_dynamic_formatter']);
    $renderer = $this->container->get('renderer');
    return (string) $renderer->executeInRenderContext(new RenderContext(), static fn() => $renderer->render($build));
  }

  /**
   * The content of the field in the answer read by the front.
   */
  protected function frontAnswer(NodeInterface $node): array {
    $manager = new DynamicFieldManager(
      $this->container->get('entity_type.manager'),
      $this->container->get('vactory_dynamic_field.vactory_provider_manager'),
      $this->createMock(MediaFilesManager::class),
      $this->container->get('entity.repository'),
      $this->createMock(JsonApiGenerator::class),
      $this->createMock(SlugManager::class),
      $this->container->get('module_handler'),
      $this->container->get('language_manager'),
      $this->container->get('vactory.views.to_api'),
      $this->container->get('config.factory'),
      $this->container->get('token'),
      $this->createMock(Client::class),
      $this->createMock(EditLiveModeHelper::class),
    );
    $result = $manager->process($node->get('field_df')->first()->getValue());
    return json_decode($result['data']['widget_data'], TRUE);
  }

}
