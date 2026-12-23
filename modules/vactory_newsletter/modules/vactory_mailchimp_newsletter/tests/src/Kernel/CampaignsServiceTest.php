<?php

namespace Drupal\Tests\vactory_mailchimp_newsletter\Kernel;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mailchimp\ClientFactory;
use Mailchimp\MailchimpCampaigns;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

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
#[RunTestsInSeparateProcesses]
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
    $this->setMailchimpClient($this->campaigns);
  }

  /**
   * Replaces the Mailchimp client; NULL: no Mailchimp access.
   */
  protected function setMailchimpClient(?MailchimpCampaigns $campaigns): void {
    $factory = $this->createMock(ClientFactory::class);
    $factory->method('getByClassNameOrNull')
      ->with('MailchimpCampaigns')
      ->willReturn($campaigns);
    $this->container->set('mailchimp.client_factory', $factory);
    // Built again with the replaced client factory.
    $this->container->set('mailchimp.api', NULL);
  }

  /**
   * Adds a logger to the channel of the module, returns it.
   */
  protected function addModuleLogger(): LoggerInterface {
    $logger = $this->createMock(LoggerInterface::class);
    $this->container->get('logger.factory')->get('vactory_mailchimp_newsletter')->addLogger($logger);
    return $logger;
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
    // Logged on the channel named after the module.
    $this->addModuleLogger()->expects($this->once())->method('log')
      ->with(RfcLogLevel::NOTICE, $this->callback(fn ($message) => str_contains((string) $message, 'was successfully saved on Mailchimp')));

    $campaign_id = $this->withoutDeprecatedApi(fn () => $this->container->get('vactory_mailchimp_newsletter.campaigns.manage')
      ->mailchimpCreateCampaign('<p>Newsletter</p>', (object) ['list_id' => 'list-1'], (object) ['title' => 'Newsletter']));

    $this->assertSame('campaign-1', $campaign_id);
    $this->assertSame([], $this->deprecations);
  }

  /**
   * Mailchimp answers without campaign ID: NULL, nothing else is called.
   *
   * @covers ::mailchimpCreateCampaign
   */
  public function testCreateCampaignWithoutId(): void {
    $this->campaigns->method('addCampaign')->willReturn((object) []);
    $this->campaigns->expects($this->never())->method('setCampaignContent');

    $campaign_id = $this->container->get('vactory_mailchimp_newsletter.campaigns.manage')
      ->mailchimpCreateCampaign('<p>Newsletter</p>', (object) ['list_id' => 'list-1'], (object) ['title' => 'Newsletter']);

    $this->assertNull($campaign_id);
  }

  /**
   * Without Mailchimp access, sending a campaign logs an error: no crash.
   *
   * @covers ::mailchimpSendCampaign
   */
  public function testSendCampaignWithoutMailchimpAccess(): void {
    $this->setMailchimpClient(NULL);
    $this->addModuleLogger()->expects($this->once())->method('log')
      ->with(RfcLogLevel::ERROR, $this->stringContains('Cannot send campaign'));

    $sent = $this->container->get('vactory_mailchimp_newsletter.campaigns.manage')
      ->mailchimpSendCampaign((object) ['id' => 'campaign-1']);

    $this->assertFalse($sent);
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
