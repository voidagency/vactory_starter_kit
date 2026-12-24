<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Language\LanguageInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\metatag\Entity\MetatagDefaults;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\vactory_decoupled\VactoryDecoupledHelper;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * Metatags of real nodes: only the front page loses its path (Redmine #73011).
 *
 * The front reads the canonical and og:url tags of a node from its computed
 * field internal_metatag. The path and alias of the front page were removed
 * anywhere in these URLs: with a front page at /accueil, the page
 * /accueil-des-patients got /fr-des-patients, a 404. The field is built from
 * the definition of vactory_decoupled_entity_base_field_info(), with the real
 * metatag, token, alias and language services, on French nodes requested
 * under /fr.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class InternalNodeMetatagsFrontPageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'path_alias',
    'language',
    'token',
    'metatag',
    'metatag_open_graph',
  ];

  /**
   * The front page, alias /accueil.
   */
  protected NodeInterface $home;

  /**
   * Another page, alias /accueil-des-patients.
   */
  protected NodeInterface $page;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The module is not enabled (its dependencies are heavy): its helper,
    // as declared in vactory_decoupled.services.yml.
    $container->register('vactory_decoupled.helper', VactoryDecoupledHelper::class)
      ->addArgument(new Reference('entity_type.manager'))
      ->addArgument(new Reference('metatag.manager'))
      ->addArgument(new Reference('language_manager'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'language']);
    require_once dirname(__DIR__, 3) . '/vactory_decoupled.module';
    $this->setSetting('BASE_FRONTEND_URL', 'https://front.test');

    // French, under the /fr prefix of the URL negotiation.
    ConfigurableLanguage::createFromLangcode('fr')->save();
    // The language path processor is registered for a multilingual site.
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();

    // What the profile ships: canonical and og:url from the node URL.
    MetatagDefaults::create(['id' => 'global', 'label' => 'Global', 'tags' => []])->save();
    MetatagDefaults::create([
      'id' => 'node',
      'label' => 'Content',
      'tags' => ['canonical_url' => '[node:url]', 'og_url' => '[node:url]'],
    ])->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->home = $this->createPage('Accueil', '/accueil');
    $this->page = $this->createPage('Accueil des patients', '/accueil-des-patients');
    $this->config('system.site')->set('page.front', '/node/' . $this->home->id())->save();

    // A request of the front, in French.
    $request_stack = $this->container->get('request_stack');
    $request = Request::create('http://localhost/fr/node/' . $this->page->id());
    $request->setSession($request_stack->getCurrentRequest()->getSession());
    $request_stack->push($request);
    $language_manager = $this->container->get('language_manager');
    $language_manager->setNegotiator($this->container->get('language_negotiator'));
    $language_manager->reset();
  }

  /**
   * Another page keeps its URL; the front page is reduced to /fr.
   */
  public function testOnlyFrontPageIsReduced(): void {
    $this->assertSame('fr', $this->container->get('language_manager')->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId());

    // Unchanged: the front page is reduced to the language prefix.
    $this->assertSame([
      'canonical_url' => 'http://localhost/fr',
      'og_url' => 'https://front.test/fr',
    ], $this->urls($this->home));
    $this->assertSame([
      'canonical_url' => 'http://localhost/fr/accueil-des-patients',
      'og_url' => 'https://front.test/fr/accueil-des-patients',
    ], $this->urls($this->page));
  }

  /**
   * A front page path of "/" leaves the URLs of the pages unchanged.
   *
   * It used to remove every slash of the URLs.
   */
  public function testRootFrontPage(): void {
    $this->config('system.site')->set('page.front', '/')->save();

    $this->assertSame([
      'canonical_url' => 'http://localhost/fr/accueil-des-patients',
      'og_url' => 'https://front.test/fr/accueil-des-patients',
    ], $this->urls($this->page));
  }

  /**
   * A front page without a translation in the current language.
   *
   * Under /ar, a front page with only an English translation is served in
   * English: its URL is /en/home. Its English alias is still the front page
   * alias, so the URL is reduced to /en.
   */
  public function testFrontPageServedInFallbackLanguage(): void {
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('language.negotiation')->set('url.prefixes.en', 'en')->save();
    $home = Node::create(['type' => 'page', 'title' => 'Home', 'langcode' => 'en']);
    $home->save();
    PathAlias::create([
      'path' => '/node/' . $home->id(),
      'alias' => '/home',
      'langcode' => 'en',
    ])->save();
    $this->config('system.site')->set('page.front', '/node/' . $home->id())->save();

    // A request of the front, in Arabic.
    $request_stack = $this->container->get('request_stack');
    $request = Request::create('http://localhost/ar/node/' . $home->id());
    $request->setSession($request_stack->getCurrentRequest()->getSession());
    $request_stack->push($request);
    $language_manager = $this->container->get('language_manager');
    $language_manager->reset();
    $this->assertSame('ar', $language_manager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId());

    $this->assertSame([
      'canonical_url' => 'http://localhost/en',
      'og_url' => 'https://front.test/en',
    ], $this->urls($home));
  }

  /**
   * Creates a French page with an alias.
   */
  protected function createPage(string $title, string $alias): NodeInterface {
    $node = Node::create(['type' => 'page', 'title' => $title, 'langcode' => 'fr']);
    $node->save();
    PathAlias::create([
      'path' => '/node/' . $node->id(),
      'alias' => $alias,
      'langcode' => 'fr',
    ])->save();
    return $node;
  }

  /**
   * The canonical and og:url URLs of the node, as its computed field gives.
   */
  protected function urls(NodeInterface $node): array {
    $definitions = vactory_decoupled_entity_base_field_info($node->getEntityType());
    $items = $this->container->get('typed_data_manager')
      ->create($definitions['internal_metatag'], NULL, 'internal_metatag', $node->getTypedData());
    $urls = [];
    foreach ($items->getValue()[0] as $tag) {
      $urls[$tag['id']] = $tag['attributes']['href'] ?? $tag['attributes']['content'];
    }
    return $urls;
  }

}
