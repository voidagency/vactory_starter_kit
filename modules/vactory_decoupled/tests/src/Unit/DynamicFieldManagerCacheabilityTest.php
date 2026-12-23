<?php

namespace Drupal\Tests\vactory_decoupled\Unit;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Utility\Token;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_core\SlugManager;
use Drupal\vactory_decoupled\DynamicFieldManager;
use Drupal\vactory_decoupled\EditLiveModeHelper;
use Drupal\vactory_decoupled\JsonApiGenerator;
use Drupal\vactory_decoupled\MediaFilesManager;
use Drupal\vactory_dynamic_field\ViewsToApi;
use GuzzleHttp\Client;

/**
 * Cacheability returned by DynamicFieldManager::process() (Redmine #73032).
 *
 * Called without its second argument (vactory_multivers, the menu hooks of
 * the projects), process() returned no cacheability: the tags gathered while
 * the template was processed were lost.
 *
 * @group vactory_decoupled
 * @coversDefaultClass \Drupal\vactory_decoupled\DynamicFieldManager
 */
class DynamicFieldManagerCacheabilityTest extends UnitTestCase {

  /**
   * Template settings: one list of article nodes.
   */
  const SETTINGS = [
    'uuid' => 'vactory_decoupled_cacheability_test',
    'name' => 'Cacheability test',
    'multiple' => FALSE,
    'fields' => [
      'list' => ['type' => 'decoupled_entity_reference', 'label' => 'List'],
    ],
  ];

  /**
   * The cacheability received by hook_df_jsonapi_output_alter().
   *
   * @var mixed
   */
  protected $hookCacheability = 'not called';

  /**
   * Builds the manager with the services that process() uses.
   */
  protected function manager(): DynamicFieldManager {
    $node_type = $this->createMock(EntityTypeInterface::class);
    $node_type->method('getKey')->willReturnMap([['status', 'status']]);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn([]);
    $storage->method('loadByProperties')->willReturn([]);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($storage);
    $entity_type_manager->method('getDefinition')->willReturn($node_type);
    $entity_type_repository = $this->createMock(EntityTypeRepositoryInterface::class);
    $entity_type_repository->method('getEntityTypeFromClass')->willReturn('image_style');

    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')->willReturn(FALSE);
    $module_handler->method('alter')->willReturnCallback(function ($type, &$data, &$context1 = NULL) {
      if ($type === 'df_jsonapi_output') {
        $this->hookCacheability = $context1;
        $context1?->addCacheTags(['df_jsonapi_output_hook']);
      }
    });

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    $container->set('entity_type.repository', $entity_type_repository);
    $container->set('module_handler', $module_handler);
    $cache_contexts_manager = $this->createMock(CacheContextsManager::class);
    $cache_contexts_manager->method('assertValidTokens')->willReturn(TRUE);
    $container->set('cache_contexts_manager', $cache_contexts_manager);
    \Drupal::setContainer($container);

    $provider = new class() {

      /**
       * Settings of the test template.
       */
      public function loadSettings($widget_id) {
        return DynamicFieldManagerCacheabilityTest::SETTINGS;
      }

    };
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('en');
    $language_manager = $this->createMock(LanguageManagerInterface::class);
    $language_manager->method('getCurrentLanguage')->willReturn($language);

    return new DynamicFieldManager(
      $entity_type_manager,
      $provider,
      $this->createMock(MediaFilesManager::class),
      $this->createMock(EntityRepositoryInterface::class),
      $this->createMock(JsonApiGenerator::class),
      $this->createMock(SlugManager::class),
      $module_handler,
      $language_manager,
      $this->createMock(ViewsToApi::class),
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(Token::class),
      $this->createMock(Client::class),
      $this->createMock(EditLiveModeHelper::class),
    );
  }

  /**
   * A stored value of the template: a list of article nodes.
   */
  protected function data(): array {
    $list = ['entity_reference' => ['entity_type' => 'node', 'bundle' => 'article']];
    return [
      'widget_id' => 'vactory_decoupled:cacheability_test',
      'widget_data' => json_encode(['0' => ['list' => $list, '_weight' => 1]]),
    ];
  }

  /**
   * Without second argument, the cacheability gathered is returned.
   *
   * @covers ::process
   */
  public function testCacheabilityWithoutSecondArgument(): void {
    $result = $this->manager()->process($this->data());

    $this->assertInstanceOf(CacheableMetadata::class, $result['cacheability']);
    $this->assertEqualsCanonicalizing(['node_list:article', 'df_jsonapi_output_hook'], $result['cacheability']->getCacheTags());
    $this->assertSame(['url.query_args:q'], $result['cacheability']->getCacheContexts());
    $this->assertInstanceOf(CacheableMetadata::class, $this->hookCacheability, 'The output hook receives a cacheability to add to.');
  }

  /**
   * With a second argument, unchanged: the same object, completed.
   *
   * @covers ::process
   */
  public function testCacheabilityWithSecondArgument(): void {
    $cacheability = (new CacheableMetadata())->addCacheTags(['caller']);
    $result = $this->manager()->process($this->data(), $cacheability);

    $this->assertSame($cacheability, $result['cacheability']);
    $this->assertSame($cacheability, $this->hookCacheability);
    $this->assertEqualsCanonicalizing(['caller', 'node_list:article', 'df_jsonapi_output_hook'], $cacheability->getCacheTags());
    $this->assertSame(['url.query_args:q'], $cacheability->getCacheContexts());
  }

}
