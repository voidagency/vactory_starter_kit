<?php

namespace Drupal\Tests\vactory_mailchimp_newsletter\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mailchimp\ClientFactory;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\vactory_mailchimp_newsletter\Services\CampaignsService;
use Mailchimp\MailchimpCampaigns;
use Mailchimp\MailchimpLists;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Saving a newsletter with "send test" sends it to the tester.
 *
 * The hook returned a redirect, which core ignores for hook_node_presave():
 * it only built the URL of the newsletter listing, and failed when that
 * route was missing, after the test newsletter was sent (Redmine #72851).
 *
 * @group vactory_mailchimp_newsletter
 */
#[RunTestsInSeparateProcesses]
class NodePresaveSendTestTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'options',
    'mailchimp',
    'vactory_mailchimp',
    'vactory_mailchimp_newsletter',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['mailchimp']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    NodeType::create(['type' => 'newsletter', 'name' => 'Newsletter'])->save();
  }

  /**
   * The tester is subscribed and the newsletter sent; the node is saved.
   */
  public function testSendTestNewsletter(): void {
    $campaigns = $this->createMock(MailchimpCampaigns::class);
    $campaigns->method('hasApiAccess')->willReturn(TRUE);
    $lists = $this->createMock(MailchimpLists::class);
    $lists->method('hasApiAccess')->willReturn(TRUE);
    $lists->method('getMembers')->willReturn((object) ['members' => []]);
    $lists->expects($this->once())->method('addMember')
      ->with('list-1', 'tester@example.com', ['status' => 'subscribed']);
    $factory = $this->createMock(ClientFactory::class);
    $factory->method('getByClassNameOrNull')->willReturnMap([
      ['MailchimpCampaigns', $campaigns],
      ['MailchimpLists', $lists],
    ]);
    $this->container->set('mailchimp.client_factory', $factory);
    // Built again with the replaced client factory.
    $this->container->set('mailchimp.api', NULL);
    $service = $this->createMock(CampaignsService::class);
    $service->expects($this->once())->method('mailchimpSendNewsletter')
      ->with($this->isInstanceOf(Node::class), 'list-1');
    $this->container->set('vactory_mailchimp_newsletter.campaigns.manage', $service);

    $node = Node::create([
      'type' => 'newsletter',
      'title' => 'Newsletter',
      'send_test' => 1,
      'test_audience' => 'list-1',
      'tester_email' => 'tester@example.com',
    ]);
    $node->save();

    $this->assertNotNull($node->id());
  }

}
