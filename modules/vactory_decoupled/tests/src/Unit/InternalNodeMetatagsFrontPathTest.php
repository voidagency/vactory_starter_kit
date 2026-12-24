<?php

namespace Drupal\Tests\vactory_decoupled\Unit;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Language\Language;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled\Plugin\Field\InternalNodeMetatagsFieldItemList;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * Only URLs of the front page lose its path in metatags (Redmine #73011).
 *
 * The path and alias of the front page were removed anywhere in every URL of
 * the canonical and og:url tags: /fr/accueil-des-patients became
 * /fr-des-patients when the front page alias was /accueil. The field output is
 * checked, host replacement of the Open Graph tag included. The Kernel test
 * InternalNodeMetatagsFrontPageTest covers the same field on real nodes.
 *
 * Correction proposed by Mehdi Najeddine.
 *
 * @group vactory_decoupled
 */
final class InternalNodeMetatagsFrontPathTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Cache metadata checks its contexts when assertions are enabled.
    $contexts = $this->createMock(CacheContextsManager::class);
    $contexts->method('assertValidTokens')->willReturn(TRUE);
    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $contexts);
    \Drupal::setContainer($container);
  }

  /**
   * The canonical and og:url tags of a URL, with the given front page alias.
   */
  #[DataProvider('cases')]
  public function testPaths(string $alias, string $input, string $expected, string $source = 'path_prefix'): void {
    $property = new \ReflectionProperty(Settings::class, 'instance');
    $previous = $property->getValue();
    $request = Request::create('/');
    $host = $request->getSchemeAndHttpHost();
    $frontend = $host . '/site';
    new Settings(['BASE_FRONTEND_URL' => $frontend, 'BASE_MEDIA_URL' => $frontend]);
    try {
      $field = new class extends InternalNodeMetatagsFieldItemList {

        public function __construct() {}

        /**
         * {@inheritdoc}
         */
        public function getEntity() {
          return $this;
        }

        /**
         * {@inheritdoc}
         */
        public function getEntityTypeId() {
          return 'node';
        }

        /**
         * {@inheritdoc}
         */
        public function isNew() {
          return FALSE;
        }

        /**
         * {@inheritdoc}
         */
        public function language() {
          return new Language(['id' => 'fr']);
        }

        /**
         * {@inheritdoc}
         */
        protected function createItem($offset = 0, $value = NULL) {
          return $value;
        }

        /**
         * Computes the field for one URL; returns its normalized tags.
         */
        public function renderTags(Request $request, string $alias, string $value, string $source): array {
          $this->request = $request;
          $this->cacheMetadata = new CacheableMetadata();
          $services = new class($alias, $value, $source) {

            public function __construct(private string $alias, private string $value, private string $source) {}

            /**
             * Entity repository: the entity itself.
             */
            public function getTranslationFromContext($entity) {
              return $entity;
            }

            /**
             * Decoupled helper: no default tags.
             */
            public function metatagGetDefaultTags() {
              return [];
            }

            /**
             * Metatag manager: no tags on the entity.
             */
            public function tagsFromEntity() {
              return [];
            }

            /**
             * Module handler: no alter hook.
             */
            public function alter() {}

            /**
             * Config factory and config: front page and language negotiation.
             */
            public function get($key) {
              return match ($key) {
                'page.front' => '/node/42',
                'url.source' => $this->source,
                'url.prefixes' => ['fr' => 'fr', 'en' => 'en', 'es' => 'es-mx', 'de' => ''],
                default => $this,
              };
            }

            /**
             * Alias manager: the alias of the case.
             */
            public function getAliasByPath() {
              return $this->alias;
            }

            /**
             * Metatag manager: canonical and og:url tags of the URL.
             */
            public function generateRawElements() {
              return [
                'canonical_url' => ['#tag' => 'link', '#attributes' => ['href' => $this->value]],
                'og_url' => ['#tag' => 'meta', '#attributes' => ['content' => $this->value]],
              ];
            }

          };
          $this->entityRepository = $this->vactoryDecoupledHelper = $services;
          $this->metatagManager = $this->configFactory = $services;
          $this->moduleHandler = $this->aliasManager = $services;
          $this->computeValue();
          return $this->list[0];
        }

      };
      $tags = $field->renderTags($request, $alias, $host . $input, $source);
      self::assertSame($host . $expected, $tags[0]['attributes']['href']);
      self::assertSame($frontend . $expected, $tags[1]['attributes']['content']);
    }
    finally {
      $property->setValue(NULL, $previous);
    }
  }

  /**
   * Front page alias, URL path, expected path, language negotiation source.
   */
  public static function cases(): array {
    return [
      'plain' => ['/home', '/home', ''],
      'internal' => ['/home', '/fr/node/42', '/fr'],
      'suffix' => ['/home', '/en/home/', '/en/'],
      'alias' => ['/accueil', '/fr/accueil', '/fr'],
      'custom prefix' => ['/home', '/es-mx/home', '/es-mx'],
      'nested alias' => ['/start/index', '/en/start/index', '/en'],
      'query' => ['/home', '/en/home?next=/home', '/en?next=/home'],
      'fragment' => ['/home', '/home#top', '#top'],
      'similar slug' => ['/home', '/fr/home-care', '/fr/home-care'],
      'nested' => ['/home', '/fr/x/home', '/fr/x/home'],
      'unconfigured prefix' => ['/home', '/xx/home', '/xx/home'],
      'different node' => ['/home', '/fr/node/420', '/fr/node/420'],
      'descendant' => ['/home', '/home/item', '/home/item'],
      'in query' => ['/home', '/item?return=/home', '/item?return=/home'],
      'in fragment' => ['/home', '/item#/node/42', '/item#/node/42'],
      'no alias' => ['/node/42', '/fr/node/42', '/fr'],
      'root alias' => ['/', '/fr/article', '/fr/article'],
      'encoded alias' => ['/accueil-é', '/fr/accueil-%C3%A9', '/fr'],
      'domain negotiation' => ['/home', '/home', '', 'domain'],
      'domain negotiation, prefix-like path' => ['/home', '/fr/home', '/fr/home', 'domain'],
    ];
  }

}
