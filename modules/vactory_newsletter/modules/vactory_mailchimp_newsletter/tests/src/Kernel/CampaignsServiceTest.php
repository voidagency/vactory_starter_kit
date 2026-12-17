<?php

namespace Drupal\Tests\vactory_mailchimp_newsletter\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mailchimp\ClientFactory;
use Mailchimp\MailchimpCampaigns;

/**
 * The campaigns service gets the Mailchimp client from mailchimp.api.
 *
 * The function mailchimp_get_api_object() is deprecated in mailchimp 3.1 and
 * removed from mailchimp 4.0 (Redmine #72851). The Mailchimp client is
 * replaced: no network call in the test.
 *
 * @coversDefaultClass \Drupal\vactory_mailchimp_newsletter\Services\CampaignsService
 * @group vactory_mailchimp_newsletter
 */
class CampaignsServiceTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'mailchimp',
    'mailchimp_campaign',
    'vactory_mailchimp_newsletter',
  ];

  /**
   * The replaced Mailchimp campaigns client.
   *
   * @var \Mailchimp\MailchimpCampaigns|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $campaigns;

  /**
   * Deprecation messages about mailchimp_get_api_object().
   *
   * @var string[]
   */
  protected array $deprecations = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['mailchimp']);
    $this->campaigns = $this->createMock(MailchimpCampaigns::class);
    $this->campaigns->method('hasApiAccess')->willReturn(TRUE);
    $factory = $this->createMock(ClientFactory::class);
    $factory->method('getByClassNameOrNull')
      ->with('MailchimpCampaigns')
      ->willReturn($this->campaigns);
    $this->container->set('mailchimp.client_factory', $factory);
    // Built again with the replaced client factory.
    $this->container->set('mailchimp.api', NULL);
  }

  /**
   * A campaign is created with its content.
   *
   * @covers ::mailchimpCreateCampaign
   */
  public function testCreateCampaign(): void {
    $this->campaigns->expects($this->once())->method('addCampaign')
      ->willReturn((object) ['id' => 'campaign-1']);
    $this->campaigns->expects($this->once())->method('setCampaignContent')
      ->with('campaign-1', ['html' => '<p>Newsletter</p>']);

    $campaign_id = $this->withoutDeprecatedApi(fn () => $this->container->get('vactory_mailchimp_newsletter.campaigns.manage')
      ->mailchimpCreateCampaign('<p>Newsletter</p>', (object) ['list_id' => 'list-1'], (object) ['title' => 'Newsletter']));

    $this->assertSame('campaign-1', $campaign_id);
    $this->assertSame([], $this->deprecations);
  }

  /**
   * A campaign is sent.
   *
   * @covers ::mailchimpSendCampaign
   */
  public function testSendCampaign(): void {
    $this->campaigns->expects($this->once())->method('send')->with('campaign-1');
    $this->campaigns->method('getCampaign')
      ->willReturn((object) ['id' => 'campaign-1', 'status' => 'sent']);

    $sent = $this->withoutDeprecatedApi(fn () => $this->container->get('vactory_mailchimp_newsletter.campaigns.manage')
      ->mailchimpSendCampaign((object) ['id' => 'campaign-1']));

    $this->assertTrue($sent);
    $this->assertSame([], $this->deprecations);
  }

  /**
   * Runs the callback, records the deprecations of the removed API.
   *
   * The test configuration of PHPUnit does not report deprecations
   * (SYMFONY_DEPRECATIONS_HELPER disabled): they are recorded here.
   */
  protected function withoutDeprecatedApi(callable $callback): mixed {
    $previous = set_error_handler(function (int $level, string $message) use (&$previous) {
      if ($level === E_USER_DEPRECATED && str_contains($message, 'mailchimp_get_api_object')) {
        $this->deprecations[] = $message;
        return TRUE;
      }
      return $previous ? $previous(...func_get_args()) : FALSE;
    });
    try {
      return $callback();
    }
    finally {
      restore_error_handler();
    }
  }

}
