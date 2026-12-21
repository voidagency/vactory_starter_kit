<?php

namespace Drupal\Tests\vactory_rate\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * The vote routes of vactory_rate, through the HTTP kernel.
 *
 * Requests go through routing, access checks and the controller, as a front
 * sends them (Redmine #71498, #71383).
 *
 * @group vactory_rate
 */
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
   * Sends a request and returns its status and decoded body.
   */
  protected function request(string $method, string $path): array {
    $response = $this->container->get('http_kernel')->handle(Request::create($path, $method));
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
   * Behaviour of 3.x, before Redmine #71498 and #71383.
   */
  public function testCurrentBehaviour(): void {
    $published = $this->published->id();
    $unpublished = $this->unpublished->id();

    // A value out of the five-star range is stored.
    $out = $this->request('POST', "/api/rate/node/$published/fivestar/999999");
    $this->assertSame(200, $out['status']);
    $this->assertEquals(999999, $out['body']['fivestar']['vote_average']);

    // A node the voter cannot see takes the vote, and shows its results.
    $hidden = $this->request('POST', "/api/rate/node/$unpublished/fivestar/3");
    $this->assertSame(200, $hidden['status']);
    $this->assertSame(1, $this->countVotes('node', $unpublished));
    $results = $this->request('GET', "/api/rate/results/node/$unpublished");
    $this->assertSame(200, $results['status']);
    $this->assertEquals(3, $results['body']['fivestar']['vote_average']);

    // The two errors below are logged to stderr, which fails an isolated test.
    ini_set('error_log', '/dev/null');

    // A node that does not exist: error, after the vote is stored.
    $missing = $this->request('POST', '/api/rate/node/4242/fivestar/3');
    $this->assertSame(500, $missing['status']);
    $this->assertSame(1, $this->countVotes('node', 4242));

    // An entity type that does not exist: error.
    $type = $this->request('POST', '/api/rate/nope/1/fivestar/3');
    $this->assertSame(500, $type['status']);
  }

}
