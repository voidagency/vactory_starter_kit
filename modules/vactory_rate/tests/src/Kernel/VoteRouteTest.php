<?php

namespace Drupal\Tests\vactory_rate\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The vote routes of vactory_rate, through the HTTP kernel.
 *
 * Requests go through routing, access checks and the controller, as a front
 * sends them (Redmine #71498, #71383).
 *
 * @group vactory_rate
 */
#[RunTestsInSeparateProcesses]
class VoteRouteTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'path_alias',
    'field',
    'text',
    'filter',
    'node',
    'views',
    'datetime',
    'votingapi',
    'rate',
    'vactory_rate',
  ];

  /**
   * Published node.
   */
  protected NodeInterface $published;

  /**
   * Unpublished node.
   */
  protected NodeInterface $unpublished;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('node');
    $this->installEntitySchema('vote');
    $this->installEntitySchema('vote_result');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('rate', ['rate_bot_agent', 'rate_bot_ip']);
    $this->installConfig(['system', 'votingapi']);
    $this->container->get('entity_type.manager')->getStorage('vote_type')->create([
      'id' => 'fivestar',
      'label' => 'Five star',
      'value_type' => 'points',
    ])->save();
    $this->container->get('entity_type.manager')->getStorage('vote_type')->create([
      'id' => 'updown',
      'label' => 'Up/Down',
      'value_type' => 'points',
    ])->save();
    $this->container->get('node.grant_storage')->writeDefault();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->published = Node::create(['type' => 'page', 'title' => 'Published', 'status' => 1]);
    $this->published->save();
    $this->unpublished = Node::create(['type' => 'page', 'title' => 'Unpublished', 'status' => 0]);
    $this->unpublished->save();
    // The first account is the super user: not used.
    $this->createUser();
    $this->setCurrentUser($this->createUser([
      'access content',
      'can vote entity',
      'Undo entity vote',
    ]));
  }

  /**
   * Handles a request the way the site does.
   */
  protected function handle(Request $request): Response {
    // An error page is built by a sub-request, which leaves a GET context on
    // the router: the next request of the same process would then get a 405.
    // @see \Drupal\Core\EventSubscriber\DefaultExceptionHtmlSubscriber::makeSubrequest()
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Sends a request and returns its status and decoded body.
   */
  protected function request(string $method, string $path): array {
    $response = $this->handle(Request::create($path, $method));
    return [
      'status' => $response->getStatusCode(),
      'body' => json_decode((string) $response->getContent(), TRUE),
    ];
  }

  /**
   * Counts the votes stored for an entity.
   */
  protected function countVotes(string $entity_type_id, int|string $entity_id): int {
    $storage = $this->container->get('entity_type.manager')->getStorage('vote');
    $storage->resetCache();
    return count($storage->loadByProperties([
      'entity_type' => $entity_type_id,
      'entity_id' => $entity_id,
    ]));
  }

  /**
   * A vote the front sends: whole or half star, on a published node.
   */
  public function testVoteOnPublishedNode(): void {
    $id = $this->published->id();
    $vote = $this->request('POST', "/api/rate/node/$id/fivestar/4.5");
    $this->assertSame(200, $vote['status']);
    $this->assertTrue($vote['body']['status']);
    $this->assertEquals(4.5, $vote['body']['fivestar']['vote_average']);
    $this->assertSame(1, $this->countVotes('node', $id));

    $results = $this->request('GET', "/api/rate/results/node/$id");
    $this->assertSame(200, $results['status']);
    $this->assertTrue($results['body']['hasVoted']);

    $undo = $this->request('POST', "/api/rate/undo/node/$id");
    $this->assertSame(200, $undo['status']);
    $this->assertTrue($undo['body']['status']);
    $this->assertSame(0, $this->countVotes('node', $id));
  }

  /**
   * Values outside those of the vote type are refused, before any storage.
   */
  public function testValueChecked(): void {
    $published = $this->published->id();

    foreach (['999999', '0', '-1', '5.5', '4.2', 'abc'] as $value) {
      $out = $this->request('POST', "/api/rate/node/$published/fivestar/$value");
      $this->assertSame(400, $out['status'], $value);
    }
    $this->assertSame(0, $this->countVotes('node', $published));

    // A vote type that does not exist.
    $type = $this->request('POST', "/api/rate/node/$published/nope/3");
    $this->assertSame(404, $type['status']);
    $this->assertSame(0, $this->countVotes('node', $published));

    foreach (['0.5', '1', '5'] as $value) {
      $this->assertSame(200, $this->request('POST', "/api/rate/node/$published/fivestar/$value")['status'], $value);
    }
  }

  /**
   * Up/down votes: 1 or -1 only.
   */
  public function testUpDownValueChecked(): void {
    $published = $this->published->id();

    foreach (['0', '2', '0.5', '-0.5', '-2', 'abc'] as $value) {
      $out = $this->request('POST', "/api/rate/node/$published/updown/$value");
      $this->assertSame(400, $out['status'], $value);
    }
    $this->assertSame(0, $this->countVotes('node', $published));

    $this->assertSame(200, $this->request('POST', "/api/rate/node/$published/updown/1")['status']);
    $this->assertSame(1, $this->countVotes('node', $published));

    // Another voter votes down.
    $this->setCurrentUser($this->createUser(['access content', 'can vote entity']));
    $this->assertSame(200, $this->request('POST', "/api/rate/node/$published/updown/-1")['status']);
    $this->assertSame(2, $this->countVotes('node', $published));
  }

  /**
   * An entity the voter cannot see takes no vote and shows no results.
   */
  public function testHiddenOrMissingEntity(): void {
    $unpublished = $this->unpublished->id();

    // A node the voter cannot see.
    $hidden = $this->request('POST', "/api/rate/node/$unpublished/fivestar/3");
    $this->assertSame(403, $hidden['status']);
    $this->assertSame(0, $this->countVotes('node', $unpublished));
    $this->assertSame(403, $this->request('GET', "/api/rate/results/node/$unpublished")['status']);
    $this->assertSame(403, $this->request('POST', "/api/rate/undo/node/$unpublished")['status']);

    // The same node for an account that can see it.
    $this->setCurrentUser($this->createUser([
      'access content',
      'can vote entity',
      'bypass node access',
    ]));
    $this->assertSame(200, $this->request('POST', "/api/rate/node/$unpublished/fivestar/3")['status']);
    $this->assertSame(1, $this->countVotes('node', $unpublished));

    // A node that does not exist.
    $missing = $this->request('POST', '/api/rate/node/4242/fivestar/3');
    $this->assertSame(404, $missing['status']);
    $this->assertSame(0, $this->countVotes('node', 4242));
    $this->assertSame(404, $this->request('GET', '/api/rate/results/node/4242')['status']);

    // An entity type that does not exist.
    $this->assertSame(404, $this->request('POST', '/api/rate/nope/1/fivestar/3')['status']);
    $this->assertSame(404, $this->request('GET', '/api/rate/results/nope/1')['status']);
  }

  /**
   * A request with a session cookie must send the CSRF header of the session.
   *
   * The account is authenticated by another provider (an OAuth token, for
   * instance) and the request also carries a Drupal session cookie, as when a
   * browser holds a back-office session. The header is then required.
   * Without a session cookie it is not (testVoteOnPublishedNode()).
   */
  public function testSessionCookieNeedsCsrfHeader(): void {
    $id = $this->published->id();
    $session_name = $this->container->get('session_configuration')->getOptions(Request::create('/'))['name'];
    $path = "/api/rate/node/$id/fivestar/4";

    $request = Request::create($path, 'POST', [], [$session_name => 'session-id']);
    $this->assertSame(403, $this->handle($request)->getStatusCode());

    $request = Request::create($path, 'POST', [], [$session_name => 'session-id']);
    $request->headers->set('X-CSRF-Token', 'not-the-session-token');
    $this->assertSame(403, $this->handle($request)->getStatusCode());
    $this->assertSame(0, $this->countVotes('node', $id));
  }

}
