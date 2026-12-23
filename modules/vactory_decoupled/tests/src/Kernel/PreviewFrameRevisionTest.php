<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The preview frame shows the requested revision (Redmine #71470).
 *
 * The back office shows the front in a frame. On the latest version and
 * revision routes, the frame pointed at the internal path of the route
 * (/node/N/latest), which the front cannot resolve: it now points at the
 * address of the page with ?revision=<vid>, the parameter the front reads.
 * The request is matched by the router (real route names and parameters),
 * then hook_preprocess_html() builds the address of the frame.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class PreviewFrameRevisionTest extends KernelTestBase {

  use ContentModerationTestTrait;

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
    'workflows',
    'content_moderation',
  ];

  /**
   * The node: published revision, then a pending draft.
   */
  protected NodeInterface $node;

  /**
   * Id of the published revision.
   */
  protected int $publishedVid;

  /**
   * Id of the pending draft.
   */
  protected int $draftVid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation']);
    // The module is not enabled (its dependencies are heavy): load its hooks.
    require_once dirname(__DIR__, 3) . '/vactory_decoupled.module';
    $this->setSetting('BASE_FRONTEND_URL', 'https://front.test/');

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $workflow = $this->createEditorialWorkflow();
    $workflow->getTypePlugin()->addEntityTypeAndBundle('node', 'page');
    $workflow->save();

    $this->node = Node::create([
      'type' => 'page',
      'title' => 'PUBLISHED',
      'moderation_state' => 'published',
    ]);
    $this->node->save();
    $this->publishedVid = (int) $this->node->getRevisionId();
    $this->node->setTitle('DRAFT');
    $this->node->set('moderation_state', 'draft');
    $this->node->setNewRevision();
    $this->node->save();
    $this->draftVid = (int) $this->node->getRevisionId();
    $this->assertNotSame($this->publishedVid, $this->draftVid);

    PathAlias::create([
      'path' => '/node/' . $this->node->id(),
      'alias' => '/ma-page',
      'langcode' => 'en',
    ])->save();
  }

  /**
   * Unchanged: the page itself, at its alias, without parameter.
   */
  public function testCanonicalPage(): void {
    $this->assertSame('https://front.test/en/ma-page', $this->frameUrl('/node/' . $this->node->id()));
  }

  /**
   * The "Latest version" tab: the pending draft.
   */
  public function testLatestVersion(): void {
    $this->assertSame(
      'https://front.test/en/ma-page?revision=' . $this->draftVid,
      $this->frameUrl('/node/' . $this->node->id() . '/latest')
    );
  }

  /**
   * View of a revision: that revision, draft or published.
   */
  public function testRevisionView(): void {
    $nid = $this->node->id();
    $this->assertSame(
      'https://front.test/en/ma-page?revision=' . $this->draftVid,
      $this->frameUrl("/node/$nid/revisions/{$this->draftVid}/view")
    );
    $this->assertSame(
      'https://front.test/en/ma-page?revision=' . $this->publishedVid,
      $this->frameUrl("/node/$nid/revisions/{$this->publishedVid}/view")
    );
  }

  /**
   * Matches the path with the router and builds the address of the frame.
   *
   * @param string $path
   *   The path requested in the back office.
   *
   * @return string
   *   The address of the frame.
   */
  protected function frameUrl(string $path): string {
    $request = Request::create($path);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $attributes = $this->container->get('router.no_access_checks')->matchRequest($request);
    $request->attributes->add($attributes);
    $this->container->get('request_stack')->push($request);
    $variables = [];
    vactory_decoupled_preprocess_html($variables);
    $this->assertTrue($variables['is_decoupled'] ?? FALSE);
    return $variables['iframe_url'];
  }

}
