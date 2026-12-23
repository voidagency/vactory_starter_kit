<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_decoupled\BlocksManager;
use Drupal\vactory_decoupled\JsonApiClient;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

/**
 * The content of the theme blocks is computed for each request and page.
 *
 * The content of a block comes from a JSON:API sub-request that carries the
 * current page. BlocksManager::getThemeBlocks() kept it for the whole PHP
 * request: a second request (sub-request of the router, of a list) or another
 * page got the content computed for the first one (Redmine #72452).
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class ThemeBlocksPerRequestTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'block',
    'block_content',
  ];

  /**
   * Sub-requests sent for the content of the blocks.
   *
   * @var string[]
   */
  protected array $subRequests = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('block_content');
    $this->installConfig(['system', 'filter']);
    // The modules are not enabled (their dependencies are heavy): load the
    // classes of BlocksManager.
    $loader = $this->container->get('class_loader');
    $loader->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
    $loader->addPsr4('Drupal\\vactory_core\\', dirname(__DIR__, 4) . '/vactory_core/src');

    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    $block_content = BlockContent::create(['type' => 'basic', 'info' => 'Block of the page']);
    $block_content->save();
    Block::create([
      'id' => 'page_block',
      'theme' => 'stark',
      'region' => 'content',
      'plugin' => 'block_content:' . $block_content->uuid(),
      'settings' => ['label' => 'Block of the page'],
    ])->save();
  }

  /**
   * The blocks manager, its JSON:API client answering the current page.
   */
  protected function blocksManager(): BlocksManager {
    $request_stack = $this->container->get('request_stack');
    $client = $this->createMock(JsonApiClient::class);
    $client->method('serializeIndividual')->willReturnCallback(function () use ($request_stack) {
      $page = $request_stack->getCurrentRequest()->attributes->get('_raw_variables')?->get('entity') ?? 'none';
      $this->subRequests[] = $page;
      return [
        'data' => json_encode(['data' => ['attributes' => ['field_dynamic_block_components' => 'list of ' . $page]]]),
        'cache' => ['tags' => [], 'contexts' => [], 'max-age' => -1],
      ];
    });
    return new BlocksManager(
      $this->container->get('plugin.manager.block'),
      $this->container->get('theme.manager'),
      $this->container->get('entity_type.manager'),
      $this->container->get('plugin.manager.condition'),
      $client,
      $this->container->get('module_handler'),
      $this->container->get('logger.factory'),
      $this->container->get('current_user'),
      $request_stack,
    );
  }

  /**
   * Pushes the JSON:API request of a page.
   */
  protected function pushPage(string $entity): Request {
    $request = Request::create('/jsonapi/node/page/' . $entity);
    $request->attributes->set('_raw_variables', new InputBag(['entity' => $entity]));
    $this->container->get('request_stack')->push($request);
    return $request;
  }

  /**
   * Returns the content of the blocks given for a node.
   */
  protected function contents(BlocksManager $manager, int $nid): array {
    return array_column($manager->getBlocksByNode($nid), 'content');
  }

  /**
   * Two pages in one PHP request: each gets the content computed for it.
   */
  public function testEachRequestGetsItsOwnContent(): void {
    $manager = $this->blocksManager();

    $this->pushPage('page-a');
    $this->assertSame(['list of page-a'], $this->contents($manager, 1));
    $this->container->get('request_stack')->pop();

    $this->pushPage('page-b');
    $this->assertSame(['list of page-b'], $this->contents($manager, 2));
    $this->container->get('request_stack')->pop();

    $this->assertSame(['page-a', 'page-b'], $this->subRequests);
  }

  /**
   * Several nodes of one request: the content is computed once.
   */
  public function testOneRequestComputesTheContentOnce(): void {
    $manager = $this->blocksManager();
    $this->pushPage('page-a');
    $this->assertSame(['list of page-a'], $this->contents($manager, 1));
    $this->assertSame(['list of page-a'], $this->contents($manager, 2));
    $this->container->get('request_stack')->pop();
    $this->assertSame(['page-a'], $this->subRequests);
  }

}
